<?php

namespace App\Http\Middleware;

use App\Services\ListExport;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Maatwebsite\Excel\Facades\Excel;

/**
 * ?unduh=xlsx pada halaman daftar: halaman yang sama dijalankan tanpa batas baris, lalu datanya jadi Excel.
 * Dipasang paling dalam di grup web supaya pemeriksaan hak akses rute tetap berjalan.
 */
class ExportsList
{
    public function handle(Request $request, Closure $next)
    {
        $route = $request->route()?->getName();
        if (! $request->isMethod('GET') || $request->query('unduh') !== 'xlsx' || ! ListExport::supports($route)) {
            return $next($request);
        }

        set_time_limit(300);
        ini_set('memory_limit', '1024M');
        $request->attributes->set('all_rows', true);
        $request->query->remove('page');
        $request->headers->set('X-Inertia', 'true');
        $response = $next($request);
        $request->headers->remove('X-Inertia');

        if (! $response instanceof JsonResponse || $response->getStatusCode() !== 200) {
            return $response;
        }
        [$name, $export] = ListExport::build($route, $response->getData(true)['props'] ?? []);

        return Excel::download($export, $name);
    }
}
