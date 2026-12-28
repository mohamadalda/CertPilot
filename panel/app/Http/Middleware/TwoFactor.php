<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Setelah password, sesi baru berlaku penuh sesudah TOTP terverifikasi. */
class TwoFactor
{
    public function handle(Request $request, Closure $next): Response
    {
        $u = $request->user();
        if (! $u->is_active) {
            auth()->logout();
            $request->session()->invalidate();

            return redirect()->route('login')->withErrors(['email' => 'Akun dinonaktifkan']);
        }
        if (! $u->totp_confirmed_at || $request->session()->get('2fa') !== $u->twoFactorMark()) {
            return $request->expectsJson() ? response()->json(['message' => 'Verifikasi 2FA diperlukan'], 403) : redirect()->route('2fa');
        }

        return $next($request);
    }
}
