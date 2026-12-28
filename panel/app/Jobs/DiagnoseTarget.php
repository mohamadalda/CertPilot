<?php

namespace App\Jobs;

use App\Models\DeploymentTarget;
use App\Services\Ai\Advisor;
use App\Services\Ai\AiException;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

class DiagnoseTarget implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 600;

    public function __construct(public int $targetId)
    {
        $this->onQueue('ai');
    }

    public function handle(Advisor $ai): void
    {
        $t = DeploymentTarget::find($this->targetId);
        try {
            $t?->update(['ai_diagnosis' => $ai->diagnose($t), 'ai_status' => 'ok']);
        } catch (AiException $e) {
            $t->update(['ai_status' => 'failed']);
        }
    }
}
