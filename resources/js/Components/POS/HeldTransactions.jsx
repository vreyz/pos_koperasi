import React from "react";
import { IconTrash } from "@tabler/icons-react";
import { rupiah } from "@/Components/Cooperative/ui";
import PosDialog from "./PosDialog";

/** Daftar belanja yang ditahan. */
export default function HeldTransactions({ held, hasActiveCart, onResume, onDelete, onClose }) {
    return (
        <PosDialog title="Daftar Tahan" onClose={onClose}>
            {hasActiveCart && held.length > 0 && <p className="mb-2 text-sm text-amber-700 dark:text-amber-400">Selesaikan atau tahan dulu belanja yang sedang terbuka.</p>}
            {held.map((row) => (
                <div key={row.hold_id} className="flex items-center gap-2 border-b border-slate-100 py-2 last:border-0 dark:border-slate-800">
                    <div className="min-w-0 flex-1">
                        <p className="truncate text-sm font-medium text-slate-900 dark:text-white">{row.label}</p>
                        <p className="text-xs tabular-nums text-slate-500">{Number(row.items_count)} barang, {rupiah(row.total)}</p>
                    </div>
                    <button type="button" disabled={hasActiveCart} onClick={() => onResume(row.hold_id)} className="rounded-lg bg-primary-600 px-3 py-2 text-sm font-semibold text-white hover:bg-primary-700 disabled:opacity-40">Lanjutkan</button>
                    <button type="button" aria-label={`Hapus ${row.label}`} onClick={() => confirm("Hapus belanja yang ditahan ini?") && onDelete(row.hold_id)} className="rounded-lg p-2 text-slate-400 hover:bg-danger-50 hover:text-danger-600 dark:hover:bg-danger-950/50"><IconTrash size={16} /></button>
                </div>
            ))}
            {!held.length && <p className="py-6 text-center text-sm text-slate-500">Tidak ada belanja yang ditahan.</p>}
        </PosDialog>
    );
}
