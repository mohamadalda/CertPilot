@extends('layouts.app')
@section('title', 'Dashboard')
@section('content')
<div class="stats mb-3">@foreach ($stats as $k => $v)<div><b>{{ $v }}</b><span class="muted">{{ $k }}</span></div>@endforeach</div>
<div class="row g-3 mb-3">
@foreach ([['Sertifikat per sisa masa berlaku', 'Sertifikat', $buckets], ['Hasil deployment per server, 30 hari terakhir', 'Server', $results]] as [$t, $l, $d])
<div class="col-lg-6"><section class="panel h-100"><h2>{{ $t }}</h2>
@if (array_sum($d))
<div class="chart"><canvas data-chart="{{ json_encode($d) }}" data-label="{{ $l }}" role="img" aria-label="{{ $t }}"></canvas></div>
<details class="mt-2"><summary class="muted">Lihat sebagai tabel</summary><table class="table table-sm mt-2 mb-0"><tbody>@foreach ($d as $k => $v)<tr><th scope="row">{{ $k }}</th><td class="text-end">{{ $v }}</td></tr>@endforeach</tbody></table></details>
@else<p class="muted mb-0">Belum ada data.</p>@endif
</section></div>
@endforeach
</div>
<section class="panel"><h2>Kedaluwarsa dalam 30 hari</h2>
@forelse ($soon as $e)
@if ($loop->first)<div class="table-responsive"><table class="table mb-0"><thead><tr><th>Domain</th><th>Server</th><th>Berlaku sampai</th><th>Sisa</th></tr></thead><tbody>@endif
<tr><td>{{ $e->domain }}:{{ $e->port }}</td><td>{{ $e->server?->name ?? $e->host }}</td><td>{{ $e->not_after->format('d-m-Y') }}</td><td>{{ $e->not_after->isPast() ? 'Kedaluwarsa' : (int) ceil(now()->diffInHours($e->not_after) / 24).' hari' }}</td></tr>
@if ($loop->last)</tbody></table></div>@endif
@empty<p class="muted mb-0">Tidak ada sertifikat aktif yang segera kedaluwarsa.</p>@endforelse
</section>
@endsection
