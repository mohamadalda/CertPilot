@extends('layouts.app')
@section('title', $server->name)
@php($u = auth()->user())
@section('actions')
@if ($u->isAdmin())
<button class="btn {{ $server->host_key ? 'btn-outline-secondary' : 'btn-primary' }}" data-hostkey="/servers/{{ $server->id }}" data-busy="Mengambil">{{ $server->host_key ? 'Konfirmasi ulang identitas' : '1. Konfirmasi identitas' }}</button>
@if ($server->host_key)
<button class="btn btn-outline-secondary" data-action="/servers/{{ $server->id }}/test" data-busy="Menguji">Uji koneksi</button>
<button class="btn {{ $server->helper_ready ? 'btn-outline-secondary' : 'btn-primary' }}" data-action="/servers/{{ $server->id }}/prepare" data-busy="Menyiapkan">{{ $server->helper_ready ? 'Siapkan ulang' : '2. Siapkan server' }}</button>
@endif
@endif
@if ($u->canOperate() && $server->helper_ready)<button class="btn btn-primary" data-action="/servers/{{ $server->id }}/detect" data-busy="Mendeteksi">{{ $server->detected_at ? 'Deteksi ulang' : '3. Deteksi service' }}</button>@endif
@endsection
@section('content')
@if ($server->last_error)<div class="alert alert-danger">{{ $server->last_error }}</div>@endif
<section class="panel mb-3"><dl class="meta">
<dt>Alamat</dt><dd>{{ $server->host }}:{{ $server->port }} ({{ $server->os === 'linux' ? 'SSH' : 'WinRM HTTPS' }})</dd>
<dt>Login</dt><dd>{{ $server->credential->username }}</dd>
<dt>Grup</dt><dd>{{ $server->groups->pluck('name')->implode(', ') ?: '-' }}</dd>
<dt>Identitas</dt><dd>@if ($server->host_key_fingerprint)<code>{{ $server->host_key_fingerprint }}</code>@else Belum dikonfirmasi @endif</dd>
<dt>Keadaan</dt><dd>{{ $server->blocker() ?? 'Siap' }}</dd>
<dt>Deteksi terakhir</dt><dd>{{ $server->detected_at?->format('d-m-Y H:i') ?? '-' }}</dd></dl></section>
@foreach ($server->detection['warnings'] ?? [] as $x)<div class="alert alert-warning">{{ $x }}</div>@endforeach
@forelse ($server->services as $s)
<section class="panel mb-3"><h2>{{ $s->key }} <span class="muted fw-normal">{{ $s->version }} {{ $s->image }}</span></h2>
@foreach ($s->notes as $x)<p class="muted mb-1">{{ $x }}</p>@endforeach
@if ($s->sites)<div class="table-responsive"><table class="table mb-0"><thead><tr><th>Domain</th><th>Port</th><th>File</th><th>Sertifikat aktif</th></tr></thead><tbody>
@foreach ($s->sites as $x)<tr><td>{{ implode(', ', $x['domains']) ?: '-' }}</td><td>{{ $x['port'] }}@if ($x['public_port'] && $x['public_port'] !== $x['port']) <span class="muted">(luar {{ $x['public_port'] }})</span>@endif</td>
<td>@foreach ($x['files'] as $f)<div><code>{{ $f['path'] }}</code> <span class="muted">{{ $f['role'] }}</span></div>@endforeach @if ($x['manual'])<div class="text-danger">{{ $x['reason'] }}</div>@endif</td>
<td>@if ($x['cert']){{ $x['cert']['common_name'] }}<div class="muted">s.d. {{ \Illuminate\Support\Carbon::parse($x['cert']['not_after'])->timezone(config('app.timezone'))->format('d-m-Y') }}</div>@else - @endif</td></tr>@endforeach
</tbody></table></div>@else<p class="muted mb-0">Terpasang, tetapi tidak melayani TLS.</p>@endif</section>
@empty @if ($server->detected_at)<section class="panel mb-3"><p class="mb-0">Tidak ada service yang dikenali.</p></section>@endif @endforelse
@if (!empty($server->detection['unknown']))
<section class="panel mb-3"><h2>Port TLS yang belum dikenali</h2>
<ul>@foreach ($server->detection['unknown'] as $x)<li>Port {{ $x['port'] }}, proses {{ $x['process'] ?? 'tidak diketahui' }}, sertifikat {{ $x['cert']['common_name'] ?? '-' }}</li>@endforeach</ul>
<div id="map-result" class="mb-2"></div>
@if ($u->canOperate())<button class="btn btn-outline-secondary btn-sm" data-map="/servers/{{ $server->id }}/map" data-busy="Menganalisis">Minta AI memetakan</button>@endif
@if ($u->isAdmin())<a class="btn btn-outline-secondary btn-sm" href="{{ route('templates.index') }}">Buat template</a>@endif</section>
@endif
@if ($targets->isNotEmpty())<section class="panel"><h2>Deployment terakhir</h2><table class="table mb-0"><tbody>@foreach ($targets as $t)<tr><td><a href="{{ route('deployments.show', $t->deployment_id) }}">#{{ $t->deployment_id }}</a></td><td>{{ $t->deployment->certificate?->name }}</td><td>{{ ucfirst(\App\Models\DeploymentTarget::LABELS[$t->status]) }}</td><td>{{ $t->finished_at?->format('d-m-Y H:i') }}</td></tr>@endforeach</tbody></table></section>@endif
@endsection
