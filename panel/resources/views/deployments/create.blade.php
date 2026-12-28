@extends('layouts.app')
@section('title', 'Buat deployment')
@section('content')
@if ($certificates->isEmpty() || $servers->isEmpty())<div class="alert alert-warning">Perlu minimal satu sertifikat yang masih berlaku dan satu server.</div>@endif
<form id="wizard">
<section class="panel mb-3"><div class="row g-3">
<div class="col-lg-5"><label class="form-label" for="cert">Sertifikat baru</label><select class="form-select" id="cert" name="certificate_id">@foreach ($certificates as $c)<option value="{{ $c->id }}" @selected($c->id === $selected)>{{ $c->name }}, s.d. {{ $c->not_after->format('d-m-Y') }}</option>@endforeach</select></div>
<div class="col-lg-7"><span class="form-label d-block">Server</span>
@if ($groups->isNotEmpty())<div class="d-flex flex-wrap gap-1 mb-2">@foreach ($groups as $g)<button type="button" class="btn btn-sm btn-outline-secondary" data-group="{{ $g->servers->pluck('id')->toJson() }}">Pilih grup {{ $g->name }}</button>@endforeach</div>@endif
<div class="border rounded p-2" style="max-height:220px;overflow:auto">@foreach ($servers as $s)<div class="form-check"><input class="form-check-input" type="checkbox" name="server" id="s{{ $s->id }}" value="{{ $s->id }}"><label class="form-check-label" for="s{{ $s->id }}">{{ $s->name }} <span class="muted">{{ $s->host }} @if ($b = $s->blocker())({{ $b }})@endif</span></label></div>@endforeach</div></div>
<div class="col-12"><button type="button" class="btn btn-outline-secondary" id="load" data-busy="Memuat">Tampilkan service</button></div></div></section>
<div id="candidates" aria-live="polite"></div>
<section class="panel" id="finish" hidden><p>Server percobaan dikerjakan lebih dulu. Server lain baru menyusul bila server itu berhasil.</p>
<div class="form-check mb-3"><input class="form-check-input" type="checkbox" id="dry" name="dry_run"><label class="form-check-label" for="dry">Dry-run, periksa semuanya tanpa mengubah apa pun</label></div>
<button type="submit" class="btn btn-primary" data-busy="Menyusun">Susun rencana</button></section>
</form>
@endsection
