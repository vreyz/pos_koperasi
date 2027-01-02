import React, { useMemo, useState } from "react";
import { Head, router, useForm } from "@inertiajs/react";
import DashboardLayout from "@/Layouts/DashboardLayout";
import { SortLink, useRowSort } from "@/Components/Dashboard/Sort";
import { IconCalendarExclamation } from "@tabler/icons-react";
import { Badge, Field, PageHeader, Panel, Stat, btn, inputBase, inputClass, rupiah, th, td, useFlashToasts } from "@/Components/Cooperative/ui";
import { NumberInput, SearchSelect } from "@/Components/Cooperative/inputs";
import { useAuthorization } from "@/Utils/authorization";

const num = (n) => Number(n || 0).toLocaleString("id-ID");
const tgl = (s) => s.split("-").reverse().join("/");
const sum = (rows, k) => rows.reduce((s, r) => s + r[k], 0);
const sisa = (d) => (d < 0 ? `lewat ${num(-d)} hari` : d === 0 ? "hari ini terakhir" : `${num(d)} hari lagi`);

/** Ubah tanggal/jumlah atau keluarkan dari stok, terbuka di bawah baris yang dipilih. */
function RowForm({ batch, mode, onDone }) {
    const dispose = mode === "dispose";
    const form = useForm({ expired_at: batch.expired_at, qty: batch.stock, note: "" });
    const submit = (e) => {
        e.preventDefault();
        const opt = { preserveScroll: true, onSuccess: onDone };
        dispose ? form.post(route("product-expiry.dispose", batch.id), opt) : form.put(route("product-expiry.update", batch.id), opt);
    };
    return (
        <form onSubmit={submit} className="flex flex-wrap items-end gap-3 bg-slate-50 p-3 dark:bg-slate-800/50">
            {!dispose && (
                <Field label="Tanggal kedaluwarsa" error={form.errors.expired_at}>
                    <input type="date" className={inputClass} value={form.data.expired_at} onChange={(e) => form.setData("expired_at", e.target.value)} required />
                </Field>
            )}
            <Field label="Jumlah" error={form.errors.qty}><NumberInput className="w-28" value={form.data.qty} onChange={(v) => form.setData("qty", v)} required /></Field>
            {dispose && (
                <Field label="Catatan (boleh kosong)" error={form.errors.note}>
                    <input className={inputClass} value={form.data.note} onChange={(e) => form.setData("note", e.target.value)} placeholder="mis. dimusnahkan" />
                </Field>
            )}
            <button type="submit" className={dispose ? btn.danger : btn.primary} disabled={form.processing}>{dispose ? "Keluarkan dari stok" : "Simpan"}</button>
            <button type="button" className={btn.secondary} onClick={onDone}>Batal</button>
            {dispose && (
                <p className="w-full text-xs text-slate-500">
                    {batch.consigned
                        ? "Barang titipan: dicatat ditarik penitip. Koperasi tidak menanggung rugi."
                        : `Stok berkurang dan nilainya (harga beli) dicatat sebagai selisih persediaan, seperti stock opname. Nilai baris ini ${rupiah(batch.value)}.`}
                </p>
            )}
        </form>
    );
}

