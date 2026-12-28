@extends('layouts.app')
@section('title', 'Pengaturan')
@section('content')
@php($f = fn ($k) => old($k, $v[$k]))
<form method="post" style="max-width:760px">@csrf @method('PUT')
<section class="panel mb-3"><h2>Deployment</h2><div class="row g-3">
<div class="col-md-6"><label class="form-label" for="ct">Batas waktu konfirmasi, detik</label><input class="form-control" id="ct" type="number" min="30" max="900" name="commit_timeout" value="{{ $f('commit_timeout') }}"><div class="form-text">Bila koneksi putus selama ini, server mengembalikan sertifikat lama sendiri.</div></div>
<div class="col-md-6"><label class="form-label" for="br">Masa simpan backup, hari</label><input class="form-control" id="br" type="number" min="1" max="365" name="backup_retention_days" value="{{ $f('backup_retention_days') }}"></div></div></section>
<section class="panel mb-3"><h2>AI</h2><div class="row g-3">
<div class="col-12 form-check ms-2"><input class="form-check-input" type="checkbox" id="ae" name="ai_enabled" value="1" @checked($f('ai_enabled'))><label class="form-check-label" for="ae">Aktifkan bantuan AI</label></div>
<div class="col-md-4"><label class="form-label" for="ad">Penyedia</label><select class="form-select" id="ad" name="ai_driver"><option value="ollama" @selected($f('ai_driver') === 'ollama')>Ollama (lokal)</option><option value="anthropic" @selected($f('ai_driver') === 'anthropic')>Claude API (cloud)</option></select></div>
<div class="col-md-4"><label class="form-label" for="ou">Alamat Ollama</label><input class="form-control" id="ou" name="ollama_url" value="{{ $f('ollama_url') }}"></div>
<div class="col-md-4"><label class="form-label" for="om">Model Ollama</label><input class="form-control" id="om" name="ollama_model" value="{{ $f('ollama_model') }}"></div>
<div class="col-md-6"><label class="form-label" for="am">Model Claude</label><input class="form-control" id="am" name="anthropic_model" value="{{ $f('anthropic_model') }}"></div>
<div class="col-md-6"><label class="form-label" for="ak">API key Claude</label><input class="form-control" id="ak" type="password" name="anthropic_key" autocomplete="off" placeholder="{{ $v['anthropic_key'] ? 'Tersimpan' : '' }}"></div>
<p class="form-text mb-0">Dengan penyedia cloud, nama server, domain, path, dan log yang sudah disensor dikirim ke luar jaringan.</p></div></section>
<section class="panel mb-3"><h2>Notifikasi</h2><div class="row g-3">
<div class="col-12"><label class="form-label" for="ne">Email penerima, pisahkan dengan koma</label><input class="form-control" id="ne" name="notify_emails" value="{{ $f('notify_emails') }}"><div class="form-text">Server SMTP diatur di file .env.</div></div>
<div class="col-md-6"><label class="form-label" for="tt">Token bot Telegram</label><input class="form-control" id="tt" type="password" name="telegram_token" autocomplete="off" placeholder="{{ $v['telegram_token'] ? 'Tersimpan' : '' }}"></div>
<div class="col-md-6"><label class="form-label" for="tc">Chat ID Telegram</label><input class="form-control" id="tc" name="telegram_chat_id" value="{{ $f('telegram_chat_id') }}"></div></div></section>
<button class="btn btn-primary">Simpan</button> <button type="button" class="btn btn-outline-secondary" data-action="/settings/test-notification" data-busy="Mengirim">Kirim notifikasi uji</button>
</form>
<section class="panel mt-4"><h2>Permintaan AI terakhir</h2><p class="muted">Isi persis yang dikirim, untuk memastikan tidak ada rahasia di dalamnya.</p>
@forelse ($requests as $q)<details class="mb-1"><summary>{{ $q->created_at->format('d-m-Y H:i') }}, {{ $q->purpose }}, {{ $q->model }}, {{ $q->ok ? 'berhasil' : 'gagal: '.$q->error }}</summary><pre class="log mt-2">{{ $q->payload }}</pre></details>@empty<p class="mb-0">Belum ada.</p>@endforelse</section>
@endsection
