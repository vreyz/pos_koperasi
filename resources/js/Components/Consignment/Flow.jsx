import React from "react";
import { IconArrowBackUp, IconArrowDownLeft, IconBoxSeam, IconCash, IconAdjustments } from "@tabler/icons-react";

export const fmtQty = (q) => Number(q || 0).toLocaleString("id-ID");

/** Arah stok titipan. Warna sama di semua menu: terjual biru, ditarik kuning. */
export const KINDS = {
    in: { label: "Titip masuk", hint: "dari penitip", sign: "+", icon: IconArrowDownLeft, text: "text-success-700 dark:text-success-400", bg: "bg-success-100 dark:bg-success-900/30", bar: "bg-success-500" },
    sold: { label: "Terjual", hint: "dibayar ke penitip", sign: "−", icon: IconCash, text: "text-sky-700 dark:text-sky-400", bg: "bg-sky-100 dark:bg-sky-900/40", bar: "bg-sky-500" },
    out: { label: "Ditarik", hint: "kembali ke penitip", sign: "−", icon: IconArrowBackUp, text: "text-warning-700 dark:text-warning-400", bg: "bg-warning-100 dark:bg-warning-900/30", bar: "bg-warning-500" },
    adjust: { label: "Penyesuaian", hint: "stock opname, retur, dll.", sign: "", icon: IconAdjustments, text: "text-slate-700 dark:text-slate-300", bg: "bg-slate-100 dark:bg-slate-800", bar: "bg-slate-400" },
};

const signed = (q) => `${q > 0 ? "+" : q < 0 ? "−" : ""}${fmtQty(Math.abs(q))}`;

export function KindBadge({ kind }) {
    const { label, icon: Icon, text, bg } = KINDS[kind];
    return <span className={`inline-flex items-center gap-1 whitespace-nowrap rounded-lg px-2 py-0.5 text-xs font-medium ${bg} ${text}`}><Icon size={13} /> {label}</span>;
}

/** Jumlah berwarna sesuai arah; nol dibuat samar supaya yang berisi cepat terlihat. */
export function KindQty({ kind, qty }) {
    if (!Number(qty)) return <span className="text-slate-400 dark:text-slate-600">0</span>;
    return <span className={`font-semibold ${KINDS[kind].text}`}>{kind === "adjust" ? signed(qty) : fmtQty(qty)}</span>;
}

/** Porsi terjual, ditarik, dan sisa dari semua barang yang pernah dititip. */
export function FlowBar({ flow, className = "" }) {
    const left = Math.max(0, flow?.stock || 0);
    const total = (flow?.sold || 0) + (flow?.out || 0) + left;
    if (!total) return null;
    const width = (q) => ({ width: `${(q / total) * 100}%` });
    return (
        <div className={`flex h-1.5 overflow-hidden rounded-full bg-slate-200 dark:bg-slate-700 ${className}`} title={`Terjual ${fmtQty(flow.sold)}, ditarik ${fmtQty(flow.out)}, sisa ${fmtQty(left)}`}>
            <span className={KINDS.sold.bar} style={width(flow.sold)} />
            <span className={KINDS.out.bar} style={width(flow.out)} />
        </div>
    );
}

/** Ringkasan: titip masuk − terjual − ditarik ± penyesuaian = sisa stok. onPick: klik untuk membuka riwayatnya. */
export function FlowStrip({ flow, stockValue, onPick }) {
    const kinds = ["in", "sold", "out", ...(flow?.adjust ? ["adjust"] : [])];
    const Box = onPick ? "button" : "div";
    return (
        <div className={`mb-3 grid grid-cols-2 gap-2 ${kinds.length === 4 ? "lg:grid-cols-5" : "lg:grid-cols-4"}`}>
            {kinds.map((kind) => {
                const { label, hint, sign, icon: Icon, text, bg } = KINDS[kind];
                return (
                    <Box key={kind} {...(onPick ? { type: "button", onClick: () => onPick(kind), title: `Lihat riwayat ${label.toLowerCase()}` } : {})}
                        className={`flex items-center gap-3 rounded-xl border border-slate-200 bg-white px-3 py-2.5 text-left dark:border-slate-800 dark:bg-slate-900 ${onPick ? "transition-colors hover:border-slate-400 dark:hover:border-slate-600" : ""}`}>
                        <span className={`hidden rounded-lg p-2 sm:block ${bg} ${text}`}><Icon size={20} /></span>
                        <span>
                            <span className="block text-sm text-slate-600 dark:text-slate-400">{label}</span>
                            <span className={`block text-xl font-bold leading-tight ${text}`}>{kind === "adjust" ? signed(flow.adjust) : `${flow?.[kind] ? sign : ""}${fmtQty(flow?.[kind])}`}</span>
                            <span className="block text-xs text-slate-500 dark:text-slate-400">{hint}</span>
                        </span>
                    </Box>
                );
            })}
            <div className="col-span-2 flex items-center gap-3 rounded-xl border-2 border-slate-300 bg-white lg:col-span-1 px-3 py-2.5 dark:border-slate-600 dark:bg-slate-900">
                <span className="hidden rounded-lg bg-slate-100 p-2 text-slate-700 dark:bg-slate-800 dark:text-slate-200 sm:block"><IconBoxSeam size={20} /></span>
                <span>
                    <span className="block text-sm text-slate-600 dark:text-slate-400">Sisa stok</span>
                    <span className="block text-xl font-bold leading-tight text-slate-900 dark:text-white">{fmtQty(flow?.stock)}</span>
                    <span className="block text-xs text-slate-500 dark:text-slate-400">nilai jual {stockValue}</span>
                </span>
            </div>
        </div>
    );
}
