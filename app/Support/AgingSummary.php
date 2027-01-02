<?php

namespace App\Support;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/** Umur piutang/hutang. Dijumlah di database per tanggal jatuh tempo, karena dipakai di setiap halaman. */
class AgingSummary
{
    public const BUCKETS = ['current', '0-30', '31-60', '61-90', '90+'];

    public static function bucket(CarbonInterface $dueDate): string
    {
        if (! now()->gt($dueDate)) {
            return 'current';
        }

        $daysOverdue = (int) $dueDate->diffInDays(now(), true);

        return match (true) {
            $daysOverdue <= 30 => '0-30',
            $daysOverdue <= 60 => '31-60',
            $daysOverdue <= 90 => '61-90',
            default => '90+',
        };
    }

    public static function summarize(Builder $query): Collection
    {
        $rows = $query
            ->where('status', '!=', 'paid')
            ->whereNotNull('due_date')
            ->toBase()
            ->selectRaw('due_date, COUNT(*) as jumlah, SUM(total) as total, SUM(paid) as paid, SUM(CASE WHEN total > paid THEN total - paid ELSE 0 END) as remaining')
            ->groupBy('due_date')
            ->get()
            ->groupBy(fn ($row) => self::bucket(Carbon::parse($row->due_date)));

        return collect(self::BUCKETS)->map(fn (string $bucket) => [
            'bucket' => $bucket,
            'count' => (int) $rows->get($bucket, collect())->sum('jumlah'),
            'total' => (float) $rows->get($bucket, collect())->sum('total'),
            'paid' => (float) $rows->get($bucket, collect())->sum('paid'),
            'remaining' => (float) $rows->get($bucket, collect())->sum('remaining'),
        ]);
    }
}
