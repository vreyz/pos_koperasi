import React, { useMemo } from "react";
import { router, useForm } from "@inertiajs/react";
import PosDialog from "@/Components/POS/PosDialog";
import { Field, btn, inputClass, rupiah } from "@/Components/Cooperative/ui";
import { MoneyInput, SearchSelect } from "@/Components/Cooperative/inputs";
import { KINDS, fmtQty } from "@/Components/Consignment/Flow";

const WarehouseSelect = ({ warehouses, value, onChange }) => (
    <select className={inputClass} value={value} onChange={(e) => onChange(e.target.value)}>
        {warehouses.map((w) => <option key={w.id} value={w.id}>{w.name}</option>)}
    </select>
);

/** Titip masuk (in) atau ditarik penitip (out). Yang terjual tercatat sendiri dari kasir. */
export function MoveDialog({ consignor, type, product, products, warehouses, today, onClose }) {
    const form = useForm({ product_id: product?.id || "", warehouse_id: product?.warehouses.find((w) => w.stock > 0)?.id || warehouses[0]?.id || "", type, qty: 1, date: today, note: "" });
    const options = useMemo(() => products.map((p) => ({ value: p.id, label: p.title, sub: `sisa ${fmtQty(p.stock)}` })), [products]);
    const picked = products.find((p) => p.id === form.data.product_id);
    const here = picked?.warehouses.find((w) => String(w.id) === String(form.data.warehouse_id))?.stock ?? 0;
    const out = type === "out";

    return (
        <PosDialog title={out ? "Ditarik penitip" : "Titip masuk"} keepOpen onClose={onClose}>
            <form className="space-y-3" onSubmit={(e) => { e.preventDefault(); form.post(route("consignments.moves.store", consignor.id), { preserveScroll: true, preserveState: true, onSuccess: onClose }); }}>
                <p className={`rounded-lg px-3 py-2 text-sm ${KINDS[type].bg} ${KINDS[type].text}`}>
                    {out ? "Barang kembali ke penitip dan tidak dibayar. Barang yang terjual jangan dicatat di sini, sudah otomatis dari kasir." : "Barang datang dari penitip. Stok bertambah, belum menjadi hutang sampai terjual."}
                </p>
                <Field label="Barang" error={form.errors.product_id}><SearchSelect options={options} value={form.data.product_id} onChange={(v) => form.setData("product_id", v)} placeholder="Pilih barang titipan…" /></Field>
                <Field label="Gudang/outlet" hint={picked ? `Stok di sini ${fmtQty(here)}` : null}><WarehouseSelect warehouses={warehouses} value={form.data.warehouse_id} onChange={(v) => form.setData("warehouse_id", v)} /></Field>
                <div className="grid grid-cols-2 gap-2">
                    <Field label="Jumlah" error={form.errors.qty}><input type="number" min="1" max={out && picked ? Math.max(1, here) : undefined} className={inputClass} value={form.data.qty} onChange={(e) => form.setData("qty", e.target.value)} /></Field>
                    <Field label="Tanggal" error={form.errors.date}><input type="date" className={inputClass} value={form.data.date} onChange={(e) => form.setData("date", e.target.value)} /></Field>
                </div>
                {out && here > 1 && <button type="button" className="text-sm font-medium text-primary-600 hover:underline dark:text-primary-400" onClick={() => form.setData("qty", here)}>Tarik semua ({fmtQty(here)})</button>}
                <Field label="Catatan"><input className={inputClass} value={form.data.note} onChange={(e) => form.setData("note", e.target.value)} placeholder={out ? "mis. rusak, diganti barang baru" : ""} /></Field>
                <button type="submit" className={btn.primary} disabled={form.processing || !form.data.product_id}>{out ? "Simpan penarikan" : "Simpan titip masuk"}</button>
            </form>
        </PosDialog>
    );
}

export function PriceDialog({ consignor, product, onClose }) {
    const form = useForm({ buy_price: product.buy_price, sell_price: product.sell_price });
    const detach = () => confirm(`Lepaskan ${product.title} dari daftar titipan? Penjualan berikutnya dianggap barang koperasi.`)
        && router.post(route("consignments.products.attach", consignor.id), { product_id: product.id, detach: true }, { preserveScroll: true, onSuccess: onClose });

    return (
        <PosDialog title={product.title} keepOpen onClose={onClose}>
            <form className="space-y-3" onSubmit={(e) => { e.preventDefault(); form.put(route("consignments.products.price", [consignor.id, product.id]), { preserveScroll: true, onSuccess: onClose }); }}>
                <div className="grid grid-cols-2 gap-2">
                    <Field label="Harga titip" error={form.errors.buy_price} hint="Dibayar ke penitip per unit terjual"><MoneyInput value={form.data.buy_price} onChange={(v) => form.setData("buy_price", v)} /></Field>
                    <Field label="Harga jual" error={form.errors.sell_price} hint={`Komisi ${rupiah(form.data.sell_price - form.data.buy_price)} per unit`}><MoneyInput value={form.data.sell_price} onChange={(v) => form.setData("sell_price", v)} /></Field>
                </div>
                <p className="text-xs text-slate-500">Berlaku untuk penjualan berikutnya.</p>
                <div className="flex flex-wrap justify-between gap-2">
                    <button type="submit" className={btn.primary} disabled={form.processing}>Simpan harga</button>
                    <button type="button" className={btn.secondary} onClick={detach}>Lepas dari titipan</button>
                </div>
            </form>
        </PosDialog>
    );
}

