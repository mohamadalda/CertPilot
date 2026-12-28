<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use App\Casts\Sealed;

class Credential extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['secret'];

    protected function casts(): array
    {
        return ['secret' => Sealed::class.':json'];
    }

    public function servers()
    {
        return $this->hasMany(Server::class);
    }

}
