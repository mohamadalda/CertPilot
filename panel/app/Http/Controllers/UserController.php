<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\Audit;
use App\Services\ExecutorException;
use App\Support\DataTable;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class UserController extends Controller
{
    public function index()
    {
        return view('admin.users');
    }

    public function data(Request $r)
    {
        return DataTable::json($r, User::query(), ['name', 'email', 'role', 'is_active', null], ['name', 'email'], fn ($u) => ['id' => $u->id, 'name' => $u->name, 'email' => $u->email, 'role' => User::ROLES[$u->role], 'active' => $u->is_active, 'totp' => (bool) $u->totp_confirmed_at]);
    }

    public function edit(int $id)
    {
        return User::findOrFail($id)->only(['id', 'name', 'email', 'role', 'is_active']);
    }

    public function store(Request $r)
    {
        return $this->save($r, new User);
    }

    public function update(Request $r, int $id)
    {
        return $this->save($r, User::findOrFail($id));
    }

    private function save(Request $r, User $u)
    {
        // Pola ketat, tidak bergantung pada aturan 'email' bawaan yang pernah meloloskan CRLF (CVE-2026-48019)
        $d = $r->validate(['name' => 'required|string|max:100', 'email' => ['required', 'string', 'max:255', 'regex:/\A[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\z/', Rule::unique('users')->ignore($u)],
            'role' => 'required|in:admin,operator,viewer', 'is_active' => 'boolean', 'password' => [$u->exists ? 'nullable' : 'required', 'string', Password::min(12)]]);
        $d['is_active'] = $r->boolean('is_active');
        if ($u->is($r->user()) && ($d['role'] !== 'admin' || ! $d['is_active'])) {
            throw new ExecutorException('Anda tidak bisa mencabut akses admin milik sendiri');
        }
        $u->fill(array_filter($d, fn ($v) => $v !== null))->save();
        Audit::log('user.save', $u->email, ['peran' => $u->role, 'aktif' => $u->is_active]);

        return ['message' => 'Pengguna disimpan'];
    }

    public function resetTwoFactor(int $id)
    {
        $u = User::findOrFail($id);
        $u->forceFill(['totp_secret' => null, 'totp_confirmed_at' => null, 'totp_last_step' => null])->save();
        Audit::log('user.reset-2fa', $u->email);

        return ['message' => '2FA direset. Pengguna mendaftarkannya lagi saat login'];
    }

    public function destroy(Request $r, int $id)
    {
        $u = User::findOrFail($id);
        if ($u->is($r->user())) {
            throw new ExecutorException('Anda tidak bisa menghapus akun sendiri');
        }
        $u->delete();
        Audit::log('user.delete', $u->email);

        return ['message' => 'Pengguna dihapus'];
    }
}
