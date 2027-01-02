<?php

namespace App\Services\Accounting;

use App\Models\KantinInvoice;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** Histori kantin per hari dari kasir: penjualan dikurangi retur, komisi koperasi, dan bagian ibu kantin. */
class KantinDaily
{
    /**
     * @return list<array{date:string,sales:int,keeper:int,commission:int,cash:int,payroll:int,other:int,returns:int}>
     */
    public function days(string $from, string $to): array
    {
        $range = [Carbon::parse($from)->startOfDay(), Carbon::parse($to)->endOfDay()];
        $rows = [];
        $add = function (string $date, string $key, int $amount) use (&$rows) {
            $rows[$date] ??= ['date' => $date, 'sales' => 0, 'keeper' => 0, 'commission' => 0, 'cash' => 0, 'payroll' => 0, 'other' => 0, 'returns' => 0];
            $rows[$date][$key] += $amount;
        };

        DB::table('transaction_details as d')->join('transactions as t', 't.id', '=', 'd.transaction_id')
            ->whereNotNull('d.kantin_cost')->whereIn('t.payment_status', ['paid', 'unpaid'])->whereBetween('t.created_at', $range)
            ->selectRaw('DATE(t.created_at) as date, t.payment_method as method, SUM(d.price) as sales, SUM(d.kantin_cost) as keeper')
            ->groupByRaw('DATE(t.created_at), t.payment_method')->get()
            ->each(function ($r) use ($add) {
                $add($r->date, 'sales', (int) $r->sales);
                $add($r->date, 'keeper', (int) $r->keeper);
                $add($r->date, match ($r->method) {
                    'cash' => 'cash', 'potong_gaji' => 'payroll', default => 'other',
                }, (int) $r->sales);
            });

        // Retur mengurangi bagian ibu kantin pada tanggal returnya, sama seperti jurnalnya.
        DB::table('sales_return_items as i')->join('sales_returns as r', 'r.id', '=', 'i.sales_return_id')->join('transaction_details as d', 'd.id', '=', 'i.transaction_detail_id')
            ->whereNotNull('d.kantin_cost')->where('r.status', 'completed')->whereBetween('r.completed_at', $range)
            ->get(['r.completed_at', 'i.subtotal', 'd.kantin_cost', 'd.price'])
            ->each(function ($r) use ($add) {
                $date = substr((string) $r->completed_at, 0, 10);
                $add($date, 'returns', (int) $r->subtotal);
                $add($date, 'sales', -(int) $r->subtotal);
                $add($date, 'keeper', -(int) round($r->subtotal * $r->kantin_cost / max(1, $r->price)));
            });

        krsort($rows);

        return array_values(array_map(fn ($r) => [...$r, 'commission' => $r['sales'] - $r['keeper']], $rows));
    }

    /** Invoice yang periodenya beririsan dengan rentang ini (satu hari hanya boleh ditagih sekali). */
    public static function overlapping(string $from, string $to)
    {
        return KantinInvoice::whereDate('period_from', '<=', $to)->whereDate('period_to', '>=', $from);
    }
}
