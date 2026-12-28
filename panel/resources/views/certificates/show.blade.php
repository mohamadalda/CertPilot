@extends('layouts.app')
@section('title', $cert->name)
@section('actions')@if (auth()->user()->canOperate() && $cert->not_after->isFuture())<a class="btn btn-primary" href="{{ route('deployments.create', ['certificate' => $cert->id]) }}">Pasang ke server</a>@endif @endsection
@section('content')
@foreach ($cert->warnings as $x)<div class="alert alert-warning mb-2">{{ $x }}</div>@endforeach
<section class="panel mb-3"><dl class="meta">
<dt>Nama umum</dt><dd>{{ $cert->common_name }}</dd><dt>Domain</dt><dd>{{ implode(', ', $cert->sans) }}</dd><dt>Penerbit</dt><dd>{{ $cert->issuer }}</dd>
<dt>Berlaku</dt><dd>{{ $cert->not_before->format('d-m-Y') }} sampai {{ $cert->not_after->format('d-m-Y H:i') }}</dd><dt>Jenis key</dt><dd>{{ $cert->key_type }}</dd>
<dt>Sidik SHA-256</dt><dd><code>{{ $cert->fingerprint }}</code></dd><dt>Diunggah</dt><dd>{{ $cert->created_at->format('d-m-Y H:i') }} oleh {{ $cert->uploader?->name ?? '-' }}</dd></dl></section>
<section class="panel mb-3"><h2>Terpasang di</h2>@forelse ($endpoints as $e)<div>{{ $e->domain }}:{{ $e->port }} <span class="muted">{{ $e->server?->name ?? $e->host }}</span></div>@empty<p class="muted mb-0">Belum terdeteksi aktif di domain mana pun.</p>@endforelse</section>
@if ($deployments->isNotEmpty())<section class="panel"><h2>Deployment</h2>@foreach ($deployments as $d)<div><a href="{{ route('deployments.show', $d) }}">#{{ $d->id }}</a> {{ $d->targets_count }} server, {{ \App\Models\Deployment::LABELS[$d->status] }}</div>@endforeach</section>@endif
@endsection
