<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Support\Redactor;

class Audit
{
    public static function log(string $action, ?string $subject = null, array $meta = []): void
    {
        AuditLog::create(['user_id' => auth()->id(), 'actor' => auth()->user()?->email ?? 'sistem', 'action' => $action,
            'subject' => $subject, 'meta' => Redactor::deep($meta), 'ip' => app()->runningInConsole() ? null : request()->ip()]);
    }
}
