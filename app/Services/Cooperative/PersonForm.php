<?php

namespace App\Services\Cooperative;

use App\Models\Customer;
use App\Models\CustomerAlias;
use App\Services\LoyaltyService;
use App\Support\Phone;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Laravolt\Indonesia\Models\City;
use Laravolt\Indonesia\Models\District;
use Laravolt\Indonesia\Models\Province;
use Laravolt\Indonesia\Models\Village;

/**
 * Isian data orang: satu aturan untuk menu Pelanggan dan menu Pegawai, karena datanya memang satu.
 * Pegawai = pelanggan yang jenis pegawainya terisi.
 */
class PersonForm
{
    public function __construct(private readonly LoyaltyService $loyalty) {}

    public const REGIONS = [
        'province' => Province::class,
        'regency' => City::class,
        'district' => District::class,
        'village' => Village::class,
    ];

    public function save(Request $request, ?Customer $customer = null, bool $mustBeEmployee = false): Customer
    {
        $data = $this->validated($request, $customer, $mustBeEmployee);
        $aliases = $data['aliases'] ?? null;
        unset($data['aliases']);
        if (isset($data['loyalty_tier'])) {
            $data = $this->loyalty->membershipPayload(['loyalty_tier' => $data['loyalty_tier']], $customer) + $data;
        }

        return DB::transaction(function () use ($data, $aliases, $customer, $request) {
            if ($customer) {
                $customer->update($data);
            } else {
                $customer = Customer::create($data + ['no_telp' => null, 'address' => '']);
            }
            if ($request->has('aliases')) {
                $this->syncAliases($customer, (string) $aliases);
            }

            return $customer;
        });
    }

    /** Pilihan & data untuk mengisi formulir. */
    public function props(?Customer $customer = null): array
    {
        return [
            'person' => $customer ? $customer->load('aliases:id,customer_id,alias') : null,
            'types' => Customer::EMPLOYEE_TYPES,
            'statuses' => Customer::employees()->whereNotNull('employment_status')->distinct()->orderBy('employment_status')->pluck('employment_status'),
            'provinces' => Province::select('code', 'name')->orderBy('name')->get(),
        ];
    }

    private function validated(Request $request, ?Customer $customer, bool $mustBeEmployee): array
    {
        if ($request->has('nip')) {
            $request->merge(['nip' => Nip::normalize($request->input('nip')) ?: null]);
        }
        if ($request->has('no_telp')) {
            $request->merge(['no_telp' => Phone::normalize($request->input('no_telp'))]);
        }

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'no_telp' => ['nullable', 'digits_between:5,15', Rule::unique('customers', 'no_telp')->ignore($customer?->id)],
            'nip' => ['nullable', 'string', 'max:30', Rule::unique('customers', 'nip')->ignore($customer?->id)],
            'employee_type' => [$mustBeEmployee ? 'required' : 'nullable', Rule::in(Customer::EMPLOYEE_TYPES)],
            'employment_status' => ['nullable', 'string', 'max:30'],
            'work_unit' => ['nullable', 'string', 'max:255'],
            'position' => ['nullable', 'string', 'max:255'],
            'rank' => ['nullable', 'string', 'max:255'],
            'grade' => ['nullable', 'string', 'max:20'],
            'active_from' => ['nullable', 'date'],
            'active_until' => ['nullable', 'date', 'after_or_equal:active_from'],
            'aliases' => ['nullable', 'string', 'max:2000'],
            'loyalty_tier' => ['nullable', Rule::in(array_keys(Customer::MEMBER_TYPES))],
            'address' => ['nullable', 'string', 'max:1000'],
            'province_id' => ['nullable', 'string'],
            'regency_id' => ['nullable', 'string'],
            'district_id' => ['nullable', 'string'],
            'village_id' => ['nullable', 'string'],
        ], ['no_telp.unique' => 'Nomor HP ini sudah dipakai orang lain.', 'nip.unique' => 'NIP ini sudah dipakai orang lain.']);

        if (array_key_exists('address', $data)) {
            $data['address'] = (string) $data['address'];
        }
        if (($data['loyalty_tier'] ?? null) === null) {
            unset($data['loyalty_tier']);
        }
        if (array_key_exists('employee_type', $data) || array_key_exists('employment_status', $data)) {
            $type = array_key_exists('employee_type', $data) ? $data['employee_type'] : $customer?->employee_type;
            $status = strtoupper(trim((string) ($data['employment_status'] ?? '')));
            $data['employment_status'] = $status !== '' ? $status : ($type ? 'AKTIF' : null);
        }
        foreach (self::REGIONS as $level => $model) {
            if (array_key_exists("{$level}_id", $data)) {
                $data["{$level}_name"] = $data["{$level}_id"] ? $model::where('code', $data["{$level}_id"])->value('name') : null;
            }
        }

        return $data;
    }

    private function syncAliases(Customer $customer, string $aliases): void
    {
        $keys = collect(preg_split('/[,;\n]/', $aliases))
            ->map(fn ($a) => NameMatcher::normalize($a))
            ->filter()
            ->reject(fn ($a) => $a === NameMatcher::normalize($customer->name))
            ->unique();

        $customer->aliases()->whereNotIn('alias', $keys)->delete();
        foreach ($keys as $key) {
            CustomerAlias::updateOrCreate(['alias' => $key], ['customer_id' => $customer->id]);
        }
    }
}
