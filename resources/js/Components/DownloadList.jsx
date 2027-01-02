import React, { useState } from "react";
import { usePage } from "@inertiajs/react";
import { IconDownload } from "@tabler/icons-react";
import { btn } from "@/Components/Cooperative/ui";
import { downloadTables, readVisibleTables } from "@/Utils/downloadTable";

/** Laporan yang bentuknya bukan satu daftar: yang diunduh adalah tabel-tabel yang sedang tampil. */
const ON_SCREEN = {
    "Dashboard/Accounting/Reports": "laporan-keuangan",
    "Dashboard/Accounting/TrialBalance": "neraca-saldo",
    "Dashboard/Accounting/Kantin": "rekap-kantin",
    "Dashboard/Accounting/KantinSales": "penjualan-kantin",
    "Dashboard/Aging/Index": "umur-hutang-piutang",
    "Dashboard/Reports/Insights": "analisa-penjualan",
    "Dashboard/ProductExpiry/Index": "kedaluwarsa",
    "Dashboard/Consignment/Index": "titipan",
    "Dashboard/Consignment/Show": "titipan-rincian",
};

/** Tombol unduh Excel di atas halaman daftar; isinya mengikuti saringan yang sedang dipakai. */
export default function DownloadList() {
    const { component, url, props } = usePage();
    const [busy, setBusy] = useState(false);
    const label = <><IconDownload size={18} /> {busy ? "Menyiapkan…" : "Unduh Excel"}</>;

    if (props.canDownloadList) {
        const [path, query = ""] = url.split("?");
        const params = new URLSearchParams(query);
        params.delete("page");
        params.delete("per_page");
        params.set("unduh", "xlsx");
        return (
            <div className="mb-2 flex justify-end print:hidden">
                <a href={`${path}?${params}`} className={btn.secondary} title="Semua baris sesuai saringan, bukan hanya halaman ini.">{label}</a>
            </div>
        );
    }
    if (!ON_SCREEN[component]) return null;

    const download = async (event) => {
        const tables = readVisibleTables(event.currentTarget.closest("main"));
        if (tables.length === 0) return;
        setBusy(true);
        await downloadTables(ON_SCREEN[component], tables);
        setBusy(false);
    };
    return (
        <div className="mb-2 flex justify-end print:hidden">
            <button type="button" onClick={download} disabled={busy} className={btn.secondary} title="Tabel yang sedang tampil di layar.">{label}</button>
        </div>
    );
}
