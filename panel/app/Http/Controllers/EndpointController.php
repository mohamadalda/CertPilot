<?php

namespace App\Http\Controllers;

use App\Models\Endpoint;
use App\Services\Audit;
use App\Services\Monitor;
use App\Support\DataTable;
use Illuminate\Http\Request;

class EndpointController extends Controller
{
    public function index()
    {
        return view('endpoints.index');
    }

    public function data(Request $r)
    {
        return DataTable::json($r, Endpoint::with('server'), ['domain', 'host', 'common_name', 'not_after', 'status', 'checked_at'], ['domain', 'host', 'common_name', 'server.name'],
            fn ($e) => ['id' => $e->id, 'domain' => $e->domain, 'host' => "{$e->host}:{$e->port}", 'server' => $e->server?->name, 'common_name' => $e->common_name, 'not_after' => $e->not_after?->format('d-m-Y'),
                'days' => $e->not_after ? (int) floor(now()->diffInDays($e->not_after)) : null, 'status' => $e->status, 'error' => $e->error, 'checked' => $e->checked_at?->diffForHumans()]);
    }

    public function store(Request $r, Monitor $m)
    {
        $host = ['string', 'max:255', 'regex:/^[A-Za-z0-9]([A-Za-z0-9.:-]*[A-Za-z0-9])?$/'];
        $d = $r->validate(['domain' => ['required', ...$host], 'host' => ['nullable', ...$host], 'port' => 'required|integer|between:1,65535']);
        $e = Endpoint::firstOrCreate(['domain' => $d['domain'], 'host' => $d['host'] ?? $d['domain'], 'port' => $d['port']]);
        $m->check($e);
        Audit::log('endpoint.create', $e->domain);

        return ['message' => $e->status === 'ok' ? 'Domain dipantau' : 'Domain ditambahkan, tetapi belum bisa dihubungi'];
    }

    public function check(Endpoint $endpoint, Monitor $m)
    {
        $m->check($endpoint);

        return ['message' => $endpoint->status === 'ok' ? 'Pemeriksaan berhasil' : 'Gagal: '.$endpoint->error];
    }

    public function destroy(Endpoint $endpoint)
    {
        $endpoint->delete();
        Audit::log('endpoint.delete', $endpoint->domain);

        return ['message' => 'Domain dihapus dari pemantauan'];
    }
}
