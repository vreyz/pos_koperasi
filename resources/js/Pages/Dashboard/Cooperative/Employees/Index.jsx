import React, { useState } from "react";
import { Head, Link, router } from "@inertiajs/react";
import DashboardLayout from "@/Layouts/DashboardLayout";
import SortableTable, { useFilteredRows } from "@/Components/Cooperative/SortableTable";
import Modal from "@/Components/Modal";
import { IconAlertTriangle, IconDownload, IconId, IconPencil, IconPlus, IconTrash, IconUpload } from "@tabler/icons-react";
import PersonFields, { personData } from "@/Components/PersonFields";
import { MEMBER_TYPE_LABELS, memberTypeLabel } from "@/Utils/memberType";
import { phoneLocal } from "@/Utils/phone";
import { useAuthorization } from "@/Utils/authorization";
import { Badge, PageHeader, Panel, Stat, btn, rupiah, useFlashToasts } from "@/Components/Cooperative/ui";

const statusColor = (status) =>
    status === "AKTIF" ? "green" : ["MUTASI", "PENSIUN", "KELUAR"].includes(status) ? "amber" : "gray";

export default function Index({ employees, types, statuses, provinces, summary }) {
    const view = useFilteredRows(employees, (e) => e.id); // kartu jumlah pegawai ikut saringan tabel
    useFlashToasts();
    const { can } = useAuthorization();
    const [editing, setEditing] = useState(null);
    const [form, setForm] = useState(() => personData(null));
    const [errors, setErrors] = useState({});

    const open = (employee) => {
        setErrors({});
        setEditing(employee || "new");
        setForm(personData(employee, { employee_type: "PNS", employment_status: "AKTIF" }));
    };

    const submit = (e) => {
        e.preventDefault();
        const options = { preserveScroll: true, onError: setErrors, onSuccess: () => setEditing(null) };
        editing === "new"
            ? router.post(route("employees.store"), form, options)
            : router.put(route("employees.update", editing.id), form, options);
    };

    const destroy = (employee) => {
        if (confirm(`Hapus pegawai ${employee.name}?`)) router.delete(route("employees.destroy", employee.id), { preserveScroll: true });
    };

    return (
        <>
            <Head title="Data Pegawai" />
            <PageHeader
                icon={IconId}
                title="Data Pegawai"
                subtitle="Satu data pegawai (kunci: NIP) dipakai bersama oleh kasir POS, simpanan, dan SHU."
                actions={
                    <>
                        <a href={route("employees.export", view.filtered ? { ids: view.shown.map((e) => e.id).join(",") } : {})} className={btn.secondary} title="Sesuai saringan. Bisa diubah di Excel lalu diunggah lagi; data lama diganti, tidak dobel.">
                            <IconDownload size={18} /> Unduh Excel
                        </a>
                        <a href={route("cooperative-members.export")} className={btn.secondary} title="Anggota koperasi = pembayar simpanan pokok/wajib/sukarela (otomatis).">
                            <IconDownload size={18} /> Unduh anggota
                        </a>
                        {can("employees-import") && (
                            <Link href={route("employees.import")} className={btn.secondary}>
                                <IconUpload size={18} /> Unggah Excel
                            </Link>
                        )}
                        {can("employees-create") && (
                            <button onClick={() => open(null)} className={btn.primary}>
                                <IconPlus size={18} /> Tambah
                            </button>
                        )}
                    </>
                }
            />

            <div className="mb-6 grid grid-cols-2 gap-3 md:grid-cols-5">
                <Stat label="Total pegawai" value={view.filtered ? view.shown.length : summary.total} helper={view.filtered ? `sesuai saringan, dari ${summary.total}` : ""} />
                {types.map((t) => (
                    <Stat key={t} label={t} value={view.filtered ? view.shown.filter((e) => e.employee_type === t).length : summary.by_type?.[t] || 0} helper={view.filtered ? "sesuai saringan" : ""} />
                ))}
            </div>
            {summary.without_nip > 0 && (
                <p className="mb-4 flex items-center gap-2 text-sm text-warning-700 dark:text-warning-400">
                    <IconAlertTriangle size={18} /> {summary.without_nip} pegawai belum punya NIP.
                </p>
            )}

            <Panel title={`Daftar Pegawai (${employees.length})`}>
                <SortableTable
                    rows={employees}
                    rowKey={(e) => e.id}
                    onFilter={view.onFilter}
                    initialSort={{ key: "name", dir: "asc" }}
                    download={false}
                    emptyText="Belum ada data pegawai. Gunakan Unggah Excel untuk memasukkan daftar pegawai."
                    columns={[
                        {
                            key: "nip", label: "NIP", filter: "text", value: (e) => e.nip || "",
                            render: (e) => <span className="font-mono">{e.nip || <span className="text-slate-400">—</span>}{e.nip_problem && <span title={e.nip_problem} className="ml-1 inline-block align-middle text-warning-600"><IconAlertTriangle size={16} /></span>}</span>,
                        },
                        {
                            key: "name", label: "Nama", filter: "text", value: (e) => `${e.name} ${(e.aliases || []).map((a) => a.alias).join(" ")}`,
                            render: (e) => (
                                <>
                                    <div className="font-medium text-slate-900 dark:text-white">{e.name}</div>
                                    {e.aliases?.length > 0 && <div className="max-w-xs truncate text-xs text-slate-500" title={e.aliases.map((a) => a.alias).join(", ")}>alias: {e.aliases.map((a) => a.alias).join(", ")}</div>}
                                </>
                            ),
                        },
                        { key: "member", label: "Keanggotaan", filter: "select", options: Object.entries(MEMBER_TYPE_LABELS).map(([value, label]) => ({ value, label })), value: (e) => e.loyalty_tier, render: (e) => memberTypeLabel(e.loyalty_tier) },
                        { key: "phone", label: "No. HP / WA", filter: "text", value: (e) => phoneLocal(e.no_telp), render: (e) => phoneLocal(e.no_telp) || <span className="text-slate-400">—</span> },
                        { key: "type", label: "Jenis", filter: "select", options: types.map((t) => ({ value: t, label: t })), value: (e) => e.employee_type, render: (e) => <Badge color={e.employee_type === "PPNPN" ? "blue" : "gray"}>{e.employee_type}</Badge> },
                        { key: "unit", label: "Unit / Jabatan", filter: "text", value: (e) => `${e.work_unit || ""} ${e.position || ""}`, render: (e) => <><div>{e.work_unit || "-"}</div><div className="text-xs text-slate-500">{[e.position, e.grade].filter(Boolean).join(" · ")}</div></> },
                        {
                            key: "status", label: "Status", filter: "select", options: statuses.map((st) => ({ value: st, label: st })), value: (e) => e.employment_status || "",
                            render: (e) => <><Badge color={statusColor(e.employment_status)}>{e.employment_status || "-"}</Badge>{e.active_until && <div className="text-xs text-slate-500">s.d. {new Date(e.active_until).toLocaleDateString("id-ID")}</div>}</>,
                        },
                        { key: "savings", label: "Saldo simpanan", align: "right", filter: "number", value: (e) => Number(e.savings_total || 0), render: (e) => rupiah(e.savings_total) },
                        {
                            key: "actions", label: "", value: () => "",
                            render: (e) => (
                                <div className="text-right">
                                    {can("employees-edit") && <button onClick={() => open(e)} className="rounded-lg p-2 text-slate-500 hover:bg-slate-100 dark:hover:bg-slate-800" title="Ubah"><IconPencil size={18} /></button>}
                                    {can("employees-delete") && <button onClick={() => destroy(e)} className="rounded-lg p-2 text-danger-500 hover:bg-danger-50 dark:hover:bg-danger-900/20" title="Hapus"><IconTrash size={18} /></button>}
                                </div>
                            ),
                        },
                    ]}
                />
            </Panel>

            <Modal show={editing !== null} onClose={() => setEditing(null)} maxWidth="2xl">
                <form onSubmit={submit} className="space-y-4 p-6">
                    <h2 className="text-lg font-semibold text-slate-900 dark:text-white">{editing === "new" ? "Tambah Pegawai" : "Ubah Pegawai"}</h2>
                    <PersonFields data={form} set={(patch) => setForm((f) => ({ ...f, ...patch }))} errors={errors} types={types} statuses={statuses} provinces={provinces} requireType />
                    <div className="flex justify-end gap-2">
                        <button type="button" onClick={() => setEditing(null)} className={btn.secondary}>Batal</button>
                        <button type="submit" className={btn.primary}>Simpan</button>
                    </div>
                </form>
            </Modal>
        </>
    );
}

Index.layout = (page) => <DashboardLayout children={page} />;
