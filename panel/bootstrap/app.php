<?php

use App\Http\Middleware\Csrf;
use App\Http\Middleware\Role;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\TwoFactor;
use App\Services\Ai\AiException;
use App\Services\ExecutorException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(web: __DIR__.'/../routes/web.php', commands: __DIR__.'/../routes/console.php', health: '/up')
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->alias(['2fa' => TwoFactor::class, 'role' => Role::class]);
        $middleware->web(append: [SecurityHeaders::class], replace: [PreventRequestForgery::class => Csrf::class]);
        $proxies = trim((string) env('TRUSTED_PROXIES', ''));
        $middleware->trustProxies(at: $proxies === '*' ? '*' : array_filter(array_map('trim', explode(',', $proxies))));
        $middleware->redirectUsersTo('/');
    })
    ->withExceptions(function (Exceptions $exceptions) {
        $known = fn ($e, $request) => $request->expectsJson()
            ? response()->json(['message' => $e->getMessage()], 422) : back()->withInput()->with('error', $e->getMessage());
        $exceptions->render(fn (ExecutorException $e, $r) => $known($e, $r));
        $exceptions->render(fn (AiException $e, $r) => $known($e, $r));
        $exceptions->dontReport([ExecutorException::class, AiException::class]);
        $exceptions->dontFlash(['password', 'secret', 'private_key', 'passphrase', 'become_password', 'anthropic_key', 'telegram_token']);
    })->create();
