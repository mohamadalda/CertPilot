<!doctype html>
<html lang="id">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>@yield('title') - {{ config('app.name') }}</title><link rel="icon" href="data:,">
<link rel="stylesheet" href="/vendor/bootstrap.min.css"><link rel="stylesheet" href="/css/app.css"></head>
<body><div class="auth"><main class="panel flex-grow-0"><p class="muted mb-1">{{ config('app.name') }}</p><h1 class="mb-3">@yield('title')</h1>
@if ($errors->any())<div class="alert alert-danger" role="alert">{{ $errors->first() }}</div>@endif
@yield('content')</main></div></body></html>
