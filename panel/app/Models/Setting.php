<?php

namespace App\Models;

use App\Support\SecretBox;
use Illuminate\Database\Eloquent\Model;

class Setting extends Model
{
    protected $guarded = [];

    protected $primaryKey = 'key';

    protected $keyType = 'string';

    public $incrementing = false;

    public $timestamps = false;

    public static function read(string $key): mixed
    {
        $row = static::find($key);
        if (! $row || $row->value === null) {
            return config("ssl.defaults.$key");
        }
        $v = in_array($key, config('ssl.sealed_settings'), true) ? SecretBox::open($row->value, "settings.$key") : $row->value;

        return json_decode($v, true);
    }

    public static function write(string $key, mixed $value): void
    {
        $v = json_encode($value);
        static::updateOrCreate(['key' => $key], ['value' => in_array($key, config('ssl.sealed_settings'), true) ? SecretBox::seal($v, "settings.$key") : $v]);
    }
}
