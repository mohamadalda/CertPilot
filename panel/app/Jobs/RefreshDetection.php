<?php

namespace App\Jobs;

use App\Models\Endpoint;
use App\Models\Server;
use App\Services\ExecutorException;
use App\Services\Monitor;
use App\Services\ServerService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

class RefreshDetection implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 300;

    public function __construct(public int $serverId)
    {
        $this->onQueue('default');
    }

    public function handle(ServerService $servers, Monitor $monitor): void
    {
        $s = Server::find($this->serverId);
        try {
            $s && $servers->detect($s);
        } catch (ExecutorException) {
            return; // galat sudah tercatat di server
        }
        Endpoint::where('server_id', $this->serverId)->get()->each(fn ($e) => $monitor->check($e));
    }
}
