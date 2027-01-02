import { useCallback, useEffect, useRef } from "react";
import { router } from "@inertiajs/react";
import axios from "axios";
import toast from "react-hot-toast";
import { getPendingTransactions, removePendingTransaction, updatePendingTransaction } from "@/Utils/offlineDb";

/** Kirim transaksi yang tersimpan saat offline: waktu layar dibuka dan waktu internet kembali. */
export default function useOfflineSales(offlineScopeKey) {
    const flushPromiseRef = useRef(null);

    const flushPendingTransactions = useCallback(async () => {
        if (!navigator.onLine) return;
        if (flushPromiseRef.current) return flushPromiseRef.current;

        flushPromiseRef.current = (async () => {
            const pending = await getPendingTransactions(offlineScopeKey);
            // Conflicts require user intervention and must not be retried
            // automatically. Failed rows are retryable; the API remains the
            // source of truth for duplicate detection.
            const sendable = pending.filter((row) =>
                ["pending", "failed"].includes(row.status)
            );
            if (sendable.length === 0) return;

            const attemptAt = new Date().toISOString();
            await Promise.all(
                sendable.map((row) =>
                    updatePendingTransaction(row.id, {
                        status: "syncing",
                        attempts: (row.attempts ?? 0) + 1,
                        last_attempt_at: attemptAt,
                    })
                )
            );

            let data;
            try {
                ({ data } = await axios.post(
                    "/api/v1/pos/transactions/sync",
                    {
                        transactions: sendable.map((row) => ({
                            ...row.data,
                            queue_id: row.id,
                        })),
                    },
                    { headers: { Accept: "application/json" } }
                ));
            } catch (error) {
                const reason =
                    error?.response?.data?.message ||
                    "Server tidak tersedia. Transaksi akan dicoba lagi.";
                await Promise.all(
                    sendable.map((row) =>
                        updatePendingTransaction(row.id, {
                            status: "failed",
                            last_error: reason,
                            last_attempt_at: new Date().toISOString(),
                        })
                    )
                );
                return;
            }

            const results = data?.data?.results || [];
            let synced = 0;
            let failed = 0;

            for (let i = 0; i < sendable.length; i++) {
                const result = results[i];
                const row = sendable[i];

                if (!result) {
                    failed++;
                    await updatePendingTransaction(row.id, {
                        status: "failed",
                        last_error: "Server mengembalikan hasil sync yang tidak lengkap.",
                        last_attempt_at: new Date().toISOString(),
                    });
                    continue;
                }

                if (["synced", "pending_approval", "duplicate"].includes(result.status)) {
                    await updatePendingTransaction(row.id, {
                        status: result.status === "pending_approval" ? "synced" : result.status,
                        synced_at: new Date().toISOString(),
                        last_attempt_at: new Date().toISOString(),
                        last_error: null,
                    });
                    await removePendingTransaction(row.id);
                    synced++;
                } else {
                    failed++;
                    await updatePendingTransaction(row.id, {
                        status: result.status === "conflict" ? "conflict" : "failed",
                        last_error: result.reason || "kesalahan tidak diketahui",
                        last_attempt_at: new Date().toISOString(),
                    });
                    toast.error(
                        `Sync gagal: ${result.reason || "kesalahan tidak diketahui"}`
                    );
                }
            }

            if (synced > 0) {
                toast.success(
                    `${synced} transaksi offline sudah terkirim.`,
                    { duration: 2500 }
                );
                router.reload({ only: ["cart", "products"] });
            }

        })().finally(() => {
            flushPromiseRef.current = null;
        });

        return flushPromiseRef.current;
    }, [offlineScopeKey]);

    // Flush pending transactions on mount (if online)
    useEffect(() => {
        if (navigator.onLine) {
            flushPendingTransactions().catch(() => {});
        }
    }, [flushPendingTransactions]);

    // Flush on reconnect
    useEffect(() => {
        const handleOnline = () => {
            flushPendingTransactions().catch(() => {});
        };

        window.addEventListener("online", handleOnline);
        return () => window.removeEventListener("online", handleOnline);
    }, [flushPendingTransactions]);
}
