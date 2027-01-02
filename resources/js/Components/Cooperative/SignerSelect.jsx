import React, { useState } from "react";

const OTHER = "__lain";

/** Pilih penanda tangan: kasir, pengurus (dari SK), atau ketik nama lain. */
export default function SignerSelect({ signers = [], value, onChange, className = "" }) {
    const known = signers.some((s) => s.name === value);
    const [other, setOther] = useState(!!value && !known);
    const option = (s) => <option key={s.name} value={s.name}>{s.name}{s.position ? ` (${s.position})` : ""}</option>;
    const isCashier = (s) => s.position === "Kasir";

    return (
        <>
            <select aria-label="Penanda tangan" className={className} value={other ? OTHER : value || ""} onChange={(e) => {
                setOther(e.target.value === OTHER);
                onChange(e.target.value === OTHER ? "" : e.target.value);
            }}>
                <option value="">Kosong (diisi tangan)</option>
                {signers.some(isCashier) && <optgroup label="Kasir">{signers.filter(isCashier).map(option)}</optgroup>}
                {signers.some((s) => !isCashier(s)) && <optgroup label="Pengurus">{signers.filter((s) => !isCashier(s)).map(option)}</optgroup>}
                <option value={OTHER}>Nama lain…</option>
            </select>
            {other && <input aria-label="Nama penanda tangan" maxLength={120} className={`${className} mt-1`} value={value || ""} onChange={(e) => onChange(e.target.value)} placeholder="Ketik nama" />}
        </>
    );
}
