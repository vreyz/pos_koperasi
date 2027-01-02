import React, { useEffect } from "react";
import { IconX } from "@tabler/icons-react";

export default function PosDialog({ title, onClose, wide = false, children }) {
    useEffect(() => {
        const close = (event) => event.key === "Escape" && onClose();
        window.addEventListener("keydown", close);
        return () => window.removeEventListener("keydown", close);
    }, [onClose]);

    return (
        <div className="fixed inset-0 z-[60] flex items-center justify-center bg-slate-900/60 p-3" onClick={onClose}>
            <div role="dialog" aria-modal="true" aria-label={title} onClick={(event) => event.stopPropagation()} className={`flex max-h-full w-full flex-col rounded-xl bg-white shadow-xl dark:bg-slate-900 ${wide ? "max-w-3xl" : "max-w-md"}`}>
                <div className="flex items-center justify-between border-b border-slate-200 px-4 py-2 dark:border-slate-800">
                    <h2 className="text-base font-semibold text-slate-900 dark:text-white">{title}</h2>
                    <button type="button" onClick={onClose} aria-label="Tutup" className="rounded-lg p-2 text-slate-500 hover:bg-slate-100 dark:hover:bg-slate-800"><IconX size={18} /></button>
                </div>
                <div className="overflow-y-auto p-3">{children}</div>
            </div>
        </div>
    );
}
