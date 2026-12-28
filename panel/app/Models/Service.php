<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Service extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['notes' => 'array', 'sites' => 'array'];
    }

    public function server()
    {
        return $this->belongsTo(Server::class);
    }

}
