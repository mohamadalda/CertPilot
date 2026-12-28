<?php

namespace App\Services;

use App\Jobs\DiagnoseTarget;
use App\Jobs\RefreshDetection;
use App\Models\Backup;
use App\Models\Deployment;
use App\Models\DeploymentTarget;
use App\Models\Setting;
use App\Support\Redactor;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

class TargetRunner
{
    public function __construct(private Executor $executor, private Notifier $notifier) {}

    /** Jalankan satu server. Kembalikan true bila berhasil. */
    public function run(DeploymentTarget $t): bool
    {
        if (! DeploymentTarget::whereKey($t->id)->where('status', 'pending')->update(['status' => 'running', 'started_at' => now()])) {
            return false;
        }
        $t->refresh();
        $lock = Cache::lock("server:{$t->server_id}", 2400);
        if (! $lock->get()) {
            $this->finish($t, ['state' => 'failed', 'error' => 'Server sedang menjalankan deployment lain. Tidak ada yang diubah']);

            return false;
        }
        try {
            $dep = $t->deployment;
            $c = $dep->certificate;
            $plan = collect($t->plan)->except('risks')->all() + ['id' => $t->txn_id];
            $cert = $dep->type === 'restore' ? null : ['cert' => $c->cert, 'chain' => $c->chain, 'key' => $c->private_key];
            $final = $this->executor->deploy($t->server, $plan, $cert, fn (array $e) => $this->step($t, $e));
            $this->finish($t, $final);
        } finally {
            $lock->release();
        }

        return $t->status === 'success';
    }

    private function secrets(DeploymentTarget $t): array
    {
        return array_values(array_filter($t->server->credential->secret));
    }

    public function step(DeploymentTarget $t, array $e): void
    {
        $t->steps()->create(['step' => $e['step'], 'status' => $e['status'], 'message' => Redactor::clean($e['message'] ?? '', $this->secrets($t)),
            'at' => Carbon::createFromTimestampMs((int) ($e['at'] * 1000), config('app.timezone'))]);
    }

    /** Terapkan keadaan akhir dari eksekutor. */
    public function finish(DeploymentTarget $t, array $f): void
    {
        $status = match ($f['state']) {
            'committed', 'dry_run_ok' => 'success',
            'rolled_back' => 'rolled_back',
            default => 'failed',
        };
        $error = $f['error'] ?? null;
        if ($f['state'] === 'rollback_failed') {
            $error = "ROLLBACK GAGAL, server perlu ditangani segera. {$error}";
        }
        $known = $this->secrets($t);
        $t->update(['status' => $status, 'finished_at' => now(), 'needs_reconcile' => $f['state'] === 'unknown',
            'error' => $status === 'success' ? null : Redactor::clean($error, $known),
            'diagnostics' => Redactor::clean($f['diagnostics'] ?? '', $known) ?: null]);
        if (! empty($f['backup'])) {
            Backup::updateOrCreate(['deployment_target_id' => $t->id], ['server_id' => $t->server_id, 'txn_id' => $t->txn_id, 'path' => $f['backup'],
                'previous' => $f['previous'] ?? [], 'expires_at' => now()->addDays((int) Setting::read('backup_retention_days'))]);
        }
        Audit::log('deployment.target', "{$t->server->name} (deployment #{$t->deployment_id})", ['hasil' => DeploymentTarget::LABELS[$status], 'galat' => $t->error]);
        if ($status === 'success' && $f['state'] === 'committed') {
            RefreshDetection::dispatch($t->server_id);
        }
        if ($status !== 'success') {
            $t->update(['ai_status' => 'pending']);
            DiagnoseTarget::dispatch($t->id);
            $this->notifier->send(($f['state'] === 'rollback_failed' ? '[KRITIS] ' : '')."Deployment #{$t->deployment_id} ".DeploymentTarget::LABELS[$status]." di {$t->server->name}",
                [$t->error ?: 'Lihat rincian di panel.']);
        }
        $this->finalize($t->deployment()->first());
    }

    public function finalize(Deployment $dep): void
    {
        $s = $dep->targets()->pluck('status');
        if ($s->contains(fn ($x) => in_array($x, ['pending', 'running'], true))) {
            return;
        }
        $ok = $s->filter(fn ($x) => $x === 'success')->count();
        $dep->update(['status' => $ok === $s->count() ? 'success' : ($ok ? 'partial' : 'failed'), 'finished_at' => now()]);
    }

    /** Tanyakan status sebenarnya untuk target yang hubungannya sempat putus. */
    public function reconcile(DeploymentTarget $t): void
    {
        try {
            $st = $this->executor->status($t->server, $t->txn_id);
        } catch (ExecutorException $e) {
            $n = $t->reconcile_attempts + 1;
            $t->update(['reconcile_attempts' => $n, 'needs_reconcile' => $n < 30]);

            return;
        }
        if (! in_array($st['state'], ['committed', 'rolled_back', 'rollback_failed', 'failed', 'dry_run_ok'], true)) {
            return;
        }
        $last = $t->steps()->max('at');
        foreach ($st['events'] as $e) {
            if (! $last || $e['at'] > Carbon::parse($last)->getPreciseTimestamp(3) / 1000) {
                $this->step($t, $e);
            }
        }
        $this->finish($t, $st);
    }
}
