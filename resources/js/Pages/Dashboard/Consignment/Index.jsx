import React, { useMemo, useState } from "react";
import { Head, Link, useForm } from "@inertiajs/react";
import DashboardLayout from "@/Layouts/DashboardLayout";
import { SortLink, useRowSort } from "@/Components/Dashboard/Sort";
import { IconBuildingWarehouse, IconUserPlus } from "@tabler/icons-react";
import { useAuthorization } from "@/Utils/authorization";
import { Badge, Field, PageHeader, Panel, Stat, btn, inputClass, rupiah, th, td, useFlashToasts } from "@/Components/Cooperative/ui";
import { SearchSelect, employeeOptions } from "@/Components/Cooperative/inputs";
import { FlowBar, FlowStrip, KindQty, fmtQty } from "@/Components/Consignment/Flow";
import PosDialog from "@/Components/POS/PosDialog";

/** Daftar penitip: ke mana stoknya (terjual / ditarik / sisa), penjualan, dan hutang ke penitip. */
export default function Index({ consignors, employees, numberCode }) {
    const sort = useRowSort();
    useFlashToasts();
    const { can } = useAuthorization();
    const [adding, setAdding] = useState(false);
    const people = useMemo(() => employeeOptions(employees), [employees]);
    const form = useForm({ name: "", customer_id: "", phone: "", bank_name: "", bank_account: "", account_holder: "", notes: "", is_active: true });
    const pickEmployee = (id) => {
        const e = employees.find((x) => x.id === id);
        form.setData((d) => ({ ...d, customer_id: id || "", name: d.name || e?.name || "", account_holder: d.account_holder || e?.name || "" }));
    };
    const sum = (k) => consignors.reduce((s, c) => s + (c.summary?.[k] || 0), 0);
    const flow = { in: sum("in"), sold: sum("sold"), out: sum("out"), adjust: sum("adjust"), stock: sum("stock") };
    const head = (by, label, right = true) => <th className={`${th} ${right ? "text-right" : ""}`}><SortLink by={by} on={sort} table="list">{label}</SortLink></th>;

    return (
        <>
            <Head title="Konsinyasi" />
            <PageHeader
                icon={IconBuildingWarehouse}
                title="Konsinyasi (barang titipan)"
                subtitle="Barang milik penitip. Yang terjual dibayar ke penitip sebesar harga titip, yang ditarik kembali ke penitip tanpa dibayar."
                actions={can("products-edit") && <button type="button" className={btn.primary} onClick={() => setAdding(true)}><IconUserPlus size={18} /> Tambah penitip</button>}
            />
            <FlowStrip flow={flow} stockValue={rupiah(sum("stock_value"))} />
            <div className="mb-4 grid gap-2 sm:grid-cols-3">
                <Stat label="Penjualan titipan" value={rupiah(sum("sales"))} />
                <Stat label="Komisi koperasi" value={rupiah(sum("sales") - sum("owed"))} />
                <Stat label="Hutang ke penitip" value={rupiah(sum("balance"))} helper={`Belum dibuat instruksi ${rupiah(sum("unbilled"))}`} />
            </div>
            <Panel title={`Penitip (${consignors.filter((c) => c.is_active).length} aktif)`}>
                <div className="overflow-x-auto">
                    <table className="w-full">
                        <thead className="bg-slate-50 dark:bg-slate-800/50">
                            <tr>
                                {head("name", "Penitip", false)}{head("summary.items", "Jenis barang")}{head("summary.in", "Titip masuk")}{head("summary.sold", "Terjual")}{head("summary.out", "Ditarik")}
                                {flow.adjust !== 0 && head("summary.adjust", "Penyesuaian")}{head("summary.stock", "Sisa stok")}{head("summary.sales", "Penjualan")}{head("summary.balance", "Hutang")}
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-slate-100 dark:divide-slate-800">
                            {sort.rows("list", consignors).map((c) => (
                                <tr key={c.id} className="hover:bg-slate-50 dark:hover:bg-slate-800/40">
                                    <td className="min-w-[12rem] px-3 py-2 text-sm">
                                        <Link className="font-semibold text-primary-600 hover:underline dark:text-primary-400" href={route("consignments.show", c.id)}>{c.name}</Link>
                                        {!c.is_active && <span className="ml-2"><Badge>berhenti</Badge></span>}
                                        {c.customer && <span className="block text-xs text-slate-500">Pegawai{c.customer.nip ? ` · ${c.customer.nip}` : ""}</span>}
                                        <FlowBar flow={c.summary} className="mt-1.5 max-w-[14rem]" />
                                    </td>
                                    <td className={`${td} text-right`}>{fmtQty(c.summary?.items)}</td>
                                    <td className={`${td} text-right`}><KindQty kind="in" qty={c.summary?.in} /></td>
                                    <td className={`${td} text-right`}><KindQty kind="sold" qty={c.summary?.sold} /></td>
                                    <td className={`${td} text-right`}><KindQty kind="out" qty={c.summary?.out} /></td>
                                    {flow.adjust !== 0 && <td className={`${td} text-right`}><KindQty kind="adjust" qty={c.summary?.adjust} /></td>}
                                    <td className={`${td} text-right font-bold`}>{fmtQty(c.summary?.stock)}</td>
                                    <td className={`${td} text-right tabular-nums`}>{rupiah(c.summary?.sales)}</td>
                                    <td className={`${td} text-right tabular-nums ${c.summary?.balance ? "font-semibold" : ""}`}>{rupiah(c.summary?.balance)}</td>
                                </tr>
                            ))}
                            {!consignors.length && <tr><td colSpan={9} className="p-6 text-center text-sm text-slate-500">Belum ada penitip. Klik Tambah penitip.</td></tr>}
                        </tbody>
                    </table>
                </div>
                <p className="px-3 py-2 text-xs text-slate-500 dark:text-slate-400">Garis di bawah nama: biru = terjual, kuning = ditarik, abu-abu = sisa stok.</p>
            </Panel>

            {adding && (
                <PosDialog title="Tambah penitip" keepOpen onClose={() => setAdding(false)}>
                    <form className="space-y-3" onSubmit={(e) => { e.preventDefault(); form.post(route("consignments.store")); }}>
                        <Field label="Pegawai (bila penitip pegawai)">
                            <SearchSelect options={people} value={form.data.customer_id} onChange={pickEmployee} placeholder="Cari pegawai…" clearable />
                        </Field>
                        <Field label="Nama penitip" error={form.errors.name}>
                            <input className={inputClass} value={form.data.name} onChange={(e) => form.setData("name", e.target.value)} required />
                        </Field>
                        <Field label="Telepon"><input className={inputClass} value={form.data.phone} onChange={(e) => form.setData("phone", e.target.value)} /></Field>
                        <div className="grid grid-cols-2 gap-2">
                            <Field label="Bank"><input className={inputClass} value={form.data.bank_name} onChange={(e) => form.setData("bank_name", e.target.value)} /></Field>
                            <Field label="No. rekening"><input className={inputClass} value={form.data.bank_account} onChange={(e) => form.setData("bank_account", e.target.value)} /></Field>
                        </div>
                        <Field label="Nama pemilik rekening"><input className={inputClass} value={form.data.account_holder} onChange={(e) => form.setData("account_holder", e.target.value)} /></Field>
                        <button type="submit" className={btn.primary} disabled={form.processing}>Simpan penitip</button>
                        <p className="text-xs text-slate-500">Nomor Instruksi Pembayaran: urut per tahun, mis. 30/{numberCode}/XI/26.</p>
                    </form>
                </PosDialog>
            )}
        </>
    );
}

Index.layout = (page) => <DashboardLayout children={page} />;
