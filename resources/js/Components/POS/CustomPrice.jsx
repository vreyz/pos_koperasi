import React, { useRef, useState } from "react";
import { rupiah } from "@/Components/Cooperative/ui";
import { formatNumberId } from "@/Components/Cooperative/inputs";
import PosDialog from "./PosDialog";

const MAX = 1000000; // sama dengan Product::MAX_OPEN_PRICE

/** Nama dan harga barang diketik kasir. Nama atau harga yang berbeda menjadi baris belanja tersendiri. */
export default function CustomPrice({ product, onSubmit, onClose }) {
    const [name, setName] = useState("");
    const [price, setPrice] = useState("");
    const priceRef = useRef(null);
    const tooHigh = Number(price) > MAX;
    const cleanName = name.trim().replace(/\s+/g, " ").toUpperCase(); // sama dengan Cart::cleanItemName di server
    const ready = cleanName && Number(price) > 0 && !tooHigh;

    return (
        <PosDialog title={product.title} onClose={onClose}>
            <form
                onSubmit={(event) => {
                    event.preventDefault();
                    if (ready) onSubmit(cleanName, Number(price));
                }}
                className="space-y-3"
            >
                <label className="block">
                    <span className="mb-1 block text-sm font-medium text-slate-700 dark:text-slate-300">Nama barang</span>
                    <input
                        type="text"
                        autoFocus
                        maxLength={60}
                        placeholder="Contoh: Nasi rames ayam"
                        value={name}
                        onChange={(event) => setName(event.target.value)}
                        onKeyDown={(event) => {
                            if (event.key !== "Enter" || ready) return;
                            event.preventDefault();
                            priceRef.current?.focus();
                        }}
                        className="h-12 w-full rounded-lg border border-slate-300 bg-white px-3 text-base text-slate-900 focus:border-primary-500 focus:ring-2 focus:ring-primary-500/20 dark:border-slate-700 dark:bg-slate-900 dark:text-white"
                    />
                </label>
                <label className="block">
                    <span className="mb-1 block text-sm font-medium text-slate-700 dark:text-slate-300">Harga satu porsi (Rp)</span>
                    <input
                        type="text"
                        ref={priceRef}
                        inputMode="numeric"
                        placeholder="0"
                        value={formatNumberId(price)}
                        onChange={(event) => setPrice(event.target.value.replace(/\D/g, ""))}
                        className="h-12 w-full rounded-lg border border-slate-300 bg-white px-3 text-right text-2xl font-semibold tabular-nums text-slate-900 focus:border-primary-500 focus:ring-2 focus:ring-primary-500/20 dark:border-slate-700 dark:bg-slate-900 dark:text-white"
                    />
                </label>
                {tooHigh && <p className="text-sm text-danger-600">Harga paling tinggi {rupiah(MAX)}.</p>}
                <button type="submit" disabled={!ready} className="h-12 w-full rounded-lg bg-primary-600 text-base font-semibold text-white hover:bg-primary-700 disabled:opacity-40">Masukkan ke belanja</button>
            </form>
        </PosDialog>
    );
}
