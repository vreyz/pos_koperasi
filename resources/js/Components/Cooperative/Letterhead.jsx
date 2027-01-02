import React from "react";
import { usePage } from "@inertiajs/react";

/** Kolom kiri dan kanan selalu sama lebar supaya nama koperasi tepat di tengah, walau logonya hanya satu. */
const Logo = ({ src }) => (
    <div style={{ width: "24mm", flexShrink: 0, textAlign: "center" }}>
        {src && <img src={src} alt="" style={{ display: "inline-block", height: "18mm", width: "auto", maxWidth: "24mm", objectFit: "contain" }} />}
    </div>
);

/*
 * Kop surat koperasi: logo pertama di kiri, logo kedua di kanan, nama, alamat, dan kontak di tengah, lalu garis ganda.
 * Isinya dari Profil Toko (lihat App\Support\Letterhead), jadi sama di semua dokumen.
 * Ukuran ditulis langsung (mm/pt) supaya tidak ikut tampilan padat aplikasi.
 */
export default function Letterhead({ className = "", style }) {
    const kop = usePage().props.storeProfile?.letterhead;
    if (!kop) return null;
    const [left, right] = kop.logos;
    return (
        <div className={`letterhead ${className}`} style={{ fontFamily: "Arial, Helvetica, sans-serif", color: "#000", marginBottom: "5mm", ...style }}>
            <div style={{ display: "flex", alignItems: "center", gap: "3mm", paddingBottom: "2.5mm", borderBottom: "1.5pt solid #000" }}>
                {left && <Logo src={left} />}
                <div style={{ flex: 1, minWidth: 0, textAlign: "center" }}>
                    <div style={{ fontSize: "15pt", fontWeight: "bold", lineHeight: 1.2 }}>{kop.name.toUpperCase()}</div>
                    {kop.address && <div style={{ fontSize: "9pt", lineHeight: 1.35, marginTop: "1mm" }}>{kop.address}</div>}
                    {kop.contact && <div style={{ fontSize: "9pt", lineHeight: 1.35 }}>{kop.contact}</div>}
                </div>
                {left && <Logo src={right} />}
            </div>
            <div style={{ borderTop: "0.5pt solid #000", marginTop: "0.6mm" }} />
        </div>
    );
}
