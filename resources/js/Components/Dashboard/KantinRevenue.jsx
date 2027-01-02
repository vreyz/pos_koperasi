import React from "react";
import { Link } from "@inertiajs/react";
import { rupiah } from "@/Components/Cooperative/ui";

/**
 * Omzet dengan dua cara menghitung kantin, berdampingan (permintaan Anz 2 Januari 2027,
 * sementara sampai rapat memutuskan dasar SHU). `revenue` sudah berisi komisi kantin saja.
 */
export default function KantinRevenue({ rows, linked = true }) {
    if (!rows.some((row) => row.kantin?.sales)) return null;
    const cell = "whitespace-nowrap px-3 py-2 text-right tabular-nums";

    return (
        <section aria-label="Omzet dan komisi kantin" className="overflow-hidden rounded-2xl border border-slate-200 bg-white dark:border-slate-800 dark:bg-slate-900">
            <div className="flex flex-wrap items-baseline justify-between gap-x-4 px-4 py-3">
                <div>
                    <h2 className="text-base font-semibold text-slate-900 dark:text-white">Omzet dan komisi kantin</h2>
                    <p className="text-sm text-slate-500 dark:text-slate-400">Ditampilkan dua cara sampai rapat memutuskan dasar SHU.</p>
                </div>
                {linked && <Link href={route("reports.sales.index")} className="text-sm font-medium text-primary-600 hover:underline dark:text-primary-400">Laporan Penjualan</Link>}
            </div>
            <div className="overflow-x-auto">
                <table className="w-full text-sm text-slate-700 dark:text-slate-300">
                    <thead className="bg-slate-50 text-xs text-slate-600 dark:bg-slate-800 dark:text-slate-400">
                        <tr>
                            {rows.length > 1 && <th className="px-3 py-2 text-left font-medium">Periode</th>}
                            <th className={`${cell} font-semibold text-slate-900 dark:text-white`}>Omzet (kantin penuh)</th>
                            <th className={`${cell} font-semibold text-slate-900 dark:text-white`}>Omzet (komisi saja)</th>
                            <th className={`${cell} font-medium`}>Penjualan toko</th>
                            <th className={`${cell} font-medium`}>Penjualan kantin</th>
                            <th className={`${cell} font-medium`}>Hak ibu kantin</th>
                            <th className={`${cell} font-medium`}>Komisi kantin</th>
                        </tr>
                    </thead>
                    <tbody className="divide-y divide-slate-100 dark:divide-slate-800">
                        {rows.map(({ label, revenue, kantin }) => (
                            <tr key={label}>
                                {rows.length > 1 && <th scope="row" className="whitespace-nowrap px-3 py-2 text-left font-medium">{label}</th>}
                                <td className={`${cell} font-bold text-slate-900 dark:text-white`}>{rupiah(revenue + kantin.keeper)}</td>
                                <td className={`${cell} font-bold text-slate-900 dark:text-white`}>{rupiah(revenue)}</td>
                                <td className={cell}>{rupiah(revenue - kantin.commission)}</td>
                                <td className={cell}>{rupiah(kantin.sales)}</td>
                                <td className={cell}>{rupiah(kantin.keeper)}</td>
                                <td className={cell}>{rupiah(kantin.commission)}</td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>
        </section>
    );
}
