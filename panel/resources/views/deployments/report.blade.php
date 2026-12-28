@extends('layouts.app')
@section('title', 'Laporan deployment #'.$dep->id)
@section('actions')<button class="btn btn-outline-secondary" id="print">Cetak</button>@endsection
@section('content')
<section class="panel mb-3"><dl class="meta"><dt>Status</dt><dd>{{ ucfirst(\App\Models\Deployment::LABELS[$dep->status]) }}</dd><dt>Sertifikat</dt><dd>{{ $dep->certificate->common_name }}, <code>{{ $dep->certificate->fingerprint }}</code></dd>
<dt>Dibuat</dt><dd>{{ $dep->created_at->format('d-m-Y H:i') }} oleh {{ $dep->creator?->name ?? '-' }}</dd><dt>Disetujui</dt><dd>{{ $dep->approved_at ? $dep->approved_at->format('d-m-Y H:i').' oleh '.($dep->approver?->name ?? '-') : '-' }}</dd>
<dt>Berjalan</dt><dd>{{ $dep->started_at?->format('d-m-Y H:i:s') ?? '-' }} sampai {{ $dep->finished_at?->format('d-m-Y H:i:s') ?? '-' }}</dd></dl></section>
@foreach ($dep->targets->sortBy('position') as $t)
<section class="panel mb-3"><h2>{{ $t->server->name }}: {{ \App\Models\DeploymentTarget::LABELS[$t->status] }}</h2>@if ($t->error)<p>{{ $t->error }}</p>@endif
<table class="table table-sm mb-0"><tbody>@foreach ($t->steps->sortBy('id') as $s)<tr><td class="text-nowrap">{{ $s->at?->format('H:i:s') }}</td><td>{{ $s->step }}</td><td>{{ $s->status }}</td><td style="white-space:pre-wrap;overflow-wrap:anywhere">{{ $s->message }}</td></tr>@endforeach</tbody></table></section>
@endforeach
@endsection
