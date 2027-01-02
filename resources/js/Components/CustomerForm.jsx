import React from "react";
import { Head, Link, useForm } from "@inertiajs/react";
import { IconArrowLeft, IconDeviceFloppy, IconUsers } from "@tabler/icons-react";
import toast from "react-hot-toast";
import { PageHeader, Panel, btn } from "@/Components/Cooperative/ui";
import PersonFields, { personData } from "@/Components/PersonFields";

/** Tambah & ubah pelanggan; isiannya sama dengan menu Pegawai. */
export default function CustomerForm({ person, types, statuses, provinces }) {
    const form = useForm(personData(person));
    const title = person ? "Ubah Pelanggan" : "Tambah Pelanggan";

    const submit = (e) => {
        e.preventDefault();
        const options = { onSuccess: () => toast.success("Data pelanggan disimpan"), onError: () => toast.error("Periksa isian yang ditandai merah") };
        person ? form.put(route("customers.update", person.id), options) : form.post(route("customers.store"), options);
    };

    return (
        <>
            <Head title={title} />
            <PageHeader icon={IconUsers} title={title} subtitle="Hanya nama yang wajib. Isian ini sama dengan menu Pegawai."
                actions={<Link href={route("customers.index")} className={btn.secondary}><IconArrowLeft size={18} /> Kembali</Link>} />
            <form onSubmit={submit} className="max-w-3xl">
                <Panel>
                    <div className="p-4">
                        <PersonFields data={form.data} set={(patch) => form.setData((d) => ({ ...d, ...patch }))} errors={form.errors} types={types} statuses={statuses} provinces={provinces} />
                        <div className="mt-6 flex justify-end gap-2">
                            <Link href={route("customers.index")} className={btn.secondary}>Batal</Link>
                            <button type="submit" disabled={form.processing} className={btn.primary}><IconDeviceFloppy size={18} /> {form.processing ? "Menyimpan..." : "Simpan"}</button>
                        </div>
                    </div>
                </Panel>
            </form>
        </>
    );
}
