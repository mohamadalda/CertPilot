<?php

namespace App\Services;

use App\Models\Certificate;
use App\Models\Server;
use App\Support\Domains;

/** Menyusun rencana secara deterministik dari hasil deteksi. AI hanya menjelaskan hasilnya. */
class PlanBuilder
{
    /** Semua titik sertifikat di server beserta kecocokannya dengan sertifikat baru. */
    public function candidates(Server $server, Certificate $cert): array
    {
        $out = [];
        foreach ($server->services as $svc) {
            foreach ($svc->sites as $i => $site) {
                $domains = $site['domains'] ?: ($site['cert']['sans'] ?? []);
                $covered = array_values(array_filter($domains, fn ($d) => Domains::covers($cert->sans, $d)));
                $out[] = ['id' => $svc->id.':'.$i, 'service_key' => $svc->key, 'adapter' => $svc->adapter, 'container' => $svc->container,
                    'port' => $site['port'], 'domains' => $domains, 'uncovered' => array_values(array_diff($domains, $covered)),
                    'match' => $covered !== [], 'manual' => $site['manual'], 'reason' => $site['reason'],
                    'files' => array_map(fn ($f) => ['path' => $f['path'], 'role' => $f['role']], $site['files']),
                    'current' => $site['cert'], 'same' => ($site['cert']['fingerprint'] ?? null) === $cert->fingerprint];
            }
        }

        return $out;
    }

    public function build(Server $server, Certificate $cert, array $siteIds): array
    {
        $all = [];
        foreach ($server->services as $svc) {
            foreach ($svc->sites as $i => $site) {
                $all[$svc->id.':'.$i] = ['svc' => $svc, 'site' => $site];
            }
        }
        $picked = array_intersect_key($all, array_flip($siteIds));
        if (! $picked || count($picked) !== count(array_unique($siteIds))) {
            throw new ExecutorException("Pilihan service di {$server->name} sudah berubah. Muat ulang rencana");
        }
        $risks = [];
        $risk = function (string $level, string $text) use (&$risks) {
            $risks[$text] = ['level' => $level, 'text' => $text];
        };
        foreach ($picked as $p) {
            if ($p['site']['manual']) {
                throw new ExecutorException("{$p['svc']->key}: {$p['site']['reason']}");
            }
        }
        // File yang dipakai bersama ikut mengubah situs lain, jadi situs itu wajib masuk rencana.
        $real = fn ($s) => array_map(fn ($f) => $f['realpath'] ?? $f['path'], $s['files']);
        do {
            $paths = array_merge(...array_values(array_map(fn ($p) => $real($p['site']), $picked)));
            $added = false;
            foreach ($all as $id => $p) {
                if (! isset($picked[$id]) && array_intersect($real($p['site']), $paths)) {
                    if ($p['site']['manual']) {
                        throw new ExecutorException("{$p['svc']->key} memakai file yang sama tetapi harus ditangani manual: {$p['site']['reason']}");
                    }
                    $picked[$id] = $p;
                    $added = true;
                    $name = implode(', ', $p['site']['domains']) ?: "port {$p['site']['port']}";
                    $risk('medium', "{$p['svc']->key} ({$name}) memakai file sertifikat yang sama, jadi ikut diperbarui");
                }
            }
        } while ($added);

        $targets = [];
        foreach ($picked as $p) {
            [$svc, $site] = [$p['svc'], $p['site']];
            $t = &$targets[$svc->key];
            $t ??= ['service_key' => $svc->key, 'test' => $svc->test_command, 'reload' => $svc->reload_command, 'files' => [], 'verify' => []];
            foreach ($site['files'] as $f) {
                $t['files'][$f['path']] = ['path' => $f['path'], 'role' => $f['role']];
                if (str_contains(($f['realpath'] ?? '').$f['path'], '/etc/letsencrypt/')) {
                    $risk('high', "{$f['path']} dikelola certbot dan bisa tertimpa saat perpanjangan otomatis");
                }
            }
            $sni = Domains::sni($site['domains'] ?: array_merge(
                array_filter($cert->sans, fn ($d) => ! str_starts_with($d, '*')), $cert->sans));
            $v = ['port' => $site['port'], 'public_port' => $site['public_port'], 'sni' => $sni];
            $t['verify']["{$v['port']}|{$sni}"] = $v;
            unset($t);

            $domains = $site['domains'] ?: ($site['cert']['sans'] ?? []);
            $bad = array_filter($domains, fn ($d) => ! Domains::covers($cert->sans, $d));
            if ($bad) {
                $risk('high', "{$svc->key}: domain ".implode(', ', $bad).' tidak tercakup sertifikat baru dan akan memunculkan peringatan di browser');
            }
            if (($old = $site['cert']) && $old['not_after'] && strtotime($old['not_after']) > $cert->not_after->timestamp) {
                $risk('medium', "{$svc->key}: sertifikat yang aktif berlaku lebih lama daripada sertifikat baru");
            }
            if ($svc->adapter === 'tomcat' || ($server->os === 'windows' && $svc->adapter !== 'iis')) {
                $risk('medium', "{$svc->key} harus dimulai ulang, layanan terputus sesaat");
            }
        }
        if ($cert->not_before->isFuture()) {
            $risk('high', 'Sertifikat baru belum mulai berlaku');
        }

        return ['fingerprint' => $cert->fingerprint, 'commit_timeout' => (int) \App\Models\Setting::read('commit_timeout'),
            'retention_days' => (int) \App\Models\Setting::read('backup_retention_days'),
            'risks' => array_values($risks),
            'targets' => array_values(array_map(fn ($t) => ['files' => array_values($t['files']), 'verify' => array_values($t['verify'])] + $t, $targets))];
    }
}
