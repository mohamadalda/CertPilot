<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Template extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['files' => 'array', 'domains' => 'array', 'approved_at' => 'datetime'];
    }

    /** Bentuk yang dipasang di server. Hash berubah bila isinya berubah, sehingga server perlu disiapkan ulang. */
    public function payload(): array
    {
        $d = ['slug' => $this->slug, 'name' => $this->name,
            'files' => array_map(fn ($f) => ['path' => $f['path'], 'role' => $f['role']], $this->files),
            'test_command' => $this->test_command, 'reload_command' => $this->reload_command,
            'port' => $this->port, 'domains' => $this->domains];

        return $d + ['hash' => substr(hash('sha256', json_encode($d)), 0, 16)];
    }

}
