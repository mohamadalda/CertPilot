<?php

namespace App\Services;

use App\Models\Server;
use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

/** Klien layanan eksekutor. Pesan galat dari eksekutor sudah disensor. */
class Executor
{
    private function http(int $timeout): PendingRequest
    {
        return Http::baseUrl(config('ssl.executor_url'))->withToken(config('ssl.executor_token'))->connectTimeout(5)->timeout($timeout);
    }

    private function post(string $path, array $body, int $timeout = 60): array
    {
        try {
            $r = $this->http($timeout)->post($path, $body);
        } catch (ConnectionException) {
            throw new ExecutorException('Layanan eksekutor tidak bisa dihubungi');
        }
        if ($r->failed()) {
            throw new ExecutorException($r->json('error') ?: "Eksekutor gagal (HTTP {$r->status()})");
        }

        return $r->json();
    }

    public function parseCertificate(array $files, ?string $password): array
    {
        return $this->post('/certificates/parse', compact('files', 'password'));
    }

    public function hostKey(Server $s): array
    {
        return $this->post('/servers/host-key', ['host' => $s->host, 'port' => $s->port, 'os' => $s->os], 40);
    }

    public function ping(Server $s): array
    {
        return $this->post('/servers/ping', ['server' => $s->connection()], 130);
    }

    public function prepare(Server $s, array $templates): array
    {
        return $this->post('/servers/prepare', ['server' => $s->connection(), 'templates' => $templates], 260);
    }

    public function detect(Server $s): array
    {
        return $this->post('/servers/detect', ['server' => $s->connection()], 200);
    }

    public function status(Server $s, string $id): array
    {
        return $this->post('/deploy/status', ['server' => $s->connection(), 'id' => $id], 100);
    }

    /** Jalankan deployment; $onEvent dipanggil untuk tiap langkah. Kembalikan peristiwa akhir. */
    public function deploy(Server $s, array $plan, ?array $certificate, Closure $onEvent): array
    {
        $final = null;
        try {
            $r = $this->http(1800)->withOptions(['stream' => true])
                ->post('/deploy', ['server' => $s->connection(), 'plan' => $plan, 'certificate' => $certificate]);
            if ($r->failed()) {
                return ['state' => 'failed', 'error' => "Eksekutor menolak permintaan (HTTP {$r->status()})"];
            }
            $body = $r->toPsrResponse()->getBody();
            $buf = '';
            while (! $body->eof()) {
                $buf .= $body->read(1);
                if (! str_ends_with($buf, "\n")) {
                    continue;
                }
                $e = json_decode($buf, true);
                $buf = '';
                if (($e['type'] ?? '') === 'final') {
                    $final = $e;
                } elseif ($e) {
                    $onEvent($e);
                }
            }
        } catch (\Throwable $e) {
            report(new ExecutorException('Aliran eksekutor terputus: '.$e::class));
        }

        return $final ?? ['state' => 'unknown', 'error' => 'Hubungan ke eksekutor terputus. Status akan diperiksa ulang otomatis'];
    }
}
