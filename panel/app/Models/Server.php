<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Server extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['host_key', 'detection'];

    protected function casts(): array
    {
        return ['helper_templates' => 'array', 'helper_ready' => 'boolean', 'checked_at' => 'datetime', 'detected_at' => 'datetime', 'detection' => 'array'];
    }

    public function credential()
    {
        return $this->belongsTo(Credential::class);
    }

    public function groups()
    {
        return $this->belongsToMany(ServerGroup::class);
    }

    public function services()
    {
        return $this->hasMany(Service::class);
    }

    /** Data koneksi lengkap untuk eksekutor. Jangan dicatat di log. */
    public function connection(): array
    {
        return ['host' => $this->host, 'port' => $this->port, 'os' => $this->os, 'username' => $this->credential->username,
            'auth' => ['type' => $this->credential->type, ...$this->credential->secret], 'host_key' => $this->host_key,
            'verify_mode' => $this->verify_mode, 'winrm_transport' => $this->winrm_transport];
    }

    /** Alasan server belum bisa menerima deployment, atau null. */
    public function blocker(): ?string
    {
        if (! $this->host_key) {
            return 'Identitas server belum dikonfirmasi';
        }
        if (! $this->helper_ready) {
            return 'Server belum disiapkan';
        }
        if (! $this->detected_at) {
            return 'Deteksi belum dijalankan';
        }

        return null;
    }

}