export function AddProductDialog({ consignor, categories, warehouses, otherProducts, today, onClose }) {
    const add = useForm({ title: "", barcode: "", category_id: categories[0]?.id || "", buy_price: 0, sell_price: 0, qty: 0, warehouse_id: warehouses[0]?.id || "", date: today });
    const attach = useForm({ product_id: "" });
    const options = useMemo(() => otherProducts.map((p) => ({ value: p.id, label: p.title, sub: p.barcode })), [otherProducts]);

    return (
        <PosDialog title="Tambah barang titipan" keepOpen onClose={onClose}>
            <form className="space-y-3" onSubmit={(e) => { e.preventDefault(); add.post(route("consignments.products.store", consignor.id), { preserveScroll: true, preserveState: true, onSuccess: onClose }); }}>
                <Field label="Nama barang" error={add.errors.title}><input className={inputClass} value={add.data.title} onChange={(e) => add.setData("title", e.target.value)} required /></Field>
                <div className="grid grid-cols-2 gap-2">
                    <Field label="Barcode" error={add.errors.barcode}><input className={inputClass} value={add.data.barcode} onChange={(e) => add.setData("barcode", e.target.value)} placeholder="Kosong = otomatis" /></Field>
                    <Field label="Kategori" error={add.errors.category_id}>
                        <select className={inputClass} value={add.data.category_id} onChange={(e) => add.setData("category_id", e.target.value)}>
                            {categories.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}
                        </select>
                    </Field>
                    <Field label="Harga titip" error={add.errors.buy_price}><MoneyInput value={add.data.buy_price} onChange={(v) => add.setData("buy_price", v)} /></Field>
                    <Field label="Harga jual" error={add.errors.sell_price}><MoneyInput value={add.data.sell_price} onChange={(v) => add.setData("sell_price", v)} /></Field>
                    <Field label="Jumlah dititip" error={add.errors.qty}><input type="number" min="0" className={inputClass} value={add.data.qty} onChange={(e) => add.setData("qty", e.target.value)} /></Field>
                    <Field label="Gudang/outlet"><WarehouseSelect warehouses={warehouses} value={add.data.warehouse_id} onChange={(v) => add.setData("warehouse_id", v)} /></Field>
                </div>
                <button type="submit" className={btn.primary} disabled={add.processing}>Tambah barang</button>
            </form>
            <form className="mt-4 space-y-2 border-t border-slate-200 pt-3 dark:border-slate-800" onSubmit={(e) => { e.preventDefault(); attach.post(route("consignments.products.attach", consignor.id), { preserveScroll: true, preserveState: true, onSuccess: onClose }); }}>
                <Field label="Atau tandai barang yang sudah ada" error={attach.errors.product_id} hint="Harga beli barang dipakai sebagai harga titip."><SearchSelect options={options} value={attach.data.product_id} onChange={(v) => attach.setData("product_id", v)} placeholder="Cari barang…" /></Field>
                <button type="submit" className={btn.secondary} disabled={attach.processing || !attach.data.product_id}>Tandai sebagai titipan</button>
            </form>
        </PosDialog>
    );
}

export function ConsignorDialog({ consignor, onClose }) {
    const form = useForm({ name: consignor.name, customer_id: consignor.customer_id, phone: consignor.phone || "", bank_name: consignor.bank_name || "", bank_account: consignor.bank_account || "", account_holder: consignor.account_holder || "", notes: consignor.notes || "", is_active: consignor.is_active });
    const text = (key, label) => <Field label={label} error={form.errors[key]}><input className={inputClass} value={form.data[key]} onChange={(e) => form.setData(key, e.target.value)} /></Field>;

    return (
        <PosDialog title="Data penitip" keepOpen onClose={onClose}>
            <form className="space-y-3" onSubmit={(e) => { e.preventDefault(); form.put(route("consignments.update", consignor.id), { preserveScroll: true, onSuccess: onClose }); }}>
                {text("name", "Nama")}
                {text("phone", "Telepon")}
                <div className="grid grid-cols-2 gap-2">{text("bank_name", "Bank")}{text("bank_account", "No. rekening")}</div>
                {text("account_holder", "Nama pemilik rekening")}
                <label className="flex items-center gap-2 text-sm text-slate-700 dark:text-slate-300"><input type="checkbox" checked={!!form.data.is_active} onChange={(e) => form.setData("is_active", e.target.checked)} /> Penitip aktif</label>
                <button type="submit" className={btn.primary} disabled={form.processing}>Simpan data penitip</button>
            </form>
        </PosDialog>
    );
}
