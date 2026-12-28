<?php

namespace App\Jobs;

use App\Models\Deployment;
use App\Services\Ai\Advisor;
use App\Services\Ai\AiException;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

class ExplainDeployment implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 600;

    public function __construct(public int $deploymentId)
    {
        $this->onQueue('ai');
    }

    public function handle(Advisor $ai): void
    {
        $d = Deployment::find($this->deploymentId);
        try {
            $d?->update(['ai_explanation' => $ai->explain($d), 'ai_status' => 'ok']);
        } catch (AiException $e) {
            $d->update(['ai_status' => 'failed']);
        }
    }
}
