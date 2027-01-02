import React from "react";
import DashboardLayout from "@/Layouts/DashboardLayout";
import ImportReview from "@/Components/ImportReview";

const rupiah = (n) => (n === null || n === undefined ? null : `Rp ${Number(n).toLocaleString("id-ID")}`);

export default function Import(props) {
    return (
        <ImportReview
            {...props}
            base="products"
            noun="barang"
            title="Unggah Data Produk"
            subtitle="Barang dicocokkan lewat barcode, lalu SKU. Yang berubah dan yang baru ditampilkan dulu untuk dikonfirmasi."
            codeLabel="Barcode"
            columnsHelp={
                <>
                    Cara termudah: unduh daftar produk, ubah di Excel, lalu unggah lagi. Sel kosong tidak menghapus data lama.
                    Kolom <b>Stok</b> hanya dipakai untuk barang baru; stok barang yang sudah ada dikoreksi lewat <b>Stock Opname</b> supaya ada penjelasannya.
                </>
            }
            describe={(d) => ({ code: d.barcode || d.sku, name: d.title, info: [d.category, rupiah(d.sell_price)] })}
        />
    );
}

Import.layout = (page) => <DashboardLayout children={page} />;
