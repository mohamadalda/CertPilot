<?php

namespace App\Services;

use App\Jobs\ExplainDeployment;
use App\Jobs\RunDeployment;
use App\Models\Backup;
use App\Models\Certificate;
use App\Models\Deployment;
use App\Models\Server;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class DeploymentService
{
    public function __construct(private PlanBuilder $plans) {}

    private function txn(): string
    {
        return 'd'.strtolower((string) Str::ulid());
    }

    /** $selection: [server_id => [site id, ...]]; server pertama menjadi server percobaan. */
    public function create(Certificate $cert, array $selection, bool $dryRun, User $by): Deployment
    {
        $dep = DB::transaction(function () use ($cert, $selection, $dryRun, $by) {
            $dep = Deployment::create(['certificate_id' => $cert->id, 'dry_run' => $dryRun, 'created_by' => $by->id, 'status' => 'draft']);
            $pos = 0;
            foreach ($selection as $serverId => $sites) {
                $server = Server::with('services')->findOrFail($serverId);
                if ($why = $server->blocker()) {
                    throw new ExecutorException("{$server->name}: {$why}");
                }
                $dep->targets()->create(['server_id' => $server->id, 'position' => $pos++, 'txn_id' => $this->txn(),
                    'plan' => $this->plans->build($server, $cert, $sites) + ['dry_run' => $dryRun]]);
            }
            $dep->update(['plan_hash' => $dep->computeHash(), 'ai_status' => 'pending']);

            return $dep;
        });
        Audit::log('deployment.create', "Deployment #{$dep->id}", ['sertifikat' => $cert->common_name, 'server' => count($selection), 'dry_run' => $dryRun]);
        ExplainDeployment::dispatch($dep->id);

        return $dep;
    }

    public function restore(Backup $backup, User $by): Deployment
    {
        $src = $backup->target;
        $prev = collect($backup->previous);
        $plan = collect($src->plan)->except(['dry_run', 'risks'])->all();
        foreach ($plan['targets'] as &$t) {
            foreach ($t['verify'] as &$v) {
                $v['expected'] = $prev->first(fn ($p) => $p['service_key'] === $t['service_key'] && $p['port'] === $v['port'] && $p['sni'] === $v['sni'])['fingerprint']
                    ?? throw new ExecutorException('Data backup tidak lengkap');
            }
        }
        $plan += ['restore_of' => $backup->txn_id, 'risks' => [['level' => 'medium', 'text' => 'Sertifikat sebelumnya akan dipasang kembali']]];
        $dep = DB::transaction(function () use ($plan, $src, $by) {
            $dep = Deployment::create(['certificate_id' => $src->deployment->certificate_id, 'type' => 'restore', 'created_by' => $by->id]);
            $dep->targets()->create(['server_id' => $src->server_id, 'position' => 0, 'txn_id' => $this->txn(), 'plan' => $plan]);
            $dep->update(['plan_hash' => $dep->computeHash()]);

            return $dep;
        });
        Audit::log('deployment.restore', "Deployment #{$dep->id}", ['dari' => $src->deployment_id]);

        return $dep;
    }

    public function approve(Deployment $dep, string $hash, ?Carbon $at, User $by): void
    {
        if (! hash_equals((string) $dep->plan_hash, $hash) || $dep->computeHash() !== $hash) {
            throw new ExecutorException('Rencana berubah sejak halaman dibuka. Muat ulang lalu tinjau kembali');
        }
        if ($dep->type === 'deploy' && $dep->certificate->not_after->isBefore($at ?? now())) {
            throw new ExecutorException('Sertifikat sudah kedaluwarsa pada waktu itu');
        }
        // Pembaruan bersyarat: dua klik bersamaan tidak bisa menyetujui dua kali
        $ok = Deployment::whereKey($dep->id)->where('status', 'draft')->update(['status' => 'approved', 'approved_by' => $by->id,
            'approved_at' => now(), 'scheduled_at' => $at]);
        if (! $ok) {
            throw new ExecutorException('Deployment ini sudah diproses');
        }
        Audit::log('deployment.approve', "Deployment #{$dep->id}", ['jadwal' => $at?->toDateTimeString() ?? 'langsung', 'plan_hash' => $hash]);
        if (! $at) {
            RunDeployment::dispatch($dep->id);
        }
    }

    public function cancel(Deployment $dep): void
    {
        if (! Deployment::whereKey($dep->id)->whereIn('status', ['draft', 'approved'])->update(['status' => 'cancelled', 'finished_at' => now()])) {
            throw new ExecutorException('Deployment yang sudah berjalan tidak bisa dibatalkan');
        }
        $dep->targets()->update(['status' => 'cancelled']);
        Audit::log('deployment.cancel', "Deployment #{$dep->id}");
    }
}
