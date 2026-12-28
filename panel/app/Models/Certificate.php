<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use App\Casts\Sealed;

class Certificate extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['private_key', 'cert', 'chain'];

    protected function casts(): array
    {
        return ['sans' => 'array', 'warnings' => 'array', 'not_before' => 'datetime', 'not_after' => 'datetime', 'private_key' => Sealed::class];
    }

    public function uploader()
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    public function deployments()
    {
        return $this->hasMany(Deployment::class);
    }

    public function daysLeft(): int
    {
        return (int) floor(now()->diffInDays($this->not_after));
    }

}
