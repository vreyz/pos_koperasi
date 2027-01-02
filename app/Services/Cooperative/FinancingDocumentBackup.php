<?php

namespace App\Services\Cooperative;

use App\Models\Financing;
use App\Models\FinancingDocument;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

/** Cadangan dokumen pendukung di folder server: <dana|barang>/<nomor pembiayaan>/<jenis dokumen>-<id>.<ext>. */
class FinancingDocumentBackup
{
    /** Samakan cadangan dengan dokumen sekarang. False bila ada yang gagal disalin (dicoba lagi pada unggahan berikutnya). */
    public function sync(Financing $financing): bool
    {
        $ok = true;
        foreach ($financing->documents()->get() as $document) {
            try {
                $this->copy($financing, $document);
            } catch (Throwable $e) {
                report($e);
                $ok = false;
            }
        }

        return $ok;
    }

    /** Hapus salinan; folder nomor yang sudah kosong ikut dihapus. */
    public function forget(?string $path): void
    {
        if (! $path) {
            return;
        }
        $disk = Storage::disk('financing_backup');
        $disk->delete($path);
        if ($disk->allFiles(dirname($path)) === []) {
            $disk->deleteDirectory(dirname($path));
        }
    }

    private function copy(Financing $financing, FinancingDocument $document): void
    {
        $extension = pathinfo($document->file_path, PATHINFO_EXTENSION);
        $path = implode('/', [
            $financing->type,
            $this->safe((string) $financing->number) ?: "tanpa-nomor-{$financing->id}",
            ($this->safe($document->label) ?: 'dokumen')."-{$document->id}.{$extension}",
        ]);
        $target = Storage::disk('financing_backup');
        $content = Storage::disk('financing')->get($document->file_path);
        if ($content === null) {
            throw new RuntimeException("Berkas dokumen pembiayaan #{$document->id} tidak ditemukan.");
        }
        if (! $target->put($path, $content)) {
            throw new RuntimeException("Cadangan dokumen pembiayaan #{$document->id} gagal ditulis.");
        }
        $old = $document->backup_path;
        if ($old !== $path) {
            $document->forceFill(['backup_path' => $path])->saveQuietly();
            $this->forget($old);
        }
    }

    /** Nama folder/berkas yang diterima Windows: 001/UJI/I/27 menjadi 001-UJI-I-27. */
    private function safe(string $name): string
    {
        return trim(mb_substr((string) preg_replace('/[\\\\\/:*?"<>|\x00-\x1F]+/u', '-', $name), 0, 100), " .\t");
    }
}
