<?php

namespace App\Support;

use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DataTable
{
    /** Protokol server-side DataTables. $columns: kolom DB yang boleh diurutkan, sesuai urutan kolom tabel (null = tidak). */
    public static function json(Request $r, Builder $query, array $columns, array $search, Closure $map): JsonResponse
    {
        $total = (clone $query)->count();
        $term = trim((string) $r->input('search.value'));
        if ($term !== '') {
            $like = '%'.addcslashes($term, '%_\\').'%';
            $query->where(function ($q) use ($search, $like) {
                foreach ($search as $col) {
                    if (str_contains($col, '.')) {
                        [$rel, $c] = explode('.', $col);
                        $q->orWhereHas($rel, fn ($x) => $x->where($c, 'like', $like));
                    } else {
                        $q->orWhere($col, 'like', $like);
                    }
                }
            });
        }
        $filtered = (clone $query)->count();
        $col = $columns[(int) $r->input('order.0.column', -1)] ?? null;
        $col ? $query->orderBy($col, $r->input('order.0.dir') === 'desc' ? 'desc' : 'asc') : $query->orderByDesc('id');
        $rows = $query->offset(max(0, (int) $r->input('start')))->limit(min(100, max(1, (int) $r->input('length', 25))))->get();

        return response()->json(['draw' => (int) $r->input('draw'), 'recordsTotal' => $total,
            'recordsFiltered' => $filtered, 'data' => $rows->map($map)->values()]);
    }
}
