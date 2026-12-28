@extends('layouts.auth')
@section('title', $setup ? 'Daftarkan 2FA' : 'Verifikasi 2FA')
@section('content')
@if ($setup)
<p>Pindai kode ini dengan aplikasi autentikator, lalu masukkan 6 digit yang muncul.</p>
<p class="text-center"><img src="{{ $qr }}" width="200" height="200" alt="Kode QR pendaftaran 2FA"></p>
<p class="muted small">Tidak bisa memindai? Masukkan kunci ini: <code>{{ $secret }}</code></p>
@endif
<form method="post" action="/2fa">@csrf
<label class="form-label" for="code">Kode 6 digit</label><input class="form-control mb-3" id="code" name="code" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" autocomplete="one-time-code" required autofocus>
<button class="btn btn-primary w-100">Verifikasi</button></form>
<form method="post" action="/logout" class="mt-3 text-center">@csrf<button class="btn btn-link btn-sm">Keluar</button></form>
@endsection
