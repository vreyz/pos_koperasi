import React, { useEffect, useRef, useState } from "react";
import { IconMinus, IconPlus, IconTrash } from "@tabler/icons-react";

const number = (value) => Math.round(Number(value || 0)).toLocaleString("id-ID");

function QtyInput({ item, onQty, onScan, onDone }) {
    const [text, setText] = useState(String(item.qty));
    const skipBlur = useRef(false);
    useEffect(() => setText(String(item.qty)), [item.qty]);

    const commit = () => {
        if (skipBlur.current) {
            skipBlur.current = false;
            return;
        }
        const qty = parseInt(text, 10);
        // 6 angka atau lebih berarti scanner menembak saat kursor di kolom jumlah, bukan jumlah barang.
        if (text.length >= 6) onScan(text);
        if (qty > 0 && text.length < 6) {
            if (qty !== item.qty) onQty(item.product_id, qty);
        } else {
            setText(String(item.qty));
        }
    };

    return (
        <input
            type="text"
            inputMode="numeric"
            data-qty={item.product_id}
            aria-label={`Jumlah ${item.title}`}
            value={text}
            onChange={(event) => setText(event.target.value.replace(/\D/g, ""))}
            onFocus={(event) => event.target.select()}
            onBlur={commit}
            onKeyDown={(event) => {
                if (event.key === "Enter") onDone();
                if (event.key === "Escape") {
                    event.stopPropagation();
                    skipBlur.current = true;
                    setText(String(item.qty));
                    onDone();
                }
            }}
            className="h-9 w-12 rounded border border-slate-300 bg-white px-1 text-center text-base font-semibold tabular-nums text-slate-900 focus:border-primary-500 focus:ring-2 focus:ring-primary-500/20 dark:border-slate-700 dark:bg-slate-900 dark:text-white"
        />
    );
}

/** Daftar belanja: pusat layar kasir. */
export default function ShoppingTable({ items, pricing, busy, selected, onSelect, onQty, onRemove, onScan, onDone }) {
    const box = useRef(null);
    const prices = Object.fromEntries((pricing?.items || []).map((row) => [row.cart_id, row]));

    useEffect(() => {
        box.current?.querySelector(`[data-row="${selected}"]`)?.scrollIntoView({ block: "nearest" });
    }, [selected, items.length]);

    const step = "flex h-9 w-9 items-center justify-center rounded text-slate-600 hover:bg-slate-200 disabled:opacity-30 dark:text-slate-300 dark:hover:bg-slate-700 lg:h-8 lg:w-7";

    return (
        <div ref={box} data-tour="pos-cart" className="min-h-0 flex-1 overflow-y-auto bg-white dark:bg-slate-900">
            <table className="w-full text-sm">
                <thead className="sticky top-0 z-10 bg-slate-100 text-xs font-semibold text-slate-600 dark:bg-slate-800 dark:text-slate-300">
                    <tr>
                        <th className="hidden w-10 px-3 py-2 text-right sm:table-cell">No</th>
                        <th className="px-3 py-2 text-left">Barang</th>
                        <th className="w-32 px-1 py-2 text-center">Jumlah</th>
                        <th className="hidden w-28 px-3 py-2 text-right sm:table-cell">Harga</th>
                        <th className="w-24 px-3 py-2 text-right sm:w-32">Total</th>
                        <th className="w-10"><span className="sr-only">Hapus</span></th>
                    </tr>
                </thead>
                <tbody>
                    {items.map((item, i) => {
                        const price = busy ? null : prices[item.id];
                        const unitPrice = Number(price?.effective_unit_price ?? item.price / item.qty);
                        const normal = Number(price?.base_unit_price ?? unitPrice);
                        const total = Number(price?.line_total ?? item.price);
                        const discounted = unitPrice < normal;
                        return (
                            <tr
                                key={item.product_id}
                                data-row={item.product_id}
                                onClick={() => onSelect(item.product_id)}
                                className={`border-b border-slate-100 dark:border-slate-800 ${item.product_id === selected ? "bg-primary-50 dark:bg-primary-500/30" : ""}`}
                            >
                                <td className="hidden px-3 py-1.5 text-right tabular-nums text-slate-400 sm:table-cell">{i + 1}</td>
                                <td className="px-3 py-1.5">
                                    <p className="text-[15px] font-medium leading-tight text-slate-900 dark:text-white">
                                        {item.title}
                                        {item.unit_code && <span className="ml-1 text-xs font-normal text-slate-500">{item.unit_code}</span>}
                                    </p>
                                    <p className="text-xs tabular-nums text-slate-500 sm:hidden">@ {number(unitPrice)}</p>
                                    {discounted && price?.pricing_rule?.name && <p className="text-xs text-emerald-700 dark:text-emerald-400">{price.pricing_rule.name}</p>}
                                </td>
                                <td className="px-1 py-1.5">
                                    <div className="flex items-center justify-center">
                                        <button type="button" tabIndex={-1} aria-label={`Kurangi ${item.title}`} className={step} disabled={item.qty <= 1} onClick={() => { onQty(item.product_id, item.qty - 1); onDone(); }}><IconMinus size={15} /></button>
                                        <QtyInput item={item} onQty={onQty} onScan={onScan} onDone={onDone} />
                                        <button type="button" tabIndex={-1} aria-label={`Tambah ${item.title}`} className={step} onClick={() => { onQty(item.product_id, item.qty + 1); onDone(); }}><IconPlus size={15} /></button>
                                    </div>
                                </td>
                                <td className="hidden px-3 py-1.5 text-right tabular-nums text-slate-700 dark:text-slate-300 sm:table-cell">
                                    {discounted && <span className="block text-xs text-slate-400 line-through">{number(normal)}</span>}
                                    {number(unitPrice)}
                                </td>
                                <td className="px-3 py-1.5 text-right text-base font-semibold tabular-nums text-slate-900 dark:text-white">{number(total)}</td>
                                <td className="pr-2">
                                    <button type="button" tabIndex={-1} aria-label={`Hapus ${item.title}`} onClick={(event) => { event.stopPropagation(); onRemove(item.product_id); onDone(); }} className="flex h-9 w-8 items-center justify-center rounded text-slate-400 hover:bg-danger-50 hover:text-danger-600 dark:hover:bg-danger-950/50">
                                        <IconTrash size={16} />
                                    </button>
                                </td>
                            </tr>
                        );
                    })}
                </tbody>
            </table>
            {!items.length && <p className="px-4 py-16 text-center text-sm text-slate-500">Belum ada barang. Scan barcode atau ketik nama barang di kotak atas.</p>}
        </div>
    );
}

