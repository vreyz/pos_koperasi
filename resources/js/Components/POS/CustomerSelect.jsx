import React, { useEffect, useMemo, useRef, useState } from "react";
import { router } from "@inertiajs/react";
import axios from "axios";
import toast from "react-hot-toast";
import { IconCrown, IconUser, IconUserPlus, IconX } from "@tabler/icons-react";
import { CustomerHistoryButton } from "./CustomerHistoryPanel";
import AddCustomerModal from "./AddCustomerModal";

const LIMIT = 30;

/** Pelanggan satu baris. Kosong berarti "Umum"; hanya potong gaji dan nota yang wajib memilih nama. */
export default function CustomerSelect({ customers = [], selected, onSelect, open, onOpenChange, error, required, tierOptions = [] }) {
    const [search, setSearch] = useState("");
    const [active, setActive] = useState(0);
    const [showAddModal, setShowAddModal] = useState(false);
    const box = useRef(null);

    const results = useMemo(() => {
        const words = search.trim().toLowerCase().split(/\s+/).filter(Boolean);
        return customers
            .filter((customer) => {
                const haystack = `${customer.name ?? ""} ${customer.no_telp ?? ""} ${customer.member_code ?? ""}`.toLowerCase();
                return words.every((word) => haystack.includes(word));
            })
            .slice(0, LIMIT);
    }, [customers, search]);

    useEffect(() => setActive(0), [search]);
    useEffect(() => {
        if (!open) {
            setSearch("");
            return;
        }
        const close = (event) => !box.current?.contains(event.target) && onOpenChange(false);
        document.addEventListener("mousedown", close);
        return () => document.removeEventListener("mousedown", close);
    }, [open]);

    const choose = (customer) => {
        onSelect(customer);
        onOpenChange(false);
    };

    const handleKeyDown = (event) => {
        if (event.key === "Enter") {
            event.preventDefault();
            if (results[active]) choose(results[active]);
        } else if (event.key === "Escape") {
            onOpenChange(false);
        } else if (event.key === "ArrowDown" || event.key === "ArrowUp") {
            event.preventDefault();
            const step = event.key === "ArrowDown" ? 1 : -1;
            setActive((now) => Math.min(results.length - 1, Math.max(0, now + step)));
        }
    };

    const upgrade = async () => {
        try {
            const { data } = await axios.post(route("customers.upgrade-member", selected.id), { loyalty_tier: tierOptions[0]?.value || "regular" });
            if (data.success) {
                onSelect(data.customer);
                router.reload({ only: ["customers"] });
            }
        } catch {
            toast.error("Gagal menjadikan member");
        }
    };

    const icon = "flex h-9 w-9 shrink-0 items-center justify-center rounded-lg border border-slate-200 text-slate-500 hover:bg-slate-100 dark:border-slate-700 dark:text-slate-300 dark:hover:bg-slate-800";

    return (
        <div ref={box} className="relative" data-tour="pos-customer">
            <div className="flex items-center gap-1.5">
                <button
                    type="button"
                    onClick={() => onOpenChange(!open)}
                    className={`flex h-9 min-w-0 flex-1 items-center gap-2 rounded-lg border px-3 text-left text-sm ${required && !selected ? "border-amber-500 bg-amber-50 dark:bg-amber-950/30" : "border-slate-300 bg-white dark:border-slate-700 dark:bg-slate-900"}`}
                >
                    <IconUser size={16} className="shrink-0 text-slate-400" />
                    <span className={`min-w-0 flex-1 truncate ${selected ? "font-medium text-slate-900 dark:text-white" : "text-slate-600 dark:text-slate-300"}`}>
                        {selected ? selected.name : required ? "Pilih pelanggan dulu" : "Umum"}
                    </span>
                    <kbd className="hidden rounded bg-slate-100 px-1.5 py-0.5 text-[11px] font-semibold text-slate-500 dark:bg-slate-800 lg:block">F3</kbd>
                </button>
                {selected && <button type="button" title="Kembali ke Umum" aria-label="Kembali ke Umum" onClick={() => onSelect(null)} className={icon}><IconX size={16} /></button>}
                {selected && <CustomerHistoryButton customerId={selected.id} customerName={selected.name} className={icon} />}
                {selected && !selected.is_loyalty_member && <button type="button" title="Jadikan member" aria-label="Jadikan member" onClick={upgrade} className={icon}><IconCrown size={16} /></button>}
                {!selected && <button type="button" title="Tambah pelanggan baru" aria-label="Tambah pelanggan baru" onClick={() => setShowAddModal(true)} className={icon}><IconUserPlus size={16} /></button>}
            </div>
            {error && <p className="mt-1 text-xs text-danger-600">{error}</p>}

            {open && (
                <div className="absolute inset-x-0 top-full z-40 mt-1 rounded-lg border border-slate-200 bg-white shadow-xl dark:border-slate-700 dark:bg-slate-900">
                    <input
                        autoFocus
                        type="text"
                        value={search}
                        onChange={(event) => setSearch(event.target.value)}
                        onKeyDown={handleKeyDown}
                        aria-label="Cari pelanggan"
                        placeholder="Nama, telepon, atau nomor anggota"
                        className="h-10 w-full rounded-t-lg border-0 border-b border-slate-200 bg-transparent px-3 text-sm text-slate-900 focus:ring-0 dark:border-slate-700 dark:text-white"
                    />
                    <ul className="max-h-64 overflow-y-auto py-1">
                        {results.map((customer, i) => (
                            <li key={customer.id}>
                                <button
                                    type="button"
                                    onMouseEnter={() => setActive(i)}
                                    onClick={() => choose(customer)}
                                    className={`flex w-full items-baseline gap-2 px-3 py-1.5 text-left text-sm ${i === active ? "bg-primary-50 dark:bg-primary-500/30" : ""}`}
                                >
                                    <span className="min-w-0 flex-1 truncate text-slate-900 dark:text-white">{customer.name}</span>
                                    <span className="shrink-0 text-xs text-slate-500">{customer.member_code || customer.no_telp}</span>
                                </button>
                            </li>
                        ))}
                        {!results.length && (
                            <li className="px-3 py-2 text-sm text-slate-500">
                                Tidak ditemukan.{" "}
                                <button type="button" onClick={() => { onOpenChange(false); setShowAddModal(true); }} className="font-medium text-primary-600 hover:underline dark:text-primary-400">Tambah pelanggan baru</button>
                            </li>
                        )}
                    </ul>
                </div>
            )}

            <AddCustomerModal
                isOpen={showAddModal}
                onClose={() => setShowAddModal(false)}
                onSuccess={(customer) => {
                    setShowAddModal(false);
                    router.reload({ only: ["customers"] });
                    onSelect(customer);
                }}
                tierOptions={tierOptions}
            />
        </div>
    );
}
