import React, { useMemo, useState } from "react";
import { Head, Link, router, useForm } from "@inertiajs/react";
import DashboardLayout from "@/Layouts/DashboardLayout";
import { SortLink, useRowSort } from "@/Components/Dashboard/Sort";
import { IconArrowLeft, IconClipboardCheck, IconDownload, IconUpload } from "@tabler/icons-react";
import { Field, PageHeader, Panel, Stat, btn, inputBase, inputClass, td, th, useFlashToasts } from "@/Components/Cooperative/ui";

const signed = (n) => (n > 0 ? `+${n}` : String(n));
const moment = (value) => new Intl.DateTimeFormat("id-ID", { dateStyle: "long", timeStyle: "short" }).format(new Date(value));

export default function Count({ preview, warehouses, categories, today }) {
    const sort = useRowSort();
    useFlashToasts();
    const [sheet, setSheet] = useState({ date: today, warehouse_id: preview?.warehouse.id || warehouses[0]?.id || "", category_id: "" });
    const upload = useForm({ file: null, warehouse_id: sheet.warehouse_id });
    const [reasons, setReasons] = useState(() => Object.fromEntries((preview?.rows || []).map((r) => [r.row, r.reason || ""])));
    const [filter, setFilter] = useState("diff");
    const [bulk, setBulk] = useState("");
    const [errors, setErrors] = useState({});
    const [saving, setSaving] = useState(false);

    const groups = useMemo(() => {
        const rows = preview?.rows || [];
        return {
            all: rows,
            diff: rows.filter((r) => !r.error && r.difference !== 0),
            same: rows.filter((r) => !r.error && r.difference === 0),
            error: rows.filter((r) => r.error),
        };
    }, [preview]);
    const missing = groups.diff.filter((r) => !reasons[r.row]?.trim());
    const rows = filter === "missing" ? missing : groups[filter];

    const commit = () => {
        if (!confirm(`Simpan ${groups.diff.length + groups.same.length} barang ke draf stock opname? Stok belum berubah sampai difinalkan.`)) return;
        setSaving(true);
        router.post(route("stock-opnames.count.commit"), { token: preview.token, warehouse_id: preview.warehouse.id, reasons }, { onError: setErrors, onFinish: () => setSaving(false), preserveScroll: true });
    };

    return (
        <>
            <Head title="Stock Opname lewat Excel" />
            <PageHeader
                icon={IconClipboardCheck}
                title="Stock Opname lewat Excel"
                subtitle="Unduh lembar hitung, isi stok fisik dan penjelasan selisih, lalu unggah lagi."
                actions={<Link href={route("stock-opnames.index")} className={btn.secondary}><IconArrowLeft size={18} /> Kembali</Link>}
            />

            <div className="mb-6 grid gap-4 lg:grid-cols-2">
                <Panel title="1. Unduh lembar hitung">
                    <div className="space-y-4 p-4">
                        <div className="grid gap-4 sm:grid-cols-2">
                            <Field label="Stok per tanggal" hint={sheet.date === today ? "Hari ini: stok saat tombol ditekan. Unduh saat toko tidak sedang melayani." : "Stok pada akhir hari itu."}>
                                <input type="date" max={today} className={inputClass} value={sheet.date} onChange={(e) => setSheet({ ...sheet, date: e.target.value })} />
                            </Field>
                            <Field label="Kategori">
                                <select className={inputClass} value={sheet.category_id} onChange={(e) => setSheet({ ...sheet, category_id: e.target.value })}>
                                    <option value="">Semua barang</option>
                                    {categories.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}
                                </select>
                            </Field>
                            {warehouses.length > 1 && (
                                <Field label="Gudang">
                                    <select className={inputClass} value={sheet.warehouse_id} onChange={(e) => { setSheet({ ...sheet, warehouse_id: e.target.value }); upload.setData("warehouse_id", e.target.value); }}>
                                        {warehouses.map((w) => <option key={w.id} value={w.id}>{w.name}</option>)}
                                    </select>
                                </Field>
                            )}
                        </div>
                        {sheet.date && sheet.warehouse_id && (
                            <a href={route("stock-opnames.count.sheet", Object.fromEntries(Object.entries(sheet).filter(([, v]) => v)))} className={btn.primary}><IconDownload size={18} /> Unduh lembar hitung</a>
                        )}
                        <p className="text-xs text-slate-500">Barang kantin dan paket tidak ikut. Barang yang kolom Stok Fisiknya dikosongkan dianggap belum dihitung dan stoknya tidak berubah.</p>
                    </div>
                </Panel>

                <Panel title="2. Unggah hasil hitung">
                    <form className="space-y-4 p-4" onSubmit={(e) => { e.preventDefault(); upload.post(route("stock-opnames.count.preview"), { forceFormData: true }); }}>
                        <Field label="File Excel" error={upload.errors.file || upload.errors.warehouse_id} hint="Jangan ubah kolom Barcode dan Stok Per.">
                            <input type="file" accept=".xlsx,.xls,.csv" className={inputClass} onChange={(e) => upload.setData("file", e.target.files[0])} />
                        </Field>
                        <button type="submit" disabled={!upload.data.file || upload.processing} className={btn.primary}><IconUpload size={18} /> {upload.processing ? "Membaca..." : "Periksa"}</button>
                    </form>
                </Panel>
            </div>

            {preview && (
                <Panel
                    title={`3. Periksa selisih — stok per ${moment(preview.at)}`}
                    actions={<button type="button" onClick={commit} disabled={saving || missing.length > 0 || groups.diff.length + groups.same.length === 0} className={btn.primary}>{saving ? "Menyimpan..." : "Simpan ke draf"}</button>}
                >
                    {preview.draft && <p className="px-4 pt-4 text-sm text-warning-700 dark:text-warning-400">Lembar ini sudah punya draf {preview.draft}. Barang yang sama akan diganti dengan isi file ini, barang lain ditambahkan.</p>}
                    <div className="grid grid-cols-2 gap-3 p-4 md:grid-cols-4">
                        {[["diff", "Ada selisih", groups.diff.length], ["missing", "Belum dijelaskan", missing.length], ["same", "Cocok", groups.same.length], ["error", "Tidak terbaca", groups.error.length]].map(([key, label, value]) => (
                            <button type="button" key={key} onClick={() => setFilter(filter === key ? "all" : key)} className={`text-left ${filter === key ? "rounded-xl ring-2 ring-primary-400" : ""}`}>
                                <Stat label={label} value={value} />
                            </button>
                        ))}
                    </div>
                    {missing.length > 0 && (
                        <div className="flex flex-wrap items-center gap-2 px-4 pb-4 text-sm">
                            <span className="text-danger-600">{missing.length} barang berselisih wajib diberi penjelasan sebelum disimpan.</span>
                            <input className={inputBase + " w-64"} placeholder="Penjelasan yang sama…" maxLength={255} value={bulk} onChange={(e) => setBulk(e.target.value)} />
                            <button type="button" className={btn.secondary} disabled={!bulk.trim()} onClick={() => setReasons({ ...reasons, ...Object.fromEntries(missing.map((r) => [r.row, bulk.trim()])) })}>Isi ke semua yang kosong</button>
                        </div>
                    )}
                    {errors.reasons && <p className="px-4 pb-4 text-sm text-danger-600">{errors.reasons}</p>}
                    <div className="overflow-x-auto">
                        <table className="w-full">
                            <thead className="bg-slate-50 dark:bg-slate-950">
                                <tr>
                                    <th className={th}><SortLink by="row" on={sort} table="items">Baris</SortLink></th><th className={th}><SortLink by="title" on={sort} table="items">Barang</SortLink></th>
                                    <th className={th + " text-right"}><SortLink by="system" on={sort} table="items">Tercatat</SortLink></th><th className={th + " text-right"}><SortLink by="physical" on={sort} table="items">Fisik</SortLink></th><th className={th + " text-right"}><SortLink by="difference" on={sort} table="items">Selisih</SortLink></th>
                                    <th className={th}>Penjelasan selisih</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-slate-100 dark:divide-slate-800">
                                {sort.rows("items", rows).map((r) => (
                                    <tr key={r.row}>
                                        <td className={td}>{r.row}</td>
                                        <td className={td}><div className="font-medium">{r.title || "—"}</div><div className="font-mono text-xs text-slate-500">{r.barcode}</div></td>
                                        <td className={td + " text-right"}>{r.system ?? "—"}</td>
                                        <td className={td + " text-right"}>{r.physical}</td>
                                        <td className={td + " text-right font-semibold " + (r.difference < 0 ? "text-danger-600" : r.difference > 0 ? "text-success-700" : "")}>{r.error ? "—" : signed(r.difference)}</td>
                                        <td className={td}>
                                            {r.error ? <span className="text-danger-600">{r.error} — tidak disimpan</span>
                                                : r.difference === 0 ? <span className="text-slate-400">cocok</span>
                                                    : <input className={inputBase + " w-full min-w-[16rem] " + (reasons[r.row]?.trim() ? "" : "border-danger-400")} maxLength={255} placeholder="Wajib diisi, mis. rusak, hilang, salah input" value={reasons[r.row] || ""} onChange={(e) => setReasons({ ...reasons, [r.row]: e.target.value })} />}
                                        </td>
                                    </tr>
                                ))}
                                {rows.length === 0 && <tr><td colSpan={6} className="p-8 text-center text-slate-500">{preview.rows.length === 0 ? "Belum ada Stok Fisik yang diisi di file ini." : "Tidak ada barang di kelompok ini."}</td></tr>}
                            </tbody>
                        </table>
                    </div>
                </Panel>
            )}
        </>
    );
}

Count.layout = (page) => <DashboardLayout children={page} />;
