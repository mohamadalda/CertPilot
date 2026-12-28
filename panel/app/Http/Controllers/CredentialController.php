<?php

namespace App\Http\Controllers;

use App\Models\Credential;
use App\Services\Audit;
use App\Services\ExecutorException;
use App\Support\DataTable;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class CredentialController extends Controller
{
    private const SECRETS = ['password', 'private_key', 'passphrase', 'become_password'];

    public function index()
    {
        return view('admin.credentials');
    }

    public function data(Request $r)
    {
        return DataTable::json($r, Credential::withCount('servers'), ['name', 'type', 'username', 'servers_count'], ['name', 'username'], fn ($c) => $c->only(['id', 'name', 'type', 'username', 'servers_count']));
    }

    /** Rahasia tidak pernah dikirim balik ke browser. */
    public function edit(int $id)
    {
        return Credential::findOrFail($id)->only(['id', 'name', 'type', 'username']);
    }

    public function store(Request $r)
    {
        return $this->save($r, new Credential);
    }

    public function update(Request $r, int $id)
    {
        return $this->save($r, Credential::findOrFail($id));
    }

    private function save(Request $r, Credential $c)
    {
        $new = ! $c->exists || $c->type !== $r->input('type');
        $need = fn ($t) => [Rule::requiredIf($new && $r->input('type') === $t), 'nullable', 'string'];
        $d = $r->validate(['name' => ['required', 'string', 'max:100', Rule::unique('credentials')->ignore($c)], 'type' => 'required|in:password,key', 'username' => ['required', 'string', 'max:255', 'regex:/^[A-Za-z0-9_][A-Za-z0-9._@\\\\ -]*$/'],
            'password' => [...$need('password'), 'max:1024'], 'private_key' => [...$need('key'), 'max:20000'], 'passphrase' => 'nullable|string|max:1024', 'become_password' => 'nullable|string|max:1024']);
        $secret = array_filter(collect($d)->only(self::SECRETS)->all()) + ($new ? [] : ($c->secret ?? []));
        $c->fill(collect($d)->only(['name', 'type', 'username'])->all() + ['secret' => $secret])->save();
        Audit::log('credential.save', $c->name);

        return ['message' => 'Credential disimpan terenkripsi'];
    }

    public function destroy(int $id)
    {
        $c = Credential::findOrFail($id);
        if ($c->servers()->exists()) {
            throw new ExecutorException('Credential masih dipakai server');
        }
        $c->delete();
        Audit::log('credential.delete', $c->name);

        return ['message' => 'Credential dihapus'];
    }
}
