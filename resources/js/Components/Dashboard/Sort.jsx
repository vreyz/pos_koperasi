import React, { useState } from "react";
import { router } from "@inertiajs/react";
import { IconArrowsSort, IconSortAscending, IconSortDescending } from "@tabler/icons-react";

const urlSort = () => {
    const params = new URLSearchParams(window.location.search);
    return { by: params.get("sort") || "", dir: params.get("dir") === "desc" ? "desc" : "asc" };
};

/** Urutkan seluruh data di server (Controller::sorted). by kosong = urutan bawaan halaman. */
const sortOnServer = (by, dir) => {
    const url = new URL(window.location.href);
    url.searchParams.delete("page");
    url.searchParams.set("sort", by); // sengaja tetap ada walau kosong, lihat useKeepListView
    if (by) url.searchParams.set("dir", dir);
    else url.searchParams.delete("dir");
    router.get(url.pathname + url.search, {}, { preserveState: true, preserveScroll: true });
};

/** Klik pertama A→Z, kedua Z→A, ketiga kembali ke urutan bawaan. */
const nextSort = (current, by) =>
    current?.by !== by ? { by, dir: "asc" } : current.dir === "asc" ? { by, dir: "desc" } : { by: "", dir: "asc" };

/**
 * Judul kolom yang bisa diklik untuk mengurutkan.
 * Daftar berhalaman: <SortLink by="title">Produk</SortLink> → diurutkan server, seluruh data.
 * Daftar yang semua barisnya sudah ada di halaman: pakai useRowSort() lalu <SortLink by="title" on={sort} table="items">.
 */
export function SortLink({ by, on, table = "", children }) {
    const current = on ? on.state[table] : urlSort();
    const active = current?.by === by;
    const Icon = !active ? IconArrowsSort : current.dir === "asc" ? IconSortAscending : IconSortDescending;
    const click = () => {
        const next = nextSort(current, by);
        if (on) on.set(table, next);
        else sortOnServer(next.by, next.dir);
    };

    return (
        <button
            type="button"
            onClick={click}
            title="Klik untuk mengurutkan"
            className={`inline-flex items-center gap-1 whitespace-nowrap hover:text-slate-900 dark:hover:text-white ${active ? "text-slate-900 dark:text-white" : ""}`}
            style={{ font: "inherit", letterSpacing: "inherit", textTransform: "inherit" }}
        >
            {children}
            <Icon size={14} className={`shrink-0 ${active ? "text-accent-600 dark:text-accent-400" : "opacity-30"}`} />
        </button>
    );
}

/** Pilihan "Urutkan" untuk daftar berbentuk kartu (tidak punya judul kolom). options: [[kolom, nama], ...] */
export function SortSelect({ options }) {
    const { by, dir } = urlSort();

    return (
        <select
            className="h-9 rounded-xl border border-slate-200 bg-white py-1 pl-3 pr-8 text-sm text-slate-700 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-200"
            value={by ? `${by}:${dir}` : ""}
            onChange={(e) => sortOnServer(...(e.target.value ? e.target.value.split(":") : ["", "asc"]))}
            aria-label="Urutkan"
        >
            <option value="">Urutkan: bawaan</option>
            {options.map(([key, label]) => (
                <React.Fragment key={key}>
                    <option value={`${key}:asc`}>{label} ↑</option>
                    <option value={`${key}:desc`}>{label} ↓</option>
                </React.Fragment>
            ))}
        </select>
    );
}

const read = (row, path) => path.split(".").reduce((value, key) => value?.[key], row);

const compare = (a, b) => {
    const emptyA = a === null || a === undefined || a === "";
    const emptyB = b === null || b === undefined || b === "";
    if (emptyA || emptyB) return emptyA - emptyB;
    if (typeof a === "boolean") return b - a;
    if (!Number.isNaN(Number(a)) && !Number.isNaN(Number(b))) return Number(a) - Number(b);
    return String(a).localeCompare(String(b), "id", { sensitivity: "base", numeric: true });
};

/**
 * Urutan di browser untuk tabel yang semua barisnya sudah ada di halaman. Satu hook cukup untuk beberapa tabel:
 *   const sort = useRowSort();
 *   sort.rows("items", order.items, { subtotal: (r) => r.qty * r.price }).map(...)
 * Kolom tanpa fungsi dibaca dari namanya, mis. "product.title".
 */
export function useRowSort() {
    const [state, setState] = useState({});

    return {
        state,
        set: (table, next) => setState((s) => ({ ...s, [table]: next })),
        rows: (table, rows, values = {}) => {
            const { by, dir } = state[table] || {};
            if (!by || !rows) return rows;
            const value = values[by] || ((row) => read(row, by));
            const sign = dir === "desc" ? -1 : 1;
            return [...rows].sort((a, b) => compare(value(a), value(b)) * sign);
        },
    };
}
