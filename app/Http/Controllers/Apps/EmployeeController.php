<?php

namespace App\Http\Controllers\Apps;

use App\Exports\ArrayExport;
use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\MemberContribution;
use App\Services\Cooperative\EmployeeImportService;
use App\Services\Cooperative\ImportFileStore;
use App\Services\Cooperative\Nip;
use App\Services\Cooperative\PersonForm;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Maatwebsite\Excel\Facades\Excel;
use RuntimeException;

class EmployeeController extends Controller
{
    public function __construct(
        private readonly EmployeeImportService $importService,
        private readonly ImportFileStore $files,
        private readonly PersonForm $personForm,
    ) {}

    public function index(Request $request)
    {
        $employees = Customer::employees()
            ->with('aliases:id,customer_id,alias')
            ->withSum(['contributions as savings_total' => fn ($q) => $q->whereIn('type', MemberContribution::SAVINGS_TYPES)], 'amount')
            ->orderBy('name')
            ->get();

        $employees->each(fn (Customer $c) => $c->setAttribute('nip_problem', $c->nip ? Nip::problem($c->nip) : null));

        return Inertia::render('Dashboard/Cooperative/Employees/Index', [
            'employees' => $employees,
            ...collect($this->personForm->props())->except('person')->all(),
            'summary' => [
                'total' => Customer::employees()->count(),
                'by_type' => Customer::employees()->selectRaw('employee_type, COUNT(*) as total')->groupBy('employee_type')->pluck('total', 'employee_type'),
                'without_nip' => Customer::employees()->whereNull('nip')->count(),
            ],
        ]);
    }

    public function store(Request $request)
    {
        $this->personForm->save($request, null, true);

        return back()->with('success', 'Pegawai ditambahkan.');
    }

    public function update(Request $request, Customer $employee)
    {
        $this->personForm->save($request, $employee, true);

        return back()->with('success', 'Data pegawai diperbarui.');
    }

    public function destroy(Customer $employee)
    {
        if ($employee->contributions()->exists() || $employee->transactions()->exists()) {
            return back()->with('error', 'Pegawai punya riwayat simpanan/transaksi. Ubah statusnya saja (mis. MUTASI/PENSIUN).');
        }
        $employee->delete();

        return back()->with('success', 'Pegawai dihapus.');
    }

    /** Impor dipakai menu Pegawai dan Pelanggan (rute customers.import*): berkas dan pemeriksaannya sama. */
    private function forCustomers(Request $request): bool
    {
        return $request->routeIs('customers.*');
    }

    public function import(Request $request)
    {
        set_time_limit(600); // file Excel besar (mis. rekap potongan 2020–2026)
        $customers = $this->forCustomers($request);
        $base = $customers ? 'customers' : 'employees';
        $token = $request->query('token');
        $preview = null;
        $path = $this->files->path($base, $token);

        if ($token && ! $path) {
            return to_route("{$base}.import")->with('error', 'File pratinjau sudah kedaluwarsa. Upload ulang.');
        }

        if ($path) {
            try {
                $rows = array_values($this->importService->classify($this->importService->parse($path, $customers), $customers));
            } catch (RuntimeException $e) {
                $this->files->forget($base, $token);

                return to_route("{$base}.import")->with('error', $e->getMessage());
            }
            $counts = array_count_values(array_column($rows, 'status'));
            $preview = ['token' => $token, 'rows' => $rows, 'counts' => $counts];
        }

        return Inertia::render('Dashboard/Cooperative/Employees/Import', [
            'preview' => $preview,
            'fieldLabels' => EmployeeImportService::FIELD_LABELS,
            'base' => $base,
            'memberTypes' => Customer::MEMBER_TYPES,
        ]);
    }

    public function previewImport(Request $request)
    {
        $request->validate(['file' => ['required', 'file', 'mimes:xlsx,xls,csv', 'max:10240']]);
        $base = $this->forCustomers($request) ? 'customers' : 'employees';
        $token = $this->files->put($request->file('file'), $base);

        return to_route("{$base}.import", ['token' => $token]);
    }

