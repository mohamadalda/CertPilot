<?php

namespace App\Http\Controllers;

use App\Models\Backup;
use App\Models\Certificate;
use App\Models\Deployment;
use App\Models\DeploymentStep;
use App\Models\DeploymentTarget;
use App\Models\Server;
use App\Models\ServerGroup;
use App\Services\Ai\Advisor;
use App\Services\DeploymentService;
use App\Services\PlanBuilder;
use App\Support\DataTable;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class DeploymentController extends Controller
{
    public function __construct(private DeploymentService $service) {}

    public function index()
    {
        return view('deployments.index');
    }

    public function data(Request $r)
    {
        return DataTable::json($r, Deployment::with('certificate', 'creator')->withCount('targets'), ['id', null, null, 'status', 'scheduled_at', null, 'created_at'], ['id', 'certificate.common_name', 'certificate.name'],
            fn ($d) => ['id' => $d->id, 'certificate' => $d->certificate?->name, 'type' => $d->type === 'restore' ? 'Pemulihan' : ($d->dry_run ? 'Dry-run' : 'Pemasangan'), 'servers' => $d->targets_count, 'status' => $d->status,
                'label' => Deployment::LABELS[$d->status], 'scheduled' => $d->scheduled_at?->format('d-m-Y H:i'), 'by' => $d->creator?->name, 'created' => $d->created_at->format('d-m-Y H:i')]);
    }

    public function create(Request $r)
    {
        return view('deployments.create', ['certificates' => Certificate::where('not_after', '>', now())->orderBy('name')->get(), 'groups' => ServerGroup::with('servers:id')->orderBy('name')->get(),
            'servers' => Server::orderBy('name')->get(), 'selected' => $r->integer('certificate')]);
    }

    public function candidates(Request $r, PlanBuilder $plans)
    {
        $d = $r->validate(['certificate_id' => 'required|exists:certificates,id', 'servers' => 'required|array|max:200', 'servers.*' => 'integer|exists:servers,id']);
        $cert = Certificate::find($d['certificate_id']);

        return ['servers' => Server::with('services')->whereIn('id', $d['servers'])->orderBy('name')->get()->map(fn ($s) => ['id' => $s->id, 'name' => $s->name, 'blocker' => $s->blocker(),
            'detected' => $s->detected_at?->diffForHumans(), 'sites' => $plans->candidates($s, $cert)])];
    }

    public function store(Request $r)
    {
        $d = $r->validate(['certificate_id' => 'required|exists:certificates,id', 'dry_run' => 'boolean', 'canary' => 'required|integer',
            'selection' => 'required|array|min:1|max:200', 'selection.*' => 'array|min:1', 'selection.*.*' => ['string', 'regex:/^\d+:\d+$/']]);
        abort_unless(isset($d['selection'][$d['canary']]), 422, 'Pilih server percobaan dari server yang dipilih');
        $sel = [$d['canary'] => $d['selection'][$d['canary']]] + $d['selection'];
        $dep = $this->service->create(Certificate::find($d['certificate_id']), $sel, (bool) ($d['dry_run'] ?? false), $r->user());

        return ['message' => 'Rencana tersusun', 'redirect' => route('deployments.show', $dep)];
    }

    public function show(Deployment $deployment)
    {
        return view('deployments.show', ['dep' => $deployment->load('certificate', 'creator', 'approver', 'targets.server', 'targets.backup')]);
    }

    public function log(Request $r, Deployment $deployment)
    {
        $steps = DeploymentStep::whereIn('deployment_target_id', $deployment->targets()->select('id'))->where('id', '>', $r->integer('after'))->orderBy('id')->limit(500)->get();

        return ['status' => $deployment->status, 'label' => Deployment::LABELS[$deployment->status], 'ai_status' => $deployment->ai_status, 'ai' => $deployment->ai_explanation,
            'targets' => $deployment->targets()->with('backup')->orderBy('position')->get()->map(fn ($t) => ['id' => $t->id, 'status' => $t->status, 'label' => DeploymentTarget::LABELS[$t->status], 'error' => $t->error,
                'diagnostics' => $t->diagnostics, 'reconcile' => $t->needs_reconcile, 'ai_status' => $t->ai_status, 'ai' => $t->ai_diagnosis ? $t->ai_diagnosis + ['action_label' => Advisor::ACTIONS[$t->ai_diagnosis['action']]] : null,
                'backup' => $t->status === 'success' && $t->backup && $t->backup->expires_at->isFuture() ? $t->backup->id : null]),
            'steps' => $steps->map(fn ($s) => ['id' => $s->id, 'target' => $s->deployment_target_id, 'step' => $s->step, 'status' => $s->status, 'message' => $s->message, 'at' => $s->at?->timezone(config('app.timezone'))->format('H:i:s')])];
    }

    public function report(Deployment $deployment)
    {
        return view('deployments.report', ['dep' => $deployment->load('certificate', 'creator', 'approver', 'targets.server', 'targets.steps')]);
    }

    public function approve(Request $r, Deployment $deployment)
    {
        $d = $r->validate(['plan_hash' => 'required|string|size:64', 'scheduled_at' => 'nullable|date|after:now']);
        $this->service->approve($deployment, $d['plan_hash'], empty($d['scheduled_at']) ? null : Carbon::parse($d['scheduled_at']), $r->user());

        return ['message' => empty($d['scheduled_at']) ? 'Deployment dimulai' : 'Deployment dijadwalkan', 'reload' => true];
    }

    public function cancel(Deployment $deployment)
    {
        $this->service->cancel($deployment);

        return ['message' => 'Deployment dibatalkan', 'reload' => true];
    }

    public function restore(Request $r, Backup $backup)
    {
        return ['message' => 'Rencana pemulihan tersusun', 'redirect' => route('deployments.show', $this->service->restore($backup, $r->user()))];
    }
}
