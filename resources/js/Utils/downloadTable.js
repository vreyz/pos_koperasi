import axios from "axios";
import toast from "react-hot-toast";

/** Kirim tabel yang sedang tampil ke server untuk dijadikan Excel, lalu unduh. tables: [{ title, headings, rows }] */
export async function downloadTables(name, tables) {
    try {
        const response = await axios.post(route("export.table"), { name, tables }, { responseType: "blob" });
        const file = /filename="?([^";]+)"?/.exec(response.headers["content-disposition"] || "")?.[1] || `${name}.xlsx`;
        const url = URL.createObjectURL(response.data);
        const link = document.createElement("a");
        link.href = url;
        link.download = file;
        link.click();
        setTimeout(() => URL.revokeObjectURL(url), 10000);
    } catch {
        toast.error("Gagal mengunduh. Coba lagi.");
    }
}

/** "Rp 1.234.567" → 1234567, "(1.500)" → -1500; teks lain dibiarkan. */
export function cellValue(text) {
    const value = text.replace(/\s+/g, " ").trim();
    const match = /^(-|\()?\s*(?:Rp\s*)?(-)?(\d{1,3}(?:\.\d{3})*)(?:,(\d+))?\)?$/.exec(value);
    if (!match) return value;
    const number = Number(match[3].replace(/\./g, "") + (match[4] ? `.${match[4]}` : ""));
    return match[1] || match[2] ? -number : number;
}

const cellText = (cell) => {
    const input = cell.querySelector("input:not([type=checkbox]), textarea");
    return input ? input.value : cell.innerText;
};

/** Baca tabel-tabel yang terlihat di halaman. */
export function readVisibleTables(root) {
    return [...root.querySelectorAll("table")]
        .filter((table) => table.offsetParent !== null)
        .map((table) => {
            const rows = (selector) =>
                [...table.querySelectorAll(selector)].map((tr) =>
                    [...tr.cells].flatMap((cell) => [cellValue(cellText(cell)), ...Array(Math.max(0, cell.colSpan - 1)).fill("")])
                );
            const head = rows("thead tr");
            const heading = table.closest("section, .rounded-2xl, .rounded-xl")?.querySelector("h2, h3, h4")?.innerText || "";
            return {
                title: heading.slice(0, 60),
                headings: (head.pop() || []).map(String),
                rows: [...rows("tbody tr"), ...rows("tfoot tr")],
            };
        })
        .filter((table) => table.rows.length > 0);
}
