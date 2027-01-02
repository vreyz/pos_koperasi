<?php

namespace App\Http\Controllers\Apps;

use App\Http\Controllers\Controller;
use App\Models\KantinInvoice;
use App\Models\ShiftCashMovement;
use App\Services\Accounting\AutoJournalService;
use App\Services\Accounting\KantinDaily;
use App\Services\CashierShiftService;
use App\Services\Consignment\DocumentNumber;
use App\Services\Cooperative\FinancingSettings;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

/** Invoice kantin harian atau per periode (nomor NN/BC-KKJ/BULAN/YYYY): penjualan − fee koperasi − potongan = dibayar ke penjaga. */
class KantinInvoiceController extends Controller
{
    public function __construct(private readonly KantinDaily $daily, private readonly CashierShiftService $shifts) {}

    /** Penjualan barang kantin di kasir pada satu periode, untuk mengisi invoice. */
    public function sales(Request $request)
    {
        $data = $request->validate(['from' => ['required', 'date'], 'to' => ['required', 'date', 'after_or_equal:from']]);

        return response()->json(['sales' => array_sum(array_column($this->daily->days($data['from'], $data['to']), 'sales'))]);
    }

    /** Satu klik dari histori: invoice untuk penjualan satu hari, penerima & penanda tangan seperti invoice terakhir. */
    public function storeDay(Request $request)
    {
        $date = $request->validate(['date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today']])['date'];
        if (! AutoJournalService::enabledFor($date)) {
            throw ValidationException::withMessages(['date' => 'Tanggal ini sebelum pencatatan otomatis dimulai. Pakai formulir invoice di bawah.']);
        }
        $day = $this->daily->days($date, $date)[0] ?? null;
        if (! $day || $day['keeper'] <= 0) {
            throw ValidationException::withMessages(['date' => 'Tidak ada penjualan kantin pada tanggal ini.']);
        }
        $last = KantinInvoice::latest('id')->first();
        $today = now()->toDateString();
        $inv = Cache::lock('kantin-invoice', 10)->block(5, function () use ($date, $day, $last, $today, $request) {
            $this->assertNotBilled($date, $date);

            return KantinInvoice::create([
                'number' => DocumentNumber::next('kantin', $today), 'year' => now()->year, 'seq' => DocumentNumber::nextSeq('kantin', $today),
                'date' => $today, 'period_from' => $date, 'period_to' => $date, 'sales' => $day['sales'],
                'fee_percent' => round(100 * $day['commission'] / $day['sales'], 2), 'deductions' => [], 'total' => $day['keeper'],
                'payee_name' => $last?->payee_name, 'payee_bank' => $last?->payee_bank, 'payee_account' => $last?->payee_account,
                'signer' => $last?->signer, 'created_by' => $request->user()?->id,
            ]);
        });

