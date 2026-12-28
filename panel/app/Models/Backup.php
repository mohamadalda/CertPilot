<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Backup extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['previous' => 'array', 'expires_at' => 'datetime'];
    }

    public function target()
    {
        return $this->belongsTo(DeploymentTarget::class, 'deployment_target_id');
    }

    public function server()
    {
        return $this->belongsTo(Server::class);
    }

}
