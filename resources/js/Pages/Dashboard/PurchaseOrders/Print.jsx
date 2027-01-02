import React, { useState } from "react";
import InvoiceSheet, { rp } from "@/Components/Cooperative/InvoiceSheet";
import SignerSelect from "@/Components/Cooperative/SignerSelect";

const qty = (q) => Number(q || 0).toLocaleString("id-ID");

/** Cetak Purchase Order untuk pemasok; penanda tangan dipilih di atas lembar. */
export default function Print({ order, date, coop, signers, defaultSigner }) {
    const [signer, setSigner] = useState(defaultSigner || "");
    const total = order.items.reduce((s, r) => s + r.qty_ordered * r.unit_price, 0);

    return (
        <InvoiceSheet
            title="PURCHASE ORDER"
            coop={coop}
            number={order.document_number}
            date={date}
            to={(order.supplier?.name || "-").toUpperCase()}
            signer={signer}
            signerTitle={signers.find((s) => s.name === signer)?.position}
            copies={["Pemasok", "Koperasi"]}
            toolbar={<div className="mr-auto flex items-center gap-2 text-sm">Penanda tangan<div><SignerSelect signers={signers} value={signer} onChange={setSigner} className="w-72 rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm text-black" /></div></div>}
        >
            <table className="iv-table">
                <thead>
                    <tr><th>NO</th><th>SKU</th><th>NAMA BARANG</th><th>JUMLAH</th><th>HARGA SATUAN</th><th>SUBTOTAL</th></tr>
                </thead>
                <tbody>
                    {order.items.map((r, i) => (
                        <tr key={r.id}>
                            <td className="ctr">{i + 1}</td>
                            <td>{r.product?.sku || "-"}</td>
                            <td>{r.product?.title || "-"}</td>
                            <td className="ctr">{qty(r.qty_ordered)}</td>
                            <td className="r">{rp(r.unit_price)}</td>
                            <td className="r">{rp(r.qty_ordered * r.unit_price)}</td>
                        </tr>
                    ))}
                    <tr className="iv-total">
                        <td colSpan={5} className="r">Jumlah :</td>
                        <td className="r">{rp(total)}</td>
                    </tr>
                </tbody>
            </table>
            {order.notes && <p style={{ marginTop: "4mm" }}>Catatan: {order.notes}</p>}
        </InvoiceSheet>
    );
}
