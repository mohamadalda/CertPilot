<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DeploymentStep extends Model
{
    protected $guarded = ['id'];

    public $timestamps = false;

    protected $dateFormat = 'Y-m-d H:i:s.v';

    protected function casts(): array
    {
        return ['at' => 'datetime'];
    }

}
