import React, { useRef, useState } from "react";
import { router } from "@inertiajs/react";
import { IconCircleCheck, IconCircleDashed, IconPlus, IconTrash, IconUpload } from "@tabler/icons-react";
import { Panel, btn, inputBase } from "@/Components/Cooperative/ui";

const ACCEPT = ".pdf,.jpg,.jpeg,.png,.webp,.doc,.docx";
const same = (a, b) => a.trim().toLowerCase() === b.trim().toLowerCase();
const kb = (n) => (n >= 1048576 ? `${(n / 1048576).toLocaleString("id-ID", { maximumFractionDigits: 1 })} MB` : `${Math.max(1, Math.round(n / 1024))} KB`);
const link = "text-xs font-medium text-primary-600 hover:underline disabled:opacity-50";

/** Dokumen pendukung yang melekat ke satu pembiayaan: tiap jenis bisa berisi beberapa berkas. */
export default function FinancingDocuments({ financingId, documents, types, canEdit }) {
    const picker = useRef(null);
    const target = useRef(null);
    const [progress, setProgress] = useState(null);
    const [error, setError] = useState(null);
    const [other, setOther] = useState("");
    const [draft, setDraft] = useState(null); // daftar jenis yang sedang diubah

    const send = (url, data) => {
        setError(null);
        router.post(url, data, {
            preserveScroll: true, forceFormData: true,
            onStart: () => setProgress(0),
            onProgress: (p) => setProgress(p?.percentage ?? 0),
            onSuccess: () => setOther(""),
            onError: (e) => setError(Object.values(e)[0]),
            onFinish: () => setProgress(null),
        });
    };
    const pick = (t) => {
        target.current = t;
        picker.current.multiple = !t.document;
        picker.current.click();
    };
    const picked = (e) => {
        const files = [...e.target.files];
        e.target.value = "";
        if (!files.length) return;
        const t = target.current;
        if (files.some((f) => f.size > 10 * 1048576)) return setError("Ukuran berkas maksimal 10 MB.");
        if (t.document) send(route("financing.documents.update", t.document.id), { label: t.document.label, file: files[0] });
        else send(route("financing.documents.store", financingId), { label: t.label, files });
    };
    const rename = (d) => {
        const label = prompt("Nama dokumen", d.label);
        if (label && label.trim() && label.trim() !== d.label) send(route("financing.documents.update", d.id), { label: label.trim() });
    };
    const saveTypes = (e) => {
        e.preventDefault();
        setError(null);
        router.put(route("financing.document-types"), { types: draft.map((t) => t.trim()).filter(Boolean) }, {
            preserveScroll: true, onSuccess: () => setDraft(null), onError: (er) => setError(Object.values(er)[0]),
        });
    };

    const busy = progress !== null;
    const extra = [...new Set(documents.map((d) => d.label).filter((l) => !types.some((t) => same(t, l))))];
    const rows = [...types, ...extra].map((label) => ({ label, files: documents.filter((d) => same(d.label, label)) }));

    return (
        <Panel
            title={`Dokumen pendukung (${documents.length} berkas)`}
            className="mt-6"
            actions={canEdit && !draft && <button type="button" onClick={() => setDraft([...types])} className={btn.secondary + " py-1 text-xs"}>Ubah jenis dokumen</button>}
        >
            {error && <p role="alert" className="mx-4 mt-4 rounded-lg bg-danger-50 p-3 text-sm text-danger-700 dark:bg-danger-900/20 dark:text-danger-300">{error}</p>}
            {busy && <p role="status" className="px-4 pt-4 text-sm text-slate-500">Mengunggah… {Math.round(progress)}%</p>}

            {draft ? (
                <form onSubmit={saveTypes} className="space-y-2 p-4">
                    <p className="text-sm text-slate-500">Daftar ini berlaku untuk semua pembiayaan. Berkas yang sudah diunggah tidak ikut berubah.</p>
                    {draft.map((t, i) => (
                        <div key={i} className="flex gap-2">
                            <input aria-label={`Jenis dokumen ${i + 1}`} maxLength={100} className={`${inputBase} w-full max-w-sm`} value={t} onChange={(e) => setDraft(draft.map((x, k) => (k === i ? e.target.value : x)))} />
                            <button type="button" aria-label={`Hapus jenis ${t}`} onClick={() => setDraft(draft.filter((_, k) => k !== i))} className="p-2 text-slate-500 hover:text-danger-600"><IconTrash size={16} /></button>
                        </div>
                    ))}
                    <div className="flex flex-wrap gap-2 pt-2">
                        <button type="button" onClick={() => setDraft([...draft, ""])} className={btn.secondary}><IconPlus size={16} /> Tambah jenis</button>
                        <button type="button" onClick={() => setDraft(null)} className={btn.secondary}>Batal</button>
                        <button type="submit" className={btn.primary}>Simpan daftar</button>
                    </div>
                </form>
            ) : (
                <>
                    <ul className="divide-y divide-slate-100 dark:divide-slate-800">
                        {rows.map(({ label, files }) => (
                            <li key={label} className="flex flex-wrap items-start gap-3 p-4">
                                {files.length ? <IconCircleCheck className="shrink-0 text-success-600" size={22} /> : <IconCircleDashed className="shrink-0 text-slate-400" size={22} />}
                                <div className="min-w-0 flex-1 text-sm">
                                    <p className="font-medium text-slate-900 dark:text-white">{label}</p>
                                    {files.length === 0 && <p className="text-xs text-slate-500">Belum ada berkas</p>}
                                    {files.map((d) => (
                                        <div key={d.id} className="mt-1 flex flex-wrap items-center gap-x-3 gap-y-1">
                                            <a href={route("financing.documents.show", d.id)} target="_blank" rel="noopener noreferrer" className="min-w-0 break-all text-primary-600 hover:underline">{d.file_name}</a>
                                            <span className="text-xs text-slate-500">{kb(d.size)} · {new Date(d.updated_at).toLocaleDateString("id-ID")}{d.uploader ? ` · ${d.uploader.name}` : ""}</span>
                                            {canEdit && <>
                                                <button type="button" disabled={busy} className={link} onClick={() => pick({ document: d })}>Ganti berkas</button>
                                                <button type="button" disabled={busy} className={link} onClick={() => rename(d)}>Ubah nama</button>
                                                <button type="button" disabled={busy} className="text-xs font-medium text-danger-600 hover:underline disabled:opacity-50" onClick={() => confirm(`Hapus berkas ${d.file_name}? Berkas tidak bisa dikembalikan.`) && router.delete(route("financing.documents.destroy", d.id), { preserveScroll: true })}>Hapus</button>
                                            </>}
                                        </div>
                                    ))}
                                </div>
                                {canEdit && <button type="button" disabled={busy} aria-label={`Unggah ${label}`} onClick={() => pick({ label })} className={btn.secondary + " py-1 text-xs"}><IconUpload size={14} /> {files.length ? "Tambah" : "Unggah"}</button>}
                            </li>
                        ))}
                    </ul>
                    {canEdit && (
                        <div className="border-t border-slate-100 p-4 dark:border-slate-800">
                            <div className="flex flex-wrap items-center gap-2">
                                <input aria-label="Nama dokumen lain" maxLength={100} className={`${inputBase} w-full max-w-xs`} value={other} onChange={(e) => setOther(e.target.value)} placeholder="Nama dokumen lain, mis. Slip gaji" />
                                <button type="button" disabled={busy || !other.trim()} onClick={() => pick({ label: other.trim() })} className={btn.secondary}><IconUpload size={16} /> Unggah</button>
                            </div>
                            <p className="mt-2 text-xs text-slate-500">PDF, foto, atau Word. Maksimal 10 MB per berkas, 3 berkas sekali unggah.</p>
                            <input ref={picker} type="file" accept={ACCEPT} className="hidden" onChange={picked} />
                        </div>
                    )}
                </>
            )}
        </Panel>
    );
}
