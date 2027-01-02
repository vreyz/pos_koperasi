import React, { useEffect, useRef, useState } from "react";
import { router } from "@inertiajs/react";
import Pagination from "@/Components/Dashboard/Pagination";
import { Panel, inputBase, rupiah, th, td } from "@/Components/Cooperative/ui";
import { fmtDate } from "@/Components/Accounting/shared";
import { KINDS, KindBadge, KindQty, fmtQty } from "@/Components/Consignment/Flow";

/** Riwayat stok titipan; terjual dan ditarik dipisah. Disaring di server supaya jumlahnya seluruh data. */
export default function StockHistory({ consignor, history, totals, filter }) {
    const [q, setQ] = useState(filter.q);
    const timer = useRef(null);
    useEffect(() => () => clearTimeout(timer.current), []);
    const load = (changes) => {
        clearTimeout(timer.current);
        const query = Object.fromEntries(Object.entries({ ...filter, q, ...changes, tab: "riwayat" }).filter(([, v]) => v));
        router.get(route("consignments.show", consignor.id), query, { preserveState: true, preserveScroll: true, replace: true, only: ["history", "historyTotals", "historyFilter"] });
    };
    const search = (value) => {
        setQ(value);
        clearTimeout(timer.current);
        timer.current = setTimeout(() => load({ q: value }), 350);
    };
    const sign = (row) => (row.kind === "adjust" ? "" : KINDS[row.kind].sign);

    return (
        <Panel>
            <div className="flex flex-wrap items-center gap-2 mb-2 p-3 pb-0">
                {["", ...Object.keys(KINDS)].map((kind) => {
                    const active = filter.kind === kind;
                    return (
                        <button key={kind || "all"} type="button" aria-pressed={active} onClick={() => load({ kind })}
                            className={`rounded-lg border px-3 py-1.5 text-sm font-medium transition-colors ${active ? "border-primary-500 bg-primary-500 text-white" : "border-slate-200 text-slate-700 hover:bg-slate-50 dark:border-slate-700 dark:text-slate-300 dark:hover:bg-slate-800"}`}>
                            {kind ? `${KINDS[kind].label} ${fmtQty(totals[kind])}` : "Semua"}
                        </button>
                    );
                })}
                <input type="search" aria-label="Cari barang" className={`${inputBase} w-full sm:ml-auto sm:w-52`} placeholder="Cari barang…" value={q} onChange={(e) => search(e.target.value)} />
                <input type="month" aria-label="Bulan" className={inputBase} value={filter.month} onChange={(e) => load({ month: e.target.value })} />
            </div>
            <div className="overflow-x-auto">
                <table className="w-full">
                    <thead className="bg-slate-50 dark:bg-slate-800/50">
                        <tr>
                            <th className={th}>Tanggal</th><th className={th}>Jenis</th><th className={th}>Barang</th><th className={`${th} text-right`}>Jumlah</th>
                            <th className={`${th} text-right`}>Nilai jual</th><th className={`${th} text-right`}>Bagian penitip</th><th className={th}>Keterangan</th>
                        </tr>
                    </thead>
                    <tbody className="divide-y divide-slate-100 dark:divide-slate-800">
                        {history.data.map((r) => (
                            <tr key={r.key}>
                                <td className={td}>{fmtDate(r.date)}</td>
                                <td className={td}><KindBadge kind={r.kind} /></td>
                                <td className="min-w-[12rem] px-3 py-1.5 text-sm text-slate-800 dark:text-slate-200">{r.title}</td>
                                <td className={`${td} text-right`}><span className={`font-semibold ${KINDS[r.kind].text}`}>{sign(r)}</span><KindQty kind={r.kind} qty={r.qty} /></td>
                                <td className={`${td} text-right tabular-nums`}>{r.sales === null ? "" : rupiah(r.sales)}</td>
                                <td className={`${td} text-right tabular-nums`}>{r.cost === null ? "" : rupiah(r.cost)}</td>
                                <td className="px-3 py-1.5 text-xs text-slate-500 dark:text-slate-400">{[r.warehouse, r.note].filter(Boolean).join(" · ")}</td>
                            </tr>
                        ))}
                        {!history.data.length && <tr><td colSpan={7} className="p-6 text-center text-sm text-slate-500">Tidak ada catatan untuk pilihan ini.</td></tr>}
                    </tbody>
                </table>
            </div>
            <Pagination links={history.links} />
        </Panel>
    );
}
