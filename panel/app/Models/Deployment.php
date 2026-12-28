<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Deployment extends Model
{
    protected $guarded = ['id'];

    protected $attributes = ['type' => 'deploy', 'status' => 'draft', 'dry_run' => false];

    public const LABELS = ['draft' => 'menunggu persetujuan', 'approved' => 'terjadwal', 'running' => 'berjalan', 'success' => 'berhasil',
        'partial' => 'sebagian gagal', 'failed' => 'gagal', 'cancelled' => 'dibatalkan'];

    protected function casts(): array
    {
        return ['dry_run' => 'boolean', 'scheduled_at' => 'datetime', 'approved_at' => 'datetime', 'started_at' => 'datetime', 'finished_at' => 'datetime', 'ai_explanation' => 'array'];
    }

    public function certificate()
    {
        return $this->belongsTo(Certificate::class);
    }

    public function targets()
    {
        return $this->hasMany(DeploymentTarget::class);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function approver()
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    /** Sidik isi rencana: yang dijalankan harus persis yang disetujui. */
    public function computeHash(): string
    {
        $data = [$this->certificate?->fingerprint, $this->dry_run, $this->type,
            $this->targets()->orderBy('position')->get()->map(fn ($t) => [$t->server_id, $t->txn_id, $t->plan])->all()];
        $sort = function (&$a) use (&$sort) {
            if (is_array($a)) {
                array_is_list($a) || ksort($a);
                foreach ($a as &$v) {
                    $sort($v);
                }
            }
        };
        $sort($data);

        return hash('sha256', json_encode($data));
    }

}
