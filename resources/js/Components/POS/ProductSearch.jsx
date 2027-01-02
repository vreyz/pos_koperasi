import React, { useEffect, useMemo, useState } from "react";
import { IconBarcode } from "@tabler/icons-react";
import { rupiah } from "@/Components/Cooperative/ui";

const LIMIT = 8;

/** Barang × satuan, siap dicari lewat kode barang atau nama. */
export function useProductIndex(products) {
    return useMemo(() => {
        const choices = products.flatMap((product) => [
            { key: `${product.id}`, product, unit: null, code: product.barcode, price: product.sell_price },
            ...(product.units || [])
                .filter((unit) => !unit.is_base)
                .map((unit) => ({ key: `${product.id}-${unit.unit_id}`, product, unit, code: unit.barcode, price: unit.sell_price })),
        ]);
        const byCode = new Map();
        choices.forEach((choice) => {
            const code = String(choice.code ?? "").trim().toLowerCase();
            if (code && !byCode.has(code)) byCode.set(code, choice);
        });
        return { choices, find: (code) => byCode.get(String(code).trim().toLowerCase()) };
    }, [products]);
}

/** Kotak cari/scan. Daftar hasil hanya muncul selama mengetik. */
export default function ProductSearch({ index, onPick, onUnknown, inputRef, onMoveRow, onDeleteRow }) {
    const [query, setQuery] = useState("");
    const [active, setActive] = useState(0);

    const results = useMemo(() => {
        const text = query.trim().toLowerCase();
        if (!text) return [];
        const words = text.split(/\s+/);
        return index.choices
            .filter(({ product, code }) => {
                const haystack = `${product.title} ${code ?? ""}`.toLowerCase();
                return words.every((word) => haystack.includes(word));
            })
            .sort((a, b) => b.product.title.toLowerCase().startsWith(text) - a.product.title.toLowerCase().startsWith(text))
            .slice(0, LIMIT);
    }, [query, index]);

    useEffect(() => setActive(0), [query]);

    const pick = (choice) => {
        setQuery("");
        onPick(choice.product, choice.unit);
    };

    const handleKeyDown = (event) => {
        if (event.key === "Enter") {
            event.preventDefault();
            const text = query.trim();
            if (!text) return;
            const choice = index.find(text) ?? results[active];
            if (choice) return pick(choice);
            setQuery("");
            onUnknown(text);
        } else if (event.key === "Escape") {
            setQuery("");
        } else if (event.key === "ArrowDown" || event.key === "ArrowUp") {
            event.preventDefault();
            const step = event.key === "ArrowDown" ? 1 : -1;
            if (results.length) setActive((now) => Math.min(results.length - 1, Math.max(0, now + step)));
            else onMoveRow(step);
        } else if (event.key === "Delete" && !query) {
            event.preventDefault();
            onDeleteRow();
        }
    };

    return (
        <div className="relative min-w-0 flex-1" data-tour="pos-search">
            <IconBarcode size={20} className="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-slate-400" />
            <input
                ref={inputRef}
                type="text"
                value={query}
                onChange={(event) => setQuery(event.target.value)}
                onKeyDown={handleKeyDown}
                autoComplete="off"
                aria-label="Scan atau cari barang"
                placeholder="Scan barcode atau ketik nama barang"
                className="h-11 w-full rounded-lg border border-slate-300 bg-white pl-10 pr-12 text-base text-slate-900 placeholder-slate-400 focus:border-primary-500 focus:ring-2 focus:ring-primary-500/20 dark:border-slate-700 dark:bg-slate-900 dark:text-white"
            />
            <kbd className="pointer-events-none absolute right-3 top-1/2 hidden -translate-y-1/2 rounded bg-slate-100 px-1.5 py-0.5 text-[11px] font-semibold text-slate-500 dark:bg-slate-800 lg:block">F1</kbd>

            {query.trim() && (
                <ul className="absolute inset-x-0 top-full z-30 mt-1 max-h-[60vh] overflow-y-auto rounded-lg border border-slate-200 bg-white py-1 shadow-xl dark:border-slate-700 dark:bg-slate-900">
                    {results.map((choice, i) => (
                        <li key={choice.key}>
                            <button
                                type="button"
                                tabIndex={-1}
                                onMouseDown={(event) => event.preventDefault()}
                                onMouseEnter={() => setActive(i)}
                                onClick={() => pick(choice)}
                                className={`flex w-full items-center gap-3 px-3 py-2 text-left text-sm ${i === active ? "bg-primary-50 dark:bg-primary-500/30" : ""}`}
                            >
                                <span className="min-w-0 flex-1 truncate font-medium text-slate-800 dark:text-slate-100">
                                    {choice.product.title}
                                    {choice.unit && ` (${choice.unit.code})`}
                                </span>
                                {!choice.product.is_kantin && <span className="shrink-0 text-xs text-slate-500">stok {choice.product.stock}</span>}
                                <span className="w-24 shrink-0 text-right font-semibold tabular-nums text-slate-900 dark:text-white">{choice.product.open_price ? "Isi harga" : rupiah(choice.price)}</span>
                            </button>
                        </li>
                    ))}
                    {!results.length && <li className="px-3 py-3 text-sm text-slate-500">Barang tidak ada, atau stoknya habis.</li>}
                </ul>
            )}
        </div>
    );
}
