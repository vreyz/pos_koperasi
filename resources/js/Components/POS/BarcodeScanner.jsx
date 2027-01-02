import React, { useEffect, useRef, useState } from "react";

const REPEAT_MS = 1800; // kode yang sama baru dihitung lagi setelah jeda ini

/** Scan barcode atau QR lewat kamera HP. Kamera tetap menyala supaya bisa scan banyak barang. */
export default function BarcodeScanner({ onScan, onClose, children }) {
    const [error, setError] = useState("");
    const [ready, setReady] = useState(false);
    const scan = useRef(onScan);
    scan.current = onScan;

    useEffect(() => {
        let scanner = null;
        let stopped = false;
        let last = { text: "", at: 0 };

        const stop = async () => {
            try {
                await scanner?.stop();
                scanner?.clear();
            } catch {
                // kamera memang belum sempat menyala
            }
        };

        (async () => {
            if (!navigator.mediaDevices?.getUserMedia) {
                setError("Kamera hanya bisa dipakai kalau kasir dibuka lewat alamat online (https), bukan alamat jaringan kantor.");
                return;
            }
            try {
                const { Html5Qrcode } = await import("html5-qrcode");
                if (stopped) return;
                scanner = new Html5Qrcode("barcode-scanner-element");
                await scanner.start(
                    { facingMode: "environment" },
                    { fps: 10, qrbox: (width, height) => ({ width: Math.floor(width * 0.85), height: Math.floor(Math.min(height * 0.6, width * 0.6)) }) },
                    (text) => {
                        const now = Date.now();
                        const repeat = text === last.text && now - last.at < REPEAT_MS;
                        last = { text, at: now };
                        if (repeat) return;
                        navigator.vibrate?.(60);
                        scan.current(text);
                    },
                    () => {}
                );
                if (stopped) stop();
                else setReady(true);
            } catch (reason) {
                setError(
                    String(reason?.name || reason).includes("NotAllowed")
                        ? "Izin kamera ditolak. Izinkan kamera untuk alamat ini di pengaturan browser."
                        : "Kamera tidak bisa dibuka di perangkat ini."
                );
            }
        })();

        return () => {
            stopped = true;
            stop();
        };
    }, []);

    return (
        <div className="fixed inset-0 z-[60] flex flex-col bg-black text-white">
            <p className="p-3 text-center text-sm">{ready ? "Arahkan kamera ke barcode atau QR barang" : error ? "" : "Menyalakan kamera…"}</p>
            <div className="flex min-h-0 flex-1 items-center justify-center px-3">
                {error ? <p className="max-w-sm text-center text-sm">{error}</p> : <div id="barcode-scanner-element" className="w-full max-w-md overflow-hidden rounded-lg" />}
            </div>
            <div className="space-y-3 p-4">
                {children}
                <button type="button" onClick={onClose} className="h-12 w-full rounded-lg bg-white text-base font-semibold text-slate-900">Selesai</button>
            </div>
        </div>
    );
}
