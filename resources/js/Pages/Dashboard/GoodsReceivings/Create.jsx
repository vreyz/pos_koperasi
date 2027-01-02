import React, { useState } from "react";
import DashboardLayout from "@/Layouts/DashboardLayout";
import { Head, Link, useForm, usePage } from "@inertiajs/react";
import Button from "@/Components/Dashboard/Button";
import { useFlashToasts } from "@/Components/Cooperative/ui";
import {
    IconArrowLeft,
    IconTruckDelivery,
} from "@tabler/icons-react";
import toast from "react-hot-toast";

export default function Create({ orders }) {
    useFlashToasts();
    const { data, setData, post, transform, processing, errors } = useForm({
        purchase_order_id: "",
        supplier_invoice: "",
        notes: "",
        items: [],
    });

    const [selectedPoId, setSelectedPoId] = useState("");
    const selectedOrder = orders.find((o) => o.id === Number(selectedPoId));

    const selectPO = (poId) => {
        setSelectedPoId(poId);
        const order = orders.find((o) => o.id === Number(poId));
        if (order) {
            const initialItems = order.items
                .filter((item) => {
                    const outstanding = item.qty_ordered - (item.qty_received || 0);
                    return outstanding > 0;
                })
                .map((item) => ({
                    purchase_order_item_id: item.id,
                    product_title: item.product?.title || "Produk #" + item.product_id,
                    product_sku: item.product?.sku || "-",
                    qty_ordered: item.qty_ordered,
                    qty_received_already: item.qty_received || 0,
                    outstanding: item.qty_ordered - (item.qty_received || 0),
                    qty_received: item.qty_ordered - (item.qty_received || 0),
                    unit_price: Number(item.unit_price) || 0,
                    sell_price: Number(item.product?.sell_price) || 0,
                    no_expiry: Boolean(item.product?.no_expiry),
                    expired_at: "",
                    notes: "",
                }));
            setData({
                purchase_order_id: poId,
                supplier_invoice: data.supplier_invoice,
                notes: "",
                items: initialItems,
            });
        }
    };

    const change = (index, values) => setData("items", data.items.map((item, i) => (i === index ? { ...item, ...values } : item)));
    const isSplit = (index) => index > 0 && data.items[index - 1].purchase_order_item_id === data.items[index].purchase_order_item_id;

    const updateQty = (index, value) => {
        const item = data.items[index];
        const others = data.items.reduce((sum, row, i) => sum + (i !== index && row.purchase_order_item_id === item.purchase_order_item_id ? row.qty_received : 0), 0);
        change(index, { qty_received: Math.max(0, Math.min(parseInt(value) || 0, item.outstanding - others)) });
    };

    // Barang yang sama dengan tanggal kedaluwarsa lain = lot lain: baris baru di bawahnya.
    const addLot = (index) => setData("items", [
        ...data.items.slice(0, index + 1),
        { ...data.items[index], qty_received: 0, expired_at: "", notes: "" },
        ...data.items.slice(index + 1),
    ]);

    const total = data.items.reduce((sum, item) => sum + item.qty_received * (Number(item.unit_price) || 0), 0);

    const submit = (e) => {
        e.preventDefault();
        if (!data.purchase_order_id) {
            toast.error("Pilih purchase order terlebih dahulu.");
            return;
        }
        if (!data.items.some((item) => item.qty_received > 0)) {
            toast.error("Terima minimal satu item.");
            return;
        }
        transform((form) => ({
            ...form,
            items: form.items.filter((item) => item.qty_received > 0).map(({ purchase_order_item_id, qty_received, unit_price, expired_at, notes }) => ({
                purchase_order_item_id, qty_received, unit_price, expired_at, notes,
            })),
        }));
        post(route("goods-receivings.store"), {
            onError: () => toast.error("Gagal mencatat penerimaan"),
            preserveScroll: true,
        });
    };

    return (
        <>
            <Head title="Terima Barang" />
            <div className="mb-6">
                <Link
                    href={route("goods-receivings.index")}
                    className="mb-3 inline-flex items-center gap-2 text-sm text-slate-500 hover:text-primary-600"
                >
                    <IconArrowLeft size={16} />
                    Kembali ke daftar penerimaan
                </Link>
                <h1 className="flex items-center gap-2 text-2xl font-bold text-slate-900 dark:text-white">
                    <IconTruckDelivery size={28} className="text-primary-500" />
                    Terima Barang
                </h1>
            </div>

            <form onSubmit={submit} className="max-w-6xl">
                <div className="space-y-6">
                    <div className="rounded-2xl border border-slate-200 bg-white p-5 dark:border-slate-800 dark:bg-slate-900">
                        <h2 className="mb-4 text-lg font-semibold text-slate-900 dark:text-white">Pilih Purchase Order</h2>
                        <select
                            value={selectedPoId}
                            onChange={(e) => selectPO(e.target.value)}
                            className="h-11 w-full rounded-xl border border-slate-200 bg-slate-50 px-3 text-sm text-slate-800 outline-none transition focus:border-primary-500 focus:ring-2 focus:ring-primary-500/20 dark:border-slate-700 dark:bg-slate-800 dark:text-slate-200"
                        >
                            <option value="">Pilih PO yang sudah dipesan...</option>
                            {orders.map((order) => (
                                <option key={order.id} value={order.id}>
                                    {order.document_number} - {order.supplier?.name || "Tanpa Supplier"}
                                </option>
                            ))}
                        </select>
                        {errors.purchase_order_id && <p className="mt-1 text-xs text-danger-500">{errors.purchase_order_id}</p>}
                        <label htmlFor="supplier-invoice" className="mb-1 mt-4 block text-sm font-semibold text-slate-700 dark:text-slate-200">No. nota pemasok</label>
                        <input
                            id="supplier-invoice"
                            type="text"
                            maxLength={100}
                            value={data.supplier_invoice}
                            onChange={(e) => setData("supplier_invoice", e.target.value)}
                            placeholder="Nomor invoice/nota dari pemasok (opsional)"
                            className="h-11 w-full rounded-xl border border-slate-200 bg-slate-50 px-3 text-sm text-slate-800 outline-none transition focus:border-primary-500 focus:ring-2 focus:ring-primary-500/20 dark:border-slate-700 dark:bg-slate-800 dark:text-slate-200"
                        />
                    </div>

                    {selectedOrder && data.items.length > 0 && (
                        <div className="rounded-2xl border border-slate-200 bg-white p-5 dark:border-slate-800 dark:bg-slate-900">
                            <h2 className="mb-4 text-lg font-semibold text-slate-900 dark:text-white">
                                Item Diterima
                            </h2>
                            <p className="-mt-2 mb-4 text-sm text-slate-500">
                                Satu baris menjadi satu lot dengan satu harga beli dan satu tanggal kedaluwarsa. Nomor lot dibuat otomatis. Bila tanggalnya lebih dari satu, kurangi qty lalu tekan "+ Tanggal lain".
                            </p>
                            {Object.keys(errors).length > 0 && <p className="mb-3 text-sm text-danger-500">{Object.values(errors)[0]}</p>}
                            <div className="overflow-x-auto">
                                <table className="w-full text-sm">
                                    <thead>
                                        <tr className="border-b border-slate-200 dark:border-slate-700">
                                            <th className="px-3 py-2 text-left font-semibold text-slate-700 dark:text-slate-200">Produk</th>
                                            <th className="px-3 py-2 text-right font-semibold text-slate-700 dark:text-slate-200">Qty PO</th>
                                            <th className="px-3 py-2 text-right font-semibold text-slate-700 dark:text-slate-200">Sudah Diterima</th>
                                            <th className="px-3 py-2 text-right font-semibold text-slate-700 dark:text-slate-200">Sisa</th>
                                            <th className="px-3 py-2 text-right font-semibold text-slate-700 dark:text-slate-200">Qty Diterima</th>
                                            <th className="px-3 py-2 text-right font-semibold text-slate-700 dark:text-slate-200">Harga Beli</th>
                                            <th className="px-3 py-2 text-right font-semibold text-slate-700 dark:text-slate-200">Kedaluwarsa</th>
                                            <th className="px-3 py-2 text-right font-semibold text-slate-700 dark:text-slate-200">Catatan</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {data.items.map((item, index) => (
                                            <tr key={index} className="border-b border-slate-100 align-top dark:border-slate-800">
                                                <td className="px-3 py-3">
                                                    {isSplit(index) ? (
                                                        <button type="button" onClick={() => setData("items", data.items.filter((_, i) => i !== index))} className="text-xs text-danger-500 hover:underline">
                                                            Hapus baris lot ini
                                                        </button>
                                                    ) : (
                                                        <>
                                                            <p className="font-medium text-slate-800 dark:text-slate-200">{item.product_title}</p>
                                                            <p className="text-xs text-slate-500">{item.product_sku}</p>
                                                        </>
                                                    )}
                                                </td>
                                                <td className="px-3 py-3 text-right">{isSplit(index) ? "" : item.qty_ordered}</td>
                                                <td className="px-3 py-3 text-right text-slate-500">{isSplit(index) ? "" : item.qty_received_already}</td>
                                                <td className="px-3 py-3 text-right font-semibold text-warning-600">{isSplit(index) ? "" : item.outstanding}</td>
                                                <td className="px-3 py-3 text-right">
                                                    <input type="number" min="0" aria-label={`Qty diterima ${item.product_title}`} value={item.qty_received}
                                                        onChange={(e) => updateQty(index, e.target.value)} className="h-10 w-20 text-right rounded-lg border border-slate-200 bg-slate-50 px-3 text-sm text-slate-800 outline-none transition focus:border-primary-500 focus:ring-2 focus:ring-primary-500/20 dark:border-slate-700 dark:bg-slate-800 dark:text-slate-200" />
                                                </td>
                                                <td className="px-3 py-3 text-right">
                                                    <input type="number" min="0" step="any" aria-label={`Harga beli ${item.product_title}`} value={item.unit_price}
                                                        onChange={(e) => change(index, { unit_price: e.target.value })} className="h-10 w-28 text-right rounded-lg border border-slate-200 bg-slate-50 px-3 text-sm text-slate-800 outline-none transition focus:border-primary-500 focus:ring-2 focus:ring-primary-500/20 dark:border-slate-700 dark:bg-slate-800 dark:text-slate-200" />
                                                    {item.sell_price > 0 && Number(item.unit_price) > item.sell_price && (
                                                        <p className="mt-1 text-xs text-danger-500">Di atas harga jual {item.sell_price.toLocaleString("id-ID")}</p>
                                                    )}
                                                </td>
                                                <td className="px-3 py-3 text-right">
                                                    <input type="date" aria-label={`Kedaluwarsa ${item.product_title}`} value={item.expired_at}
                                                        onChange={(e) => change(index, { expired_at: e.target.value })} className="h-10 w-36 rounded-lg border border-slate-200 bg-slate-50 px-3 text-sm text-slate-800 outline-none transition focus:border-primary-500 focus:ring-2 focus:ring-primary-500/20 dark:border-slate-700 dark:bg-slate-800 dark:text-slate-200" />
                                                    {item.no_expiry ? (
                                                        <p className="mt-1 text-xs text-slate-500">Tanpa kedaluwarsa</p>
                                                    ) : (
                                                        <button type="button" onClick={() => addLot(index)} className="mt-1 text-xs font-medium text-primary-600 hover:underline">+ Tanggal lain</button>
                                                    )}
                                                </td>
                                                <td className="px-3 py-3 text-right">
                                                    <input type="text" aria-label={`Catatan ${item.product_title}`} value={item.notes || ""} placeholder="-"
                                                        onChange={(e) => change(index, { notes: e.target.value })} className="h-10 w-32 rounded-lg border border-slate-200 bg-slate-50 px-3 text-sm text-slate-800 outline-none transition focus:border-primary-500 focus:ring-2 focus:ring-primary-500/20 dark:border-slate-700 dark:bg-slate-800 dark:text-slate-200" />
                                                </td>
                                            </tr>
                                        ))}
                                    </tbody>
                                    <tfoot>
                                        <tr>
                                            <td colSpan={5} className="px-3 py-3 text-right font-bold text-slate-800 dark:text-slate-200">Total penerimaan</td>
                                            <td colSpan={3} className="px-3 py-3 font-bold text-primary-600 dark:text-primary-400">Rp {total.toLocaleString("id-ID")}</td>
                                        </tr>
                                    </tfoot>
                                </table>
                            </div>
                        </div>
                    )}

                    {selectedOrder && data.items.length > 0 && (
                        <div className="rounded-2xl border border-slate-200 bg-white p-5 dark:border-slate-800 dark:bg-slate-900">
                            <h2 className="mb-4 text-lg font-semibold text-slate-900 dark:text-white">Catatan Penerimaan</h2>
                            <textarea
                                value={data.notes}
                                onChange={(e) => setData("notes", e.target.value)}
                                rows={3}
                                className="w-full rounded-xl border border-slate-200 bg-slate-50 px-4 py-3 text-sm text-slate-800 outline-none transition focus:border-primary-500 focus:ring-2 focus:ring-primary-500/20 dark:border-slate-700 dark:bg-slate-800 dark:text-slate-200"
                                placeholder="Catatan penerimaan barang (opsional)"
                            />
                        </div>
                    )}

                    <div className="flex justify-end gap-3">
                        <Link
                            href={route("goods-receivings.index")}
                            className="flex h-11 items-center rounded-xl border border-slate-200 bg-white px-6 text-sm font-semibold text-slate-700 transition hover:bg-slate-50 dark:border-slate-700 dark:bg-slate-800 dark:text-slate-300 dark:hover:bg-slate-700"
                        >
                            Batal
                        </Link>
                        {selectedOrder && data.items.length > 0 && (
                            <Button
                                type="submit"
                                icon={<IconTruckDelivery size={18} />}
                                className="bg-success-500 hover:bg-success-600 text-white shadow-lg shadow-success-500/30"
                                label={processing ? "Menyimpan..." : "Konfirmasi Penerimaan"}
                                disabled={processing}
                            />
                        )}
                    </div>
                </div>
            </form>
        </>
    );
}

Create.layout = (page) => <DashboardLayout children={page} />;
