<?php

namespace App\Models;

use App\Support\Phone;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Customer extends Model
{
    use HasFactory;

    /**
     * fillable
     *
     * @var array
     */
    public const EMPLOYEE_TYPES = ['PNS', 'PPPK', 'PPNPN', 'LAINNYA'];

    public const MEMBER_ANGGOTA = 'anggota';

    public const MEMBER_PEGAWAI = 'pegawai';

    public const MEMBER_UMUM = 'umum';

    /** Kategori member; disimpan di kolom loyalty_tier. */
    public const MEMBER_TYPES = [
        self::MEMBER_ANGGOTA => 'Anggota Koperasi',
        self::MEMBER_PEGAWAI => 'Pegawai Non Anggota',
        self::MEMBER_UMUM => 'Non Member (Umum)',
    ];

    protected $fillable = [
        'name',
        'nip',
        'employee_type',
        'rank',
        'grade',
        'position',
        'work_unit',
        'employment_status',
        'active_from',
        'active_until',
        'no_telp',
        'address',
        'is_loyalty_member',
        'member_code',
        'loyalty_tier',
        'loyalty_points',
        'loyalty_total_spent',
        'loyalty_transaction_count',
        'loyalty_member_since',
        'last_purchase_at',
        'province_id',
        'province_name',
        'regency_id',
        'regency_name',
        'district_id',
        'district_name',
        'village_id',
        'village_name',
    ];

    protected $casts = [
        'is_loyalty_member' => 'boolean',
        'loyalty_points' => 'integer',
        'loyalty_total_spent' => 'integer',
        'loyalty_transaction_count' => 'integer',
        'loyalty_member_since' => 'datetime',
        'last_purchase_at' => 'datetime',
        'active_from' => 'date:Y-m-d',
        'active_until' => 'date:Y-m-d',
    ];

    /**
     * Kategori dan is_loyalty_member selalu sejalan: hanya Anggota Koperasi yang member.
     * Kategori yang dipilih menang; selain itu ditentukan dari status member dan data pegawai.
     */
    protected static function booted(): void
    {
        static::saving(function (Customer $customer) {
            if ($customer->isDirty('loyalty_tier') && isset(self::MEMBER_TYPES[$customer->loyalty_tier])) {
                $customer->is_loyalty_member = $customer->loyalty_tier === self::MEMBER_ANGGOTA;
            } elseif (! $customer->exists || $customer->isDirty(['loyalty_tier', 'is_loyalty_member', 'employee_type'])) {
                $customer->loyalty_tier = match (true) {
                    (bool) $customer->is_loyalty_member => self::MEMBER_ANGGOTA,
                    $customer->employee_type !== null => self::MEMBER_PEGAWAI,
                    default => self::MEMBER_UMUM,
                };
            }
        });
    }

    /** Kolomnya angka dan wajib isi: 0 berarti belum ada nomor. */
    protected function noTelp(): Attribute
    {
        return Attribute::make(
            get: fn ($value) => $value ? (string) $value : null,
            set: fn ($value) => Phone::normalize($value) ?? 0,
        );
    }

    /** Saringan daftar pelanggan; dipakai halaman dan unduhannya. */
    public function scopeListFilter($query, array $filters)
    {
        return $query
            ->when(trim((string) ($filters['search'] ?? '')), fn ($q, $search) => $q->where(fn ($w) => $w
                ->where('name', 'like', "%{$search}%")
                ->orWhere('member_code', 'like', "%{$search}%")
                ->orWhere('nip', 'like', "%{$search}%")
                ->when(Phone::normalize($search), fn ($p, $phone) => $p->orWhere('no_telp', 'like', "%{$phone}%"))))
            ->when($filters['tier'] ?? null, fn ($q, $tier) => $q->where('loyalty_tier', $tier))
            ->when($filters['type'] ?? null, fn ($q, $type) => $type === 'bukan' ? $q->whereNull('employee_type') : $q->where('employee_type', $type));
    }

    public function memberTypeLabel(): string
    {
        return self::MEMBER_TYPES[$this->loyalty_tier] ?? self::MEMBER_TYPES[self::MEMBER_UMUM];
    }

    public function scopeEmployees($query)
    {
        return $query->whereNotNull('employee_type');
    }

    /**
     * Pegawai yang masa aktifnya mencakup sebagian tahun $year (tanggal kosong = aktif).
     */
    public function scopeActiveInYear($query, int $year)
    {
        return $query
            ->where(fn ($q) => $q->whereNull('active_from')->orWhere('active_from', '<=', "{$year}-12-31"))
            ->where(fn ($q) => $q->whereNull('active_until')->orWhere('active_until', '>=', "{$year}-01-01"));
    }

    public function aliases()
    {
        return $this->hasMany(CustomerAlias::class);
    }

    public function financings()
    {
        return $this->hasMany(Financing::class);
    }

    public function contributions()
    {
        return $this->hasMany(MemberContribution::class);
    }

    public function salesReturns()
    {
        return $this->hasMany(SalesReturn::class);
    }

    public function customerCredits()
    {
        return $this->hasMany(CustomerCredit::class);
    }

    public function transactions()
    {
        return $this->hasMany(Transaction::class);
    }

    public function loyaltyPointHistories()
    {
        return $this->hasMany(LoyaltyPointHistory::class);
    }

    public function vouchers()
    {
        return $this->hasMany(CustomerVoucher::class);
    }

    public function receivables()
    {
        return $this->hasMany(Receivable::class);
    }

    public function segmentMemberships()
    {
        return $this->hasMany(CustomerSegmentMembership::class);
    }

    public function segments()
    {
        return $this->belongsToMany(CustomerSegment::class, 'customer_segment_memberships')
            ->withPivot(['source', 'matched_at'])
            ->withTimestamps();
    }
}
