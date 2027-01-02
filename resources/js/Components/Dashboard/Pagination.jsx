import React, { useEffect, useState } from "react";
import { createPortal } from "react-dom";
import { Link, router, usePage } from "@inertiajs/react";
import {
    IconChevronRight,
    IconChevronLeft,
    IconDots,
} from "@tabler/icons-react";

const PER_PAGE_OPTIONS = [10, 50, 100, 500];

/**
 * Pagination — baris halaman yang tetap di bawah layar.
 * Digambar ke #page-footer (DashboardLayout), di luar area yang digulir, jadi tidak ikut ter-scroll.
 * Boleh dipasang tanpa syarat last_page: baris ini menyembunyikan diri bila datanya sedikit.
 */
export default function Pagination({ links }) {
    const { props } = usePage();
    const [footer, setFooter] = useState(null);

    useEffect(() => setFooter(document.getElementById("page-footer")), []);

    const params = new URLSearchParams(window.location.search);
    // Jumlah per halaman yang benar-benar dipakai server, diambil dari data halaman ini sendiri.
    const paginator = Object.values(props).find((p) => p?.links && p.links === links);
    const perPage = Number(paginator?.per_page ?? params.get("per_page")) || 10;

    // Tetap tampil setelah jumlah per halaman diganti, supaya pilihannya bisa dikembalikan.
    if (!links?.length || (links.length <= 3 && !params.has("per_page") && (paginator?.total ?? 0) <= PER_PAGE_OPTIONS[0])) return null;

    const options = [...new Set([...PER_PAGE_OPTIONS, perPage])].sort((a, b) => a - b);

    // Cukup nomor pertama, terakhir, dan tetangga halaman aktif, supaya muat satu baris.
    const activePage = Number(links.find((l) => l.active)?.label) || 1;
    const lastPage = Number(links[links.length - 2]?.label) || 1;
    const items = links.filter((l, i) => {
        if (i === 0 || i === links.length - 1) return true;
        const n = Number(l.label);
        return n === 1 || n === lastPage || Math.abs(n - activePage) <= 1;
    }).flatMap((l, i, all) => {
        const gap = Number(l.label) - Number(all[i - 1]?.label) > 1;
        return gap ? [{ url: null, label: "..." }, l] : [l];
    });

    const toTop = () => document.querySelector("main")?.scrollTo({ top: 0 });

    const changePerPage = (value) => {
        const url = new URL(window.location.href);
        url.searchParams.set("per_page", value);
        url.searchParams.delete("page"); // halaman lama bisa sudah tidak ada
        router.get(url.pathname + url.search, {}, { preserveState: true, preserveScroll: true, onSuccess: toTop });
    };

    const numericLabels = links
        .map((l) => l.label)
        .filter((label) => /^\d+$/.test(label))
        .map(Number);

    const current =
        links.find((l) => l.active && /^\d+$/.test(l.label))?.label || "?";
    const total = numericLabels.length ? Math.max(...numericLabels) : "?";

    const baseBtn =
        "inline-flex items-center justify-center min-w-[34px] h-[34px] text-sm border rounded-lg bg-white text-slate-500 hover:bg-slate-100 dark:bg-slate-950 dark:text-slate-400 dark:hover:bg-slate-900 dark:border-slate-800 transition-colors";
    const activeBtn =
        "border-primary-500 bg-primary-50 text-primary-700 font-semibold dark:bg-primary-950/60 dark:text-primary-300 dark:border-primary-700";
    const disabledBtn = "opacity-40 pointer-events-none";

    const isPrev = (item, i) =>
        i === 0 ||
        item.label.includes("Previous") ||
        item.label.includes("Sebelumnya");
    const isNext = (item, i) =>
        i === items.length - 1 ||
        item.label.includes("Next") ||
        item.label.includes("Berikutnya");
    const isEllipsis = (item) =>
        !item.url && !/^\d+$/.test(item.label) && !isPrev(item, 0) && !isNext(item, links.length - 1);

    const nav = (
        <nav
            aria-label="Pagination"
            className={`flex items-center justify-between gap-3 ${
                footer
                    ? "border-t border-slate-200 bg-white px-3 py-2 dark:border-slate-800 dark:bg-slate-900 md:px-5 lg:px-6"
                    : "mt-4"
            }`}
        >
            <div className="flex items-center gap-3">
                <p className="whitespace-nowrap text-sm text-slate-500 dark:text-slate-400">
                    Halaman <span className="font-medium text-slate-700 dark:text-slate-200">{current}</span> dari{" "}
                    <span className="font-medium text-slate-700 dark:text-slate-200">{total}</span>
                </p>

                <label className="flex items-center gap-1.5 text-sm text-slate-500 dark:text-slate-400">
                    <span className="hidden sm:inline">Tampilkan</span>
                    <select
                        value={perPage}
                        onChange={(e) => changePerPage(e.target.value)}
                        className="py-1 pl-2 pr-8 rounded-lg text-sm border bg-white text-slate-700 dark:bg-slate-950 dark:text-slate-300 dark:border-slate-800 border-slate-200 focus:outline-none focus:ring-0"
                        aria-label="Jumlah data per halaman"
                    >
                        {options.map((n) => <option key={n} value={n}>{n}</option>)}
                    </select>
                    <span className="hidden whitespace-nowrap xl:inline">per halaman</span>
                </label>
            </div>

            <ul className="flex items-center justify-end gap-1.5">
                {items.map((item, i) => {
                    if (isPrev(item, i)) {
                        return item.url ? (
                            <Link
                                key={i}
                                href={item.url}
                                preserveState
                                onSuccess={toTop}
                                className={baseBtn}
                                aria-label="Halaman sebelumnya"
                            >
                                <IconChevronLeft size={18} strokeWidth={1.5} />
                            </Link>
                        ) : (
                            <span
                                key={i}
                                className={`${baseBtn} ${disabledBtn}`}
                                aria-disabled="true"
                                aria-label="Halaman sebelumnya"
                            >
                                <IconChevronLeft size={18} strokeWidth={1.5} />
                            </span>
                        );
                    }

                    if (isNext(item, i)) {
                        return item.url ? (
                            <Link
                                key={i}
                                href={item.url}
                                preserveState
                                onSuccess={toTop}
                                className={baseBtn}
                                aria-label="Halaman berikutnya"
                            >
                                <IconChevronRight size={18} strokeWidth={1.5} />
                            </Link>
                        ) : (
                            <span
                                key={i}
                                className={`${baseBtn} ${disabledBtn}`}
                                aria-disabled="true"
                                aria-label="Halaman berikutnya"
                            >
                                <IconChevronRight size={18} strokeWidth={1.5} />
                            </span>
                        );
                    }

                    if (isEllipsis(item) || !item.url) {
                        return (
                            <span
                                key={i}
                                className={`${baseBtn} ${disabledBtn} max-md:hidden`}
                                aria-disabled="true"
                            >
                                <IconDots size={16} />
                            </span>
                        );
                    }

                    return (
                        <Link
                            key={i}
                            href={item.url}
                            preserveState
                                onSuccess={toTop}
                            aria-current={item.active ? "page" : undefined}
                            className={`${baseBtn} px-2.5 ${item.active ? activeBtn : "max-md:hidden"}`}
                        >
                            {item.label}
                        </Link>
                    );
                })}
            </ul>
        </nav>
    );

    return footer ? createPortal(nav, footer) : nav;
}
