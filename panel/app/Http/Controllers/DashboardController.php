<?php

namespace App\Http\Controllers;

use App\Models\Certificate;
use App\Models\DeploymentTarget;
use App\Models\Endpoint;
use App\Models\Server;

class DashboardController extends Controller
{
    public function __invoke()
    {
        $buckets = ['Kedaluwarsa' => 0, '0-7 hari' => 0, '8-14 hari' => 0, '15-30 hari' => 0, '31-90 hari' => 0, '> 90 hari' => 0];
        $certs = Certificate::pluck('not_after', 'fingerprint')->union(Endpoint::whereNotNull('fingerprint')->whereNotNull('not_after')->pluck('not_after', 'fingerprint'));
        foreach ($certs as $until) {
            $d = (int) ceil(now()->diffInHours($until) / 24);
            $buckets[match (true) {
                $d <= 0 => 'Kedaluwarsa', $d <= 7 => '0-7 hari', $d <= 14 => '8-14 hari', $d <= 30 => '15-30 hari', $d <= 90 => '31-90 hari', default => '> 90 hari',
            }]++;
        }
        $results = DeploymentTarget::where('finished_at', '>=', now()->subDays(30))->whereHas('deployment', fn ($q) => $q->where('dry_run', false))
            ->selectRaw('status, count(*) c')->groupBy('status')->pluck('c', 'status');
        $soon = Endpoint::with('server')->whereNotNull('not_after')->where('not_after', '<=', now()->addDays(30))->orderBy('not_after')->limit(10)->get();

        return view('dashboard', ['buckets' => $buckets, 'soon' => $soon,
            'results' => collect(['success', 'rolled_back', 'failed'])->mapWithKeys(fn ($s) => [ucfirst(DeploymentTarget::LABELS[$s]) => (int) ($results[$s] ?? 0)])->all(),
            'stats' => ['Server' => Server::count(), 'Server siap' => Server::where('helper_ready', true)->count(), 'Sertifikat dikelola' => Certificate::count(), 'Domain bermasalah' => Endpoint::where('status', 'error')->count()]]);
    }
}
