<?php

namespace App\Services\Ai;

use App\Models\Deployment;
use App\Models\DeploymentTarget;
use App\Models\Server;

/** Tugas-tugas AI. Keluarannya hanya ditampilkan atau menjadi draf; tidak pernah dieksekusi langsung. */
class Advisor
{
    public const ADAPTERS = ['nginx', 'apache', 'iis', 'haproxy', 'traefik', 'tomcat', 'custom', 'unknown'];

    /** Aksi lanjutan yang boleh disarankan AI, dengan label untuk pengguna. */
    public const ACTIONS = ['retry' => 'Coba lagi', 'redetect' => 'Jalankan deteksi ulang', 'prepare_server' => 'Siapkan ulang server',
        'check_credential' => 'Periksa credential', 'check_certificate' => 'Periksa sertifikat', 'fix_config' => 'Perbaiki konfigurasi service', 'manual' => 'Tangani manual'];

    public function __construct(private AiClient $ai) {}

    private static function obj(array $props): array
    {
        return ['type' => 'object', 'properties' => $props, 'required' => array_keys($props)];
    }

    private static function list(array $item): array
    {
        return ['type' => 'array', 'items' => $item];
    }

    public function explain(Deployment $d): array
    {
        $c = $d->certificate;
        $s = ['type' => 'string'];

        return $this->ai->ask('explain', 'Jelaskan rencana pemasangan sertifikat ini kepada operator: ringkasan, apa yang terjadi, dan risikonya. Jangan menambah langkah yang tidak ada di data.', [
            'sertifikat' => ['cn' => $c->common_name, 'san' => $c->sans, 'berlaku_sampai' => $c->not_after->toDateString(), 'peringatan' => $c->warnings],
            'dry_run' => $d->dry_run,
            'server' => $d->targets()->with('server')->orderBy('position')->get()->map(fn ($t) => ['nama' => $t->server->name, 'os' => $t->server->os,
                'percobaan' => $t->position === 0, 'service' => $t->plan['targets'], 'risiko_terdeteksi' => $t->plan['risks']])->all(),
        ], self::obj(['summary' => $s, 'steps' => self::list($s), 'risks' => self::list(self::obj(['level' => ['type' => 'string', 'enum' => ['low', 'medium', 'high']], 'text' => $s]))]),
            ['summary' => 'required|string|max:2000', 'steps' => 'present|array|max:15', 'steps.*' => 'string|max:500',
                'risks' => 'present|array|max:15', 'risks.*.level' => 'required|in:low,medium,high', 'risks.*.text' => 'required|string|max:500']);
    }

    public function diagnose(DeploymentTarget $t): array
    {
        $s = ['type' => 'string'];

        return $this->ai->ask('diagnose', 'Deployment sertifikat ini gagal. Tentukan penyebab paling mungkin berdasarkan log, bukti dari log, dan saran perbaikan. Bila bukti kurang, katakan begitu.', [
            'server_os' => $t->server->os, 'hasil' => DeploymentTarget::LABELS[$t->status], 'galat' => $t->error, 'service' => $t->plan['targets'],
            'langkah' => $t->steps()->orderBy('id')->get(['step', 'status', 'message'])->toArray(), 'log_service' => $t->diagnostics,
        ], self::obj(['cause' => $s, 'evidence' => self::list($s), 'suggestions' => self::list($s), 'action' => ['type' => 'string', 'enum' => array_keys(self::ACTIONS)]]),
            ['cause' => 'required|string|max:2000', 'evidence' => 'present|array|max:8', 'evidence.*' => 'string|max:600',
                'suggestions' => 'present|array|max:8', 'suggestions.*' => 'string|max:600', 'action' => 'required|in:'.implode(',', array_keys(self::ACTIONS))]);
    }

    /** Petakan listener TLS yang tidak dikenali ke adapter yang tersedia. */
    public function mapUnknown(Server $server): array
    {
        $found = $server->detection['unknown'] ?? [];
        $s = ['type' => 'string'];
        $r = $this->ai->ask('map', 'Petakan tiap listener TLS yang belum dikenali ke salah satu adapter yang tersedia. Pakai "custom" bila butuh template kustom dan "unknown" bila tidak yakin.', [
            'os' => $server->os, 'listener' => $found, 'service_dikenali' => $server->services()->pluck('key')->all(),
        ], self::obj(['items' => self::list(self::obj(['port' => ['type' => 'integer'], 'adapter' => ['type' => 'string', 'enum' => self::ADAPTERS], 'reason' => $s]))]),
            ['items' => 'present|array|max:40', 'items.*.port' => 'required|integer', 'items.*.adapter' => 'required|in:'.implode(',', self::ADAPTERS), 'items.*.reason' => 'required|string|max:500']);
        $ports = array_column($found, 'port');

        return array_values(array_filter($r['items'], fn ($i) => in_array($i['port'], $ports, true)));
    }

    public function draftTemplate(string $os, string $description, array $listener): array
    {
        $s = ['type' => 'string'];
        $roles = 'fullchain,cert,chain,key,bundle';

        return $this->ai->ask('template', 'Buat draf template pembaruan sertifikat untuk service ini. files berisi path absolut file sertifikat yang SUDAH ada. '
            .'test_command hanya memeriksa konfigurasi tanpa mengubah apa pun. reload_command memuat ulang service. Tulis di notes hal yang harus diperiksa admin.',
            ['os' => $os, 'deskripsi_admin' => $description, 'listener' => $listener],
            self::obj(['name' => $s, 'files' => self::list(self::obj(['path' => $s, 'role' => ['type' => 'string', 'enum' => explode(',', $roles)]])),
                'test_command' => $s, 'reload_command' => $s, 'port' => ['type' => 'integer'], 'notes' => $s]),
            ['name' => 'required|string|max:100', 'files' => 'required|array|min:1|max:10', 'files.*.path' => ['required', 'string', 'max:500', 'regex:#^(/|[A-Za-z]:\\\\)#'],
                'files.*.role' => 'required|in:'.$roles, 'test_command' => 'required|string|max:1000', 'reload_command' => 'required|string|max:1000',
                'port' => 'required|integer|between:1,65535', 'notes' => 'present|nullable|string|max:3000']);
    }
}