export default function Index({ batches, undated, over, exempt, focus }) {
    const sort = useRowSort();
    useFlashToasts();
    const { can } = useAuthorization();
    const canEdit = can("products-edit") || can("product-expiry-edit");
    const canDispose = can("stock-opnames-finalize");
    const [days, setDays] = useState(30);
    const [search, setSearch] = useState(focus?.title || "");
    const [open, setOpen] = useState(null);
    const [picked, setPicked] = useState([]);

    const groups = useMemo(() => ({
        expired: batches.filter((b) => b.days_left < 0),
        soon: batches.filter((b) => b.days_left >= 0 && b.days_left <= days),
        safe: batches.filter((b) => b.days_left > days),
    }), [batches, days]);
    const [tab, setTab] = useState(() => {
        if (focus) return batches.some((b) => b.product_id === focus.id) ? "all" : focus.no_expiry ? "exempt" : "undated";
        return groups.expired.length ? "expired" : groups.soon.length ? "soon" : batches.length ? "all" : "undated";
    });
    const tabs = [
        ["expired", "Sudah kedaluwarsa", groups.expired], ["soon", `Dalam ${days} hari`, groups.soon], ["safe", "Masih aman", groups.safe],
        ["all", "Semua tanggal", batches], ["undated", "Belum ada tanggal", undated], ["exempt", "Tanpa kedaluwarsa", exempt],
    ];
    const isBatchTab = !["undated", "exempt"].includes(tab);
    const words = search.toLowerCase().split(/\s+/).filter(Boolean);
    const rows = tabs.find(([k]) => k === tab)[2].filter((r) => words.every((w) => `${r.title} ${r.barcode || ""} ${r.batch_number || ""}`.toLowerCase().includes(w)));

    const key = (r) => `${r.product_id}-${r.warehouse_id}`;
    const focusRow = focus && undated.find((r) => r.product_id === focus.id);
    const form = useForm({ pick: focusRow ? key(focusRow) : "", expired_at: "", qty: focusRow?.undated ?? "", batch_number: "" });
    const options = useMemo(() => undated.map((r) => ({ value: key(r), label: r.title, sub: `${r.warehouse} · ${num(r.undated)} unit · ${r.barcode || ""}` })), [undated]);
    const pick = (v) => form.setData((d) => ({ ...d, pick: v || "", qty: undated.find((r) => key(r) === v)?.undated ?? "" }));
    const submit = (e) => {
        e.preventDefault();
        const [product_id, warehouse_id] = form.data.pick.split("-");
        form.transform((d) => ({ product_id, warehouse_id, expired_at: d.expired_at, qty: d.qty, batch_number: d.batch_number }));
        form.post(route("product-expiry.store"), { preserveScroll: true, onSuccess: () => form.setData({ pick: "", expired_at: "", qty: "", batch_number: "" }) });
    };
    const setExempt = (no_expiry) => router.post(route("product-expiry.exempt"), { product_ids: [...new Set(picked)], no_expiry }, { preserveScroll: true, onSuccess: () => setPicked([]) });
    const changeTab = (k) => { setTab(k); setPicked([]); setOpen(null); };
    const ids = [...new Set(rows.map((r) => r.product_id))];
    const allPicked = ids.length > 0 && ids.every((id) => picked.includes(id));

    return (
        <>
            <Head title="Kedaluwarsa Barang" />
            <PageHeader
                icon={IconCalendarExclamation}
                title="Kedaluwarsa Barang"
                subtitle="Tanggal kedaluwarsa dicatat per barang. Saat dijual, yang paling dulu kedaluwarsa terpotong duluan; yang sudah lewat tanggal tidak bisa dijual."
                actions={
                    <select className={`${inputBase} pr-9`} value={days} onChange={(e) => setDays(Number(e.target.value))} aria-label="Batas segera kedaluwarsa">
                        {[7, 14, 30, 60, 90, 180].map((d) => <option key={d} value={d}>Peringatan {d} hari</option>)}
                    </select>
                }
            />
            <div className="mb-4 grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
                <Stat label="Sudah kedaluwarsa" value={`${num(sum(groups.expired, "stock"))} unit`} helper={`${groups.expired.length} baris · harga beli ${rupiah(sum(groups.expired, "value"))}`} />
                <Stat label={`Kedaluwarsa dalam ${days} hari`} value={`${num(sum(groups.soon, "stock"))} unit`} helper={`${groups.soon.length} baris · harga beli ${rupiah(sum(groups.soon, "value"))}`} />
                <Stat label="Masih aman" value={`${num(sum(groups.safe, "stock"))} unit`} helper={`${groups.safe.length} baris`} />
                <Stat label="Belum ada tanggal" value={`${num(undated.length)} barang`} helper={`${num(sum(undated, "undated"))} unit di stok`} />
            </div>
            {over.length > 0 && (
                <div className="mb-4 rounded-xl border border-warning-300 bg-warning-50 p-3 text-sm text-warning-800 dark:border-warning-800 dark:bg-warning-900/20 dark:text-warning-300">
                    Jumlah bertanggal lebih besar dari stok (biasanya setelah stock opname atau retur). Perbaiki jumlahnya:{" "}
                    {over.slice(0, 10).map((r) => `${r.title} (${num(r.dated)} bertanggal, stok ${num(r.stock)})`).join("; ")}{over.length > 10 && `; dan ${over.length - 10} lainnya`}.
                </div>
            )}
            <div className={`grid gap-4 ${canEdit ? "xl:grid-cols-[minmax(0,1fr)_22rem]" : ""}`}>
                <Panel>
                    <div className="flex flex-wrap items-center gap-2 border-b border-slate-200 p-3 dark:border-slate-800">
                        {tabs.map(([k, label, list]) => (
                            <button key={k} type="button" onClick={() => changeTab(k)} aria-pressed={tab === k}
                                className={`rounded-lg px-2.5 py-1.5 text-sm font-medium ${tab === k ? "bg-primary-500 text-white" : "bg-slate-100 text-slate-700 hover:bg-slate-200 dark:bg-slate-800 dark:text-slate-300 dark:hover:bg-slate-700"}`}>
                                {label} ({num(list.length)})
                            </button>
                        ))}
                        <input className={`${inputBase} w-full sm:ml-auto sm:w-56`} placeholder="Cari barang / barcode" value={search} onChange={(e) => setSearch(e.target.value)} />
                    </div>
                    {canEdit && !isBatchTab && picked.length > 0 && (
                        <div className="flex flex-wrap items-center gap-3 border-b border-slate-200 p-3 text-sm dark:border-slate-800">
                            <span>{picked.length} barang dipilih</span>
                            <button type="button" className={btn.secondary} onClick={() => setExempt(tab === "undated")}>{tab === "undated" ? "Tandai tidak punya kedaluwarsa" : "Kembalikan, perlu tanggal"}</button>
                        </div>
                    )}
                    <div className="max-h-[65vh] overflow-auto">
                        <table className="w-full">
                            <thead className="sticky top-0 bg-slate-50 dark:bg-slate-800">
                                {isBatchTab ? (
                                    <tr>
                                        <th className={th}><SortLink by="title" on={sort} table="dated">Barang</SortLink></th><th className={th}><SortLink by="expired_at" on={sort} table="dated">Kedaluwarsa</SortLink></th><th className={`${th} text-right`}><SortLink by="stock" on={sort} table="dated">Jumlah</SortLink></th>
                                        <th className={`${th} text-right`}><SortLink by="value" on={sort} table="dated">Nilai beli</SortLink></th><th className={th}></th>
                                    </tr>
                                ) : (
                                    <tr>
                                        {canEdit && <th className={th}><input type="checkbox" aria-label="Pilih semua" checked={allPicked} onChange={() => setPicked(allPicked ? [] : ids)} /></th>}
                                        <th className={th}><SortLink by="title" on={sort} table="undated">Barang</SortLink></th><th className={th}><SortLink by="warehouse" on={sort} table="undated">Gudang</SortLink></th><th className={`${th} text-right`}><SortLink by="stock" on={sort} table="undated">Stok</SortLink></th>
                                        <th className={`${th} text-right`}><SortLink by="undated" on={sort} table="undated">Belum bertanggal</SortLink></th><th className={th}></th>
                                    </tr>
                                )}
                            </thead>
                            <tbody className="divide-y divide-slate-100 dark:divide-slate-800">
                                {isBatchTab && sort.rows("dated", rows).map((b) => (
                                    <React.Fragment key={b.id}>
                                        <tr>
                                            <td className="px-3 py-1.5 text-sm">
                                                <span className="font-medium">{b.title}</span> {b.consigned && <Badge color="blue">titipan</Badge>}
                                                <span className="block text-xs text-slate-500">{b.warehouse} · {b.batch_number}</span>
                                            </td>
                                            <td className={td}>{tgl(b.expired_at)} <Badge color={b.days_left < 0 ? "red" : b.days_left <= days ? "amber" : "green"}>{sisa(b.days_left)}</Badge></td>
                                            <td className={`${td} text-right`}>{num(b.stock)}</td>
                                            <td className={`${td} text-right font-mono`}>{rupiah(b.value)}</td>
                                            <td className={`${td} space-x-3 text-right`}>
                                                {canDispose && b.days_left < 0 && <button type="button" className="font-medium text-danger-600 hover:underline" onClick={() => setOpen({ id: b.id, mode: "dispose" })}>Keluarkan</button>}
                                                {canEdit && <button type="button" className="font-medium text-primary-600 hover:underline" onClick={() => setOpen({ id: b.id, mode: "edit" })}>Ubah</button>}
                                                {canEdit && (
                                                    <button type="button" className="text-slate-500 hover:underline"
                                                        onClick={() => confirm(`Hapus catatan tanggal ${tgl(b.expired_at)} untuk ${b.title}? Stok barang tidak berubah.`) && router.delete(route("product-expiry.destroy", b.id), { preserveScroll: true })}>Hapus</button>
                                                )}
                                            </td>
                                        </tr>
                                        {open?.id === b.id && <tr><td colSpan={5}><RowForm key={open.mode} batch={b} mode={open.mode} onDone={() => setOpen(null)} /></td></tr>}
                                    </React.Fragment>
                                ))}
                                {!isBatchTab && sort.rows("undated", rows).map((r) => (
                                    <tr key={key(r)}>
                                        {canEdit && <td className={td}><input type="checkbox" aria-label={`Pilih ${r.title}`} checked={picked.includes(r.product_id)} onChange={() => setPicked((p) => (p.includes(r.product_id) ? p.filter((x) => x !== r.product_id) : [...p, r.product_id]))} /></td>}
                                        <td className="px-3 py-1.5 text-sm font-medium">{r.title}<span className="block text-xs font-normal text-slate-500">{r.barcode}</span></td>
                                        <td className={td}>{r.warehouse}</td>
                                        <td className={`${td} text-right`}>{num(r.stock)}</td>
                                        <td className={`${td} text-right`}>{tab === "undated" ? num(r.undated) : "-"}</td>
                                        <td className={`${td} text-right`}>{canEdit && tab === "undated" && <button type="button" className="font-medium text-primary-600 hover:underline" onClick={() => pick(key(r))}>Isi tanggal</button>}</td>
                                    </tr>
                                ))}
                                {!rows.length && <tr><td colSpan={6} className="p-6 text-center text-sm text-slate-500">Tidak ada barang di daftar ini.</td></tr>}
                            </tbody>
                        </table>
                    </div>
                </Panel>
                {canEdit && (
                    <Panel title="Isi tanggal kedaluwarsa" className="self-start !overflow-visible">
                        <form className="space-y-3 p-3" onSubmit={submit}>
                            <Field label="Barang" error={form.errors.product_id || form.errors.warehouse_id}>
                                <SearchSelect options={options} value={form.data.pick} onChange={pick} placeholder="Cari barang…" required clearable />
                            </Field>
                            <Field label="Tanggal kedaluwarsa" error={form.errors.expired_at}>
                                <input type="date" className={inputClass} value={form.data.expired_at} onChange={(e) => form.setData("expired_at", e.target.value)} required />
                            </Field>
                            <Field label="Jumlah" error={form.errors.qty} hint="Kalau tanggalnya berbeda-beda, isi satu per satu.">
                                <NumberInput value={form.data.qty} onChange={(v) => form.setData("qty", v)} required />
                            </Field>
                            <Field label="Nomor batch (boleh kosong)" error={form.errors.batch_number}>
                                <input className={inputClass} value={form.data.batch_number} onChange={(e) => form.setData("batch_number", e.target.value)} />
                            </Field>
                            <button type="submit" className={btn.primary} disabled={form.processing}>Simpan tanggal</button>
                            <p className="text-xs text-slate-500">Barang baru bisa langsung diberi tanggal saat Penerimaan barang.</p>
                        </form>
                    </Panel>
                )}
            </div>
        </>
    );
}

Index.layout = (page) => <DashboardLayout children={page} />;
