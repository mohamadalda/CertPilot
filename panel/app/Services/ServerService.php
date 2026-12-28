<?php

namespace App\Services;

use App\Models\Endpoint;
use App\Models\Server;
use App\Models\Template;
use App\Support\Domains;
use Illuminate\Support\Facades\DB;

class ServerService
{
    public function __construct(private Executor $executor) {}

    private function track(Server $s, callable $fn): array
    {
        try {
            $r = $fn();
            $s->update(['checked_at' => now(), 'last_error' => null]);

            return $r;
        } catch (ExecutorException $e) {
            $s->update(['checked_at' => now(), 'last_error' => $e->getMessage()]);
            throw $e;
        }
    }

    private function helper(Server $s, array $r): void
    {
        $want = collect($this->templates($s))->pluck('hash')->sort()->values()->all();
        $have = collect($r['custom'] ?? [])->sort()->values()->all();
        $s->update(['helper_version' => $r['helper'], 'helper_templates' => $have, 'helper_ready' => $r['ready'] && $want === $have]);
    }

    public function templates(Server $s): array
    {
        return Template::where('os', $s->os)->where('status', 'approved')->orderBy('slug')->get()->map->payload()->all();
    }

    public function test(Server $s): array
    {
        $r = $this->track($s, fn () => $this->executor->ping($s));
        $this->helper($s, $r);

        return $r;
    }

    public function prepare(Server $s): void
    {
        $this->helper($s, $this->track($s, fn () => $this->executor->prepare($s, $this->templates($s))));
    }

    /** Deteksi read-only; hasil lama diganti seluruhnya. */
    public function detect(Server $s): Server
    {
        $d = $this->track($s, fn () => $this->executor->detect($s));
        DB::transaction(function () use ($s, $d) {
            $s->services()->whereNotIn('key', collect($d['services'])->pluck('key'))->delete();
            foreach ($d['services'] as $v) {
                $s->services()->updateOrCreate(['key' => $v['key']], collect($v)->only(['adapter', 'name', 'version', 'container', 'image',
                    'compose_project', 'test_command', 'reload_command', 'notes', 'sites'])->all());
            }
            $s->update(['detected_at' => now(), 'detection' => ['unknown' => $d['unknown'], 'warnings' => $d['warnings']]]);
            $this->endpoints($s, $d['services']);
        });

        return $s->fresh('services');
    }

    private function endpoints(Server $s, array $services): void
    {
        $keep = [];
        foreach ($services as $v) {
            foreach ($v['sites'] as $site) {
                if (! $site['public_port'] || $s->verify_mode === 'target') {
                    continue;
                }
                $domains = $site['domains'] ?: array_slice($site['cert']['sans'] ?? [], 0, 1);
                foreach ($domains as $dom) {
                    $name = Domains::sni([$dom]);
                    if ($name) {
                        $keep[] = Endpoint::firstOrCreate(['domain' => $name, 'host' => $s->host, 'port' => $site['public_port']],
                            ['server_id' => $s->id, 'source' => 'auto'])->id;
                    }
                }
            }
        }
        Endpoint::where('server_id', $s->id)->where('source', 'auto')->whereNotIn('id', $keep)->delete();
    }
}
