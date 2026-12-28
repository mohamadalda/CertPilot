@extends('layouts.app')
@section('title', 'Sertifikat')
@section('actions')
@if (auth()->user()->canOperate())<button class="btn btn-primary" data-add="modal-form">Unggah sertifikat</button>@endif
@endsection
@section('content')
<section class="panel"><div class="table-responsive"><table class="table align-middle w-100" data-table="certificates" data-empty="Belum ada sertifikat"><thead><tr><th>Nama</th><th>Domain</th><th>Penerbit</th><th>Berlaku sampai</th><th></th></tr></thead></table></div></section>
@if (auth()->user()->canOperate())
<div class="modal fade" id="modal-form" tabindex="-1" aria-labelledby="modal-form-t"><div class="modal-dialog modal-lg"><form class="modal-content" data-ajax="/certificates" enctype="multipart/form-data">
<div class="modal-header"><h2 class="modal-title" id="modal-form-t" data-edit="">Unggah sertifikat</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button></div>
<div class="modal-body"><div class="alert alert-danger form-error" role="alert" hidden></div><div class="row g-3"><div class="col-md-12"><label class="form-label" for="up-crt">1. Sertifikat (CRT atau PFX)</label><input class="form-control" type="file" id="up-crt" name="files[]" required accept=".pfx,.p12,.pem,.crt,.cer"><div class="form-text">File .crt untuk domain Anda. Bila memakai PFX, cukup isi kolom ini.</div></div><div class="col-md-12"><label class="form-label" for="up-key">2. Private key (KEY)</label><input class="form-control" type="file" id="up-key" name="files[]" accept=".key,.pem"><div class="form-text">File .key pasangan sertifikat di atas. Wajib kecuali memakai PFX.</div></div><div class="col-md-12"><label class="form-label" for="up-ca">3. CA bundle</label><input class="form-control" type="file" id="up-ca" name="files[]" accept=".pem,.crt,.cer"><div class="form-text">Sertifikat perantara dari penerbit. Sebaiknya selalu disertakan.</div></div><div class="col-md-6" ><label class="form-label" for="f10">Password PFX atau key</label><input class="form-control" type="password" id="f10" name="password" autocomplete="off"><div class="form-text">Kosongkan bila tidak ada.</div></div><div class="col-md-6" ><label class="form-label" for="f11">Nama di sistem ini</label><input class="form-control" type="text" id="f11" name="name" ><div class="form-text">Bila kosong, memakai nama domain.</div></div></div></div>
<div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Batal</button><button type="submit" class="btn btn-primary" data-busy="Memeriksa">Unggah</button></div>
</form></div></div>
@endif
@endsection
