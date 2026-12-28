@extends('layouts.app')
@section('title', 'Deployment')
@section('actions')
@if (auth()->user()->canOperate())<a class="btn btn-primary" href="{{ route('deployments.create') }}">Buat deployment</a>@endif
@endsection
@section('content')
<section class="panel"><div class="table-responsive"><table class="table align-middle w-100" data-table="deployments" data-empty="Belum ada deployment"><thead><tr><th>No</th><th>Sertifikat</th><th>Jenis</th><th>Status</th><th>Jadwal</th><th>Server</th><th>Dibuat</th></tr></thead></table></div></section>
@endsection
