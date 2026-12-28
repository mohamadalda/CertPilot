<?php

namespace App\Jobs;

use App\Models\Deployment;
use App\Models\DeploymentTarget;
use App\Services\TargetRunner;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

class RunDeployment implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 2100;

    public function __construct(public int $deploymentId)
    {
        $this->onQueue('deployments');
    }

    public function handle(TargetRunner $runner): void
    {
        $d = Deployment::findOrFail($this->deploymentId);
        if ($d->status !== 'approved') {
            return;
        }
        if ($d->computeHash() !== $d->plan_hash) {
            $d->targets()->update(['status' => 'cancelled', 'error' => 'Isi rencana tidak sama dengan yang disetujui']);
            $d->update(['status' => 'failed', 'finished_at' => now()]);

            return;
        }
        if (! Deployment::whereKey($d->id)->where('status', 'approved')->update(['status' => 'running', 'started_at' => now()])) {
            return;
        }
        [$canary, $rest] = [$d->targets()->orderBy('position')->first(), $d->targets()->where('position', '>', 0)->orderBy('position')->get()];
        if ($runner->run($canary)) {
            $rest->each(fn ($t) => RunTarget::dispatch($t->id));
        } else {
            $d->targets()->where('status', 'pending')->update(['status' => 'cancelled', 'error' => 'Dihentikan karena server percobaan gagal']);
        }
        $runner->finalize($d);
    }

    /** Worker mati di tengah jalan: helper di server tetap aman, status diperiksa ulang oleh penjadwal. */
    public function failed(): void
    {
        DeploymentTarget::where('deployment_id', $this->deploymentId)->where('status', 'running')->update(['needs_reconcile' => true]);
        DeploymentTarget::where('deployment_id', $this->deploymentId)->where('status', 'pending')
            ->update(['status' => 'cancelled', 'error' => 'Dihentikan karena proses terputus']);
    }
}
