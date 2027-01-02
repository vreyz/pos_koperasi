import React, { useMemo, useState } from "react";
import { Head, Link, router, useForm } from "@inertiajs/react";
import { useAuthorization } from "@/Utils/authorization";
import DashboardLayout from "@/Layouts/DashboardLayout";
import { SortLink, useRowSort } from "@/Components/Dashboard/Sort";
import { IconArrowBackUp, IconArrowDownLeft, IconBuildingWarehouse, IconPencil, IconPlus, IconPrinter, IconTrash, IconUser } from "@tabler/icons-react";
import { Badge, Field, PageHeader, Panel, Stat, btn, inputBase, inputClass, rupiah, th, td, useFlashToasts } from "@/Components/Cooperative/ui";
import SignerSelect from "@/Components/Cooperative/SignerSelect";
import { fmtDate } from "@/Components/Accounting/shared";
import { FlowBar, FlowStrip, KindQty, fmtQty } from "@/Components/Consignment/Flow";
import { AddProductDialog, ConsignorDialog, MoveDialog, PriceDialog } from "@/Components/Consignment/Dialogs";
import StockHistory from "@/Components/Consignment/StockHistory";

const TABS = [["barang", "Barang titipan"], ["riwayat", "Riwayat stok"], ["bayar", "Penjualan & pembayaran"]];
const SHOW = {
    all: ["Semua barang", () => true],
    stock: ["Masih ada stok", (p) => p.stock > 0],
    minus: ["Stok minus", (p) => p.stock < 0],
    price: ["Belum ada harga titip", (p) => !p.buy_price],
};