    public function commitImport(Request $request)
    {
        set_time_limit(600); // file Excel besar (mis. rekap potongan 2020–2026)
        $validated = $request->validate([
            'token' => ['required', 'uuid'],
            'actions' => ['array'],
            'actions.*' => ['string', 'regex:/^(create|update|skip|update:\d+)$/'],
        ]);
        $customers = $this->forCustomers($request);
        $base = $customers ? 'customers' : 'employees';
        $path = $this->files->path($base, $validated['token']);
        if (! $path) {
            return to_route("{$base}.import")->with('error', 'File pratinjau sudah kedaluwarsa. Upload ulang.');
        }

        $classified = $this->importService->classify($this->importService->parse($path, $customers), $customers);
        $summary = $this->importService->commit($classified, $validated['actions'] ?? []);
        $this->files->forget($base, $validated['token']);

        return to_route("{$base}.index")->with('success', 'Unggah '.($customers ? 'pelanggan' : 'pegawai')." selesai: {$summary['created']} baru, {$summary['updated']} diperbarui, {$summary['skipped']} dilewati.");
    }

    public function template(Request $request)
    {
        $customers = $this->forCustomers($request);

        return Excel::download(new ArrayExport(EmployeeImportService::HEADINGS, [
            ['', 'Contoh Pegawai PNS', '199001012015031001', 'Anggota Koperasi', '', '081200000001', 'PNS', 'AKTIF', 'BAGIAN UMUM', 'Pelaksana', 'Penata Muda', 'III.a', '', '', 'CONTOH; CONTOH P', 'Jl. Contoh 1', '', '', '', ''],
            $customers
                ? ['', 'Contoh Pembeli Umum', '', 'Non Member (Umum)', '', '081200000002', '', '', '', '', '', '', '', '', '', 'Jl. Contoh 2', '', '', '', '']
                : ['', 'Contoh Pegawai Mutasi', '', 'Pegawai Non Anggota', '', '', 'PPNPN', 'MUTASI', 'BAGIAN UMUM', 'Pramubakti', '', '', '', '31/03/2025', '', '', '', '', '', ''],
        ], EmployeeImportService::TEXT_COLUMNS), $customers ? 'template-pelanggan.xlsx' : 'template-pegawai.xlsx');
    }

    /** Unduhan mengikuti saringan halaman: Pelanggan lewat saringan di server, Pegawai lewat daftar id yang tampil. */
    public function export(Request $request)
    {
        $customers = $this->forCustomers($request);
        $ids = array_filter(array_map('intval', explode(',', (string) $request->query('ids'))));
        $rows = Customer::query()
            ->when($customers, fn ($q) => $q->listFilter($request->only(['search', 'tier', 'type'])), fn ($q) => $q->employees())
            ->when($request->has('ids'), fn ($q) => $q->whereIn('id', $ids))
            ->with('aliases')->orderBy('name')->get()
            ->map(fn (Customer $c) => EmployeeImportService::exportRow($c))->all();

        return Excel::download(new ArrayExport(EmployeeImportService::HEADINGS, $rows, EmployeeImportService::TEXT_COLUMNS), ($customers ? 'pelanggan-' : 'pegawai-').now()->format('Ymd').'.xlsx');
    }

    /** Daftar anggota koperasi (otomatis dari pembayar simpanan pokok/wajib/sukarela). */
    public function exportMembers()
    {
        $rows = Customer::where('is_loyalty_member', true)
            ->withSum(['contributions as savings_total' => fn ($q) => $q->whereIn('type', MemberContribution::SAVINGS_TYPES)], 'amount')
            ->orderBy('name')->get()
            ->map(fn (Customer $c) => [$c->member_code, $c->nip, $c->name, $c->employee_type, $c->employment_status,
                $c->loyalty_member_since?->format('d/m/Y'), (int) $c->savings_total])->all();

        return Excel::download(new ArrayExport(
            ['Kode Anggota', 'NIP', 'Nama', 'Jenis', 'Status', 'Anggota Sejak', 'Total Simpanan'],
            $rows,
            ['A' => '@', 'B' => '@'],
        ), 'anggota-koperasi.xlsx');
    }
}
