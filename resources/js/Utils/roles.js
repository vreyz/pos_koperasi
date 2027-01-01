// Nama role di kode yang ditampilkan dengan sebutan lain.
const LABELS = { "super-admin": "Admin", cashier: "Kasir" };

export const roleLabel = (name) => LABELS[name] || name;
