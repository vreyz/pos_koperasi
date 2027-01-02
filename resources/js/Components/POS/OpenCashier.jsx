import React, { useState } from "react";
import { Head, router, usePage } from "@inertiajs/react";
import { IconWallet } from "@tabler/icons-react";
import { MoneyInput } from "@/Components/Cooperative/inputs";
import { useAuthorization } from "@/Utils/authorization";

export default function OpenCashier({ warehouses = [] }) {
    const { errors, lastClosing } = usePage().props; // hitungan tutup kasir terakhir, tinggal dicek
    const { can } = useAuthorization();
    const canOpenShift = can("cashier-shifts-open");
    const [openingCashInput, setOpeningCashInput] = useState(lastClosing?.cash ?? 0);
    const [openingGopayInput, setOpeningGopayInput] = useState(lastClosing?.gopay ?? 0);
    const [shiftNotesInput, setShiftNotesInput] = useState("");
    const [shiftWarehouseId, setShiftWarehouseId] = useState(warehouses[0]?.id ?? "");

    const handleOpenShift = () => {
        router.post(route("cashier-shifts.store"), {
            opening_cash: openingCashInput || 0,
            opening_gopay: openingGopayInput || 0,
            notes: shiftNotesInput,
            warehouse_id: shiftWarehouseId || undefined,
            redirect_to: "transactions",
        });
    };

    return (
        <>
            <Head title="Buka Kasir" />

            <div className="mx-auto flex min-h-[calc(100vh-8rem)] max-w-3xl items-center justify-center px-4 py-10">
                <div className="w-full rounded-3xl border border-slate-200 bg-white p-8 shadow-xl shadow-slate-200/60 dark:border-slate-800 dark:bg-slate-900 dark:shadow-none">
                    <div className="mb-6 flex h-14 w-14 items-center justify-center rounded-2xl bg-emerald-100 text-emerald-700 dark:bg-emerald-950/40 dark:text-emerald-300">
                        <IconWallet size={28} />
                    </div>
                    <h1 className="text-2xl font-bold text-slate-900 dark:text-white">
                        Buka Kasir
                    </h1>
                    <p className="mt-2 text-sm text-slate-500 dark:text-slate-400">
                        {lastClosing ? "Isian di bawah diambil dari tutup kasir terakhir. Hitung uangnya, lalu ubah bila jumlahnya berbeda." : "Hitung uang tunai di laci dan saldo GoPay sekarang, lalu catat di sini."}
                    </p>

                    <div className="mt-6 grid gap-4 md:grid-cols-2">
                        <div>
                            <label className="mb-2 block text-sm font-medium text-slate-700 dark:text-slate-300">
                                Uang Tunai
                            </label>
                            <MoneyInput value={openingCashInput} onChange={setOpeningCashInput} placeholder="0" />
                            {errors?.opening_cash && (
                                <p className="mt-2 text-xs text-rose-500">{errors.opening_cash}</p>
                            )}
                        </div>
                        <div>
                            <label className="mb-2 block text-sm font-medium text-slate-700 dark:text-slate-300">Saldo GoPay</label>
                            <MoneyInput value={openingGopayInput} onChange={setOpeningGopayInput} placeholder="0" />
                            {errors?.opening_gopay && <p className="mt-2 text-xs text-rose-500">{errors.opening_gopay}</p>}
                        </div>
                        <div>
                            <label className="mb-2 block text-sm font-medium text-slate-700 dark:text-slate-300">
                                Catatan
                            </label>
                            <input
                                type="text"
                                value={shiftNotesInput}
                                onChange={(event) => setShiftNotesInput(event.target.value)}
                                className="h-12 w-full rounded-2xl border border-slate-200 bg-slate-50 px-4 text-sm text-slate-800 outline-none transition focus:border-primary-500 focus:ring-2 focus:ring-primary-500/20 dark:border-slate-700 dark:bg-slate-800 dark:text-slate-200"
                                placeholder="Opsional"
                            />
                        </div>
                    </div>

                    {warehouses.length > 1 && (
                        <div className="mt-4">
                            <label className="mb-2 block text-sm font-medium text-slate-700 dark:text-slate-300">
                                Gudang
                            </label>
                            <select
                                value={shiftWarehouseId}
                                onChange={(event) =>
                                    setShiftWarehouseId(event.target.value)
                                }
                                className="h-12 w-full rounded-2xl border border-slate-200 bg-slate-50 px-4 text-sm text-slate-800 outline-none transition focus:border-primary-500 focus:ring-2 focus:ring-primary-500/20 dark:border-slate-700 dark:bg-slate-800 dark:text-slate-200"
                            >
                                {warehouses.map((warehouse) => (
                                    <option key={warehouse.id} value={warehouse.id}>
                                        {warehouse.code} — {warehouse.name}
                                    </option>
                                ))}
                            </select>
                            {errors?.warehouse_id && (
                                <p className="mt-2 text-xs text-rose-500">
                                    {errors.warehouse_id}
                                </p>
                            )}
                        </div>
                    )}

                    <div className="mt-6 flex flex-col gap-3 sm:flex-row">
                        {canOpenShift && (
                            <button
                                type="button"
                                onClick={handleOpenShift}
                                className="inline-flex items-center justify-center gap-2 rounded-2xl bg-primary-500 px-5 py-3 text-sm font-medium text-white transition-colors hover:bg-primary-600"
                            >
                                <IconWallet size={18} />
                                <span>Buka Kasir</span>
                            </button>
                        )}
                        <button
                            type="button"
                            onClick={() => router.visit(route("cashier-shifts.index"))}
                            className="inline-flex items-center justify-center gap-2 rounded-2xl border border-slate-200 px-5 py-3 text-sm font-medium text-slate-700 transition-colors hover:bg-slate-50 dark:border-slate-700 dark:text-slate-200 dark:hover:bg-slate-800"
                        >
                            <span>Riwayat Kasir</span>
                        </button>
                    </div>
                </div>
            </div>
        </>
    );
}
