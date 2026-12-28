<?php

namespace App\Http\Controllers;

use App\Models\Credential;
use App\Models\Server;
use App\Models\ServerGroup;
use App\Services\Ai\Advisor;
use App\Services\Audit;
use App\Services\Executor;
use App\Services\ExecutorException;
use App\Services\ServerService;
use App\Support\DataTable;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ServerController extends Controller
{
    public function index()
    {
        $admin = auth()->user()->isAdmin();

        return view('servers.index', ['credentials' => $admin ? Credential::orderBy('name')->get(['id', 'name', 'type']) : [], 'groups' => ServerGroup::orderBy('name')->get()]);
    }

    public function data(Request $r)
    {
        $q = Server::with('groups')->withCount('services');
        if ($r->filled('group')) {
            $q->whereHas('groups', fn ($x) => $x->whereKey($r->integer('group')));
        }

        return DataTable::json($r, $q, ['name', 'host', 'os', null, null, 'detected_at'], ['name', 'host', 'groups.name'], fn ($s) => [
            'id' => $s->id, 'name' => $s->name, 'host' => "{$s->host}:{$s->port}", 'os' => $s->os, 'groups' => $s->groups->pluck('name'),
            'state' => $s->blocker() ?? 'Siap', 'ready' => ! $s->blocker(), 'error' => $s->last_error, 'services' => $s->services_count, 'detected' => $s->detected_at?->diffForHumans()]);
    }

    public function show(Server $server)
    {
        return view('servers.show', ['server' => $server->load('services', 'groups', 'credential'),
            'targets' => $server->hasMany(\App\Models\DeploymentTarget::class)->with('deployment.certificate', 'backup')->latest('id')->limit(10)->get()]);
    }

    public function edit(Server $server)
    {
        return $server->only(['id', 'name', 'host', 'port', 'os', 'credential_id', 'verify_mode', 'winrm_transport']) + ['groups' => $server->groups()->pluck('server_groups.id')];
    }

    private function rules(Request $r, ?Server $s = null): array
    {
        $d = $r->validate([
            'name' => ['required', 'string', 'max:100', Rule::unique('servers')->ignore($s)],
            // Tidak boleh diawali '-' karena dipakai sebagai argumen ssh
            'host' => ['required', 'string', 'max:255', 'regex:/^[A-Za-z0-9]([A-Za-z0-9.:-]*[A-Za-z0-9])?$/', Rule::unique('servers')->where('port', $r->input('port'))->ignore($s)],
            'port' => 'required|integer|between:1,65535', 'os' => 'required|in:linux,windows', 'credential_id' => 'required|exists:credentials,id',
            'verify_mode' => 'required|in:executor,target', 'winrm_transport' => 'required|in:ntlm,basic,credssp', 'groups' => 'array', 'groups.*' => 'exists:server_groups,id']);
        if ($d['os'] === 'windows' && Credential::find($d['credential_id'])->type === 'key') {
            abort(response()->json(['message' => 'Server Windows memerlukan credential berjenis password'], 422));
        }

        return $d;
    }

    public function store(Request $r)
    {
        $d = $this->rules($r);
        $s = Server::create(collect($d)->except('groups')->all());
        $s->groups()->sync($d['groups'] ?? []);
        Audit::log('server.create', $s->name, ['host' => $s->host]);

        return ['id' => $s->id, 'message' => 'Server ditambahkan. Lanjutkan dengan mengonfirmasi identitasnya', 'redirect' => route('servers.show', $s)];
    }

    public function update(Request $r, Server $server)
    {
        $d = $this->rules($r, $server);
        $server->fill(collect($d)->except('groups')->all());
        if ($server->isDirty(['host', 'port', 'os'])) {
            // Alamat baru berarti mesin yang mungkin berbeda: identitas harus dikonfirmasi ulang
            $server->fill(['host_key' => null, 'host_key_fingerprint' => null, 'helper_ready' => false, 'detected_at' => null]);
            $server->services()->delete();
        }
        $server->save();
        $server->groups()->sync($d['groups'] ?? []);
        Audit::log('server.update', $server->name);

        return ['message' => 'Server diperbarui'];
    }

    public function destroy(Server $server)
    {
        if (\App\Models\DeploymentTarget::where('server_id', $server->id)->exists()) {
            throw new ExecutorException('Server punya riwayat deployment sehingga tidak bisa dihapus');
        }
        $server->delete();
        Audit::log('server.delete', $server->name);

        return ['message' => 'Server dihapus'];
    }

    public function hostKey(Server $server, Executor $x, Request $r)
    {
        $k = $x->hostKey($server);
        $r->session()->put("hostkey.{$server->id}", $k);

        return ['type' => $k['type'], 'fingerprint' => $k['fingerprint'], 'changed' => $server->host_key && $server->host_key !== $k['host_key']];
    }

    public function trust(Server $server, Request $r)
    {
        // Yang disimpan persis yang tadi ditampilkan ke admin
        $k = $r->session()->pull("hostkey.{$server->id}");
        if (! $k || $k['fingerprint'] !== $r->input('fingerprint')) {
            throw new ExecutorException('Ambil ulang identitas server lalu konfirmasi');
        }
        $server->update(['host_key' => $k['host_key'], 'host_key_fingerprint' => $k['fingerprint']]);
        Audit::log('server.trust', $server->name, ['fingerprint' => $k['fingerprint']]);

        return ['message' => 'Identitas server dikonfirmasi', 'reload' => true];
    }

    public function test(Server $server, ServerService $s)
    {
        $s->test($server);

        return ['message' => $server->helper_ready ? 'Koneksi berhasil, server siap' : 'Koneksi berhasil. Server perlu disiapkan', 'reload' => true];
    }

    public function prepare(Server $server, ServerService $s)
    {
        $s->prepare($server);
        Audit::log('server.prepare', $server->name);

        return ['message' => 'Helper terpasang, server siap', 'reload' => true];
    }

    public function detect(Server $server, ServerService $s)
    {
        $s->detect($server);
        Audit::log('server.detect', $server->name);

        return ['message' => 'Deteksi selesai', 'reload' => true];
    }

    public function map(Server $server, Advisor $ai)
    {
        return ['items' => $ai->mapUnknown($server)];
    }
}
