<?php

namespace App\Casts;

use App\Support\SecretBox;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;

/** Sealed atau Sealed:json */
class Sealed implements CastsAttributes
{
    public function __construct(private string $format = 'string') {}

    public function get(Model $model, string $key, mixed $value, array $attributes): mixed
    {
        if ($value === null) {
            return null;
        }
        $plain = SecretBox::open($value, $model->getTable().'.'.$key);

        return $this->format === 'json' ? json_decode($plain, true) : $plain;
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null) {
            return null;
        }

        return SecretBox::seal($this->format === 'json' ? json_encode($value) : $value, $model->getTable().'.'.$key);
    }
}
