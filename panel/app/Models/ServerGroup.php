<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ServerGroup extends Model
{
    protected $guarded = ['id'];

    public function servers()
    {
        return $this->belongsToMany(Server::class);
    }

}
