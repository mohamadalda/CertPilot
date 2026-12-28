@extends('layouts.auth')
@section('title', 'Masuk')
@section('content')
<form method="post" action="/login">@csrf
<label class="form-label" for="email">Email</label><input class="form-control mb-3" id="email" name="email" value="{{ old('email') }}" autocomplete="username" required autofocus>
<label class="form-label" for="password">Password</label><input class="form-control mb-4" id="password" type="password" name="password" autocomplete="current-password" required>
<button class="btn btn-primary w-100">Masuk</button></form>
@endsection
