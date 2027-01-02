import React, { useState } from "react";
import { Head, Link, router, useForm } from "@inertiajs/react";
import { useAuthorization } from "@/Utils/authorization";
import DashboardLayout from "@/Layouts/DashboardLayout";
import { IconToolsKitchen2, IconPrinter, IconTrash, IconPlus } from "@tabler/icons-react";
import { Badge, Field, MONTHS, PageHeader, Panel, Stat, btn, inputBase, inputClass, th, td, useFlashToasts } from "@/Components/Cooperative/ui";
import { MoneyInput } from "@/Components/Cooperative/inputs";
import SignerSelect from "@/Components/Cooperative/SignerSelect";
import { idr, fmtDate } from "@/Components/Accounting/shared";

const pct = (a, b) => (b ? ((100 * a) / b).toLocaleString("id-ID", { maximumFractionDigits: 2 }) + "%" : "-");

/**
 * Rekap kantin: penjualan (uang muka), bagi hasil koperasi, bagian penjaga, transfer ke penjaga, sisa hutang,
 * dan porsi aktual per bulan. Persen bagi hasil bisa diubah di sini.
 */
export default function Kantin({ year, opening, months, payments, month, daily = [], kantinShare, kantinWarehouses, autoFrom, invoices = [], nextInvoiceNumber, lastInvoice, today, signers = [] }) {
    useFlashToasts();
    const { can } = useAuthorization();
    const [share, setShare] = useState(kantinShare);
    const tot = months.reduce((s, m) => ({ sales: s.sales + m.sales, share: s.share + m.share, keeper: s.keeper + m.keeper, paid: s.paid + m.paid }), { sales: 0, share: 0, keeper: 0, paid: 0 });
    const last = months.length ? months[months.length - 1].balance : opening;
    const goYear = (y) => router.get(route("accounting.kantin"), { year: y }, { preserveScroll: true });
    const saveShare = () => router.put(route("accounting.settings"), { kantin_share_percent: share }, { preserveScroll: true });

    return (
        <>
            <Head title="Rekap Kantin" />
            <PageHeader
                icon={IconToolsKitchen2}
                title={`Rekap Kantin ${year}`}
                subtitle="Penjualan kantin dicatat sebagai uang muka, lalu dibagi: bagi hasil koperasi dan bagian penjaga kantin (hutang). Bagian penjaga ditransfer berkala."
                actions={<button type="button" className={btn.secondary} onClick={() => window.print()}><IconPrinter size={16} /> Cetak</button>}
            />
            <div className="mb-3 flex flex-wrap items-center gap-2 print:hidden">
                <button type="button" className={btn.secondary} onClick={() => goYear(year - 1)}>‹ {year - 1}</button>
                <button type="button" className={btn.secondary} onClick={() => goYear(year + 1)}>{year + 1} ›</button>
                {can("accounting-create") && <><Link className={btn.primary} href={route("accounting.record", { division: "toko", event: "TK-15" })}>Catat penjualan kantin (rekap)</Link>
                <Link className={btn.primary} href={route("accounting.record", { division: "toko", event: "TK-16" })}>Catat transfer ke penjaga</Link></>}
            </div>

            <DailyHistory month={month} rows={daily} today={today} />

            <div className="mb-4 grid gap-3 sm:grid-cols-2 xl:grid-cols-6">
                <Stat label="Penjualan kantin" value={idr(tot.sales)} />
                <Stat label="Bagi hasil koperasi" value={idr(tot.share)} helper={`Porsi aktual ${pct(tot.share, tot.sales)}`} />
                <Stat label="Bagian penjaga" value={idr(tot.keeper)} />
                <Stat label="Sudah ditransfer" value={idr(tot.paid)} />
                <Stat label="Sisa hutang ke penjaga" value={idr(last)} helper={opening ? `Saldo awal tahun ${idr(opening)}` : undefined} />
                <Panel title="Persen bagi hasil" className="print:hidden">
                    <div className="flex items-center gap-2 p-3">
                        <input type="number" min="0" max="100" step="0.01" className={`${inputBase} w-24`} value={share} onChange={(e) => setShare(e.target.value)} disabled={!can("accounting-manage")} aria-label="Persen bagi hasil koperasi" />
                        <span className="text-sm">%</span>
                        {can("accounting-manage") && <button type="button" className={btn.secondary} onClick={saveShare} disabled={String(share) === String(kantinShare)}>Simpan</button>}
                    </div>
                    <p className="px-3 pb-3 text-xs text-slate-500">Berlaku untuk jurnal kantin berikutnya. Jurnal lama tidak berubah.</p>
                </Panel>
            </div>

            <Panel className="mb-4 light-surface print:border-0" title="Per bulan">
                <div className="overflow-x-auto">
                    <table className="w-full">
                        <thead className="bg-slate-50 dark:bg-slate-800/50">
                            <tr>
                                <th className={th}>Bulan</th>
                                <th className={`${th} text-right`}>Penjualan</th>
                                <th className={`${th} text-right`}>Bagi hasil</th>
                                <th className={`${th} text-right`}>Porsi aktual</th>
                                <th className={`${th} text-right`}>Bagian penjaga</th>
                                <th className={`${th} text-right`}>Ditransfer</th>
                                <th className={`${th} text-right`}>Sisa hutang</th>
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-slate-100 dark:divide-slate-800">
                            {months.map((m) => {
                                const empty = !m.sales && !m.share && !m.keeper && !m.paid;
                                return (
                                    <tr key={m.month} className={empty ? "text-slate-400" : ""}>
                                        <td className={td}>{MONTHS[m.month - 1]} {year}</td>
                                        <td className={`${td} text-right font-mono`}>{idr(m.sales)}</td>
                                        <td className={`${td} text-right font-mono`}>{idr(m.share)}</td>
                                        <td className={`${td} text-right font-mono`}>{pct(m.share, m.sales)}</td>
                                        <td className={`${td} text-right font-mono`}>{idr(m.keeper)}</td>
                                        <td className={`${td} text-right font-mono`}>{idr(m.paid)}</td>
                                        <td className={`${td} text-right font-mono`}>{idr(m.balance)}</td>
                                    </tr>
                                );
                            })}
                            <tr className="font-semibold">
                                <td className={td}>Jumlah</td>
                                <td className={`${td} text-right font-mono`}>{idr(tot.sales)}</td>
                                <td className={`${td} text-right font-mono`}>{idr(tot.share)}</td>
                                <td className={`${td} text-right font-mono`}>{pct(tot.share, tot.sales)}</td>
                                <td className={`${td} text-right font-mono`}>{idr(tot.keeper)}</td>
                                <td className={`${td} text-right font-mono`}>{idr(tot.paid)}</td>
                                <td className={`${td} text-right font-mono`}>{idr(last)}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <p className="px-3 py-2 text-xs text-slate-500">
                    Porsi aktual = bagi hasil ÷ penjualan. Sumber: jurnal kantin (TK-15) dan transfer ke penjaga (TK-16).
                </p>
            </Panel>

            <KantinInvoices invoices={invoices} nextNumber={nextInvoiceNumber} last={lastInvoice} today={today} signers={signers} share={kantinShare} autoFrom={autoFrom} />

            <div className="grid gap-4 lg:grid-cols-2">
                <Panel title="Transfer ke penjaga kantin">
                    {payments.length ? (
                        <table className="w-full">
                            <tbody className="divide-y divide-slate-100 dark:divide-slate-800">
                                {payments.map((p) => (
                                    <tr key={p.id}>
                                        <td className={td}>{fmtDate(p.date)}</td>
                                        <td className={`${td} font-mono text-xs`}>{p.number}</td>
                                        <td className="px-3 py-1.5 text-sm text-slate-600 dark:text-slate-300">{p.description}</td>
                                        <td className={`${td} text-right font-mono`}>{idr(p.amount)}</td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    ) : (
                        <p className="p-3 text-sm text-slate-500">Belum ada transfer di tahun ini.</p>
                    )}
                </Panel>
                <Panel title="Cara kerja" className="print:hidden">
                    <ul className="list-disc space-y-1 p-3 pl-7 text-sm text-slate-600 dark:text-slate-300">
                        <li>
                            Outlet kantin:{" "}
                            {kantinWarehouses.length ? kantinWarehouses.map((n) => <Badge key={n} color="green">{n}</Badge>) : <Badge color="amber">belum dipilih</Badge>}{" "}
                            {can("accounting-manage") && <Link className="text-primary-600 hover:underline" href={route("accounting.accounts")}>ubah</Link>}
                        </li>
                        <li>Mulai {fmtDate(autoFrom)}, penjualan kasir di outlet kantin dijurnal otomatis tiap hari (uang muka, lalu bagi hasil {Number(kantinShare).toLocaleString("id-ID")}% dan hutang penjaga).</li>
                        <li>Barang bertanda "Barang kantin" (diatur di halaman produk) yang dijual di kasir toko ikut dibagi hasil dengan cara yang sama.</li>
                        <li>Sebelum tanggal itu, atau bila kantin mencatat di Excel, isi rekap mingguan lewat tombol "Catat penjualan kantin (rekap)".</li>
                        <li>Saat bagian penjaga ditransfer (dari BSI atau kas), catat dengan tombol "Catat transfer ke penjaga" supaya sisa hutang berkurang.</li>
                    </ul>
                </Panel>
            </div>
        </>
    );
}

const addDays = (iso, n) => {
    const d = new Date(iso + "T00:00:00");
    d.setDate(d.getDate() + n);
    return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, "0")}-${String(d.getDate()).padStart(2, "0")}`;
};

/** Tanggal & sumber uang pembayaran invoice; tunai tercatat sebagai kas keluar laci. */
function PayForm({ invoice, today, onDone }) {
    const form = useForm({ paid_at: today, cash_account: "11102" });
    return (
        <form className="flex flex-wrap items-end gap-2" onSubmit={(e) => { e.preventDefault(); form.post(route("accounting.kantin.invoices.pay", invoice.id), { preserveScroll: true, onSuccess: onDone }); }}>
            <p className="w-full text-sm">Bayar <b>{invoice.number}</b>: <b>{idr(invoice.total)}</b></p>
            <Field label="Tanggal bayar" error={form.errors.paid_at}><input type="date" className={inputClass} value={form.data.paid_at} onChange={(e) => form.setData("paid_at", e.target.value)} /></Field>
            <Field label="Dibayar dari" error={form.errors.cash_account || form.errors.invoice}>
                <select className={inputClass} value={form.data.cash_account} onChange={(e) => form.setData("cash_account", e.target.value)}>
                    <option value="11102">Rekening BSI (transfer)</option>
                    <option value="11104">Kas toko (tunai dari laci)</option>
                </select>
            </Field>
            <button type="submit" className={btn.primary} disabled={form.processing}>Simpan pembayaran</button>
            <button type="button" className={btn.secondary} onClick={onDone}>Batal</button>
        </form>
    );
}

/** Histori kantin per hari dari kasir, dengan tombol invoice dan bayar di tiap tanggal. */
function DailyHistory({ month, rows, today }) {
    const { canAny } = useAuthorization();
    const canMake = canAny(["accounting-create", "kantin-manage"]);
    const canPay = canAny(["accounting-create", "kantin-pay"]);
    const [paying, setPaying] = useState(null);
    const form = useForm({});
    const sum = (k) => rows.reduce((s, r) => s + r[k], 0);
    const go = (m) => m && router.get(route("accounting.kantin"), { year: m.slice(0, 4), month: m }, { preserveScroll: true });
    const make = (date) => { form.transform(() => ({ date })); form.post(route("accounting.kantin.invoices.day"), { preserveScroll: true }); };
    const num = `${td} text-right font-mono`;
    return (
        <Panel className="mb-4" title="Histori per hari" actions={<input type="month" aria-label="Bulan" className={inputBase} value={month} onChange={(e) => go(e.target.value)} />}>
            {(form.errors.date || form.errors.period_from) && <p className="px-3 pt-2 text-sm text-danger-600">{form.errors.date || form.errors.period_from}</p>}
            <div className="overflow-x-auto">
                <table className="w-full">
                    <thead className="bg-slate-50 dark:bg-slate-800/50">
                        <tr>
                            <th className={th}>Tanggal</th>
                            <th className={th}>Invoice</th>
                            {["Tunai", "QRIS & lainnya", "Potong gaji", "Retur", "Jumlah", "Komisi koperasi", "Hutang ke ibu kantin"].map((h) => <th key={h} className={`${th} text-right`}>{h}</th>)}
                        </tr>
                    </thead>
                    <tbody className="divide-y divide-slate-100 dark:divide-slate-800">
                        {rows.map((r) => (
                            <React.Fragment key={r.date}>
                                <tr>
                                    <td className={td}>{fmtDate(r.date)}</td>
                                    <td className={td}>
                                        {r.invoice ? (
                                            <span className="flex items-center gap-2">
                                                <a className="inline-flex items-center gap-1 font-mono text-xs font-medium text-primary-600" href={route("accounting.kantin.invoices.print", r.invoice.id)} target="_blank" rel="noreferrer"><IconPrinter size={14} /> {r.invoice.number}</a>
                                                {r.invoice.status === "paid" ? <Badge color="green">dibayar</Badge> : <Badge color="amber">belum dibayar</Badge>}
                                                {r.invoice.status !== "paid" && canPay && r.invoice.one_day && <button type="button" className={btn.secondary} onClick={() => setPaying(r.invoice.id)}>Bayar</button>}
                                                {r.invoice.one_day && r.invoice.sales !== r.sales && <span className="text-xs text-danger-600">Penjualan berubah {idr(r.sales - r.invoice.sales)} sesudah invoice dibuat{r.invoice.status !== "paid" ? "; hapus lalu buat lagi" : ""}</span>}
                                            </span>
                                        ) : !r.auto ? <span className="text-xs text-slate-500">sebelum pencatatan otomatis</span>
                                            : canMake && r.keeper > 0 ? <button type="button" className={btn.primary} disabled={form.processing} onClick={() => make(r.date)}>Buat invoice</button>
                                                : <span className="text-xs text-slate-500">belum ada</span>}
                                    </td>
                                    {["cash", "other", "payroll", "returns", "sales", "commission"].map((k) => <td key={k} className={num}>{idr(r[k])}</td>)}
                                    <td className={`${num} font-semibold`}>{idr(r.keeper)}</td>
                                </tr>
                                {paying && r.invoice?.id === paying && r.invoice.status !== "paid" && <tr><td colSpan={9} className="bg-slate-50 p-3 dark:bg-slate-800/50"><PayForm invoice={r.invoice} today={today} onDone={() => setPaying(null)} /></td></tr>}
                            </React.Fragment>
                        ))}
                        {rows.length ? (
                            <tr className="font-semibold">
                                <td className={td}>Jumlah</td>
                                <td className={td} />
                                {["cash", "other", "payroll", "returns", "sales", "commission", "keeper"].map((k) => <td key={k} className={num}>{idr(sum(k))}</td>)}
                            </tr>
                        ) : <tr><td colSpan={9} className="p-4 text-center text-sm text-slate-500">Belum ada penjualan kantin di bulan ini.</td></tr>}
                    </tbody>
                </table>
            </div>
            <p className="px-3 py-2 text-xs text-slate-500">Uang penjualan kantin adalah titipan milik ibu kantin. Pendapatan koperasi hanya komisinya.</p>
        </Panel>
    );
}

/** Invoice kantin per periode: penjualan − fee koperasi − potongan = dibayar ke penjaga (nomor NN/BC-KKJ/BULAN/YYYY). */
function KantinInvoices({ invoices, nextNumber, last, today, signers, share, autoFrom }) {
    const { canAny } = useAuthorization();
    const canMake = canAny(["accounting-create", "kantin-manage"]);
    const canPay = canAny(["accounting-create", "kantin-pay"]);
    const from = last?.period_to ? addDays(String(last.period_to).slice(0, 10), 1) : today;
    const form = useForm({
        number: nextNumber, date: today, period_from: from, period_to: addDays(from, 4), sales: 0, fee_percent: share, deductions: [],
        payee_name: last?.payee_name || "", payee_bank: last?.payee_bank || "", payee_account: last?.payee_account || "", signer: last?.signer || "",
    });
    const [payId, setPayId] = useState(null);
    const paying = invoices.find((v) => v.id === payId && v.status !== "paid");
    const d = form.data;
    const fee = Math.round((Number(d.sales) * Number(d.fee_percent || 0)) / 100);
    const total = Number(d.sales) - fee - d.deductions.reduce((s, x) => s + Number(x.amount || 0), 0);
    const setDed = (i, k, v) => form.setData("deductions", d.deductions.map((x, j) => (j === i ? { ...x, [k]: v } : x)));
    const setDate = async (date) => {
        form.setData("date", date);
        try {
            const r = await fetch(route("consignments.next-number", { date, type: "kantin" }), { headers: { Accept: "application/json" } });
            const j = await r.json();
            form.setData((x) => ({ ...x, date, number: j.number }));
        } catch { /* nomor tetap */ }
    };

    const fillSales = async () => {
        try {
            const r = await fetch(route("accounting.kantin.sales", { from: d.period_from, to: d.period_to }), { headers: { Accept: "application/json" } });
            if (!r.ok) throw new Error();
            const j = await r.json();
            form.setData("sales", j.sales);
        } catch {
            form.setError("sales", "Gagal mengambil penjualan. Periksa tanggalnya.");
        }
    };

    return (
        <Panel className="mb-4 print:hidden" title="Invoice kantin (beberapa hari sekaligus atau dengan potongan)">
            {canMake && <form className="grid gap-3 p-3 md:grid-cols-4" onSubmit={(e) => { e.preventDefault(); form.post(route("accounting.kantin.invoices.store"), { preserveScroll: true }); }}>
                <Field label="Tanggal invoice"><input type="date" className={inputClass} value={d.date} onChange={(e) => setDate(e.target.value)} /></Field>
                <Field label="Nomor" error={form.errors.number} hint="Urut per tahun; boleh diubah"><input className={inputClass} value={d.number} onChange={(e) => form.setData("number", e.target.value)} /></Field>
                <Field label="Penjualan dari" error={form.errors.period_from}><input type="date" className={inputClass} value={d.period_from} onChange={(e) => form.setData("period_from", e.target.value)} /></Field>
                <Field label="s.d." error={form.errors.period_to}><input type="date" className={inputClass} value={d.period_to} onChange={(e) => form.setData("period_to", e.target.value)} /></Field>
                <Field label="Penjualan kantin (kotor)" error={form.errors.sales}><MoneyInput value={d.sales} onChange={(v) => form.setData("sales", v)} /><button type="button" className="mt-1 text-xs font-medium text-primary-600 hover:underline" onClick={fillSales}>Ambil dari kasir</button></Field>
                <Field label="Fee koperasi (%)"><input type="number" step="0.01" min="0" max="100" className={inputClass} value={d.fee_percent} onChange={(e) => form.setData("fee_percent", e.target.value)} /></Field>
                <Field label="Fee"><div className={`${inputClass} bg-slate-50 text-right dark:bg-slate-900`}>{idr(fee)}</div></Field>
                <Field label="Dibayar ke penjaga"><div className={`${inputClass} bg-slate-50 text-right font-semibold dark:bg-slate-900`}>{idr(total)}</div></Field>
                <div className="space-y-2 md:col-span-4">
                    {d.deductions.map((x, i) => (
                        <div key={i} className="grid items-end gap-2 md:grid-cols-[1fr_12rem_auto]">
                            <Field label={`Potongan ${i + 1}`}><input className={inputClass} value={x.label} onChange={(e) => setDed(i, "label", e.target.value)} placeholder="mis. Potongan hutang kantin 2025" /></Field>
                            <Field label="Jumlah"><MoneyInput value={x.amount} onChange={(v) => setDed(i, "amount", v)} /></Field>
                            <button type="button" className={btn.secondary} onClick={() => form.setData("deductions", d.deductions.filter((_, j) => j !== i))}><IconTrash size={16} /></button>
                        </div>
                    ))}
                    {form.errors.deductions && <p className="text-xs text-danger-600">{form.errors.deductions}</p>}
                    <button type="button" className={btn.secondary} onClick={() => form.setData("deductions", [...d.deductions, { label: "", amount: 0, account: "11205" }])}><IconPlus size={16} /> Tambah potongan</button>
                    <p className="text-xs text-slate-500">Potongan mengurangi piutang ke ibu/penjaga kantin (akun 11205) saat invoice dibayar.</p>
                </div>
                <Field label="Rekening tujuan: nama"><input className={inputClass} value={d.payee_name} onChange={(e) => form.setData("payee_name", e.target.value)} /></Field>
                <Field label="Bank"><input className={inputClass} value={d.payee_bank} onChange={(e) => form.setData("payee_bank", e.target.value)} /></Field>
                <Field label="No. rekening"><input className={inputClass} value={d.payee_account} onChange={(e) => form.setData("payee_account", e.target.value)} /></Field>
                <Field label="Penanda tangan"><SignerSelect signers={signers} className={inputClass} value={d.signer} onChange={(v) => form.setData("signer", v)} /></Field>
                <div className="md:col-span-4"><button type="submit" className={btn.primary} disabled={form.processing}>Buat invoice</button></div>
            </form>}
            <div className="overflow-x-auto border-t border-slate-100 dark:border-slate-800">
                <table className="w-full">
                    <tbody className="divide-y divide-slate-100 dark:divide-slate-800">
                        {invoices.map((v) => (
                            <tr key={v.id}>
                                <td className={`${td} font-mono text-xs`}>{v.number}</td>
                                <td className={td}>{fmtDate(String(v.date).slice(0, 10))}<span className="block text-xs text-slate-500">{fmtDate(String(v.period_from).slice(0, 10))} s.d. {fmtDate(String(v.period_to).slice(0, 10))}</span></td>
                                <td className={`${td} text-right font-mono`}>{idr(v.sales)}</td>
                                <td className={`${td} text-right font-mono`}>{idr(v.total)}</td>
                                <td className={td}>{v.status === "paid" ? <Badge color="green">dibayar</Badge> : <Badge color="amber">belum dibayar</Badge>}</td>
                                <td className={`${td} text-right`}>
                                    <a className="mr-3 inline-flex items-center gap-1 text-xs font-medium text-primary-600" href={route("accounting.kantin.invoices.print", v.id)} target="_blank" rel="noreferrer"><IconPrinter size={14} /> Cetak</a>
                                    {v.status !== "paid" && canMake && (
                                        <>
                                            {canPay && <button type="button" className="mr-3 text-xs font-medium text-success-700" onClick={() => setPayId(v.id)}>Tandai dibayar</button>}
                                            <button type="button" className="text-xs text-danger-600" onClick={() => confirm(`Hapus ${v.number}?`) && router.delete(route("accounting.kantin.invoices.destroy", v.id), { preserveScroll: true })}><IconTrash size={14} /></button>
                                        </>
                                    )}
                                </td>
                            </tr>
                        ))}
                        {!invoices.length && <tr><td className="p-4 text-center text-sm text-slate-500">Belum ada invoice kantin di tahun ini.</td></tr>}
                    </tbody>
                </table>
            </div>
            {paying && (
                <div className="border-t border-slate-100 p-3 dark:border-slate-800">
                    <PayForm key={paying.id} invoice={paying} today={today} onDone={() => setPayId(null)} />
                    <p className="mt-2 text-xs text-slate-500">Mulai {fmtDate(autoFrom)} pembayaran invoice otomatis menjadi jurnal (hutang penjaga lunas, potongan, kas keluar). Sebelumnya catat lewat "Catat transfer ke penjaga".</p>
                </div>
            )}
        </Panel>
    );
}


Kantin.layout = (page) => <DashboardLayout children={page} />;
