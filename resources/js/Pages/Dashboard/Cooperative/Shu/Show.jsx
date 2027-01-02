import React, { useMemo, useState } from "react";
import { Head, Link, router, useForm, usePage } from "@inertiajs/react";
import DashboardLayout from "@/Layouts/DashboardLayout";
import { IconArrowLeft, IconCalculator, IconChevronRight, IconCoins, IconDownload, IconLock, IconLockOpen, IconLink, IconPencil, IconPlus, IconTrash, IconUpload, IconX } from "@tabler/icons-react";
import Modal from "@/Components/Modal";
import SortableTable, { useFilteredRows } from "@/Components/Cooperative/SortableTable";
import { useAuthorization } from "@/Utils/authorization";
import { Badge, Field, Tip, PageHeader, Panel, Stat, btn, inputBase, inputClass, percent, rupiah, td, th, useFlashToasts } from "@/Components/Cooperative/ui";
import { MoneyInput, PercentInput, SearchSelect, employeeOptions } from "@/Components/Cooperative/inputs";

const MONTH_SHORT = ["Jan", "Feb", "Mar", "Apr", "Mei", "Jun", "Jul", "Agu", "Sep", "Okt", "Nov", "Des"];
// Data lama menyimpan jumlah bulan (angka) → anggap Januari s.d. bulan ke-n.
const boardMonths = (m) => (Array.isArray(m.months) ? m.months : Array.from({ length: Math.min(12, Number(m.months || 0)) }, (_, i) => i + 1));

const SETTING_KEYS = ["total_shu", "base_per_person", "base_requires_savings", "base_for_ppnpn", "base_mode", "board_amount", "board_members", "portion_savings", "portion_purchases", "portion_financing", "savings_types", "savings_period", "sales_source", "rounding", "rounding_unit", "excluded_customer_ids"];

