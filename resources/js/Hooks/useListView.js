import { useEffect } from "react";
import { router } from "@inertiajs/react";

const KEPT = ["sort", "dir", "per_page"];

/** Saringan/pencarian di halaman yang sama tidak menghapus urutan dan jumlah per halaman yang sedang dipakai. */
function keepListOptions() {
    return router.on("before", (event) => {
        const visit = event.detail.visit;
        const current = new URL(window.location.href);
        if (visit.method !== "get" || visit.prefetch || !(visit.url instanceof URL) || visit.url.pathname !== current.pathname) return;
        if (visit.url.searchParams.has("sort")) return; // urutan sedang diganti/dikosongkan
        KEPT.forEach((key) => {
            const value = current.searchParams.get(key);
            if (value && !visit.url.searchParams.has(key)) visit.url.searchParams.set(key, value);
        });
    });
}

const BAR_GAP = 8; // jarak antar baris yang menempel; ditutup box-shadow di app.css

/** Baris alat: pencarian/saringan, atau sebaris tombol/tab. Formulir berjudul sendiri (mis. "Buka Kasir") bukan. */
function isToolbar(el, limit) {
    const height = el.offsetHeight;
    if (!height || height > limit || el.querySelector("h2, h3") || getComputedStyle(el).position === "fixed") return false;
    return Boolean(el.querySelector("select, input:not([type=checkbox]):not([type=radio]):not([type=hidden])")) ||
        (height <= 64 && Boolean(el.querySelector("button, a")));
}

/** Judul halaman (baris ber-h1) dan baris alat di antara judul dan data, urut dari atas. */
function findBars(main) {
    const title = main.querySelector("h1");
    if (!title) return [];

    const data = [...main.querySelectorAll("table, .list-head")].find((el) => title.compareDocumentPosition(el) & Node.DOCUMENT_POSITION_FOLLOWING);
    const isList = data || document.getElementById("page-footer")?.childElementCount;
    const limit = main.clientHeight * 0.35;

    let header = title;
    while (header.parentElement !== main && (data ? !header.parentElement.contains(data) : header.parentElement.offsetHeight <= main.clientHeight * 0.6)) {
        header = header.parentElement;
    }
    if (header.parentElement === main) return [];

    // Di layar ponsel judul dengan banyak tombol bisa terlalu tinggi; yang menempel cukup pencariannya.
    const bars = header.offsetHeight > limit ? [] : [header];
    if (!isList) return bars;

    for (let el = header.nextElementSibling; el;) {
        if (el === data) break;
        if (data && el.contains(data)) { el = el.firstElementChild; continue; }
        if (!isToolbar(el, limit)) {
            if (!data && el.offsetHeight > limit) break; // daftar kartu dimulai
        } else if (bars.reduce((sum, bar) => sum + bar.offsetHeight + BAR_GAP, el.offsetHeight) <= limit) {
            bars.push(el);
        }
        el = el.nextElementSibling;
    }
    return bars;
}

/**
 * Judul halaman, baris pencarian/tombol, dan judul kolom tetap di atas saat <main> digulir, di semua menu (gaya di app.css).
 * Pembungkus tabel ber-overflow menahan position: sticky, jadi:
 * - tabel yang muat → pembungkusnya dibuat overflow: clip (sudut membulat tetap) dan sticky bekerja;
 * - tabel yang lebih lebar dari layar tetap bisa digeser ke samping → judulnya digeser lewat transform;
 * - kotak yang punya gulir tegak sendiri dibiarkan, judul menempel di atas kotak itu.
 */
function stickyHeaders(main) {
    let wide = [];
    let frame = 0;

    const follow = () => {
        const top = main.getBoundingClientRect().top;
        wide.forEach(({ head, body, offset }) => {
            const box = body.getBoundingClientRect();
            const shift = Math.min(Math.max(0, top + offset - box.top), Math.max(0, box.height - head.offsetHeight * 2));
            head.style.transform = shift ? `translateY(${shift}px)` : "";
        });
    };
    const measure = () => {
        frame = 0;
        wide = [];

        const bars = findBars(main);
        main.querySelectorAll("[data-sticky-bar]").forEach((el) => {
            if (!bars.includes(el)) delete el.dataset.stickyBar;
        });
        let total = BAR_GAP; // sama dengan jarak atas halaman, jadi judul tidak bergeser sama sekali
        const offsets = bars.map((bar, i) => {
            bar.dataset.stickyBar = "";
            bar.style.setProperty("--sticky-top", `${total}px`);
            bar.style.setProperty("--sticky-layer", 30 - i);
            for (let el = bar.parentElement; el !== main; el = el.parentElement) {
                const style = getComputedStyle(el);
                if (style.overflowX === "hidden" || style.overflowY === "hidden") el.dataset.stickyClip = "";
            }
            total += bar.offsetHeight + BAR_GAP;
            return { parent: bar.parentElement, bottom: total };
        });
        main.style.scrollPaddingTop = `${total}px`;

        main.querySelectorAll("thead, .list-head").forEach((head) => {
            const body = head.tagName === "THEAD" ? head.closest("table") : head.parentElement;
            // Hanya baris yang masih menempel selama tabel ini terlihat.
            const offset = offsets.reduce((max, { parent, bottom }) => (parent.contains(head) ? bottom : max), 0);
            const boxes = [];
            let ownScroll = false;
            for (let el = body.parentElement; el && el !== main; el = el.parentElement) {
                const style = getComputedStyle(el);
                if (/auto|scroll/.test(style.overflowY) && el.scrollHeight > el.clientHeight + 1 && style.maxHeight !== "none") {
                    ownScroll = true;
                    break;
                }
                if (el.dataset.stickyClip !== undefined || style.overflowX !== "visible" || style.overflowY !== "visible") boxes.push(el);
            }
            const overflows = (el) => el.scrollWidth > el.clientWidth + 1;
            const isWide = !ownScroll && boxes.some(overflows);
            if (!ownScroll) boxes.forEach((el) => {
                if (isWide && overflows(el)) delete el.dataset.stickyClip;
                else el.dataset.stickyClip = "";
            });
            head.classList.toggle("sticky-wide", isWide);
            head.style.setProperty("--sticky-top", `${ownScroll ? 0 : offset}px`);
            head.style.transform = "";
            if (isWide) wide.push({ head, body, offset });
        });
        follow();
    };
    const schedule = () => { frame ||= requestAnimationFrame(measure); };

    const resize = new ResizeObserver(schedule);
    resize.observe(main);
    if (main.firstElementChild) resize.observe(main.firstElementChild);
    const changes = new MutationObserver(schedule);
    changes.observe(main, { childList: true, subtree: true });
    const footer = document.getElementById("page-footer");
    if (footer) changes.observe(footer, { childList: true });
    main.addEventListener("scroll", follow, { passive: true });
    schedule();

    return () => {
        cancelAnimationFrame(frame);
        resize.disconnect();
        changes.disconnect();
        main.removeEventListener("scroll", follow);
    };
}

export default function useListView() {
    useEffect(() => {
        const main = document.querySelector("main");
        const stops = [keepListOptions(), main && stickyHeaders(main)];
        return () => stops.forEach((stop) => stop?.());
    }, []);
}
