<?php

namespace App\Http\Controllers;

use App\Models\Server;
use App\Models\ServerGroup;
use App\Services\Audit;
use App\Support\DataTable;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class GroupController extends Controller
{
    public function index()
    {
        return view('admin.groups', ['servers' => Server::orderBy('name')->get(['id', 'name'])]);
    }

    public function data(Request $r)
    {
        return DataTable::json($r, ServerGroup::withCount('servers'), ['name', 'description', 'servers_count'], ['name', 'description'], fn ($g) => $g->only(['id', 'name', 'description', 'servers_count']));
    }

    public function edit(int $id)
    {
        $g = ServerGroup::findOrFail($id);

        return $g->only(['id', 'name', 'description']) + ['servers' => $g->servers()->pluck('servers.id')];
    }

    public function store(Request $r)
    {
        return $this->save($r, new ServerGroup);
    }

    public function update(Request $r, int $id)
    {
        return $this->save($r, ServerGroup::findOrFail($id));
    }

    private function save(Request $r, ServerGroup $g)
    {
        $d = $r->validate(['name' => ['required', 'string', 'max:100', Rule::unique('server_groups')->ignore($g)], 'description' => 'nullable|string|max:255', 'servers' => 'array', 'servers.*' => 'exists:servers,id']);
        $g->fill(collect($d)->except('servers')->all())->save();
        $g->servers()->sync($d['servers'] ?? []);
        Audit::log('group.save', $g->name);

        return ['message' => 'Grup disimpan'];
    }

    public function destroy(int $id)
    {
        $g = ServerGroup::findOrFail($id);
        $g->delete();
        Audit::log('group.delete', $g->name);

        return ['message' => 'Grup dihapus'];
    }
}
