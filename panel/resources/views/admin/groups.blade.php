@extends('layouts.app')
@section('title', 'Grup server')
@section('actions')
<button class="btn btn-primary" data-add="modal-form">Tambah grup</button>
@endsection
@section('content')
<section class="panel"><div class="table-responsive"><table class="table align-middle w-100" data-table="groups" data-empty="Belum ada grup"><thead><tr><th>Nama</th><th>Keterangan</th><th>Server</th><th></th></tr></thead></table></div></section>
<div class="modal fade" id="modal-form" tabindex="-1" aria-labelledby="modal-form-t"><div class="modal-dialog modal-lg"><form class="modal-content" data-ajax="/groups" enctype="multipart/form-data">
<div class="modal-header"><h2 class="modal-title" id="modal-form-t" data-edit="Ubah grup">Tambah grup</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button></div>
<div class="modal-body"><div class="alert alert-danger form-error" role="alert" hidden></div><div class="row g-3"><div class="col-md-6" ><label class="form-label" for="f15">Nama</label><input class="form-control" type="text" id="f15" name="name" required></div><div class="col-md-6" ><label class="form-label" for="f16">Keterangan</label><input class="form-control" type="text" id="f16" name="description" ></div><div class="col-md-12" ><label class="form-label" for="f17">Server</label><select class="form-select" id="f17" name="servers[]" multiple size="8">@foreach ($servers as $s)<option value="{{ $s->id }}">{{ $s->name }}</option>@endforeach</select></div></div></div>
<div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Batal</button><button type="submit" class="btn btn-primary" data-busy="Menyimpan">Simpan</button></div>
</form></div></div>
@endsection