export default function Show({ period, allocations, adjustments, rules, stats, unmatched, employees, typeLabels, buyersWithoutDues = [], boardFromDecrees = [], nonEmployeeBuyers = [], paidMonths = {} }) {
    useFlashToasts();
    const { can } = useAuthorization();
    const locked = period.status === "final";
    const editable = can("shu-manage") && !locked;
    const empty = (k) => (k.endsWith("ids") || k === "board_members" ? [] : "");
    // Bulan pengurus tanpa iuran (pindah/pensiun) otomatis tidak dicentang dan tidak dihitung.
    const paidOf = (id) => (id ? (paidMonths[id] || []).map(Number) : []);
    const onlyPaid = (m) => (m.customer_id ? { ...m, months: m.months.filter((k) => paidOf(m.customer_id).includes(k)) } : m);
    const [form, setForm] = useState(() => {
        const initial = Object.fromEntries(SETTING_KEYS.map((k) => [k, period[k] ?? empty(k)]));
        return { ...initial, board_members: initial.board_members.map((m) => onlyPaid({ ...m, months: boardMonths(m) })) };
    });
    const setBoard = (i, patch) => setForm({ ...form, board_members: form.board_members.map((x, j) => (j === i ? onlyPaid({ ...x, ...patch }) : x)) });
    const positionById = useMemo(() => Object.fromEntries(boardFromDecrees.map((m) => [m.customer_id, m.position])), [boardFromDecrees]);
    const loadBoardFromDecrees = () => setForm({ ...form, board_members: boardFromDecrees.map((m) => onlyPaid({ customer_id: m.customer_id, months: m.months })) });
    const toggleMonth = (i, month) => {
        const months = form.board_members[i].months;
        setBoard(i, { months: months.includes(month) ? months.filter((x) => x !== month) : [...months, month].sort((a, b) => a - b) });
    };
    const [errors, setErrors] = useState({});
    const [expiry, setExpiry] = useState(period.expires_at ?? "");
    const saveExpiry = (e) => {
        e.preventDefault();
        router.patch(route("shu.expiry", period.id), { expires_at: expiry }, { preserveScroll: true, onSuccess: () => setErrors({}), onError: setErrors });
    };
    const [excludeId, setExcludeId] = useState("");
    const salesUpload = useForm({ file: null });
    const [mapChoice, setMapChoice] = useState({});
    const [adjust, setAdjust] = useState(null);
    const adjustmentByCustomer = useMemo(() => Object.fromEntries(adjustments.map((a) => [a.customer_id, a])), [adjustments]);
    const openAdjust = (customerId) => {
        const a = adjustmentByCustomer[customerId];
        setAdjust({ customer_id: customerId || "", base_override: a?.base_override ?? "", amount: a?.amount || "", note: a?.note || "" });
    };
    const saveAdjust = (e) => {
        e.preventDefault();
        router.post(route("shu.adjustments.save", period.id), { ...adjust, base_override: adjust.base_override === "" ? null : adjust.base_override }, { preserveScroll: true, onSuccess: () => setAdjust(null) });
    };

    const portionTotal = ["portion_savings", "portion_purchases", "portion_financing"].reduce((sum, k) => sum + Number(form[k] || 0), 0);
    const businessTotal = ["portion_purchases", "portion_financing"].reduce((sum, k) => sum + Number(form[k] || 0), 0);
    // Pengurus tanpa Simpanan Koperasi di tahun buku tidak mendapat SHU pengurus.
    const noSavings = { has: (id) => Boolean(id) && paidOf(id).length === 0 };
    const boardTotal = (form.board_members || []).reduce((sum, m) => sum + (noSavings.has(Number(m.customer_id)) ? 0 : Number(form.board_amount || 0) * m.months.length), 0);
    const boardPerMonth = MONTH_SHORT.map((_, i) => (form.board_members || []).filter((m) => m.customer_id && m.months.includes(i + 1)).length);
    const remainder = Number(form.total_shu || 0) - stats.base_total - boardTotal - stats.adjustment_total;
    // Bagian SHU pendapatan pembiayaan (rupiah) paling banyak 30% pendapatan pembiayaan koperasi (dana + barang) di tahun buku.
    const financingCap = (() => {
        const income = Number(stats.financing_income || 0);
        const cap = income * Number(stats.financing_max_share ?? 0.3);
        const pool = (Math.max(remainder, 0) * Number(form.portion_financing || 0)) / 100;
        const maxPercent = remainder > 0 ? Math.floor((cap / remainder) * 10000) / 100 : 0;
        return { income, cap, pool, maxPercent: maxPercent.toLocaleString("id-ID"), over: pool > cap + 0.5 };
    })();
    const capError = financingCap.over ? `${rupiah(financingCap.pool)} melebihi ${Math.round(Number(stats.financing_max_share ?? 0.3) * 100)}% pendapatan pembiayaan (${rupiah(financingCap.cap)}). Maks ${financingCap.maxPercent}%.` : null;
    const employeeById = useMemo(() => Object.fromEntries(employees.map((e) => [e.id, e])), [employees]);
    const empOptions = useMemo(() => employeeOptions(employees), [employees]);
    const dirty = SETTING_KEYS.some((k) => JSON.stringify(form[k]) !== JSON.stringify(period[k] ?? empty(k)));


    const money = (key, label, shareKey, extra = {}) => ({
        key, label, align: "right", filter: "number", sum: true,
        value: (a) => Number(a[key] || 0),
        render: (a) => <>{rupiah(a[key])}{shareKey && <div className="text-xs text-slate-500">{percent(a[shareKey])}</div>}</>,
        ...extra,
    });
    const resultColumns = [
        {
            key: "name", label: "Nama", filter: "text",
            value: (a) => `${a.customer?.name || ""} ${a.customer?.nip || ""}`,
            exportAs: [["Nama", (a) => a.customer?.name], ["NIP", (a) => a.customer?.nip]],
            render: (a) => (
                <>
                    <div className="font-medium text-slate-900 dark:text-white">{a.customer?.name}</div>
                    <div className="text-xs text-slate-500"><span className="font-mono">{a.customer?.nip || "tanpa NIP"}</span> · {a.customer?.employment_status}</div>
                </>
            ),
        },
        { key: "type", label: "Jenis", filter: "select", options: ["PNS", "PPPK", "PPNPN", "LAINNYA"].map((v) => ({ value: v, label: v })), value: (a) => a.customer?.employee_type || "" },
        money("savings_amount", "Simpanan", "savings_share"),
        money("purchase_amount", "Belanja", "purchase_share"),
        ...(period.portion_financing > 0 ? [money("financing_amount", "Pend. pembiayaan", "financing_share")] : []),
        money("base_amount", "SHU dasar", null, {
            render: (a) => <>{rupiah(a.base_amount)}{period.base_mode === "monthly" && <div className="text-xs text-slate-500">{a.months_paid} bln</div>}{adjustmentByCustomer[a.customer_id]?.base_override != null && <div className="text-xs text-warning-700">manual</div>}</>,
        }),
        ...(stats.board_total > 0 ? [money("board_amount", "SHU Pengurus Koperasi")] : []),
        money("shu_savings", "SHU simpanan"),
        money("shu_purchases", "SHU belanja"),
        ...(period.portion_financing > 0 ? [money("shu_financing", "SHU pembiayaan")] : []),
        money("adjustment_amount", "Koreksi", null, {
            render: (a) => <>{a.adjustment_amount ? rupiah(a.adjustment_amount) : "-"}{a.adjustment_note && <div className="max-w-[10rem] truncate text-xs text-slate-500" title={a.adjustment_note}>{a.adjustment_note}</div>}</>,
        }),
        money("total", "Total"),
        money("total_rounded", "Dibulatkan", null, { render: (a) => <span className="font-semibold text-slate-900 dark:text-white">{rupiah(a.total_rounded)}</span> }),
        ...(editable ? [{ key: "edit", label: "", value: () => "", render: (a) => <button onClick={() => openAdjust(a.customer_id)} className="rounded-lg p-2 text-slate-500 hover:bg-slate-100 dark:hover:bg-slate-800" title="Koreksi manual"><IconPencil size={16} /></button> }] : []),
    ];

    // Kartu hasil SHU ikut saringan tabel hasil perhitungan.
    const allocView = useFilteredRows(allocations, (a) => a.id);
    const sumOf = (list, key) => list.reduce((s, r) => s + Number(r[key] || 0), 0);
    const shownAlloc = allocView.shown;
    const fNote = allocView.filtered ? " · sesuai saringan" : "";

    // Simpan + hitung ulang. Error validasi (termasuk yang tidak punya kolom sendiri, mis. baris pengurus) dan error
    // perhitungan ditampilkan di kotak dekat tombol simpan; hanya bila berhasil halaman turun ke daftar SHU.
    const [calcError, setCalcError] = useState(null);
    const showErrorBox = () => setTimeout(() => document.getElementById("shu-save-errors")?.scrollIntoView({ behavior: "smooth", block: "center" }), 150);
    const save = (e) => {
        e.preventDefault();
        setCalcError(null);
        router.put(route("shu.update", period.id), form, {
            preserveScroll: true,
            onError: (errs) => {
                setErrors(errs);
                showErrorBox();
            },
            onSuccess: (page) => {
                setErrors({});
                const error = page.props.flash?.error;
                if (error) {
                    setCalcError(error);
                    showErrorBox();
                } else {
                    setTimeout(() => document.getElementById("hasil-shu")?.scrollIntoView({ behavior: "smooth", block: "start" }), 150);
                }
            },
        });
    };
    const boardName = (i) => employeeById[Number(form.board_members?.[i]?.customer_id)]?.name;
    const errorList = Object.entries(errors).map(([key, message]) => {
        const row = key.match(/^board_members\.(\d+)\./);
        return row ? `Pengurus baris ${Number(row[1]) + 1}${boardName(row[1]) ? ` (${boardName(row[1])})` : ""}: ${message}` : message;
    });
    const post = (name, confirmText) => () => {
        if (confirmText && !confirm(confirmText)) return;
        router.post(route(name, period.id), {}, { preserveScroll: true });
    };
    const toggleType = (type) =>
        setForm({ ...form, savings_types: form.savings_types.includes(type) ? form.savings_types.filter((t) => t !== type) : [...form.savings_types, type] });

    return (
        <>
            <Head title={`SHU ${period.year}`} />
            <PageHeader
                icon={IconCoins}
                title={<>SHU Tahun Buku {period.year} {locked ? <Badge color="green">Final</Badge> : <Badge color="amber">Draf</Badge>}</>}
                subtitle={`Dibagikan pada tahun ${period.year + 1}.${period.calculated_at ? " Terakhir dihitung " + new Date(period.calculated_at).toLocaleString("id-ID") + "." : " Belum dihitung."}`}
                actions={
                    <>
                        <Link href={route("shu.index")} className={btn.secondary}><IconArrowLeft size={18} /> Kembali</Link>
                        <a href={route("shu.export", period.id)} className={btn.secondary} title={allocations.length ? "Daftar SHU per anggota beserta rincian perhitungannya" : "Belum dihitung — file berisi judul kolom saja"}><IconDownload size={18} /> Unduh Excel</a>
                        {can("shu-finalize") && !locked && period.calculated_at && <button onClick={post("shu.finalize", "Kunci SHU ini? Setelah final, pengaturan & hasil tidak bisa diubah sampai dibuka lagi.")} className={btn.secondary}><IconLock size={18} /> Kunci (final)</button>}
                        {can("shu-finalize") && locked && <button onClick={post("shu.reopen", "Buka kunci SHU ini?")} className={btn.secondary}><IconLockOpen size={18} /> Buka kunci</button>}
                        {editable && <button onClick={() => confirm(`Hapus perhitungan SHU ${period.year}?`) && router.delete(route("shu.destroy", period.id))} className={btn.secondary}><IconTrash size={18} /></button>}
                    </>
                }
            />

            <form onSubmit={saveExpiry} className="mb-6 flex flex-wrap items-center gap-3 rounded-xl border border-slate-200 bg-white p-4 dark:border-slate-800 dark:bg-slate-900">
                <label htmlFor="shu-expiry" className="text-sm font-medium text-slate-700 dark:text-slate-300">SHU ini bisa ditukar belanja sampai</label>
                <input id="shu-expiry" type="date" required disabled={!can("shu-manage")} className={inputBase + " w-44"} value={expiry} onChange={(e) => setExpiry(e.target.value)} />
                {expiry !== period.expires_at && <button type="submit" className={btn.primary}>Simpan tanggal</button>}
                <span className="text-sm text-slate-500">Lewat tanggal ini, sisa SHU yang belum ditukar hangus.</span>
                {errors.expires_at && <p className="w-full text-sm text-danger-600">{errors.expires_at}</p>}
            </form>

            <div className="mb-6 grid gap-6 lg:grid-cols-3">
                <Panel title="Pengaturan" className="lg:col-span-2">
                    <form onSubmit={save} className="space-y-4 p-4">
                        <fieldset disabled={!editable} className="space-y-4">
                            <div className="grid gap-4 sm:grid-cols-2">
                                <Field label="Jumlah SHU yang dibagi" error={errors.total_shu} tip="Total uang SHU tahun buku ini yang akan dibagikan ke anggota (sesuai keputusan RAT). Semua bagian di bawah diambil dari angka ini.">
                                    <MoneyInput value={form.total_shu} onChange={(v) => setForm({ ...form, total_shu: v })} />
                                </Field>
                                <Field label="SHU dasar per orang" error={errors.base_per_person} tip="Nominal yang sama untuk setiap penerima SHU dasar, sebelum sisa SHU dibagi berdasarkan simpanan, belanja, dan pembiayaan." hint={`Pengaturan tersimpan: ${stats.base_recipients} orang dapat SHU dasar → total ${rupiah(stats.base_total)}`}>
                                    <MoneyInput value={form.base_per_person} onChange={(v) => setForm({ ...form, base_per_person: v })} />
                                </Field>
                            </div>
                            <div className="grid gap-4 sm:grid-cols-3">
                                <Field label="Siapa dapat SHU dasar" error={errors.base_requires_savings} tip="Hanya pembayar simpanan: anggota yang membayar pokok/wajib/sukarela di tahun buku. Semua pegawai aktif yang ikut: termasuk yang hanya belanja atau ikut pembiayaan tanpa simpanan." hint={form.base_requires_savings ? "Belanja tanpa simpanan tetap dapat bagian Belanja Toko, tanpa SHU dasar." : "Siapa pun yang ikut (simpanan/belanja/pembiayaan) dapat SHU dasar."}>
                                    <select className={inputClass} value={form.base_requires_savings ? "1" : "0"} onChange={(e) => setForm({ ...form, base_requires_savings: e.target.value === "1" })}>
                                        <option value="1">Hanya yang membayar simpanan</option>
                                        <option value="0">Semua pegawai aktif yang ikut</option>
                                    </select>
                                </Field>
                                <Field label="PPNPN dapat SHU dasar?" error={errors.base_for_ppnpn} tip="Ya: PPNPN diperlakukan sama seperti pegawai lain untuk SHU dasar (tetap mengikuti aturan siapa yang dapat SHU dasar). Tidak: PPNPN hanya dapat bagian simpanan/belanja/pembiayaan.">
                                    <select className={inputClass} value={form.base_for_ppnpn ? "1" : "0"} onChange={(e) => setForm({ ...form, base_for_ppnpn: e.target.value === "1" })}>
                                        <option value="1">Ya, PPNPN dapat SHU dasar</option>
                                        <option value="0">Tidak</option>
                                    </select>
                                </Field>
                                <Field label="Besaran SHU dasar" error={errors.base_mode} tip="Penuh: setiap penerima dapat nominal penuh. Proporsional: nominal × (jumlah bulan membayar simpanan ÷ 12), cocok untuk yang masuk/keluar di tengah tahun.">
                                    <select className={inputClass} value={form.base_mode} onChange={(e) => setForm({ ...form, base_mode: e.target.value })}>
                                        <option value="full">Penuh per orang</option>
                                        <option value="monthly">Proporsional bulan membayar (÷12)</option>
                                    </select>
                                </Field>
                            </div>
                            <div className="rounded-xl border border-slate-200 p-3 dark:border-slate-700">
                                <div className="mb-2 flex flex-wrap items-end gap-3">
                                    <Field label="SHU Pengurus Koperasi per orang per bulan" error={errors.board_amount} tip="Tambahan SHU untuk pengurus koperasi, dihitung per orang per bulan bertugas. Centang bulan bertugas tiap pengurus, karena susunan pengurus bisa berganti di tengah tahun. SHU pengurus = nilai per bulan × jumlah bulan bertugas. Dipotong dari SHU yang dibagi sebelum sisa dibagi. Contoh 2023: Rp 300.000 per 6 bulan = Rp 50.000 per bulan.">
                                        <MoneyInput className="w-56" value={form.board_amount} onChange={(v) => setForm({ ...form, board_amount: v })} disabled={!editable} />
                                    </Field>
                                    <span className="pb-2 text-sm text-slate-500">Total SHU pengurus koperasi: {rupiah(boardTotal)}</span>
                                </div>
                                <div className="space-y-3">
                                    <details className="group rounded-lg border border-slate-200 dark:border-slate-700">
                                    <summary className="flex cursor-pointer list-none items-center gap-2 px-3 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50 dark:text-slate-200 dark:hover:bg-slate-800/60">
                                        <IconChevronRight size={16} className="transition-transform group-open:rotate-90" />
                                        Daftar pengurus koperasi ({(form.board_members || []).filter((m) => m.customer_id).length} orang) — klik untuk {""}
                                        <span className="group-open:hidden">buka</span><span className="hidden group-open:inline">tutup</span>
                                    </summary>
                                    <div className="space-y-3 border-t border-slate-200 p-3 dark:border-slate-700">
                                    {(form.board_members || []).map((m, i) => (
                                        <div key={i} className="space-y-1" data-field={`board_members.${i}`} data-label={`Pengurus baris ${i + 1}${employeeById[Number(m.customer_id)]?.name ? ` (${employeeById[Number(m.customer_id)].name})` : ""}`}>
                                            <div className="flex flex-wrap items-center gap-2">
                                                <SearchSelect className="min-w-[16rem] flex-1" options={empOptions} value={m.customer_id} onChange={(v) => setBoard(i, { customer_id: Number(v) })} placeholder="Cari pengurus…" disabled={!editable} />
                                                {positionById[m.customer_id] && <Badge color="blue">{positionById[m.customer_id]}</Badge>}
                                                {noSavings.has(Number(m.customer_id)) ? (
                                                    <span className="text-xs font-medium text-danger-600">Tidak diperhitungkan — tidak membayar Simpanan Koperasi di {period.year}</span>
                                                ) : (
                                                <span className="text-xs text-slate-500">{m.months.length} bulan{m.customer_id && paidOf(m.customer_id).length < 12 ? ` (membayar simpanan ${paidOf(m.customer_id).length} bulan)` : ""} × {rupiah(form.board_amount || 0)} = <b>{rupiah(Number(form.board_amount || 0) * m.months.length)}</b></span>
                                                )}
                                                {editable && <button type="button" onClick={() => setForm({ ...form, board_members: form.board_members.filter((_, j) => j !== i) })} className="text-danger-600" title="Hapus"><IconX size={16} /></button>}
                                            </div>
                                            <div className="flex flex-wrap gap-1">
                                                {MONTH_SHORT.map((label, k) => (
                                                    <button
                                                        type="button"
                                                        key={label}
                                                        disabled={!editable || (m.customer_id && !paidOf(m.customer_id).includes(k + 1))}
                                                        title={m.customer_id && !paidOf(m.customer_id).includes(k + 1) ? "Tidak membayar simpanan bulan ini (pindah/pensiun): tidak dihitung" : undefined}
                                                        onClick={() => toggleMonth(i, k + 1)}
                                                        className={`w-11 rounded-md border py-0.5 text-xs ${m.months.includes(k + 1) ? "border-primary-500 bg-primary-500 text-white" : m.customer_id && !paidOf(m.customer_id).includes(k + 1) ? "cursor-not-allowed border-slate-100 text-slate-300 line-through dark:border-slate-800 dark:text-slate-600" : "border-slate-200 text-slate-500 dark:border-slate-700"}`}
                                                    >
                                                        {label}
                                                    </button>
                                                ))}
                                                {editable && (
                                                    <button type="button" onClick={() => setBoard(i, { months: m.months.length > 0 ? [] : MONTH_SHORT.map((_, k) => k + 1) })} className="ml-1 text-xs text-primary-600 hover:underline">
                                                        {m.months.length > 0 ? "Kosongkan" : "Semua bulan membayar simpanan"}
                                                    </button>
                                                )}
                                            </div>
                                        </div>
                                    ))}
                                    {form.board_members?.length > 0 && (
                                        <p className="text-xs text-slate-500">
                                            Jumlah pengurus per bulan: {MONTH_SHORT.map((label, k) => `${label} ${boardPerMonth[k]}`).join(" · ")}
                                        </p>
                                    )}
                                    </div>
                                    </details>
                                    {editable && (
                                        <div className="flex flex-wrap items-center gap-4">
                                            <button type="button" onClick={() => setForm({ ...form, board_members: [...(form.board_members || []), { customer_id: "", months: MONTH_SHORT.map((_, k) => k + 1) }] })} className="text-sm text-primary-600 hover:underline">+ Tambah pengurus</button>
                                            {boardFromDecrees.length > 0 ? (
                                                <button type="button" onClick={loadBoardFromDecrees} className="text-sm text-primary-600 hover:underline">
                                                    Ambil dari SK pengurus ({boardFromDecrees.length} orang)
                                                </button>
                                            ) : (
                                                <Link href={route("board.index")} className="text-sm text-slate-500 hover:underline">Belum ada SK pengurus untuk {period.year} — upload di menu Pengurus Koperasi</Link>
                                            )}
                                            <Tip text="Mengisi daftar pengurus dan bulan bertugas dari SK di menu Pengurus Koperasi. Bulan dihitung dari masa berlaku SK: SK yang berlaku di akhir bulan itu yang dipakai. Hapus yang tidak berhak (mis. pengawas) bila perlu, lalu Simpan." />
                                        </div>
                                    )}
                                </div>
                            </div>
                            <div>
                                <p className="mb-1 text-sm font-medium text-slate-700 dark:text-slate-300">
                                    Porsi sisa SHU<Tip text="Sisa = SHU yang dibagi − SHU dasar − SHU pengurus koperasi − koreksi manual. Sisa ini dibagi ke 3 bagian sesuai persentase; total harus 100%." /> ({rupiah(Math.max(remainder, 0))}) — total{" "}
                                    <span className={Math.abs(portionTotal - 100) > 0.001 ? "text-danger-600" : "text-success-700"}>{portionTotal}%</span>
                                    {Math.abs(portionTotal - 100) > 0.001 && <span className="text-danger-600"> (harus 100%)</span>}
                                    <span className="text-slate-500"> · jasa usaha (belanja + pembiayaan) {businessTotal}%</span>
                                </p>
                                <div className="grid gap-4 sm:grid-cols-3">
                                    <Field label="Simpanan Koperasi" error={errors.portion_savings} hint="pokok + wajib + sukarela" tip="Bagian ini dibagi sebanding jumlah simpanan (pokok + wajib + sukarela) tiap anggota dibanding total simpanan semua anggota.">
                                        <PercentInput value={form.portion_savings} onChange={(v) => setForm({ ...form, portion_savings: v })} />
                                    </Field>
                                    <Field label="Belanja Toko" error={errors.portion_purchases} hint="total belanja" tip="Bagian ini dibagi sebanding total belanja tiap pegawai di toko koperasi (POS atau impor Excel) dibanding total belanja semua pegawai.">
                                        <PercentInput value={form.portion_purchases} onChange={(v) => setForm({ ...form, portion_purchases: v })} />
                                    </Field>
                                    <Field label="Pendapatan Pembiayaan" error={errors.portion_financing || capError} hint={`biaya formulir + bagi hasil + biaya lain ${rupiah(financingCap.income)} · maks ${financingCap.maxPercent}%`} tip="Bagian ini dibagi sebanding pendapatan koperasi dari pembiayaan tiap pegawai di tahun buku: biaya formulir pembiayaan dana + bagi hasil pembiayaan barang (dari cicilan yang dibayar) + biaya lain saat pencairan. Cicilan pokoknya tidak dihitung. Dalam rupiah tidak boleh melebihi 30% total pendapatan pembiayaan koperasi di tahun buku ini.">
                                        <PercentInput value={form.portion_financing} onChange={(v) => setForm({ ...form, portion_financing: v })} />
                                    </Field>
                                </div>
                                {remainder < 0 && <p className="mt-1 text-sm text-danger-600">SHU dasar + SHU pengurus koperasi + koreksi melebihi SHU yang dibagi.</p>}
                            </div>
                            <div className="grid gap-4 sm:grid-cols-2">
                                <Field label="Simpanan yang dihitung" error={errors.savings_types} tip="Jenis simpanan yang dijumlahkan untuk bagian Simpanan Koperasi. Normalnya ketiganya dicentang.">
                                    <div className="flex flex-wrap gap-3 pt-1">
                                        {["pokok", "wajib", "sukarela"].map((t) => (
                                            <label key={t} className="flex items-center gap-1 text-sm">
                                                <input type="checkbox" checked={form.savings_types.includes(t)} onChange={() => toggleType(t)} /> {typeLabels[t]}
                                            </label>
                                        ))}
                                    </div>
                                </Field>
                                <Field label="Periode simpanan" error={errors.savings_period} tip="Tahun buku saja: hanya simpanan yang dibayar di tahun buku. Sejak awal: saldo simpanan yang terkumpul sejak awal menjadi anggota s.d. tahun buku (yang lebih lama jadi anggota mendapat lebih).">
                                    <select className={inputClass} value={form.savings_period} onChange={(e) => setForm({ ...form, savings_period: e.target.value })}>
                                        <option value="year">Selama tahun buku {period.year} saja</option>
                                        <option value="all_time">Sejak awal s.d. {period.year}</option>
                                    </select>
                                </Field>
                                <Field label="Sumber data belanja" error={errors.sales_source} tip="POS: transaksi kasir di aplikasi ini. Impor Excel: rekap penjualan dari file Excel (untuk tahun sebelum POS dipakai).">
                                    <select className={inputClass} value={form.sales_source} onChange={(e) => setForm({ ...form, sales_source: e.target.value })}>
                                        <option value="pos">Penjualan aplikasi (POS)</option>
                                        <option value="excel">Impor Excel</option>
                                    </select>
                                </Field>
                                <Field label="Pembulatan" error={errors.rounding || errors.rounding_unit} tip="Pembulatan nilai SHU per orang untuk uang yang disiapkan. Terdekat/ke atas/ke bawah ke kelipatan yang dipilih.">
                                    <div className="flex gap-2">
                                        <select className={inputClass} value={form.rounding} onChange={(e) => setForm({ ...form, rounding: e.target.value })}>
                                            <option value="round">Terdekat</option>
                                            <option value="ceil">Ke atas</option>
                                            <option value="floor">Ke bawah</option>
                                            <option value="none">Tidak dibulatkan</option>
                                        </select>
                                        <select className={inputClass} value={form.rounding_unit} onChange={(e) => setForm({ ...form, rounding_unit: Number(e.target.value) })} disabled={form.rounding === "none"}>
                                            {[100, 500, 1000, 5000, 10000].map((u) => <option key={u} value={u}>{rupiah(u)}</option>)}
                                        </select>
                                    </div>
                                </Field>
                            </div>
                            {(buyersWithoutDues.length > 0 || nonEmployeeBuyers.length > 0) && (
                                <div className="space-y-4 rounded-xl border border-warning-200 bg-warning-50 p-3 text-sm dark:border-warning-900/40 dark:bg-warning-900/10">
                                    {buyersWithoutDues.length > 0 && (
                                        <div>
                                            <p className="mb-2 font-medium text-warning-800 dark:text-warning-300">
                                                Belanja di {period.year} tetapi tidak tercatat simpanan di {period.year} ({buyersWithoutDues.length} orang)
                                                <Tip text="Pegawai aktif yang namanya ada di data belanja tahun ini tetapi tidak ada di data simpanan tahun ini. Mereka tetap mendapat bagian Belanja Toko (tanpa SHU dasar bila SHU dasar hanya untuk pembayar simpanan). Kecualikan bila tidak berhak, atau cocokkan namanya di menu Pencocokan Nama bila ternyata salah ejaan." />
                                            </p>
                                            <div className="flex flex-wrap gap-2">
                                                {buyersWithoutDues.map((b) => {
                                                    const out = form.excluded_customer_ids.includes(b.customer_id);
                                                    return (
                                                        <span key={b.customer_id} className={`inline-flex items-center gap-2 rounded-lg px-2 py-1 text-xs ${out ? "bg-slate-200 line-through dark:bg-slate-700" : "bg-white dark:bg-slate-900"}`}>
                                                            {b.name}{b.employee_type === "PPNPN" ? " · PPNPN" : ""} · {rupiah(b.amount)}
                                                            {editable && (
                                                                <button type="button" className="text-primary-600 hover:underline" onClick={() => setForm({ ...form, excluded_customer_ids: out ? form.excluded_customer_ids.filter((x) => x !== b.customer_id) : [...form.excluded_customer_ids, b.customer_id] })}>
                                                                    {out ? "batal" : "kecualikan"}
                                                                </button>
                                                            )}
                                                        </span>
                                                    );
                                                })}
                                            </div>
                                        </div>
                                    )}
                                    {nonEmployeeBuyers.length > 0 && (
                                        <div>
                                            <p className="mb-2 font-medium text-warning-800 dark:text-warning-300">
                                                Pembeli bukan pegawai di {period.year} — tidak ikut SHU ({nonEmployeeBuyers.length} nama)
                                                <Tip text="Pembeli umum (mis. Umum, P2, Audit, tukang pijat) atau nama di data belanja yang belum cocok dengan Data Pegawai. Non-pegawai tidak mendapat SHU. Bila ternyata pegawai (salah ejaan / nama panggilan), cocokkan namanya di bagian Penjualan dari Excel di bawah atau di menu Pencocokan Nama." />
                                            </p>
                                            <div className="flex flex-wrap gap-2">
                                                {nonEmployeeBuyers.map((b) => (
                                                    <span key={b.name} className="inline-flex items-center gap-1 rounded-lg bg-white px-2 py-1 text-xs text-slate-600 dark:bg-slate-900 dark:text-slate-300">
                                                        {b.name} · {rupiah(b.amount)}
                                                    </span>
                                                ))}
                                            </div>
                                        </div>
                                    )}
                                </div>
                            )}
                            <Field label="Dikecualikan dari SHU" error={errors.excluded_customer_ids} tip="Pegawai di daftar ini tidak mendapat SHU sama sekali (mis. akun kantor, pengurus yang sudah mendapat SHU pengurus koperasi, atau keputusan rapat).">
                                <div className="mb-2 flex flex-wrap gap-2">
                                    {form.excluded_customer_ids.map((id) => (
                                        <span key={id} className="inline-flex items-center gap-1 rounded-lg bg-slate-100 px-2 py-1 text-xs dark:bg-slate-800">
                                            {employeeById[id]?.name || `#${id}`}
                                            {editable && <button type="button" onClick={() => setForm({ ...form, excluded_customer_ids: form.excluded_customer_ids.filter((x) => x !== id) })}><IconX size={14} /></button>}
                                        </span>
                                    ))}
                                    {form.excluded_customer_ids.length === 0 && <span className="text-xs text-slate-500">Tidak ada.</span>}
                                </div>
                                {editable && (
                                    <div className="flex gap-2">
                                        <SearchSelect className="flex-1" options={empOptions.filter((o) => !form.excluded_customer_ids.includes(o.value))} value={excludeId} onChange={(v) => setExcludeId(v)} placeholder="Cari pegawai yang dikecualikan…" />
                                        <button type="button" className={btn.secondary} disabled={!excludeId} onClick={() => { setForm({ ...form, excluded_customer_ids: [...form.excluded_customer_ids, Number(excludeId)] }); setExcludeId(""); }}>Tambah</button>
                                    </div>
                                )}
                            </Field>
                        </fieldset>
                        {(errorList.length > 0 || calcError) && (
                            <div id="shu-save-errors" className="rounded-lg border border-danger-200 bg-danger-50 px-3 py-2 text-sm text-danger-800 dark:border-danger-900/60 dark:bg-danger-950/40 dark:text-danger-200">
                                <p className="font-semibold">{errorList.length > 0 ? "Belum tersimpan — perbaiki dulu:" : "Pengaturan tersimpan, tetapi SHU belum bisa dihitung:"}</p>
                                <ul className="mt-1 list-disc pl-5">
                                    {errorList.map((m, i) => <li key={i}>{m}</li>)}
                                    {calcError && <li>{calcError}</li>}
                                </ul>
                            </div>
                        )}
                        {editable && (
                            <div className="flex items-center justify-end gap-3">
                                {dirty && <span className="text-sm text-warning-700">Ada perubahan yang belum disimpan.</span>}
                                <button type="submit" className={btn.primary} title="Simpan pengaturan, hitung ulang SHU dengan data terbaru, lalu tampilkan daftar SHU"><IconCalculator size={18} /> Simpan dan Kalkulasi Ulang</button>
                            </div>
                        )}
                    </form>
                </Panel>

                <Panel title="Aturan SHU yang berlaku">
                    <ol className="list-decimal space-y-2 p-4 pl-8 text-sm text-slate-700 dark:text-slate-300">
                        {rules.map((r, i) => <li key={i}>{r}</li>)}
                    </ol>
                    <p className="px-4 pb-4 text-xs text-slate-500">Aturan di atas mengikuti pengaturan yang sudah disimpan.</p>
                </Panel>
            </div>

            {period.sales_source === "excel" && (
                <Panel title={`Penjualan dari Excel (${period.year})`} className="mb-6">
                    <div className="grid gap-3 p-4 md:grid-cols-3">
                        <Stat label="Baris tersimpan" value={stats.excel_rows.toLocaleString("id-ID")} helper="dikelompokkan per pembeli per tanggal" />
                        <Stat label="Total penjualan" value={rupiah(stats.excel_total)} />
                        <Stat label="Nama belum cocok" value={unmatched.length} helper="tidak ikut SHU sebelum dipetakan" />
                    </div>
                    {editable && (
                        <form onSubmit={(e) => { e.preventDefault(); salesUpload.post(route("shu.sales-import.preview", period.id), { forceFormData: true }); }} className="flex flex-col gap-3 px-4 pb-4 sm:flex-row sm:items-center">
                            <input type="file" accept=".xlsx,.xls,.csv" className={inputClass} onChange={(e) => salesUpload.setData("file", e.target.files[0])} />
                            <button type="submit" className={btn.primary} disabled={!salesUpload.data.file || salesUpload.processing}><IconUpload size={18} /> {salesUpload.processing ? "Membaca file..." : "Pratinjau & validasi"}</button>
                        </form>
                    )}
                    <p className="px-4 pb-4 text-xs text-slate-500">Kolom: TGL BELANJA, NAMA PEGAWAI (atau "Nama Final"), TOTAL HARGA per baris barang — mis. rekap "Penjualan {period.year}" (Sheet1). Setelah upload, isi file divalidasi dan nama dicocokkan dulu; data baru disimpan (menimpa data Excel {period.year} sebelumnya) setelah Anda klik Simpan.</p>
                    {unmatched.length > 0 && (
                        <details className="group border-t border-slate-200 dark:border-slate-800">
                        <summary className="flex cursor-pointer list-none items-center gap-2 px-4 py-3 text-sm font-medium text-slate-700 hover:bg-slate-50 dark:text-slate-200 dark:hover:bg-slate-800/60">
                            <IconChevronRight size={16} className="transition-transform group-open:rotate-90" />
                            Nama pembeli belum cocok dengan pegawai ({unmatched.length} nama, {rupiah(unmatched.reduce((s, u) => s + Number(u.total || 0), 0))}) — klik untuk {""}
                            <span className="group-open:hidden">buka</span><span className="hidden group-open:inline">tutup</span>
                        </summary>
                        <div className="overflow-x-auto border-t border-slate-200 dark:border-slate-800">
                            <table className="w-full">
                                <thead className="bg-slate-50 dark:bg-slate-950">
                                    <tr><th className={th}>Nama pembeli di Excel</th><th className={th + " text-right"}>Total</th><th className={th}>Saran</th><th className={th}>Petakan ke pegawai</th></tr>
                                </thead>
                                <tbody className="divide-y divide-slate-100 dark:divide-slate-800">
                                    {unmatched.map((u) => (
                                        <tr key={u.buyer_name} className="align-top">
                                            <td className={td + " font-medium"}>{u.buyer_name}</td>
                                            <td className={td + " text-right"}>{rupiah(u.total)}</td>
                                            <td className={td + " whitespace-normal text-xs"}>
                                                {u.suggestions.map((s) => (
                                                    <button key={s.id} onClick={() => setMapChoice({ ...mapChoice, [u.buyer_name]: String(s.id) })} className="mb-1 mr-1 rounded-lg border border-slate-200 px-2 py-0.5 hover:bg-primary-50 dark:border-slate-700">
                                                        {s.name} <span className="text-slate-400">{s.score}%</span>
                                                    </button>
                                                ))}
                                            </td>
                                            <td className={td}>
                                                <div className="flex gap-2">
                                                    <SearchSelect className="w-64" disabled={!editable} options={empOptions} value={mapChoice[u.buyer_name] || ""} onChange={(v) => setMapChoice({ ...mapChoice, [u.buyer_name]: String(v) })} placeholder="Cari pegawai…" />
                                                    <button className={btn.secondary} disabled={!editable || !mapChoice[u.buyer_name]} onClick={() => router.post(route("shu.sales-map", period.id), { buyer_name: u.buyer_name, customer_id: mapChoice[u.buyer_name] }, { preserveScroll: true })}>Simpan</button>
                                                </div>
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                            <p className="p-4 text-xs text-slate-500">Nama non-pegawai (mis. UMUM, KANTOR) cukup dibiarkan — tidak mendapat SHU.</p>
                        </div>
                        </details>
                    )}
                </Panel>
            )}

            <div id="hasil-shu" className="mb-4 grid scroll-mt-4 grid-cols-2 gap-3 md:grid-cols-4">
                {allocView.filtered ? (
                    <>
                        <Stat label="Penerima SHU" value={shownAlloc.length} helper={`dari ${allocations.length} · ${shownAlloc.filter((a) => Number(a.base_amount) > 0).length} dapat SHU dasar${fNote}`} />
                        <Stat label="Belanja toko" value={rupiah(sumOf(shownAlloc, "purchase_amount"))} helper={`${shownAlloc.filter((a) => Number(a.purchase_amount) > 0).length} pembeli · pendapatan pembiayaan ${rupiah(sumOf(shownAlloc, "financing_amount"))}${fNote}`} />
                        <Stat label="Total terbagi" value={rupiah(sumOf(shownAlloc, "total"))} helper={`dari ${rupiah(stats.distributed)}${fNote}`} />
                        <Stat label="Total dibulatkan" value={rupiah(sumOf(shownAlloc, "total_rounded"))} helper={`dari ${rupiah(stats.distributed_rounded)}${fNote}`} />
                    </>
                ) : (
                    <>
                        <Stat label="Penerima SHU" value={allocations.length} helper={`${stats.active} pegawai aktif · ${stats.base_recipients} dapat SHU dasar`} />
                        <Stat label="Belanja toko" value={rupiah(stats.purchase_total)} helper={`${stats.purchase_buyers} pembeli · sumber ${period.sales_source === "excel" ? "Excel" : "POS"} · pendapatan pembiayaan pegawai ${rupiah(stats.financing_total)}`} />
                        <Stat label="Total terbagi" value={rupiah(stats.distributed)} helper={period.total_shu ? `dari ${rupiah(period.total_shu)}` : ""} />
                        <Stat label="Total dibulatkan" value={rupiah(stats.distributed_rounded)} helper="jumlah uang yang perlu disiapkan" />
                    </>
                )}
            </div>

            <Panel
                title={`Hasil perhitungan (${allocations.length} orang)`}
                actions={
                    <div className="flex flex-wrap gap-2">
                        <a href={route("shu.export", period.id)} className={btn.secondary}><IconDownload size={18} /> Unduh Excel</a>
                        <Link href={route("name-links.index", { shu_year: period.year })} className={btn.secondary}><IconLink size={18} /> Pencocokan nama</Link>
                        {editable && <button onClick={() => openAdjust(null)} className={btn.secondary}><IconPlus size={18} /> Koreksi / penerima manual</button>}
                    </div>
                }
            >
                <SortableTable
                    key={`${period.id}-${period.calculated_at}`}
                    rows={allocations}
                    rowKey={(a) => a.id}
                    onFilter={allocView.onFilter}
                    columns={resultColumns}
                    initialSort={{ key: "total_rounded", dir: "desc" }}
                    emptyText="Belum dihitung. Isi pengaturan lalu klik “Simpan dan Kalkulasi Ulang”."
                    footer={(list) => (
                        <tr>
                            {resultColumns.map((c, i) => (
                                <td key={c.key} className={`${td} ${c.align === "right" ? "text-right" : ""}`}>
                                    {i === 0 ? "Total" : c.sum ? rupiah(list.reduce((s, r) => s + Number(c.value(r) || 0), 0)) : ""}
                                </td>
                            ))}
                        </tr>
                    )}
                />
            </Panel>

            {adjustments.length > 0 && (
                <p className="mt-3 text-sm text-slate-500">
                    {adjustments.length} koreksi manual tersimpan: {adjustments.map((a) => a.customer?.name).join(", ")}. Koreksi tetap berlaku saat dihitung ulang.
                </p>
            )}

            <Modal show={adjust !== null} onClose={() => setAdjust(null)}>
                {adjust && (
                    <form onSubmit={saveAdjust} className="space-y-4 p-6">
                        <h2 className="text-lg font-semibold text-slate-900 dark:text-white">Koreksi manual SHU</h2>
                        <p className="text-sm text-slate-500">Dipotong dari SHU yang dibagi sebelum bagian simpanan/belanja/pembiayaan dihitung. Kosongkan kedua nilai untuk menghapus koreksi.</p>
                        <Field label="Pegawai">
                            <SearchSelect required options={empOptions} value={adjust.customer_id} onChange={(v) => { const id = Number(v); const a = adjustmentByCustomer[id]; setAdjust({ customer_id: id, base_override: a?.base_override ?? "", amount: a?.amount || "", note: a?.note || "" }); }} placeholder="Cari pegawai…" />
                        </Field>
                        <div className="grid gap-4 sm:grid-cols-2">
                            <Field label="SHU dasar pengganti" hint="Kosong = ikut aturan. Isi 0 untuk meniadakan SHU dasar." tip="Mengganti SHU dasar orang ini saja, misalnya karena keputusan rapat.">
                                <MoneyInput value={adjust.base_override} onChange={(v) => setAdjust({ ...adjust, base_override: v })} />
                            </Field>
                            <Field label="Tambahan / pengurangan" hint="mis. SHU pengurus koperasi 300000, atau -50000">
                                <MoneyInput value={adjust.amount} onChange={(v) => setAdjust({ ...adjust, amount: v })} />
                            </Field>
                        </div>
                        <Field label="Catatan">
                            <input className={inputClass} value={adjust.note} onChange={(e) => setAdjust({ ...adjust, note: e.target.value })} placeholder="mis. SHU pengurus koperasi 2025" />
                        </Field>
                        <div className="flex justify-end gap-2">
                            <button type="button" onClick={() => setAdjust(null)} className={btn.secondary}>Batal</button>
                            <button type="submit" className={btn.primary}>Simpan koreksi</button>
                        </div>
                    </form>
                )}
            </Modal>
        </>
    );
}

Show.layout = (page) => <DashboardLayout children={page} />;
