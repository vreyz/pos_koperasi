<?php

namespace App\Http\Controllers\Apps;

use App\Http\Controllers\Controller;
use App\Models\Supplier;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

class SupplierController extends Controller
{
    public function index()
    {
        $suppliers = Supplier::orderBy('name')->tap(fn ($q) => $this->sorted($q, ['name', 'created_at']))->get();

        return Inertia::render('Dashboard/Suppliers/Index', [
            'suppliers' => $suppliers,
        ]);
    }

    public function store(Request $request)
    {
        $request->merge(['code' => strtoupper((string) $request->input('code')) ?: null]);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'code' => ['nullable', 'regex:/^[A-Za-z0-9]{4}$/', 'unique:suppliers,code', 'not_in:UMUM'],
            'phone' => ['nullable', 'string', 'max:50'],
            'email' => ['nullable', 'email', 'max:150'],
            'address' => ['nullable', 'string'],
        ], ['code.regex' => 'Kode harus 4 huruf/angka.', 'code.unique' => 'Kode ini sudah dipakai pemasok lain.', 'code.not_in' => 'Kode UMUM dipakai untuk PO tanpa pemasok.']);

        Supplier::create($data);

        return back()->with('success', 'Supplier berhasil ditambahkan.');
    }

    public function update(Request $request, Supplier $supplier)
    {
        $request->merge(['code' => strtoupper((string) $request->input('code')) ?: null]);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'code' => ['nullable', 'regex:/^[A-Za-z0-9]{4}$/', Rule::unique('suppliers', 'code')->ignore($supplier), 'not_in:UMUM'],
            'phone' => ['nullable', 'string', 'max:50'],
            'email' => ['nullable', 'email', 'max:150'],
            'address' => ['nullable', 'string'],
        ], ['code.regex' => 'Kode harus 4 huruf/angka.', 'code.unique' => 'Kode ini sudah dipakai pemasok lain.', 'code.not_in' => 'Kode UMUM dipakai untuk PO tanpa pemasok.']);

        $supplier->update($data);

        return back()->with('success', 'Supplier berhasil diperbarui.');
    }

    public function destroy(Supplier $supplier)
    {
        if ($supplier->payables()->exists()) {
            return back()->with('error', 'Supplier memiliki hutang, tidak dapat dihapus.');
        }
        $supplier->delete();

        return back()->with('success', 'Supplier dihapus.');
    }
}
