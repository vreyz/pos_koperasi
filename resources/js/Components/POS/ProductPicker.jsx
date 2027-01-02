import React, { useMemo, useRef, useState } from "react";
import { IconCheck, IconLayoutGrid, IconList, IconMinus, IconPackage, IconPlus, IconSearch } from "@tabler/icons-react";
import { rupiah } from "@/Components/Cooperative/ui";
import { getProductImageUrl } from "@/Utils/imageUrl";
import PosDialog from "./PosDialog";

const VIEW_KEY = "pos.daftar-barang.tampilan";
const hasPhoto = (product) => Boolean(product.image) && !product.image.endsWith("default.jpg");
const chip = (active) =>
    `h-8 shrink-0 rounded-full border px-3 text-sm font-medium ${
        active
            ? "border-primary-600 bg-primary-600 text-white"
            : "border-slate-300 text-slate-700 hover:border-primary-500 dark:border-slate-700 dark:text-slate-300"
    }`;

function Photo({ product, className }) {
    return (
        <span className={`flex shrink-0 items-center justify-center overflow-hidden bg-slate-100 text-slate-400 dark:bg-slate-800 ${className}`}>
            {hasPhoto(product) ? <img src={getProductImageUrl(product.image)} alt="" loading="lazy" className="h-full w-full object-cover" /> : <IconPackage size={22} />}
        </span>
    );
}

function Stepper({ name, qty, max, onChange }) {
    const button = "flex h-8 w-8 items-center justify-center rounded-md border border-slate-300 bg-white text-slate-700 disabled:opacity-40 dark:border-slate-600 dark:bg-slate-900 dark:text-slate-200";
    return (
        <span className="flex items-center gap-1">
            <button type="button" aria-label={`Kurangi ${name}`} onClick={() => onChange(qty - 1)} className={button}><IconMinus size={14} /></button>
            <input
                type="text"
                inputMode="numeric"
                aria-label={`Jumlah ${name}`}
                value={qty}
                onFocus={(event) => event.target.select()}
                onChange={(event) => onChange(Number(event.target.value.replace(/\D/g, "")) || 1)}
                className="h-8 w-11 rounded-md border border-slate-300 bg-white p-0 text-center text-sm font-semibold tabular-nums text-slate-900 dark:border-slate-600 dark:bg-slate-900 dark:text-white"
            />
            <button type="button" aria-label={`Tambah ${name}`} disabled={qty >= max} onClick={() => onChange(qty + 1)} className={button}><IconPlus size={14} /></button>
        </span>
    );
}

