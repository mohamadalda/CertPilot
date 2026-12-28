<?php

namespace App\Http\Controllers;

use App\Models\AiRequest;
use App\Models\AuditLog;
use App\Models\Setting;
use App\Services\Audit;
use App\Services\Notifier;
use App\Support\DataTable;
use Illuminate\Http\Request;

class SettingController extends Controller
{
    public function edit()
    {
        $v = [];
        foreach (array_keys(config('ssl.defaults')) as $k) {
            $x = Setting::read($k);
            $v[$k] = in_array($k, config('ssl.sealed_settings'), true) ? (bool) $x : $x;
        }

        return view('admin.settings', ['v' => $v, 'requests' => AiRequest::latest('id')->limit(10)->get()]);
    }

    public function update(Request $r)
    {
        $d = $r->validate(['commit_timeout' => 'required|integer|between:30,900', 'backup_retention_days' => 'required|integer|between:1,365', 'ai_enabled' => 'boolean', 'ai_driver' => 'required|in:ollama,anthropic',
            'ollama_url' => 'required|url:http,https', 'ollama_model' => 'required|string|max:100', 'anthropic_model' => 'required|string|max:100', 'anthropic_key' => 'nullable|string|max:255',
            'notify_emails' => ['nullable', 'string', 'max:1000', 'regex:/\A[A-Za-z0-9._%+@, -]*\z/'], 'telegram_token' => ['nullable', 'regex:/\A\d+:[A-Za-z0-9_-]+\z/'], 'telegram_chat_id' => ['nullable', 'regex:/\A(-?\d+|@\w+)\z/']]);
        $d['ai_enabled'] = $r->boolean('ai_enabled');
        foreach ($d as $k => $x) {
            // Rahasia yang dikosongkan berarti tidak diubah
            if ($x === null && in_array($k, config('ssl.sealed_settings'), true)) {
                continue;
            }
            Setting::write($k, in_array($k, ['commit_timeout', 'backup_retention_days'], true) ? (int) $x : ($x ?? ''));
        }
        Audit::log('settings.update', null, ['driver_ai' => $d['ai_driver'], 'ai_aktif' => $d['ai_enabled']]);

        return back()->with('ok', 'Pengaturan disimpan');
    }

    public function testNotification(Notifier $n)
    {
        $res = $n->send('Uji notifikasi', ['Notifikasi dari CertPilot berfungsi.']);
        if (! $res) {
            return response()->json(['message' => 'Belum ada saluran yang diisi'], 422);
        }

        return ['message' => collect($res)->map(fn ($ok, $ch) => ucfirst($ch).($ok ? ' terkirim' : ' gagal'))->implode(', ')];
    }

    public function audit()
    {
        return view('admin.audit');
    }

    public function auditData(Request $r)
    {
        return DataTable::json($r, AuditLog::query(), ['created_at', 'actor', 'action', 'subject', 'ip'], ['actor', 'action', 'subject', 'ip'], fn ($a) => ['at' => $a->created_at->format('d-m-Y H:i:s'), 'actor' => $a->actor, 'action' => $a->action, 'subject' => $a->subject,
            'meta' => collect($a->meta)->map(fn ($v, $k) => "$k: ".(is_scalar($v) ? var_export($v, true) : json_encode($v)))->implode(', '), 'ip' => $a->ip]);
    }
}
