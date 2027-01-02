import { MEMBER_TYPE_LABELS } from "@/Utils/memberType";

/** Pilihan kategori member: Anggota Koperasi, Pegawai Non Anggota, Non Member (Umum). */
export default function MemberTypeSelect({ value, onChange, error, info, className = "" }) {
    return (
        <div className={`rounded-2xl border border-primary-100 bg-primary-50/70 p-4 dark:border-primary-900/40 dark:bg-primary-950/20 ${className}`}>
            <label htmlFor="member-type" className="text-sm font-semibold text-slate-900 dark:text-white">
                Kategori Member
            </label>
            {info && <p className="text-xs text-slate-500 dark:text-slate-400">{info}</p>}
            <select
                id="member-type"
                value={value}
                onChange={(event) => onChange(event.target.value)}
                className="mt-2 h-11 w-full rounded-xl border border-slate-200 bg-white px-3 text-sm dark:border-slate-700 dark:bg-slate-900 dark:text-slate-200"
            >
                {Object.entries(MEMBER_TYPE_LABELS).map(([key, label]) => (
                    <option key={key} value={key}>{label}</option>
                ))}
            </select>
            {error && <p className="mt-1 text-xs text-rose-500">{error}</p>}
        </div>
    );
}
