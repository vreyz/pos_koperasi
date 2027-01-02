// Kategori member koperasi; kuncinya sama dengan Customer::MEMBER_TYPES di server.
export const MEMBER_TYPE_LABELS = {
    anggota: "Anggota Koperasi",
    pegawai: "Pegawai Non Anggota",
    umum: "Non Member (Umum)",
};

export const memberTypeLabel = (type) => MEMBER_TYPE_LABELS[type] || MEMBER_TYPE_LABELS.umum;
