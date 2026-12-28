<?php

namespace App\Services;

use App\Models\Certificate;
use App\Models\Endpoint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class Monitor
{
    public function __construct(private Notifier $notifier) {}

    public function check(Endpoint $e): void
    {
        $ctx = stream_context_create(['ssl' => ['capture_peer_cert' => true, 'verify_peer' => false, 'verify_peer_name' => false,
            'SNI_enabled' => true, 'peer_name' => $e->domain]]);
        $host = str_contains($e->host, ':') ? "[{$e->host}]" : $e->host;
        $sock = @stream_socket_client("ssl://{$host}:{$e->port}", $no, $err, 6, STREAM_CLIENT_CONNECT, $ctx);
        if (! $sock) {
            $e->update(['status' => 'error', 'error' => $err ?: 'Handshake TLS gagal', 'checked_at' => now()]);

            return;
        }
        $cert = stream_context_get_params($sock)['options']['ssl']['peer_certificate'];
        fclose($sock);
        $info = openssl_x509_parse($cert);
        $cn = $info['subject']['CN'] ?? null;
        $e->update(['status' => 'ok', 'error' => null, 'checked_at' => now(), 'fingerprint' => openssl_x509_fingerprint($cert, 'sha256'),
            'common_name' => is_array($cn) ? $cn[0] : $cn, 'not_after' => Carbon::createFromTimestamp($info['validTo_time_t'], config('app.timezone'))]);
    }

    /** Pengingat H-30, H-14, H-7: tiap ambang dikirim sekali per sertifikat per saluran, diulang bila gagal. */
    public function remind(): int
    {
        $items = [];
        foreach (Endpoint::whereNotNull('fingerprint')->whereNotNull('not_after')->get() as $e) {
            $items[$e->fingerprint] ??= ['name' => $e->common_name ?: $e->domain, 'until' => $e->not_after, 'at' => []];
            $items[$e->fingerprint]['at'][] = "{$e->domain}:{$e->port} ({$e->host})";
        }
        foreach (Certificate::all() as $c) {
            // Sertifikat di gudang yang tidak terpasang dan sudah ada penggantinya tidak perlu diingatkan
            $newer = Certificate::where('common_name', $c->common_name)->where('not_after', '>', $c->not_after)->exists();
            if (! isset($items[$c->fingerprint]) && ! $newer) {
                $items[$c->fingerprint] = ['name' => $c->common_name, 'until' => $c->not_after, 'at' => []];
            }
        }
        $sent = 0;
        foreach ($items as $fp => $i) {
            $days = (int) ceil(now()->diffInHours($i['until']) / 24);
            $threshold = collect(config('ssl.reminder_days'))->filter(fn ($d) => $days <= $d)->min();
            if ($threshold === null) {
                continue;
            }
            $done = DB::table('sent_reminders')->where(['fingerprint' => $fp, 'threshold' => $threshold])->pluck('channel')->all();
            $todo = array_values(array_diff($this->notifier->channels(), $done));
            if (! $todo) {
                continue;
            }
            $when = $days > 0 ? "akan kedaluwarsa dalam {$days} hari" : 'SUDAH KEDALUWARSA';
            $res = $this->notifier->send("Sertifikat {$i['name']} {$when}", array_merge(
                ["Berlaku sampai {$i['until']->timezone(config('app.timezone'))->format('d-m-Y H:i')}."],
                $i['at'] ? ['Terpasang di:', ...array_map(fn ($a) => "- {$a}", array_unique($i['at']))] : ['Belum terdeteksi terpasang di server mana pun.']), $todo);
            foreach (array_keys(array_filter($res)) as $ch) {
                DB::table('sent_reminders')->insertOrIgnore(['fingerprint' => $fp, 'threshold' => $threshold, 'channel' => $ch, 'sent_at' => now()]);
                $sent++;
            }
        }

        return $sent;
    }
}
