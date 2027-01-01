import React from "react";
import { Link, usePage } from "@inertiajs/react";
import { IconAlertTriangle } from "@tabler/icons-react";

const sisa = (days) => (days < 0 ? `lewat ${-days} hari` : days === 0 ? "hari ini" : `${days} hari lagi`);

/** Peringatan besar di header: barang yang sudah atau dalam 30 hari akan kedaluwarsa. Hilang sendiri setelah barangnya ditangani. */
export default function ExpiryAlert() {
    const { expiryAlert } = usePage().props;
    if (!expiryAlert) return null;
    const { expired, soon, items, href } = expiryAlert;
    const rest = expired + soon - items.length;

    return (
        <div
            role="alert"
            className={`flex flex-shrink-0 flex-wrap items-center gap-x-4 gap-y-2 px-4 py-3 text-white print:hidden lg:px-6 ${expired ? "bg-red-700" : "bg-orange-700"}`}
        >
            <IconAlertTriangle size={32} className="flex-shrink-0" aria-hidden="true" />
            <div className="min-w-0 flex-1 basis-60">
                <p className="text-base font-bold sm:text-lg">
                    {[expired > 0 && `${expired} barang SUDAH KEDALUWARSA`, soon > 0 && `${soon} barang akan kedaluwarsa dalam 30 hari`].filter(Boolean).join(" · ")}
                </p>
                <p className="line-clamp-2 text-sm">
                    {items.map((i) => `${i.title} (${i.date}, ${sisa(i.days)}, ${i.stock} unit)`).join("; ")}
                    {rest > 0 && `; dan ${rest} barang lainnya`}
                </p>
            </div>
            {href && (
                <Link href={href} className="flex-shrink-0 rounded-lg bg-white px-4 py-2 text-sm font-semibold text-slate-900 hover:opacity-90 dark:bg-white dark:text-slate-900">
                    Lihat barangnya
                </Link>
            )}
        </div>
    );
}
