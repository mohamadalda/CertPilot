<?php

namespace App\Jobs;

use App\Models\DeploymentTarget;
use App\Services\TargetRunner;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

class RunTarget implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 2100;

    public function __construct(public int $targetId)
    {
        $this->onQueue('deployments');
    }

    public function handle(TargetRunner $runner): void
    {
        $runner->run(DeploymentTarget::findOrFail($this->targetId));
    }

    /** Worker mati di tengah jalan: helper di server tetap aman, status diperiksa ulang oleh penjadwal. */
    public function failed(): void
    {
        DeploymentTarget::whereKey($this->targetId)->where('status', 'running')->update(['needs_reconcile' => true]);
    }
}