/** Satu penitip: barang titipan, riwayat stok (terjual / ditarik), penjualan dan Instruksi Pembayaran. */
export default function Show({ consignor, summary, products, history, historyTotals, historyFilter, payments, period, sales, nextNumber, today, warehouses, categories, otherProducts, cashAccounts, signers = [] }) {
    const sort = useRowSort();
    useFlashToasts();
    const { can, canAny } = useAuthorization();
    const canEdit = can("products-edit");
    const canMove = canAny(["products-edit", "consignments-move"]);
    const canBill = canAny(["products-edit", "consignments-pay"]);
    const canPay = can("consignments-pay");
    const [tab, setTab] = useState(() => new URLSearchParams(window.location.search).get("tab") || "barang");
    const [dialog, setDialog] = useState(null); // { name, type?, product? }
    const [search, setSearch] = useState("");
    const [show, setShow] = useState("all");
    const close = () => setDialog(null);
    const openHistory = (kind) => {
        setTab("riwayat");
        router.get(route("consignments.show", consignor.id), { tab: "riwayat", kind }, { preserveState: true, preserveScroll: true, replace: true, only: ["history", "historyTotals", "historyFilter"] });
    };
    const visible = useMemo(() => {
        const words = search.toLowerCase().split(/\s+/).filter(Boolean);
        return products.filter((p) => SHOW[show][1](p) && words.every((w) => `${p.title} ${p.barcode}`.toLowerCase().includes(w)));
    }, [products, search, show]);
    const hasAdjust = products.some((p) => p.flow.adjust);

    const ip = useForm({ number: nextNumber, date: today, period_from: period.from, period_to: period.to, signer: "" });
    const [pay, setPay] = useState({ id: null, paid_at: today, cash_account: "11102" });
    const reloadPeriod = (from, to) => router.get(route("consignments.show", consignor.id), { tab: "bayar", from, to }, { preserveScroll: true, preserveState: true, replace: true, only: ["sales", "period"] });
    const setIpDate = async (date) => {
        ip.setData("date", date);
        try {
            const r = await fetch(route("consignments.next-number", { date, type: "consignment" }), { headers: { Accept: "application/json" } });
            const j = await r.json();
            ip.setData((d) => ({ ...d, date, number: j.number }));
        } catch { /* nomor tetap */ }
    };
    const totalPay = sales.reduce((s, r) => s + r.payment, 0);
    const totalSales = sales.reduce((s, r) => s + r.sales, 0);

    return (
        <>
            <Head title={`Konsinyasi - ${consignor.name}`} />
            <PageHeader
                icon={IconBuildingWarehouse}
                title={consignor.name}
                subtitle={<><Link className="text-primary-600 hover:underline dark:text-primary-400" href={route("consignments.index")}>Konsinyasi</Link> · penitip {consignor.is_active ? "aktif" : "berhenti"}</>}
                actions={<>
                    {canMove && <button type="button" className={btn.primary} onClick={() => setDialog({ name: "move", type: "in" })}><IconArrowDownLeft size={18} /> Titip masuk</button>}
                    {canMove && <button type="button" className={btn.secondary} onClick={() => setDialog({ name: "move", type: "out" })}><IconArrowBackUp size={18} /> Ditarik penitip</button>}
                    {canEdit && <button type="button" className={btn.secondary} onClick={() => setDialog({ name: "add" })}><IconPlus size={18} /> Tambah barang</button>}
                    {canEdit && <button type="button" className={btn.secondary} onClick={() => setDialog({ name: "consignor" })}><IconUser size={18} /> Data penitip</button>}
                </>}
            />
            <FlowStrip flow={summary} stockValue={rupiah(summary?.stock_value)} onPick={openHistory} />
            <div className="mb-4 grid grid-cols-2 gap-2 lg:grid-cols-4">
                <Stat label="Total penjualan" value={rupiah(summary?.sales)} />
                <Stat label="Komisi koperasi" value={rupiah((summary?.sales || 0) - (summary?.owed || 0))} />
                <Stat label="Sudah dibayar" value={rupiah(summary?.paid)} />
                <Stat label="Hutang ke penitip" value={rupiah(summary?.balance)} helper={`Belum dibuat instruksi ${rupiah(summary?.unbilled)}`} />
            </div>

            <div role="tablist" className="mb-3 flex flex-wrap gap-1 border-b border-slate-200 dark:border-slate-800">
                {TABS.map(([key, label]) => (
                    <button key={key} type="button" role="tab" aria-selected={tab === key} onClick={() => setTab(key)}
                        className={`whitespace-nowrap border-b-2 px-3 py-2 text-sm font-medium ${tab === key ? "border-primary-500 text-primary-700 dark:text-primary-300" : "border-transparent text-slate-600 hover:text-slate-900 dark:text-slate-400 dark:hover:text-white"}`}>
                        {label}
                    </button>
                ))}
            </div>

            {tab === "barang" && (
                <Panel>
                    <div className="flex flex-wrap items-center gap-2 mb-2 p-3 pb-0">
                        <input type="search" aria-label="Cari barang" className={`${inputBase} w-full sm:w-64`} placeholder="Cari nama atau barcode…" value={search} onChange={(e) => setSearch(e.target.value)} />
                        <select aria-label="Saring barang" className={`${inputBase} pr-8`} value={show} onChange={(e) => setShow(e.target.value)}>
                            {Object.entries(SHOW).map(([key, [label, test]]) => <option key={key} value={key}>{label} ({products.filter(test).length})</option>)}
                        </select>
                    </div>
                    <div className="overflow-x-auto">
                        <table className="w-full">
                            <thead className="bg-slate-50 dark:bg-slate-800/50">
                                <tr>
                                    <th className={th}><SortLink by="title" on={sort} table="products">Barang</SortLink></th>
                                    <th className={`${th} text-right`}><SortLink by="flow.in" on={sort} table="products">Titip masuk</SortLink></th>
                                    <th className={`${th} text-right`}><SortLink by="flow.sold" on={sort} table="products">Terjual</SortLink></th>
                                    <th className={`${th} text-right`}><SortLink by="flow.out" on={sort} table="products">Ditarik</SortLink></th>
                                    {hasAdjust && <th className={`${th} text-right`}><SortLink by="flow.adjust" on={sort} table="products">Penyesuaian</SortLink></th>}
                                    <th className={`${th} text-right`}><SortLink by="stock" on={sort} table="products">Sisa</SortLink></th>
                                    <th className={`${th} text-right`}><SortLink by="buy_price" on={sort} table="products">Harga titip</SortLink></th>
                                    <th className={`${th} text-right`}><SortLink by="sell_price" on={sort} table="products">Harga jual</SortLink></th>
                                    <th className={`${th} text-right`}><SortLink by="komisi" on={sort} table="products">Komisi</SortLink></th>
                                    {canMove && <th className={th}></th>}
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-slate-100 dark:divide-slate-800">
                                {sort.rows("products", visible, { komisi: (p) => p.sell_price - p.buy_price }).map((p) => (
                                    <tr key={p.id} className="hover:bg-slate-50 dark:hover:bg-slate-800/40">
                                        <td className="min-w-[13rem] px-3 py-1.5 text-sm text-slate-800 dark:text-slate-200">
                                            <span className="font-medium">{p.title}</span>
                                            <span className="block text-xs text-slate-500 dark:text-slate-400">{p.barcode}{p.warehouses.length > 1 ? " · " + p.warehouses.map((w) => `${w.name} ${fmtQty(w.stock)}`).join(", ") : ""}</span>
                                            <FlowBar flow={p.flow} className="mt-1 max-w-[12rem]" />
                                        </td>
                                        <td className={`${td} text-right`}><KindQty kind="in" qty={p.flow.in} /></td>
                                        <td className={`${td} text-right`}><KindQty kind="sold" qty={p.flow.sold} /></td>
                                        <td className={`${td} text-right`}><KindQty kind="out" qty={p.flow.out} /></td>
                                        {hasAdjust && <td className={`${td} text-right`}><KindQty kind="adjust" qty={p.flow.adjust} /></td>}
                                        <td className={`${td} text-right font-bold ${p.stock < 0 ? "text-danger-600 dark:text-danger-400" : ""}`}>{fmtQty(p.stock)}</td>
                                        <td className={`${td} text-right tabular-nums`}>{p.buy_price ? rupiah(p.buy_price) : <Badge color="red">belum diisi</Badge>}</td>
                                        <td className={`${td} text-right tabular-nums`}>{rupiah(p.sell_price)}</td>
                                        <td className={`${td} text-right tabular-nums`}>{p.buy_price ? rupiah(p.sell_price - p.buy_price) : "-"}</td>
                                        {canMove && (
                                            <td className={`${td} text-right`}>
                                                <span className="inline-flex gap-1">
                                                    {[["Titip masuk", IconArrowDownLeft, { name: "move", type: "in" }, true], ["Ditarik penitip", IconArrowBackUp, { name: "move", type: "out" }, true], ["Ubah harga", IconPencil, { name: "price" }, canEdit]].filter((a) => a[3]).map(([label, Icon, next]) => (
                                                        <button key={label} type="button" title={label} aria-label={`${label}: ${p.title}`} onClick={() => setDialog({ ...next, product: p })} className="rounded-lg border border-slate-200 p-1.5 text-slate-600 hover:bg-slate-100 dark:border-slate-700 dark:text-slate-300 dark:hover:bg-slate-800"><Icon size={16} /></button>
                                                    ))}
                                                </span>
                                            </td>
                                        )}
                                    </tr>
                                ))}
                                {!visible.length && <tr><td colSpan={10} className="p-6 text-center text-sm text-slate-500">{products.length ? "Tidak ada barang yang cocok." : "Belum ada barang titipan."}</td></tr>}
                            </tbody>
                        </table>
                    </div>
                    <p className="px-3 py-2 text-xs text-slate-500 dark:text-slate-400">Harga titip dibayar ke penitip untuk tiap unit terjual. Garis di bawah nama: biru = terjual, kuning = ditarik, abu-abu = sisa stok.</p>
                </Panel>
            )}

            {tab === "riwayat" && <StockHistory consignor={consignor} history={history} totals={historyTotals} filter={historyFilter} />}

            {tab === "bayar" && (
                <div className="space-y-4">
                    <Panel title="Penjualan & Instruksi Pembayaran">
                        <div className="flex flex-wrap items-end gap-2 mb-2 p-3 pb-0">
                            <label className="text-xs text-slate-500">Periode
                                <input type="date" className={`${inputBase} ml-1`} value={ip.data.period_from} onChange={(e) => { ip.setData("period_from", e.target.value); reloadPeriod(e.target.value, ip.data.period_to); }} />
                            </label>
                            <label className="text-xs text-slate-500">s.d.
                                <input type="date" className={`${inputBase} ml-1`} value={ip.data.period_to} onChange={(e) => { ip.setData("period_to", e.target.value); reloadPeriod(ip.data.period_from, e.target.value); }} />
                            </label>
                        </div>
                        <div className="overflow-x-auto">
                            <table className="w-full">
                                <thead className="bg-slate-50 dark:bg-slate-800/50">
                                    <tr>
                                        <th className={th}><SortLink by="title" on={sort} table="sales">Nama barang</SortLink></th><th className={`${th} text-right`}><SortLink by="qty" on={sort} table="sales">Terjual</SortLink></th><th className={th}><SortLink by="unit" on={sort} table="sales">Satuan</SortLink></th><th className={`${th} text-right`}><SortLink by="stock" on={sort} table="sales">Sisa stok</SortLink></th>
                                        <th className={`${th} text-right`}><SortLink by="consign_price" on={sort} table="sales">Harga titip</SortLink></th><th className={`${th} text-right`}><SortLink by="sell_price" on={sort} table="sales">Harga jual</SortLink></th><th className={`${th} text-right`}><SortLink by="payment" on={sort} table="sales">Pembayaran</SortLink></th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-slate-100 dark:divide-slate-800">
                                    {sort.rows("sales", sales).map((r) => (
                                        <tr key={r.product_id}>
                                            <td className="px-3 py-1.5 text-sm">{r.title}</td>
                                            <td className={`${td} text-right`}>{fmtQty(r.qty)}{r.returned > 0 && <span className="block text-xs text-slate-500 dark:text-slate-400">sudah dikurangi retur {fmtQty(r.returned)}</span>}</td>
                                            <td className={td}>{r.unit}</td>
                                            <td className={`${td} text-right`}>{fmtQty(r.stock)}</td>
                                            <td className={`${td} text-right tabular-nums`}>{rupiah(r.consign_price)}</td>
                                            <td className={`${td} text-right tabular-nums`}>{rupiah(r.sell_price)}</td>
                                            <td className={`${td} text-right tabular-nums`}>{rupiah(r.payment)}</td>
                                        </tr>
                                    ))}
                                    {!sales.length && <tr><td colSpan={7} className="p-4 text-center text-sm text-slate-500">Belum ada barang titipan terjual di periode ini.</td></tr>}
                                    {sales.length > 0 && (
                                        <tr className="font-semibold">
                                            <td className={td} colSpan={6}>Jumlah (penjualan {rupiah(totalSales)}, komisi {rupiah(totalSales - totalPay)})</td>
                                            <td className={`${td} text-right tabular-nums`}>{rupiah(totalPay)}</td>
                                        </tr>
                                    )}
                                </tbody>
                            </table>
                        </div>
                        {canBill && <form className="grid gap-2 border-t border-slate-100 p-3 sm:grid-cols-4 dark:border-slate-800" onSubmit={(e) => { e.preventDefault(); ip.post(route("consignments.payments.store", consignor.id), { preserveScroll: true }); }}>
                            <Field label="Tanggal instruksi"><input type="date" className={inputClass} value={ip.data.date} onChange={(e) => setIpDate(e.target.value)} /></Field>
                            <Field label="Nomor" error={ip.errors.number} hint="Urut per tahun; boleh diubah"><input className={inputClass} value={ip.data.number} onChange={(e) => ip.setData("number", e.target.value)} /></Field>
                            <Field label="Penanda tangan"><SignerSelect signers={signers} className={inputClass} value={ip.data.signer} onChange={(v) => ip.setData("signer", v)} /></Field>
                            <div className="flex items-end"><button type="submit" className={btn.primary} disabled={ip.processing || !sales.length}>Buat instruksi pembayaran</button></div>
                            {ip.errors.period_from && <p className="text-xs text-danger-600 sm:col-span-4">{ip.errors.period_from}</p>}
                        </form>}
                    </Panel>

                    <Panel title="Instruksi pembayaran">
                        <div className="overflow-x-auto"><table className="w-full">
                            <tbody className="divide-y divide-slate-100 dark:divide-slate-800">
                                {payments.map((p) => (
                                    <tr key={p.id}>
                                        <td className={`${td} font-mono text-xs`}>{p.number}</td>
                                        <td className={td}>{fmtDate(p.date)}<span className="block text-xs text-slate-500">{fmtDate(p.period_from)} s.d. {fmtDate(p.period_to)}</span></td>
                                        <td className={`${td} text-right tabular-nums`}>{rupiah(p.total)}</td>
                                        <td className={td}>{p.status === "paid" ? <Badge color="green">dibayar {fmtDate(p.paid_at)}</Badge> : <Badge color="amber">belum dibayar</Badge>}</td>
                                        <td className={`${td} text-right`}>
                                            <a className="mr-3 inline-flex items-center gap-1 text-xs font-medium text-primary-600" href={route("consignments.payments.print", p.id)} target="_blank" rel="noreferrer"><IconPrinter size={14} /> Cetak</a>
                                            {p.status !== "paid" && (
                                                <>
                                                    {canPay && <button type="button" className="mr-3 text-xs font-medium text-success-700" onClick={() => setPay({ ...pay, id: p.id })}>Tandai dibayar</button>}
                                                    {canBill && <button type="button" className="text-xs text-danger-600" onClick={() => confirm(`Hapus ${p.number}?`) && router.delete(route("consignments.payments.destroy", p.id), { preserveScroll: true })}><IconTrash size={14} /></button>}
                                                </>
                                            )}
                                        </td>
                                    </tr>
                                ))}
                                {!payments.length && <tr><td className="p-4 text-center text-sm text-slate-500">Belum ada instruksi pembayaran.</td></tr>}
                            </tbody>
                        </table></div>
                        {pay.id && (
                            <div className="flex flex-wrap items-end gap-2 border-t border-slate-100 p-3 dark:border-slate-800">
                                <Field label="Tanggal bayar"><input type="date" className={inputClass} value={pay.paid_at} onChange={(e) => setPay({ ...pay, paid_at: e.target.value })} /></Field>
                                <Field label="Dibayar dari">
                                    <select className={inputClass} value={pay.cash_account} onChange={(e) => setPay({ ...pay, cash_account: e.target.value })}>
                                        {Object.entries(cashAccounts).map(([k, v]) => <option key={k} value={k}>{v}</option>)}
                                    </select>
                                </Field>
                                <button type="button" className={btn.primary} onClick={() => router.post(route("consignments.payments.pay", pay.id), { paid_at: pay.paid_at, cash_account: pay.cash_account }, { preserveScroll: true, onSuccess: () => setPay({ ...pay, id: null }) })}>Simpan pembayaran</button>
                                <button type="button" className={btn.secondary} onClick={() => setPay({ ...pay, id: null })}>Batal</button>
                            </div>
                        )}
                    </Panel>
                </div>
            )}

            {dialog?.name === "move" && <MoveDialog consignor={consignor} type={dialog.type} product={dialog.product} products={products} warehouses={warehouses} today={today} onClose={close} />}
            {dialog?.name === "price" && <PriceDialog consignor={consignor} product={dialog.product} onClose={close} />}
            {dialog?.name === "add" && <AddProductDialog consignor={consignor} categories={categories} warehouses={warehouses} otherProducts={otherProducts} today={today} onClose={close} />}
            {dialog?.name === "consignor" && <ConsignorDialog consignor={consignor} onClose={close} />}
        </>
    );
}

Show.layout = (page) => <DashboardLayout children={page} />;
