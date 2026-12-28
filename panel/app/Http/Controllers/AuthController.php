<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\Audit;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use PragmaRX\Google2FA\Google2FA;

class AuthController extends Controller
{
    public function form()
    {
        return view('auth.login');
    }

    private function throttle(string $key, string $field, int $max): void
    {
        if (RateLimiter::tooManyAttempts($key, $max)) {
            throw ValidationException::withMessages([$field => 'Terlalu banyak percobaan. Coba lagi dalam '.RateLimiter::availableIn($key).' detik.']);
        }
        RateLimiter::hit($key, 300);
    }

    public function login(Request $r)
    {
        $d = $r->validate(['email' => 'required|string|max:255', 'password' => 'required|string|max:255']);
        $key = 'login:'.strtolower($d['email']).'|'.$r->ip();
        $this->throttle('login-ip:'.$r->ip(), 'email', 30);
        $this->throttle($key, 'email', 5);
        // MySQL menganggap "ádmin" sama dengan "admin"; tanpa pola ini batas percobaan bisa dihindari
        $ascii = preg_match('/\A[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\z/', $d['email']);
        if (! $ascii || ! Auth::attempt($d + ['is_active' => true])) {
            Audit::log('auth.failed', $d['email']);
            throw ValidationException::withMessages(['email' => 'Email atau password salah.']);
        }
        RateLimiter::clear($key);
        $r->session()->regenerate();

        return redirect()->route('2fa');
    }

    public function twoFactor(Request $r, Google2FA $g)
    {
        $u = $r->user();
        if ($u->totp_confirmed_at && $r->session()->get('2fa') === $u->twoFactorMark()) {
            return redirect()->route('dashboard');
        }
        if ($u->totp_confirmed_at) {
            return view('auth.2fa', ['setup' => false]);
        }
        if (! $u->totp_secret) {
            $u->forceFill(['totp_secret' => $g->generateSecretKey(32)])->save();
        }
        $url = $g->getQRCodeUrl(config('app.name'), $u->email, $u->totp_secret);
        $svg = (new Writer(new ImageRenderer(new RendererStyle(200, 1), new SvgImageBackEnd)))->writeString($url);

        return view('auth.2fa', ['setup' => true, 'secret' => $u->totp_secret, 'qr' => 'data:image/svg+xml;base64,'.base64_encode($svg)]);
    }

    public function verify(Request $r, Google2FA $g)
    {
        $r->validate(['code' => 'required|digits:6']);
        $u = $r->user();
        $this->throttle("2fa:{$u->id}", 'code', 6);
        abort_unless($u->totp_secret, 400);
        // Kode yang sudah dipakai tidak bisa dipakai lagi
        $step = $g->verifyKeyNewer($u->totp_secret, $r->input('code'), $u->totp_last_step ?? 0);
        if ($step === false) {
            Audit::log('auth.2fa-failed', $u->email);
            throw ValidationException::withMessages(['code' => 'Kode salah atau sudah dipakai.']);
        }
        RateLimiter::clear("2fa:{$u->id}");
        $u->forceFill(['totp_last_step' => $step === true ? $g->getTimestamp() : $step, 'totp_confirmed_at' => $u->totp_confirmed_at ?? now()])->save();
        $r->session()->regenerate();
        $r->session()->put('2fa', $u->twoFactorMark());
        Audit::log('auth.login', $u->email);

        return redirect()->intended('/');
    }

    public function passwordForm()
    {
        return view('auth.password');
    }

    public function password(Request $r)
    {
        $d = $r->validate(['current_password' => 'required|current_password', 'password' => ['required', 'confirmed', Password::min(12)]]);
        $r->user()->update(['password' => $d['password']]);
        Auth::logoutOtherDevices($d['password']);
        Audit::log('auth.password', $r->user()->email);

        return back()->with('ok', 'Password diperbarui');
    }

    public function logout(Request $r)
    {
        Audit::log('auth.logout', $r->user()->email);
        Auth::logout();
        $r->session()->invalidate();
        $r->session()->regenerateToken();

        return redirect()->route('login');
    }
}
