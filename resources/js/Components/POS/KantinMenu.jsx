import React from "react";
import { rupiah } from "@/Components/Cooperative/ui";
import PosDialog from "./PosDialog";

/** Makanan kantin tidak punya barcode, jadi dipilih lewat tombol. */
export default function KantinMenu({ products, items, onPick, onClose }) {
    return (
        <PosDialog title="Menu Kantin" onClose={onClose} wide>
            <div className="grid grid-cols-2 gap-2 sm:grid-cols-3 lg:grid-cols-4">
                {[...products].sort((a, b) => b.open_price - a.open_price).map((product) => {
                    const qty = items.filter((item) => item.product_id === product.id).reduce((total, item) => total + Number(item.qty), 0);
                    return (
                        <button
                            key={product.id}
                            type="button"
                            onClick={() => onPick(product)}
                            className={`relative min-h-16 rounded-lg border p-2 text-left hover:border-primary-500 ${qty ? "border-primary-500 bg-primary-50 dark:bg-primary-500/30" : "border-slate-200 bg-white dark:border-slate-700 dark:bg-slate-800"}`}
                        >
                            <span className="block pr-7 text-sm font-medium leading-tight text-slate-900 dark:text-white">{product.title}</span>
                            <span className="mt-1 block text-xs tabular-nums text-slate-500 dark:text-slate-400">{product.open_price ? "Isi nama dan harga" : rupiah(product.sell_price)}</span>
                            {qty > 0 && <span className="absolute right-2 top-2 rounded-full bg-primary-600 px-1.5 text-xs font-bold text-white">{qty}</span>}
                        </button>
                    );
                })}
            </div>
        </PosDialog>
    );
}
