<?php

use App\Jobs\RunDeployment;
use App\Models\Deployment;
use App\Models\DeploymentTarget;
use App\Models\Endpoint;
use App\Models\User;
use App\Services\Audit;
use App\Services\Monitor;
use App\Services\TargetRunner;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Str;

Artisan::command('ssl:run-due', function () {
    Deployment::where('status', 'approved')->whereNotNull('scheduled_at')->where('scheduled_at', '<=', now())
        ->pluck('id')->each(fn ($id) => RunDeployment::dispatch($id));
})->purpose('Jalankan deployment terjadwal yang sudah jatuh tempo');

Artisan::command('ssl:reconcile', function (TargetRunner $runner) {
    DeploymentTarget::where('status', 'running')->where('started_at', '<', now()->subMinutes(40))->update(['needs_reconcile' => true]);
    DeploymentTarget::where('needs_reconcile', true)->with('server')->get()->each(fn ($t) => $runner->reconcile($t));
})->purpose('Periksa ulang target yang status akhirnya belum pasti');

Artisan::command('ssl:monitor', function (Monitor $m) {
    Endpoint::all()->each(fn ($e) => $m->check($e));
    $this->info('Pengingat terkirim: '.$m->remind());
})->purpose('Periksa sertifikat aktif dan kirim pengingat');

Artisan::command('ssl:user {email} {--name=} {--role=admin} {--reset-2fa}', function () {
    $u = User::firstWhere('email', $this->argument('email'));
    if ($u && $this->option('reset-2fa')) {
        $u->forceFill(['totp_secret' => null, 'totp_confirmed_at' => null, 'totp_last_step' => null])->save();
        Audit::log('user.reset-2fa', $u->email);

        return $this->info('2FA direset');
    }
    if ($u) {
        return $this->error('Pengguna sudah ada');
    }
    $pw = Str::password(16);
    User::create(['name' => $this->option('name') ?: $this->argument('email'), 'email' => $this->argument('email'), 'role' => $this->option('role'), 'password' => $pw]);
    Audit::log('user.create', $this->argument('email'));
    $this->info("Password awal: {$pw}");
})->purpose('Buat pengguna atau reset 2FA dari server');

Schedule::command('ssl:run-due')->everyMinute()->withoutOverlapping(5);
Schedule::command('ssl:reconcile')->everyTwoMinutes()->withoutOverlapping(30);
Schedule::command('ssl:monitor')->hourly()->withoutOverlapping(55);
