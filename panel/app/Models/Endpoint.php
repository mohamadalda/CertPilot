<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Endpoint extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['not_after' => 'datetime', 'checked_at' => 'datetime'];
    }

    public function server()
    {
        return $this->belongsTo(Server::class);
    }

}
