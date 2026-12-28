<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DeploymentTarget extends Model
{
    protected $guarded = ['id'];

    protected $attributes = ['status' => 'pending', 'reconcile_attempts' => 0];

    public const LABELS = ['pending' => 'menunggu', 'running' => 'berjalan', 'success' => 'berhasil', 'failed' => 'gagal',
        'rolled_back' => 'di-rollback', 'cancelled' => 'dibatalkan'];

    protected function casts(): array
    {
        return ['plan' => 'array', 'needs_reconcile' => 'boolean', 'ai_diagnosis' => 'array', 'started_at' => 'datetime', 'finished_at' => 'datetime'];
    }

    public function deployment()
    {
        return $this->belongsTo(Deployment::class);
    }

    public function server()
    {
        return $this->belongsTo(Server::class);
    }

    public function steps()
    {
        return $this->hasMany(DeploymentStep::class);
    }

    public function backup()
    {
        return $this->hasOne(Backup::class);
    }

}
