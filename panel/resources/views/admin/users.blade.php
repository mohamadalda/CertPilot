@extends('layouts.app')
@section('title', 'Pengguna')
@section('actions')
<button class="btn btn-primary" data-add="modal-form">Tambah pengguna</button>
@endsection
@section('content')
<section class="panel"><div class="table-responsive"><table class="table align-middle w-100" data-table="users" data-empty="Belum ada pengguna"><thead><tr><th>Nama</th><th>Email</th><th>Peran</th><th>Status</th><th>2FA</th><th></th></tr></thead></table></div></section>
<div class="modal fade" id="modal-form" tabindex="-1" aria-labelledby="modal-form-t"><div class="modal-dialog modal-lg"><form class="modal-content" data-ajax="/users" enctype="multipart/form-data">
<div class="modal-header"><h2 class="modal-title" id="modal-form-t" data-edit="Ubah pengguna">Tambah pengguna</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button></div>
<div class="modal-body"><div class="alert alert-danger form-error" role="alert" hidden></div><div class="row g-3"><div class="col-md-6" ><label class="form-label" for="f25">Nama</label><input class="form-control" type="text" id="f25" name="name" required></div><div class="col-md-6" ><label class="form-label" for="f26">Email</label><input class="form-control" type="email" id="f26" name="email" required></div><div class="col-md-6" ><label class="form-label" for="f27">Peran</label><select class="form-select" id="f27" name="role" ><option value="viewer">Viewer</option><option value="operator">Operator</option><option value="admin">Admin</option></select></div><div class="col-md-6" ><label class="form-label" for="f28">Password</label><input class="form-control" type="password" id="f28" name="password" autocomplete="new-password"><div class="form-text">Minimal 12 karakter. Saat mengubah, kosongkan bila tidak diganti.</div></div><div class="col-12"><div class="form-check"><input class="form-check-input" type="checkbox" id="f29" name="is_active" value="1" data-bool checked><label class="form-check-label" for="f29">Akun aktif</label></div></div></div></div>
<div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Batal</button><button type="submit" class="btn btn-primary" data-busy="Menyimpan">Simpan</button></div>
</form></div></div>
@endsection
