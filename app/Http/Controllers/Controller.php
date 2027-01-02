<?php

namespace App\Http\Controllers;

use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;

abstract class Controller
{
    /**
     * Resolve the number of items per page from the request query string,
     * clamped to a sane range. Defaults to 10, max 500, min 5.
     */
    protected function perPage(int $default = 10, int $max = 500): int
    {
        if (request()->attributes->get('all_rows')) {
            return PHP_INT_MAX >> 32; // unduhan Excel: semua baris
        }
        $requested = (int) request()->query('per_page', $default);

        return min(max($requested, 5), $max);
    }

    /**
     * Urutkan seluruh data sesuai ?sort=&dir= (klik judul kolom, Components/Dashboard/Sort.jsx).
     * $columns: 'kolom', 'relasi.kolom' (belongsTo), atau 'kunci' => [kolom, ...] | DB::raw() | fn ($q) => subquery.
     * Kolom di luar daftar diabaikan, jadi urutan bawaan halaman tetap dipakai.
     */
    protected function sorted(Builder $query, array $columns): Builder
    {
        $key = request()->query('sort');
        $columns = collect($columns)->mapWithKeys(fn ($column, $name) => [is_int($name) ? $column : $name => $column]);
        if (! is_string($key) || ! $columns->has($key)) {
            return $query;
        }

        $dir = request()->query('dir') === 'desc' ? 'desc' : 'asc';
        $model = $query->getModel();
        $query->reorder();
        foreach (Arr::wrap($columns[$key]) as $column) {
            if ($column instanceof Closure) {
                $column = $column($query);
            } elseif (is_string($column) && str_contains($column, '.')) {
                [$name, $field] = explode('.', $column);
                $relation = $model->{$name}();
                $column = $relation->getRelated()->newQueryWithoutScopes()->select($field)
                    ->whereColumn($relation->getQualifiedOwnerKeyName(), $relation->getQualifiedForeignKeyName())->limit(1);
            }
            $query->orderBy($column, $dir);
        }

        return $query->orderByDesc($model->getQualifiedKeyName()); // nilai sama: urutan tetap antarhalaman
    }
}
