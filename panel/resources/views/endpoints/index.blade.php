@extends('layouts.app')
@section('title', 'Pemantauan')
@section('actions')
@if (auth()->user()->canOperate())<button class="btn btn-primary" data-add="modal-form">Tambah domain</button>@endif
@endsection
@section('content')
<p class="muted">Diperiksa setiap jam. Domain dari hasil deteksi masuk otomatis.</p>
<section class="panel"><div class="table-responsive"><table class="table align-middle w-100" data-table="endpoints" data-empty="Belum ada domain yang dipantau"><thead><tr><th>Domain</th><th>Alamat</th><th>Sertifikat</th><th>Berlaku sampai</th><th>Status</th><th>Diperiksa</th><th></th></tr></thead></table></div></section>
@if (auth()->user()->canOperate())
<div class="modal fade" id="modal-form" tabindex="-1" aria-labelledby="modal-form-t"><div class="modal-dialog modal-lg"><form class="modal-content" data-ajax="/endpoints" enctype="multipart/form-data">
<div class="modal-header"><h2 class="modal-title" id="modal-form-t" data-edit="">Tambah domain</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button></div>
<div class="modal-body"><div class="alert alert-danger form-error" role="alert" hidden></div><div class="row g-3"><div class="col-md-5" ><label class="form-label" for="f12">Domain</label><input class="form-control" type="text" id="f12" name="domain" required></div><div class="col-md-5" ><label class="form-label" for="f13">Host tujuan</label><input class="form-control" type="text" id="f13" name="host" ><div class="form-text">Bila kosong, memakai domain.</div></div><div class="col-md-2" ><label class="form-label" for="f14">Port</label><input class="form-control" type="number" id="f14" name="port" value="443"></div></div></div>
<div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Batal</button><button type="submit" class="btn btn-primary" data-busy="Memeriksa">Tambah</button></div>
</form></div></div>
@endif
@endsection
