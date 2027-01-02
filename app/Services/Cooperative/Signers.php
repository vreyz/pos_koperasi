<?php

namespace App\Services\Cooperative;

use App\Models\Customer;
use App\Models\User;

/** Daftar nama yang boleh menandatangani dokumen koperasi: pengurus menurut SK tahun ini + kasir. */
class Signers
{
    public function __construct(private readonly BoardService $board) {}

    /** @return list<array{name: string, position: ?string}> */
    public function all(bool $withCashier = true): array
    {
        $members = collect($this->board->membersForYear((int) now()->year));
        $names = Customer::whereIn('id', $members->pluck('customer_id'))->pluck('name', 'id');

        return $members->map(fn ($m) => ['name' => $names[$m['customer_id']] ?? null, 'position' => $m['position']])
            ->concat($withCashier ? User::whereHas('roles', fn ($q) => $q->where('name', 'cashier'))->orderBy('name')->get()
                ->map(fn ($u) => ['name' => $this->fullName($u), 'position' => 'Kasir']) : [])
            ->filter(fn ($m) => $m['name'])->unique('name')->values()->all();
    }

    /** Akun sering memakai nama panggilan: pakai nama lengkap pegawai bila hanya ada satu pegawai aktif yang cocok. */
    public function fullName(User $user): string
    {
        $word = '/(^|\s)'.preg_quote(trim($user->name), '/').'(\s|,|$)/iu';
        $found = Customer::whereNull('active_until')->where('name', 'like', '%'.trim($user->name).'%')->pluck('name')->filter(fn ($n) => preg_match($word, $n));

        return $found->count() === 1 ? $found->first() : $user->name;
    }
}
