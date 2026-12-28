<!doctype html>
<html lang="id">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="csrf-token" content="{{ csrf_token() }}">
<title>@yield('title') - {{ config('app.name') }}</title>
<link rel="icon" href="data:,">
@foreach (['bootstrap.min', 'bootstrap-icons.min', 'dataTables.bootstrap5.min'] as $f)<link rel="stylesheet" href="/vendor/{{ $f }}.css">@endforeach
<link rel="stylesheet" href="/css/app.css?v={{ filemtime(public_path('css/app.css')) }}">
</head>
<body data-role="{{ auth()->user()->role }}">
<div class="shell">
<aside class="side">
<a class="brand" href="/">{{ config('app.name') }}</a>
<nav aria-label="Menu utama">
@php($menu = [['dashboard', 'speedometer2', 'Dashboard'], ['certificates.index', 'patch-check', 'Sertifikat'], ['servers.index', 'hdd-network', 'Server'], ['deployments.index', 'rocket-takeoff', 'Deployment'], ['endpoints.index', 'activity', 'Pemantauan']])
@php($adminMenu = [['groups.index', 'collection', 'Grup server'], ['credentials.index', 'key', 'Credential'], ['templates.index', 'file-code', 'Template'], ['users.index', 'people', 'Pengguna'], ['audit', 'journal-text', 'Riwayat audit'], ['settings', 'gear', 'Pengaturan']])
@foreach ($menu as [$r, $i, $t])
<a class="nav-link @if(request()->routeIs(str_replace('.index', '.*', $r))) active @endif" href="{{ route($r) }}"><i class="bi bi-{{ $i }}"></i>{{ $t }}</a>
@endforeach
@if (auth()->user()->isAdmin())
<div class="group">Administrasi</div>
@foreach ($adminMenu as [$r, $i, $t])
<a class="nav-link @if(request()->routeIs(str_replace('.index', '.*', $r))) active @endif" href="{{ route($r) }}"><i class="bi bi-{{ $i }}"></i>{{ $t }}</a>
@endforeach
@endif
<div class="group">{{ auth()->user()->name }}, {{ \App\Models\User::ROLES[auth()->user()->role] }}</div>
<a class="nav-link" href="{{ route('password') }}"><i class="bi bi-lock"></i>Ganti password</a>
<form method="post" action="{{ route('logout') }}">@csrf<button class="nav-link w-100 border-0 bg-transparent text-start text-reset px-2 py-2"><i class="bi bi-box-arrow-right me-2"></i>Keluar</button></form>
</nav>
</aside>
<main>
<header class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3"><h1>@yield('title')</h1><div class="d-flex flex-wrap gap-2 no-print">@yield('actions')</div></header>
@if (session('ok'))<div class="alert alert-success" role="status">{{ session('ok') }}</div>@endif
@if (session('error'))<div class="alert alert-danger" role="alert">{{ session('error') }}</div>@endif
@if ($errors->any())<div class="alert alert-danger" role="alert">@foreach ($errors->all() as $e)<div>{{ $e }}</div>@endforeach</div>@endif
@yield('content')
</main>
</div>
<div id="toasts" class="toast-container position-fixed bottom-0 end-0 p-3"></div>
@foreach (['jquery.min', 'bootstrap.min', 'dataTables.min', 'dataTables.bootstrap5.min', 'chart.min'] as $f)<script src="/vendor/{{ $f }}.js"></script>@endforeach
<script src="/js/app.js?v={{ filemtime(public_path('js/app.js')) }}"></script>
</body>
</html>
