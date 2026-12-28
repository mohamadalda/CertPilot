<?php

namespace App\Http\Controllers;

use App\Models\Server;
use App\Models\Template;
use App\Services\Ai\Advisor;
use App\Services\Audit;
use App\Support\DataTable;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class TemplateController extends Controller
{
    public function index()
    {
        return view('admin.templates', ['servers' => Server::orderBy('name')->get(['id', 'name'])]);
    }

    public function data(Request $r)
    {
        return DataTable::json($r, Template::query(), ['name', 'os', 'port', 'source', 'status'], ['name', 'slug'], fn ($t) => $t->only(['id', 'name', 'os', 'port', 'source', 'status', 'test_command', 'reload_command'])
            + ['hash' => $t->payload()['hash'], 'files' => collect($t->files)->map(fn ($f) => "{$f['role']}={$f['path']}")->implode("\n")]);
    }

    public function edit(int $id)
    {
        $t = Template::findOrFail($id);

        return ['files' => collect($t->files)->map(fn ($f) => "{$f['role']}={$f['path']}")->implode("\n"), 'domains' => implode(', ', $t->domains)]
            + $t->only(['id', 'name', 'os', 'port', 'test_command', 'reload_command', 'notes', 'status']);
    }

    public function store(Request $r)
    {
        return $this->save($r, new Template);
    }

    public function update(Request $r, int $id)
    {
        return $this->save($r, Template::findOrFail($id));
    }

    /** Setiap perubahan mengembalikan status ke draf, jadi selalu ada peninjauan sebelum dipakai. */
    private function save(Request $r, Template $t)
    {
        $d = $r->validate(['name' => 'required|string|max:100', 'os' => 'required|in:linux,windows', 'port' => 'required|integer|between:1,65535', 'files' => 'required|string|max:5000',
            'domains' => 'nullable|string|max:2000', 'test_command' => 'required|string|max:1000', 'reload_command' => 'required|string|max:1000', 'notes' => 'nullable|string|max:3000']);
        $files = [];
        foreach (preg_split('/\R/', trim($d['files'])) as $line) {
            if (! preg_match('#^(fullchain|cert|chain|key|bundle)=((?:/|[A-Za-z]:\\\\).+)$#', trim($line), $m)) {
                abort(response()->json(['message' => "Baris file tidak sah: {$line}. Tulis jenis=path absolut"], 422));
            }
            $files[] = ['role' => $m[1], 'path' => trim($m[2])];
        }
        $t->fill(['files' => $files, 'domains' => array_values(array_filter(array_map('trim', explode(',', $d['domains'] ?? '')))), 'status' => 'draft', 'approved_by' => null, 'approved_at' => null] + $d);
        $t->slug ??= Str::limit(Str::slug($d['name']), 30, '').'-'.strtolower(Str::random(5));
        $t->save();
        $this->stale($t->os);
        Audit::log('template.save', $t->name);

        return ['message' => 'Draf template disimpan. Tinjau lalu setujui sebelum dipakai'];
    }

    private function stale(string $os): void
    {
        Server::where('os', $os)->update(['helper_ready' => false]);
    }

    public function approve(Request $r, int $id)
    {
        $t = Template::findOrFail($id);
        if (! hash_equals($t->payload()['hash'], (string) $r->input('hash'))) {
            return response()->json(['message' => 'Isi template berubah sejak ditampilkan. Muat ulang halaman lalu tinjau lagi'], 409);
        }
        $t->update(['status' => 'approved', 'approved_by' => $r->user()->id, 'approved_at' => now()]);
        $this->stale($t->os);
        Audit::log('template.approve', $t->name, ['tes' => $t->test_command, 'reload' => $t->reload_command]);

        return ['message' => "Template disetujui. Jalankan \"Siapkan server\" lalu deteksi ulang pada server {$t->os}"];
    }

    public function draft(Request $r, Advisor $ai)
    {
        $d = $r->validate(['os' => 'required|in:linux,windows', 'description' => 'required|string|max:2000', 'server_id' => 'nullable|exists:servers,id']);
        $a = $ai->draftTemplate($d['os'], $d['description'], isset($d['server_id']) ? (Server::find($d['server_id'])->detection['unknown'] ?? []) : []);
        $t = Template::create(['slug' => Str::limit(Str::slug($a['name']), 30, '').'-'.strtolower(Str::random(5)), 'os' => $d['os'], 'source' => 'ai', 'status' => 'draft', 'domains' => []] + $a);
        Audit::log('template.ai-draft', $t->name);

        return ['message' => 'Draf dari AI dibuat. Periksa setiap path dan perintah sebelum menyetujui'];
    }

    public function destroy(int $id)
    {
        $t = Template::findOrFail($id);
        $t->delete();
        $this->stale($t->os);
        Audit::log('template.delete', $t->name);

        return ['message' => 'Template dihapus'];
    }
}