/** Daftar semua barang: pilih beberapa sekaligus, baru dimasukkan ke belanja. */
export default function ProductPicker({ index, items, onAdd, onClose }) {
    const [query, setQuery] = useState("");
    const [filter, setFilter] = useState("all");
    const [view, setView] = useState(() => (localStorage.getItem(VIEW_KEY) === "list" ? "list" : "grid"));
    const [picks, setPicks] = useState({}); // id barang → { choice, qty }; satu baris belanja hanya memuat satu satuan
    const searchRef = useRef(null);

    const categories = useMemo(() => [...new Set(index.choices.map(({ product }) => product.category).filter(Boolean))].sort(), [index]);
    const withPhotos = useMemo(() => index.choices.some(({ product }) => hasPhoto(product)), [index]);
    const inCart = useMemo(() => {
        const counts = new Map(); // menu harga bebas bisa lebih dari satu baris
        items.forEach((item) => counts.set(item.product_id, (counts.get(item.product_id) ?? 0) + Number(item.qty)));
        return counts;
    }, [items]);

    const picked = Object.values(picks);
    const total = picked.reduce((sum, { choice, qty }) => sum + Number(choice.price) * qty, 0);
    const isPicked = (choice) => picks[choice.product.id]?.choice.key === choice.key;

    const shown = useMemo(() => {
        const words = query.trim().toLowerCase().split(/\s+/).filter(Boolean);
        return index.choices.filter((choice) => {
            const { product, code } = choice;
            if (filter === "picked" && picks[product.id]?.choice.key !== choice.key) return false;
            if (filter.startsWith("category:") && product.category !== filter.slice(9)) return false;
            const haystack = `${product.title} ${code ?? ""}`.toLowerCase();
            return words.every((word) => haystack.includes(word));
        });
    }, [index, query, filter, filter === "picked" ? picks : null]);

    const maxQty = ({ product, unit }) =>
        product.is_kantin ? Infinity : Math.max(0, Math.floor(Number(product.stock) / (unit?.conversion_factor || 1)) - (inCart.get(product.id) ?? 0));

    const setQty = (choice, qty) =>
        setPicks((now) => {
            const next = { ...now };
            const allowed = Math.min(qty, maxQty(choice));
            if (allowed > 0) next[choice.product.id] = { choice, qty: allowed };
            else delete next[choice.product.id];
            return next;
        });
    const toggle = (choice) => setQty(choice, isPicked(choice) ? 0 : 1);

    const changeView = (value) => {
        setView(value);
        localStorage.setItem(VIEW_KEY, value);
    };

    // Scan atau Enter di kotak cari: barang langsung terpilih, scan lagi menambah jumlahnya.
    const handleEnter = (event) => {
        if (event.key !== "Enter") return;
        event.preventDefault();
        const choice = index.find(query) ?? (query.trim() && shown.length === 1 ? shown[0] : null);
        if (!choice) return;
        setQty(choice, (isPicked(choice) ? picks[choice.product.id].qty : 0) + 1);
        setQuery("");
    };

    const submit = () => {
        onAdd(picked);
        onClose();
    };

    const toolbar = (
        <div className="space-y-2 border-b border-slate-200 p-3 dark:border-slate-800">
            <div className="flex gap-2">
                <div className="relative min-w-0 flex-1">
                    <IconSearch size={18} className="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-slate-400" />
                    <input
                        ref={searchRef}
                        type="text"
                        autoFocus={window.matchMedia("(pointer: fine)").matches}
                        value={query}
                        onChange={(event) => setQuery(event.target.value)}
                        onKeyDown={handleEnter}
                        autoComplete="off"
                        aria-label="Cari barang di daftar"
                        placeholder="Cari nama atau kode barang"
                        className="h-10 w-full rounded-lg border border-slate-300 bg-white pl-10 pr-3 text-sm text-slate-900 placeholder-slate-400 focus:border-primary-500 focus:ring-2 focus:ring-primary-500/20 dark:border-slate-700 dark:bg-slate-900 dark:text-white"
                    />
                </div>
                <div className="flex overflow-hidden rounded-lg border border-slate-300 dark:border-slate-700">
                    {[["grid", "Tampilan kotak", IconLayoutGrid], ["list", "Tampilan daftar", IconList]].map(([value, name, Icon]) => (
                        <button key={value} type="button" aria-label={name} title={name} aria-pressed={view === value} onClick={() => changeView(value)} className={`flex h-10 w-10 items-center justify-center ${view === value ? "bg-primary-600 text-white" : "text-slate-500 hover:bg-slate-100 dark:hover:bg-slate-800"}`}>
                            <Icon size={18} />
                        </button>
                    ))}
                </div>
            </div>
            <div className="flex gap-2 overflow-x-auto pb-1">
                <button type="button" onClick={() => setFilter("all")} className={chip(filter === "all")}>Semua</button>
                {(picked.length > 0 || filter === "picked") && <button type="button" onClick={() => setFilter("picked")} className={chip(filter === "picked")}>Dipilih ({picked.length})</button>}
                {categories.map((name) => <button key={name} type="button" onClick={() => setFilter(`category:${name}`)} className={chip(filter === `category:${name}`)}>{name}</button>)}
            </div>
        </div>
    );

    const footer = (
        <div className="flex items-center gap-3 border-t border-slate-200 p-3 dark:border-slate-800">
            <div className="min-w-0 flex-1">
                <p className="text-xs text-slate-500 dark:text-slate-400">{picked.length ? `${picked.length} barang dipilih` : "Klik barang untuk memilih"}</p>
                <p className="truncate text-lg font-bold tabular-nums text-slate-900 dark:text-white">{rupiah(total)}</p>
            </div>
            {picked.length > 0 && <button type="button" onClick={() => { setPicks({}); setFilter("all"); }} className="h-11 rounded-lg px-3 text-sm font-medium text-slate-600 hover:bg-slate-100 dark:text-slate-300 dark:hover:bg-slate-800">Kosongkan</button>}
            <button type="button" disabled={!picked.length} onClick={submit} className="h-11 rounded-lg bg-primary-600 px-4 text-sm font-semibold text-white hover:bg-primary-700 disabled:opacity-40">Masukkan<span className="hidden sm:inline"> ke belanja</span></button>
        </div>
    );

    return (
        <PosDialog title="Daftar Barang" onClose={onClose} size="full" keepOpen={picked.length > 0} toolbar={toolbar} footer={footer}>
            <div className={view === "grid" ? "grid grid-cols-2 gap-2 sm:grid-cols-3 md:grid-cols-4 lg:grid-cols-5" : "divide-y divide-slate-200 dark:divide-slate-800"}>
                {shown.map((choice) => {
                    const { product, unit } = choice;
                    const active = isPicked(choice);
                    const max = maxQty(choice);
                    const name = `${product.title}${unit ? ` (${unit.code})` : ""}`;
                    const cartQty = inCart.get(product.id);
                    const notes = [!product.is_kantin && `stok ${product.stock}`, cartQty && `di belanja ${cartQty}`].filter(Boolean).join(" · ");
                    const tone = active ? "bg-primary-50 dark:bg-primary-500/30" : "hover:bg-slate-50 dark:hover:bg-slate-800";
                    const stepper = active && <Stepper name={name} qty={picks[product.id].qty} max={max} onChange={(qty) => setQty(choice, qty)} />;
                    const check = (
                        <span className={`flex h-5 w-5 shrink-0 items-center justify-center rounded border ${active ? "border-primary-600 bg-primary-600 text-white" : "border-slate-300 dark:border-slate-600"}`}>
                            {active && <IconCheck size={14} stroke={3} />}
                        </span>
                    );

                    return view === "grid" ? (
                        <div key={choice.key} className={`flex flex-col overflow-hidden rounded-lg border ${active ? "border-primary-500" : "border-slate-200 dark:border-slate-700"} ${tone}`}>
                            <button type="button" aria-pressed={active} disabled={!active && max < 1} onClick={() => toggle(choice)} className="flex flex-1 flex-col text-left disabled:opacity-50">
                                {withPhotos && <Photo product={product} className="h-24 w-full" />}
                                <span className={`flex w-full flex-1 flex-col p-2 ${active ? "pb-0" : ""}`}>
                                    <span className="flex items-start justify-between gap-2">
                                        <span className="min-w-0 break-words text-sm font-medium leading-tight text-slate-900 dark:text-white">{name}</span>
                                        {check}
                                    </span>
                                    {!active && (
                                        <span className="mt-auto block h-10 pt-1 leading-tight">
                                            <span className="block text-sm font-semibold tabular-nums text-slate-900 dark:text-white">{product.open_price ? "Isi harga" : rupiah(choice.price)}</span>
                                            <span className="text-xs text-slate-500 dark:text-slate-400">{notes}</span>
                                        </span>
                                    )}
                                </span>
                            </button>
                            {/* Menggantikan harga di tinggi yang sama, supaya kotak di bawahnya tidak bergeser saat dipilih. */}
                            {active && <div className="flex h-12 items-center justify-center">{stepper}</div>}
                        </div>
                    ) : (
                        <div key={choice.key} className={`flex items-center gap-2 pr-2 ${tone}`}>
                            <button type="button" aria-pressed={active} disabled={!active && max < 1} onClick={() => toggle(choice)} className="flex min-h-12 min-w-0 flex-1 items-center gap-3 px-2 py-1.5 text-left disabled:opacity-50">
                                {check}
                                {withPhotos && <Photo product={product} className="h-10 w-10 rounded" />}
                                <span className="min-w-0 flex-1">
                                    <span className="block truncate text-sm font-medium text-slate-900 dark:text-white">{name}</span>
                                    <span className="block text-xs text-slate-500 dark:text-slate-400">{notes}</span>
                                </span>
                                <span className="shrink-0 text-sm font-semibold tabular-nums text-slate-900 dark:text-white">{product.open_price ? "Isi harga" : rupiah(choice.price)}</span>
                            </button>
                            {stepper}
                        </div>
                    );
                })}
            </div>
            {!shown.length && <p className="py-10 text-center text-sm text-slate-500">{filter === "picked" ? "Belum ada barang dipilih." : "Barang tidak ada, atau stoknya habis."}</p>}
        </PosDialog>
    );
}
