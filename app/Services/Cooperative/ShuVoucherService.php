<?php

namespace App\Services\Cooperative;

use App\Models\ShuAllocation;
use App\Models\ShuPeriod;
use App\Models\Transaction;
use App\Models\TransactionTender;
use Illuminate\Support\Collection;

/** Hak SHU per orang yang bisa ditukar belanja, dan berapa yang sudah ditukar di kasir (cara bayar "Tukar SHU"). */
class ShuVoucherService
{
    /** SHU sampai 2024 ditukar lewat iPos, jadi tidak ikut dihitung di sini. */
    public const FIRST_YEAR = 2025;

    /**
     * Hak dari SHU yang sudah final dan belum kedaluwarsa. Setiap penukaran memotong SHU yang paling
     * dulu kedaluwarsa (dan masih berlaku di tanggal itu); sisa SHU yang lewat masa berlaku hangus.
     * Kalau belum ada yang final, dipakai hitungan draf terbaru sebagai informasi saja (tidak membatasi kasir).
     *
     * @return array{periods: list<array{year: int, expires_at: string}>, final: bool, rights: array<int, int>, used: array<int, int>}
     */
    public function balances(?int $customerId = null): array
    {
        $periods = ShuPeriod::where('year', '>=', self::FIRST_YEAR)->whereNotNull('calculated_at')->whereNotNull('expires_at')
            ->orderBy('expires_at')->orderBy('year')->get(['id', 'year', 'status', 'expires_at']);
        $finals = $periods->filter->isFinal();
        $final = $finals->isNotEmpty();
        $periods = $final ? $finals : $periods->sortBy('year')->take(-1);
        $expiry = $periods->mapWithKeys(fn ($p) => [$p->id => $p->expires_at->toDateString()])->all();

        $left = [];
        ShuAllocation::whereIn('shu_period_id', array_keys($expiry))->when($customerId, fn ($q) => $q->where('customer_id', $customerId))
            ->get(['shu_period_id', 'customer_id', 'total_rounded'])
            ->each(function ($a) use (&$left) {
                $left[$a->customer_id][$a->shu_period_id] = (int) $a->total_rounded;
            });
        $rights = $left;
        foreach ($this->exchanges($customerId) as $use) {
            $amount = (int) $use->amount;
            foreach ($expiry as $id => $until) {
                if ($amount > 0 && $until >= substr((string) $use->used_at, 0, 10)) {
                    $take = min($amount, $left[$use->customer_id][$id] ?? 0);
                    $amount -= $take;
                    $left[$use->customer_id][$id] = ($left[$use->customer_id][$id] ?? 0) - $take;
                }
            }
        }

        $valid = array_filter($expiry, fn ($until) => $until >= now()->toDateString());
        $sumValid = fn (array $amounts) => array_sum(array_intersect_key($amounts, $valid));
        $total = array_map($sumValid, $rights);

        return [
            'periods' => $periods->whereIn('id', array_keys($valid))->map(fn ($p) => ['year' => $p->year, 'expires_at' => $expiry[$p->id]])->values()->all(),
            'final' => $final,
            'rights' => $total,
            'used' => array_filter(collect($total)->map(fn ($v, $id) => $v - $sumValid($left[$id]))->all()),
        ];
    }

    /** Sisa SHU satu orang yang masih berlaku; null kalau belum ada SHU yang final (belum bisa dibatasi). */
    public function remaining(int $customerId): ?int
    {
        $balances = $this->balances($customerId);

        return $balances['final'] ? ($balances['rights'][$customerId] ?? 0) - ($balances['used'][$customerId] ?? 0) : null;
    }

    /** Semua penukaran SHU di kasir, urut tanggal: bayar penuh pakai SHU dan bagian SHU di bayar campuran. */
    private function exchanges(?int $customerId): Collection
    {
        $full = Transaction::query()->where('payment_method', PayrollReceivableService::SHU)->where('payment_status', '!=', 'failed')
            ->whereNotNull('customer_id')->when($customerId, fn ($q) => $q->where('customer_id', $customerId))
            ->toBase()->get(['customer_id', 'created_at as used_at', 'grand_total as amount']);
        $split = TransactionTender::query()->join('transactions', 'transactions.id', '=', 'transaction_tenders.transaction_id')
            ->where('transactions.payment_method', 'split')->where('transactions.payment_status', '!=', 'failed')
            ->where('transaction_tenders.method', PayrollReceivableService::SHU)
            ->whereNotNull('transactions.customer_id')->when($customerId, fn ($q) => $q->where('transactions.customer_id', $customerId))
            ->toBase()->get(['transactions.customer_id', 'transactions.created_at as used_at', 'transaction_tenders.amount']);

        return $full->concat($split)->sortBy('used_at')->values();
    }
}