        return back()->with('success', "Invoice kantin {$inv->number} dibuat.");
    }

    private function assertNotBilled(string $from, string $to): void
    {
        if ($other = KantinDaily::overlapping($from, $to)->first()) {
            throw ValidationException::withMessages(['period_from' => "Sebagian tanggal ini sudah ada di invoice {$other->number}."]);
        }
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'number' => ['nullable', 'string', 'max:60'],
            'date' => ['required', 'date'],
            'period_from' => ['required', 'date'],
            'period_to' => ['required', 'date', 'after_or_equal:period_from'],
            'sales' => ['required', 'integer', 'min:0'],
            'fee_percent' => ['required', 'numeric', 'min:0', 'max:100'],
            'deductions' => ['nullable', 'array'],
            'deductions.*.label' => ['required', 'string', 'max:150'],
            'deductions.*.amount' => ['required', 'integer', 'min:0'],
            'deductions.*.account' => ['nullable', 'string', 'max:10'],
            'payee_name' => ['nullable', 'string', 'max:150'],
            'payee_bank' => ['nullable', 'string', 'max:100'],
            'payee_account' => ['nullable', 'string', 'max:50'],
            'signer' => ['nullable', 'string', 'max:120'],
        ]);
        $this->assertNotBilled($data['period_from'], $data['period_to']);
        $number = trim($data['number'] ?? '') ?: DocumentNumber::next('kantin', $data['date']);
        if (KantinInvoice::where('number', $number)->exists()) {
            throw ValidationException::withMessages(['number' => "Nomor {$number} sudah dipakai."]);
        }
        $deductions = array_values(array_map(fn ($d) => ['label' => $d['label'], 'amount' => (int) $d['amount'], 'account' => ($d['account'] ?? null) ?: '11205'], $data['deductions'] ?? []));
        $fee = (int) round($data['sales'] * $data['fee_percent'] / 100);
        $total = $data['sales'] - $fee - array_sum(array_column($deductions, 'amount'));
        if ($total < 0) {
            throw ValidationException::withMessages(['deductions' => 'Potongan lebih besar dari bagian penjaga kantin.']);
        }
        $inv = KantinInvoice::create([
            'number' => $number, 'year' => Carbon::parse($data['date'])->year, 'seq' => DocumentNumber::parseSeq($number) ?? DocumentNumber::nextSeq('kantin', $data['date']),
            'date' => $data['date'], 'period_from' => $data['period_from'], 'period_to' => $data['period_to'], 'sales' => $data['sales'], 'fee_percent' => $data['fee_percent'],
            'deductions' => $deductions, 'total' => $total, 'payee_name' => $data['payee_name'] ?? null, 'payee_bank' => $data['payee_bank'] ?? null,
            'payee_account' => $data['payee_account'] ?? null, 'signer' => $data['signer'] ?? null, 'created_by' => $request->user()?->id,
        ]);

        return back()->with('success', "Invoice kantin {$inv->number} dibuat.");
    }

    public function print(KantinInvoice $invoice)
    {
        return Inertia::render('Dashboard/Accounting/KantinInvoicePrint', ['invoice' => $invoice, 'fee' => $invoice->fee(), 'coop' => FinancingSettings::coop()]);
    }

    public function pay(Request $request, KantinInvoice $invoice)
    {
        $data = $request->validate(['paid_at' => ['required', 'date'], 'cash_account' => ['required', Rule::in(['11102', '11104'])]]);
        $user = $request->user();
        DB::transaction(function () use ($invoice, $data, $user) {
            $locked = KantinInvoice::lockForUpdate()->findOrFail($invoice->id);
            if ($locked->status === 'paid') {
                throw ValidationException::withMessages(['invoice' => "Invoice {$locked->number} sudah dibayar."]);
            }
            $movement = null;
            if ($data['cash_account'] === '11104' && $locked->total > 0) {
                // Uang diambil dari laci: catat kas keluar supaya hitungan tutup kasir tetap cocok.
                $shift = Carbon::parse($data['paid_at'])->isToday() ? $this->shifts->getActiveShiftForUser($user->id) : null;
                if (! $shift && ! $user->can('accounting-create')) {
                    throw ValidationException::withMessages(['cash_account' => 'Bayar tunai hanya bisa hari ini saat kasir sedang dibuka.']);
                }
                $movement = $shift ? $this->shifts->recordCashMovement($shift, $user, ShiftCashMovement::TYPE_OUT, $locked->total, "Bayar invoice kantin {$locked->number}") : null;
            }
            $locked->update(['status' => 'paid', 'paid_at' => $data['paid_at'], 'cash_account' => $data['cash_account'], 'cash_movement_id' => $movement?->id]);
        });
        AutoJournalService::markDirty('kantin_invoice', (string) $invoice->id);

        return back()->with('success', "Invoice {$invoice->number} ditandai sudah dibayar.");
    }

    public function destroy(KantinInvoice $invoice)
    {
        if ($invoice->status === 'paid') {
            return back()->withErrors(['invoice' => 'Invoice yang sudah dibayar tidak bisa dihapus.']);
        }
        $invoice->delete();

        return back()->with('success', 'Invoice kantin dihapus.');
    }
}
