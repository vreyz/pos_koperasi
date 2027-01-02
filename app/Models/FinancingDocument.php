<?php

namespace App\Models;

use App\Services\Cooperative\FinancingDocumentBackup;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;

/** Dokumen pendukung satu pembiayaan (KK, KTP, ...). Berkasnya di disk 'financing', tidak bisa dibuka tanpa login. */
class FinancingDocument extends Model
{
    public const DEFAULT_TYPES = ['KK', 'KTP', 'Surat Keterangan', 'Dokumen Lainnya'];

    private const TYPES_KEY = 'financing_document_types';

    protected $fillable = ['financing_id', 'label', 'file_path', 'file_name', 'size', 'uploaded_by'];

    protected $hidden = ['file_path', 'backup_path'];

    protected static function booted(): void
    {
        static::deleted(function (self $d) {
            Storage::disk('financing')->delete($d->file_path);
            app(FinancingDocumentBackup::class)->forget($d->backup_path);
        });
    }

    public function financing()
    {
        return $this->belongsTo(Financing::class);
    }

    public function uploader()
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    /** @return list<string> Jenis dokumen yang ditagih di setiap pembiayaan; bisa diganti pengguna. */
    public static function types(): array
    {
        $saved = json_decode((string) Setting::get(self::TYPES_KEY, ''), true);

        return is_array($saved) && $saved !== [] ? array_values($saved) : self::DEFAULT_TYPES;
    }

    public static function saveTypes(array $types): void
    {
        Setting::set(self::TYPES_KEY, json_encode(array_values($types), JSON_UNESCAPED_UNICODE), 'Jenis dokumen pendukung pembiayaan');
    }
}
