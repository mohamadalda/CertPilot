<?php

use App\Http\Controllers\AuthController;
use App\Http\Controllers\CertificateController;
use App\Http\Controllers\CredentialController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DeploymentController;
use App\Http\Controllers\EndpointController;
use App\Http\Controllers\GroupController;
use App\Http\Controllers\ServerController;
use App\Http\Controllers\SettingController;
use App\Http\Controllers\TemplateController;
use App\Http\Controllers\UserController;
use Illuminate\Support\Facades\Route;

Route::middleware('guest')->group(function () {
    Route::get('login', [AuthController::class, 'form'])->name('login');
    Route::post('login', [AuthController::class, 'login']);
});
Route::middleware(['auth', 'auth.session'])->group(function () {
    Route::post('logout', [AuthController::class, 'logout'])->name('logout');
    Route::get('2fa', [AuthController::class, 'twoFactor'])->name('2fa');
    Route::post('2fa', [AuthController::class, 'verify']);
});

Route::middleware(['auth', 'auth.session', '2fa'])->group(function () {
    Route::get('/', DashboardController::class)->name('dashboard');
    Route::get('password', [AuthController::class, 'passwordForm'])->name('password');
    Route::put('password', [AuthController::class, 'password']);

    Route::get('servers', [ServerController::class, 'index'])->name('servers.index');
    Route::get('servers/data', [ServerController::class, 'data']);
    Route::get('servers/{server}', [ServerController::class, 'show'])->whereNumber('server')->name('servers.show');
    Route::get('certificates', [CertificateController::class, 'index'])->name('certificates.index');
    Route::get('certificates/data', [CertificateController::class, 'data']);
    Route::get('certificates/{certificate}', [CertificateController::class, 'show'])->whereNumber('certificate')->name('certificates.show');
    Route::get('deployments', [DeploymentController::class, 'index'])->name('deployments.index');
    Route::get('deployments/data', [DeploymentController::class, 'data']);
    Route::get('deployments/{deployment}', [DeploymentController::class, 'show'])->whereNumber('deployment')->name('deployments.show');
    Route::get('deployments/{deployment}/log', [DeploymentController::class, 'log'])->whereNumber('deployment');
    Route::get('deployments/{deployment}/report', [DeploymentController::class, 'report'])->whereNumber('deployment');
    Route::get('endpoints', [EndpointController::class, 'index'])->name('endpoints.index');
    Route::get('endpoints/data', [EndpointController::class, 'data']);

    Route::middleware('role:admin,operator')->group(function () {
        Route::post('certificates', [CertificateController::class, 'store']);
        Route::delete('certificates/{certificate}', [CertificateController::class, 'destroy']);
        Route::post('servers/{server}/detect', [ServerController::class, 'detect']);
        Route::post('servers/{server}/map', [ServerController::class, 'map']);
        Route::get('deployments/create', [DeploymentController::class, 'create'])->name('deployments.create');
        Route::post('deployments/candidates', [DeploymentController::class, 'candidates']);
        Route::post('deployments', [DeploymentController::class, 'store']);
        Route::post('deployments/{deployment}/approve', [DeploymentController::class, 'approve']);
        Route::post('deployments/{deployment}/cancel', [DeploymentController::class, 'cancel']);
        Route::post('backups/{backup}/restore', [DeploymentController::class, 'restore']);
        Route::post('endpoints', [EndpointController::class, 'store']);
        Route::post('endpoints/{endpoint}/check', [EndpointController::class, 'check']);
        Route::delete('endpoints/{endpoint}', [EndpointController::class, 'destroy']);
    });

    Route::middleware('role:admin')->group(function () {
        Route::get('servers/{server}/edit', [ServerController::class, 'edit']);
        Route::post('servers', [ServerController::class, 'store']);
        Route::put('servers/{server}', [ServerController::class, 'update']);
        Route::delete('servers/{server}', [ServerController::class, 'destroy']);
        Route::post('servers/{server}/host-key', [ServerController::class, 'hostKey']);
        Route::post('servers/{server}/trust', [ServerController::class, 'trust']);
        Route::post('servers/{server}/test', [ServerController::class, 'test']);
        Route::post('servers/{server}/prepare', [ServerController::class, 'prepare']);

        foreach (['groups' => GroupController::class, 'credentials' => CredentialController::class, 'users' => UserController::class, 'templates' => TemplateController::class] as $n => $c) {
            Route::get($n, [$c, 'index'])->name("$n.index");
            Route::get("$n/data", [$c, 'data']);
            Route::get("$n/{id}/edit", [$c, 'edit'])->whereNumber('id');
            Route::post($n, [$c, 'store']);
            Route::put("$n/{id}", [$c, 'update'])->whereNumber('id');
            Route::delete("$n/{id}", [$c, 'destroy'])->whereNumber('id');
        }
        Route::post('templates/draft', [TemplateController::class, 'draft']);
        Route::post('templates/{id}/approve', [TemplateController::class, 'approve'])->whereNumber('id');
        Route::post('users/{id}/reset-2fa', [UserController::class, 'resetTwoFactor'])->whereNumber('id');
        Route::get('settings', [SettingController::class, 'edit'])->name('settings');
        Route::put('settings', [SettingController::class, 'update']);
        Route::post('settings/test-notification', [SettingController::class, 'testNotification']);
        Route::get('audit', [SettingController::class, 'audit'])->name('audit');
        Route::get('audit/data', [SettingController::class, 'auditData']);
    });
});
