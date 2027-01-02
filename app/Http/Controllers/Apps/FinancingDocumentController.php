<?php

namespace App\Http\Controllers\Apps;

use App\Http\Controllers\Controller;
use App\Models\Financing;
use App\Models\FinancingDocument;
use App\Services\AuditLogService;
use App\Services\Cooperative\FinancingDocumentBackup;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/** Upload dokumen pendukung yang melekat ke satu pembiayaan. */
class FinancingDocumentController extends Controller
{
    private const FILE_RULE = 'file|mimes:pdf,jpg,jpeg,png,webp,doc,docx|max:10240';

    private const MESSAGES = [
        'mimes' => 'Berkas harus PDF, foto (JPG/PNG/WEBP), atau Word.',
        'files.*.max' => 'Ukuran berkas maksimal 10 MB.',
        'file.max' => 'Ukuran berkas maksimal 10 MB.',
        'uploaded' => 'Berkas gagal diunggah. Ukuran maksimal 10 MB per berkas.',
        'files.max' => 'Maksimal 3 berkas sekali unggah. Unggah sisanya sesudah ini.',
    ];

    public function __construct(private readonly AuditLogService $audit, private readonly FinancingDocumentBackup $backup) {}

    public function store(Request $request, Financing $financing)
    {
        $data = $request->validate([
            'label' => ['required', 'string', 'max:100'],
            'files' => ['required', 'array', 'min:1', 'max:3'],
            'files.*' => self::FILE_RULE,
        ], self::MESSAGES);
        foreach ($request->file('files') as $file) {
            $document = $financing->documents()->create(['label' => trim($data['label']), 'uploaded_by' => $request->user()->id] + $this->put($financing, $file));
            $this->log('uploaded', $document, 'diunggah');
        }

        return $this->done($financing, "Dokumen {$data['label']} disimpan.");
    }

    /** Ganti nama dokumen dan/atau berkasnya. */
    public function update(Request $request, FinancingDocument $document)
    {
        $data = $request->validate(['label' => ['required', 'string', 'max:100'], 'file' => 'nullable|'.self::FILE_RULE], self::MESSAGES);
        $old = $document->file_path;
        $changes = ['label' => trim($data['label'])];
        if ($request->hasFile('file')) {
            $changes += ['uploaded_by' => $request->user()->id] + $this->put($document->financing, $request->file('file'));
        }
        $document->update($changes);
        if ($document->file_path !== $old) {
            Storage::disk('financing')->delete($old);
        }
        $this->log('updated', $document, 'diganti');

        return $this->done($document->financing, "Dokumen {$document->label} diperbarui.");
    }

    public function destroy(FinancingDocument $document)
    {
        $document->delete();
        $this->log('deleted', $document, 'dihapus');

        return back()->with('success', "Dokumen {$document->label} dihapus.");
    }

    public function show(FinancingDocument $document)
    {
        $disk = Storage::disk('financing');
        abort_unless($disk->exists($document->file_path), 404, 'Berkas dokumen tidak ditemukan.');

        return $disk->response($document->file_path, $document->file_name, ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    public function types(Request $request)
    {
        $data = $request->validate(['types' => ['required', 'array', 'min:1', 'max:20'], 'types.*' => ['required', 'string', 'max:100', 'distinct:ignore_case']],
            ['types.required' => 'Isi minimal satu jenis dokumen.', 'types.*.distinct' => 'Ada jenis dokumen yang dobel.']);
        FinancingDocument::saveTypes(array_map('trim', $data['types']));

        return back()->with('success', 'Daftar jenis dokumen disimpan.');
    }

    private function done(Financing $financing, string $message)
    {
        return $this->backup->sync($financing) ? back()->with('success', $message)
            : back()->with('error', $message.' Tetapi cadangannya di folder server gagal dibuat; akan dicoba lagi pada unggahan berikutnya.');
    }

    private function put(Financing $financing, UploadedFile $file): array
    {
        $path = $file->store((string) $financing->id, 'financing');
        abort_if($path === false, 500, 'Berkas gagal disimpan.');

        return ['file_path' => $path, 'file_name' => mb_substr($file->getClientOriginalName(), -200), 'size' => $file->getSize()];
    }

    private function log(string $event, FinancingDocument $document, string $verb): void
    {
        $this->audit->log(event: "financing_document.{$event}", module: 'financing', auditable: $document->financing,
            description: "Dokumen pendukung {$document->label} {$verb}.");
    }
}
