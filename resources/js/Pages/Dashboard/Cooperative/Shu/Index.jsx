import React, { useState } from "react";
import { Head, Link, router } from "@inertiajs/react";
import DashboardLayout from "@/Layouts/DashboardLayout";
import { SortLink, useRowSort } from "@/Components/Dashboard/Sort";
import { IconCoins, IconDownload, IconPlus } from "@tabler/icons-react";
import { useAuthorization } from "@/Utils/authorization";
import { longDate } from "@/Components/Cooperative/InvoiceSheet";
import { Badge, PageHeader, Panel, btn, inputBase, inputClass, rupiah, td, th, useFlashToasts } from "@/Components/Cooperative/ui";

export default function Index({ periods, suggestedYear }) {
    const sort = useRowSort();
    useFlashToasts();
    const { can } = useAuthorization();
    const [year, setYear] = useState(suggestedYear);
    const [expiry, setExpiry] = useState(""); // kosong = bawaan 30 Juni, dua tahun setelah tahun buku
    const [errors, setErrors] = useState({});
    const expiresAt = expiry || `${Number(year) + 2}-06-30`;

    const create = (e) => {
        e.preventDefault();
        router.post(route("shu.store"), { year, expires_at: expiresAt }, { onError: setErrors });
    };

    return (
        <>
            <Head title="SHU" />
            <PageHeader
                icon={IconCoins}
                title="Sisa Hasil Usaha (SHU)"
                subtitle="SHU dihitung per tahun buku dan dibagikan di tahun berikutnya. Pilih tahun buku untuk mengatur dan menghitung."
            />

            {can("shu-manage") && (
                <Panel title="Buat perhitungan SHU" className="mb-6">
                    <form onSubmit={create} className="flex flex-wrap items-end gap-3 p-4">
                        <label className="block">
                            <span className="mb-1 block text-sm font-medium text-slate-700 dark:text-slate-300">Tahun buku</span>
                            <input type="number" className={inputBase + " w-40"} value={year} onChange={(e) => setYear(e.target.value)} />
                        </label>
                        <label className="block">
                            <span className="mb-1 block text-sm font-medium text-slate-700 dark:text-slate-300">Berlaku sampai</span>
                            <input type="date" className={inputBase + " w-44"} value={expiresAt} onChange={(e) => setExpiry(e.target.value)} />
                        </label>
                        <button type="submit" className={btn.primary}><IconPlus size={18} /> Buat SHU {year}</button>
                        <span className="text-sm text-slate-500">Dibagikan tahun {Number(year) + 1}. Pengaturan disalin dari tahun sebelumnya.</span>
                        {(errors.year || errors.expires_at) && <p className="w-full text-sm text-danger-600">{errors.year || errors.expires_at}</p>}
                    </form>
                </Panel>
            )}

            <Panel title="Daftar tahun buku">
                <div className="overflow-x-auto">
                    <table className="w-full">
                        <thead className="bg-slate-50 dark:bg-slate-950">
                            <tr>
                                <th className={th}><SortLink by="year" on={sort} table="list">Tahun buku</SortLink></th>
                                <th className={th}>Dibagikan</th>
                                <th className={th}><SortLink by="expires_at" on={sort} table="list">Berlaku sampai</SortLink></th>
                                <th className={th + " text-right"}><SortLink by="total_shu" on={sort} table="list">SHU dibagi</SortLink></th>
                                <th className={th}><SortLink by="sales_source" on={sort} table="list">Sumber penjualan</SortLink></th>
                                <th className={th + " text-right"}><SortLink by="allocations_count" on={sort} table="list">Penerima</SortLink></th>
                                <th className={th + " text-right"}><SortLink by="allocations_sum_total_rounded" on={sort} table="list">Total dibulatkan</SortLink></th>
                                <th className={th}><SortLink by="status" on={sort} table="list">Status</SortLink></th>
                                <th className={th}>Excel</th>
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-slate-100 dark:divide-slate-800">
                            {sort.rows("list", periods).map((p) => (
                                <tr key={p.id}>
                                    <td className={td}><Link href={route("shu.show", p.id)} className="font-semibold text-primary-600 hover:underline">SHU {p.year}</Link></td>
                                    <td className={td}>{p.year + 1}</td>
                                    <td className={td}>{longDate(p.expires_at)}</td>
                                    <td className={td + " text-right"}>{rupiah(p.total_shu)}</td>
                                    <td className={td}>{p.sales_source === "excel" ? "Excel" : "POS"}</td>
                                    <td className={td + " text-right"}>{p.allocations_count}</td>
                                    <td className={td + " text-right"}>{rupiah(p.allocations_sum_total_rounded)}</td>
                                    <td className={td}>{p.status === "final" ? <Badge color="green">Final</Badge> : <Badge color="amber">Draf</Badge>}</td>
                                    <td className={td}><a href={route("shu.export", p.id)} className="inline-flex items-center gap-1 text-sm text-primary-600 hover:underline dark:text-primary-300"><IconDownload size={16} /> Unduh</a></td>
                                </tr>
                            ))}
                            {periods.length === 0 && <tr><td colSpan={9} className="p-10 text-center text-slate-500">Belum ada perhitungan SHU.</td></tr>}
                        </tbody>
                    </table>
                </div>
            </Panel>
        </>
    );
}

Index.layout = (page) => <DashboardLayout children={page} />;
