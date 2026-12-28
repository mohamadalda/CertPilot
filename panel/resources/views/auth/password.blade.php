@extends('layouts.app')
@section('title', 'Ganti password')
@section('content')
<form class="panel" style="max-width:460px" method="post">@csrf @method('PUT')
@foreach (['current_password' => 'Password saat ini', 'password' => 'Password baru, minimal 12 karakter', 'password_confirmation' => 'Ulangi password baru'] as $n => $l)
<label class="form-label" for="{{ $n }}">{{ $l }}</label><input class="form-control mb-3" type="password" id="{{ $n }}" name="{{ $n }}" required>
@endforeach
<button class="btn btn-primary">Simpan</button></form>
@endsection
