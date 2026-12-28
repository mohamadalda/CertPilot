<?php

namespace App\Models;

use App\Casts\Sealed;
use Illuminate\Foundation\Auth\User as Authenticatable;

class User extends Authenticatable
{
    public const ROLES = ['admin' => 'Admin', 'operator' => 'Operator', 'viewer' => 'Viewer'];

    protected $attributes = ['is_active' => true];

    protected $fillable = ['name', 'email', 'password', 'role', 'is_active'];

    protected $hidden = ['password', 'remember_token', 'totp_secret'];

    protected function casts(): array
    {
        return ['password' => 'hashed', 'is_active' => 'boolean', 'totp_secret' => Sealed::class, 'totp_confirmed_at' => 'datetime'];
    }

    public function isAdmin(): bool
    {
        return $this->role === 'admin';
    }

    public function canOperate(): bool
    {
        return in_array($this->role, ['admin', 'operator'], true);
    }

    /** Terikat pada pendaftaran 2FA saat ini, jadi reset 2FA mengakhiri semua sesi lama. */
    public function twoFactorMark(): string
    {
        return hash_hmac('sha256', $this->id.'|'.$this->totp_secret, config('app.key'));
    }
}
