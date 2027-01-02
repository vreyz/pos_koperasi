import React, { useEffect, useState } from "react";
import axios from "axios";
import { Field, inputClass } from "@/Components/Cooperative/ui";
import { MEMBER_TYPE_LABELS } from "@/Utils/memberType";
import { phoneLocal } from "@/Utils/phone";

const STATUSES = ["AKTIF", "MUTASI", "PENSIUN", "KELUAR"];
const KEYS = ["name", "nip", "employee_type", "employment_status", "work_unit", "position", "rank", "grade", "active_from", "active_until", "address", "province_id", "regency_id", "district_id", "village_id"];

/** Isian awal; dipakai menu Pelanggan dan Pegawai. */
export function personData(person, defaults = {}) {
    return {
        ...Object.fromEntries(KEYS.map((key) => [key, person?.[key] ?? ""])),
        active_from: person?.active_from?.slice(0, 10) ?? "",
        active_until: person?.active_until?.slice(0, 10) ?? "",
        no_telp: phoneLocal(person?.no_telp),
        loyalty_tier: person?.loyalty_tier || "umum",
        aliases: (person?.aliases || []).map((a) => a.alias).join(", "),
        ...(person ? {} : defaults),
    };
}

function Region({ label, level, parentParam, parent, value, onChange, options, error }) {
    const [list, setList] = useState(options || []);
    useEffect(() => {
        if (options) return undefined;
        if (!parent) {
            setList([]);
            return undefined;
        }
        let active = true;
        axios.get(route(`regions.${level}`), { params: { [parentParam]: parent } }).then((r) => active && setList(r.data)).catch(() => active && setList([]));
        return () => { active = false; };
    }, [parent]);
    return (
        <Field label={label} error={error}>
            <select className={inputClass} value={value} disabled={!options && !parent} onChange={(e) => onChange(e.target.value)}>
                <option value="">— tidak diisi —</option>
                {list.map((r) => <option key={r.code} value={r.code}>{r.name}</option>)}
            </select>
        </Field>
    );
}

/** Semua isian data orang. `set` menerima sebagian data: set({ name: "…" }). */
export default function PersonFields({ data, set, errors = {}, types = [], statuses = [], provinces = [], requireType = false }) {
    const text = (key, label, props = {}) => (
        <Field label={label} error={errors[key]} hint={props.hint}>
            <input type={props.type || "text"} className={inputClass + (props.mono ? " font-mono" : "")} value={data[key]} required={props.required}
                placeholder={props.placeholder} inputMode={props.inputMode} onChange={(e) => set({ [key]: e.target.value })} />
        </Field>
    );

    return (
        <div className="space-y-4">
            <div className="grid gap-4 sm:grid-cols-2">
                {text("name", "Nama", { required: true })}
                {text("no_telp", "No. HP / WA", { placeholder: "08xxxxxxxxxx", inputMode: "tel", hint: "Dipakai untuk mengirim transaksi lewat WhatsApp" })}
                <Field label="Status keanggotaan" error={errors.loyalty_tier}>
                    <select className={inputClass} value={data.loyalty_tier} onChange={(e) => set({ loyalty_tier: e.target.value })}>
                        {Object.entries(MEMBER_TYPE_LABELS).map(([key, label]) => <option key={key} value={key}>{label}</option>)}
                    </select>
                </Field>
                <Field label="Jenis pegawai" error={errors.employee_type}>
                    <select className={inputClass} value={data.employee_type} required={requireType} onChange={(e) => set({ employee_type: e.target.value })}>
                        <option value="" disabled={requireType}>{requireType ? "— pilih —" : "Bukan pegawai"}</option>
                        {types.map((t) => <option key={t}>{t}</option>)}
                    </select>
                </Field>
                {text("nip", "NIP", { mono: true, hint: "Kosongkan bila tidak punya NIP" })}
                <Field label="Status pegawai" error={errors.employment_status} hint="AKTIF, MUTASI, PENSIUN, KELUAR, dll.">
                    <input className={inputClass} list="employment-statuses" value={data.employment_status} onChange={(e) => set({ employment_status: e.target.value.toUpperCase() })} />
                    <datalist id="employment-statuses">
                        {[...new Set([...STATUSES, ...statuses])].map((s) => <option key={s} value={s} />)}
                    </datalist>
                </Field>
                {text("work_unit", "Unit kerja")}
                {text("position", "Jabatan")}
                {text("rank", "Pangkat")}
                {text("grade", "Golongan")}
                {text("active_from", "Aktif sejak", { type: "date", hint: "Kosongkan bila tidak tahu" })}
                {text("active_until", "Aktif sampai", { type: "date", hint: "Tanggal mutasi/pensiun/keluar. Kosong = masih aktif. Menentukan hak SHU per tahun." })}
            </div>
            <Field label="Nama lain / alias" error={errors.aliases} hint="Pisahkan dengan koma. Dipakai untuk mencocokkan nama di Excel penjualan & simpanan.">
                <textarea className={inputClass} rows={2} value={data.aliases} onChange={(e) => set({ aliases: e.target.value })} />
            </Field>
            <Field label="Alamat" error={errors.address}>
                <textarea className={inputClass} rows={2} value={data.address} onChange={(e) => set({ address: e.target.value })} />
            </Field>
            <div className="grid gap-4 sm:grid-cols-2">
                <Region label="Provinsi" options={provinces} value={data.province_id} error={errors.province_id}
                    onChange={(v) => set({ province_id: v, regency_id: "", district_id: "", village_id: "" })} />
                <Region label="Kota/Kabupaten" level="regencies" parentParam="province_id" parent={data.province_id} value={data.regency_id} error={errors.regency_id}
                    onChange={(v) => set({ regency_id: v, district_id: "", village_id: "" })} />
                <Region label="Kecamatan" level="districts" parentParam="regency_id" parent={data.regency_id} value={data.district_id} error={errors.district_id}
                    onChange={(v) => set({ district_id: v, village_id: "" })} />
                <Region label="Kelurahan/Desa" level="villages" parentParam="district_id" parent={data.district_id} value={data.village_id} error={errors.village_id}
                    onChange={(v) => set({ village_id: v })} />
            </div>
        </div>
    );
}
