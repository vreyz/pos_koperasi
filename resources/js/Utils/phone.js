/** Nomor disimpan berawalan 62; tampilkan seperti yang biasa diketik: 08… */
export const phoneLocal = (value) => {
    const digits = String(value ?? "").replace(/\D/g, "");
    if (!digits || Number(digits) === 0) return "";
    return digits.startsWith("62") ? `0${digits.slice(2)}` : digits;
};
