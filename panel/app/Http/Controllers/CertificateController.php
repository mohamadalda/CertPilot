<?php

namespace App\Http\Controllers;

use App\Models\Certificate;
use App\Models\Endpoint;
use App\Services\Audit;
use App\Services\Executor;
use App\Services\ExecutorException;
use App\Support\DataTable;
use Illuminate\Http\Request;

class CertificateController extends Controller
{
    public function index()
    {
        return view('certificates.index');
    }

    public function data(Request $r)
    {
        return DataTable::json($r, Certificate::query(), ['name', 'common_name', 'issuer', 'not_after', 'created_at'], ['name', 'common_name', 'sans', 'issuer', 'fingerprint'],
            fn ($c) => ['id' => $c->id, 'name' => $c->name, 'common_name' => $c->common_name, 'sans' => count($c->sans), 'issuer' => $c->issuer,
                'not_after' => $c->not_after->format('d-m-Y'), 'days' => $c->daysLeft(), 'warnings' => count($c->warnings)]);
    }

    public function store(Request $r, Executor $x)
    {
        $r->validate(['name' => 'nullable|string|max:100', 'password' => 'nullable|string|max:255', 'files' => 'required|array|min:1|max:5',
            'files.*' => ['file', 'max:512', function ($a, $f, $fail) {
                in_array(strtolower($f->getClientOriginalExtension()), ['pfx', 'p12', 'pem', 'crt', 'cer', 'key'], true) || $fail('Jenis file harus PFX, P12, PEM, CRT, CER, atau KEY');
            }]]);
        $files = array_map(fn ($f) => ['name' => $f->getClientOriginalName(), 'content' => base64_encode($f->getContent())], $r->file('files'));
        $p = $x->parseCertificate($files, $r->input('password'));
        if ($old = Certificate::firstWhere('fingerprint', $p['fingerprint'])) {
            throw new ExecutorException("Sertifikat ini sudah ada dengan nama {$old->name}");
        }
        foreach (['not_before', 'not_after'] as $k) {
            $p[$k] = \Illuminate\Support\Carbon::parse($p[$k])->setTimezone(config('app.timezone'));
        }
        $c = Certificate::create(collect($p)->except('key')->all() + ['private_key' => $p['key'], 'name' => $r->input('name') ?: $p['common_name'], 'uploaded_by' => $r->user()->id]);
        Audit::log('certificate.upload', $c->name, ['fingerprint' => $c->fingerprint]);

        return ['message' => 'Sertifikat valid dan tersimpan', 'redirect' => route('certificates.show', $c)];
    }

    public function show(Certificate $certificate)
    {
        return view('certificates.show', ['cert' => $certificate->load('uploader'), 'endpoints' => Endpoint::with('server')->where('fingerprint', $certificate->fingerprint)->get(),
            'deployments' => $certificate->deployments()->withCount('targets')->latest('id')->limit(10)->get()]);
    }

    public function destroy(Certificate $certificate)
    {
        if ($certificate->deployments()->exists()) {
            throw new ExecutorException('Sertifikat punya riwayat deployment sehingga tidak bisa dihapus');
        }
        $certificate->delete();
        Audit::log('certificate.delete', $certificate->name);

        return ['message' => 'Sertifikat dihapus'];
    }
}
