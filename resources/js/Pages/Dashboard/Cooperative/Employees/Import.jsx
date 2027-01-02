import React from "react";
import DashboardLayout from "@/Layouts/DashboardLayout";
import ImportReview from "@/Components/ImportReview";

/** Dipakai menu Pegawai dan Pelanggan: kolom Excel-nya sama. */
export default function Import({ base = "employees", memberTypes, ...props }) {
    const noun = base === "customers" ? "pelanggan" : "pegawai";
    return (
        <ImportReview
            {...props}
            base={base}
            noun={noun}
            title={`Unggah Data ${base === "customers" ? "Pelanggan" : "Pegawai"}`}
            subtitle="Data yang sama dilewati, yang berbeda dan yang baru ditampilkan dulu untuk dikonfirmasi. Sel kosong tidak menghapus data lama."
            columnsHelp={
                <>
                    Cara termudah: unduh daftar {noun}, ubah di Excel, lalu unggah lagi. Kolom ID menentukan siapa yang diganti; kosongkan ID untuk orang baru.
                    Hanya kolom Nama yang wajib. Kategori Member: {Object.values(memberTypes || {}).join(", ")}. Simpan kolom NIP dan No HP sebagai <b>Teks</b>.
                </>
            }
            describe={(d) => ({ code: d.nip, name: d.name, info: [memberTypes?.[d.loyalty_tier], d.employee_type, d.work_unit, d.employment_status] })}
        />
    );
}

Import.layout = (page) => <DashboardLayout children={page} />;
