@extends('layouts.app')
@section('title', ($dep->type === 'restore' ? 'Pemulihan' : ($dep->dry_run ? 'Dry-run' : 'Deployment')).' #'.$dep->id)
@php($op = auth()->user()->canOperate())
@section('actions')
<a class="btn btn-outline-secondary" href="/deployments/{{ $dep->id }}/report">Laporan</a>
@if ($op && in_array($dep->status, ['draft', 'approved']))<button class="btn btn-outline-danger" data-action="/deployments/{{ $dep->id }}/cancel" data-confirm="Batalkan deployment ini?">Batalkan</button>@endif
@endsection
@section('content')
<div id="deployment" data-id="{{ $dep->id }}" data-status="{{ $dep->status }}" data-hash="{{ $dep->plan_hash }}">
<section class="panel mb-3"><dl class="meta">
<dt>Status</dt><dd id="dep-status">{{ \App\Models\Deployment::LABELS[$dep->status] }}</dd>
<dt>Sertifikat</dt><dd>@if ($dep->type === 'restore') Sertifikat sebelumnya, menggantikan @endif <a href="{{ route('certificates.show', $dep->certificate) }}">{{ $dep->certificate->name }}</a> @if ($dep->type === 'deploy') (s.d. {{ $dep->certificate->not_after->format('d-m-Y') }})@endif</dd>
<dt>Dibuat</dt><dd>{{ $dep->created_at->format('d-m-Y H:i') }} oleh {{ $dep->creator?->name ?? '-' }}</dd>
@if ($dep->approved_at)<dt>Disetujui</dt><dd>{{ $dep->approved_at->format('d-m-Y H:i') }} oleh {{ $dep->approver?->name ?? '-' }}</dd>@endif
@if ($dep->scheduled_at)<dt>Jadwal</dt><dd>{{ $dep->scheduled_at->format('d-m-Y H:i') }}</dd>@endif
</dl></section>
@if ($dep->type === 'deploy')<section class="panel mb-3"><h2>Penjelasan AI</h2><div id="ai-explain"></div></section>@endif
@foreach ($dep->targets->sortBy('position') as $t)
<section class="panel mb-3" id="target-{{ $t->id }}">
<div class="d-flex flex-wrap justify-content-between gap-2 mb-2"><h2 class="m-0">{{ $t->server->name }} @if ($t->position === 0 && $dep->targets->count() > 1)<span class="muted fw-normal">server percobaan</span>@endif</h2><span class="t-status">{{ \App\Models\DeploymentTarget::LABELS[$t->status] }}</span></div>
@foreach ($t->plan['risks'] ?? [] as $r)<div class="alert {{ $r['level'] === 'high' ? 'alert-danger' : 'alert-warning' }} py-2 mb-2">{{ $r['text'] }}</div>@endforeach
<details @if ($dep->status === 'draft') open @endif><summary class="mb-2">Rencana</summary>
<ol class="mb-2"><li>Periksa konfigurasi dan handshake saat ini</li><li>Backup semua file di bawah, disimpan {{ $t->plan['retention_days'] }} hari</li>
@foreach ($t->plan['targets'] as $x)<li>{{ $x['service_key'] }}: ganti @foreach ($x['files'] as $f)<code>{{ str_replace('|', ' binding ', $f['path']) }}</code>@if (!$loop->last), @endif @endforeach<div class="muted">Tes: <code>{{ $x['test'] ?? 'pemeriksaan bawaan adapter' }}</code>. Reload: <code>{{ $x['reload'] ?? 'mekanisme bawaan adapter' }}</code></div></li>@endforeach
<li>Handshake ke @foreach ($t->plan['targets'] as $x)@foreach ($x['verify'] as $v){{ $v['sni'] ?? 'tanpa SNI' }}:{{ $v['public_port'] ?? $v['port'] }} @endforeach @endforeach dan cocokkan fingerprint</li><li>Rollback otomatis bila ada yang gagal atau koneksi putus lebih dari {{ $t->plan['commit_timeout'] }} detik</li></ol></details>
<div class="alert alert-danger t-error mb-2" hidden></div>
<div class="log" role="log" aria-label="Log {{ $t->server->name }}" hidden></div>
<details class="t-diag mt-2" hidden><summary>Log service saat gagal</summary><pre class="log mt-2 mb-0"></pre></details>
<div class="t-ai border-top mt-3 pt-3" hidden></div>
@if ($op && !$dep->dry_run)<button class="btn btn-sm btn-outline-secondary mt-2 t-restore" data-confirm="Susun rencana untuk memasang kembali sertifikat sebelumnya?" hidden>Kembalikan sertifikat sebelumnya</button>@endif
</section>
@endforeach
@if ($op && $dep->status === 'draft')
<form class="panel" id="approve"><h2>Setujui rencana</h2>
<div class="form-check"><input class="form-check-input" type="radio" name="when" id="now" value="now" checked><label class="form-check-label" for="now">Jalankan sekarang</label></div>
<div class="form-check mb-2"><input class="form-check-input" type="radio" name="when" id="later" value="later"><label class="form-check-label" for="later">Jadwalkan ({{ config('app.timezone') }})</label></div>
<div class="mb-3" data-when="when=later" style="max-width:260px"><input class="form-control" type="datetime-local" name="scheduled_at" aria-label="Waktu pelaksanaan" min="{{ now()->format('Y-m-d\TH:i') }}"></div>
<button type="submit" class="btn btn-primary" data-busy="Memproses">Setujui</button></form>
@endif
</div>
@endsection
