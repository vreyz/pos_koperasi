import { useCallback, useEffect, useRef, useState } from "react";
import axios from "axios";

/** Sama dengan `key` dari server (TransactionController::cartState). */
export const rowKey = (product, customPrice = null, itemName = null) => (customPrice === null ? product.id : `${product.id}@${customPrice}@${itemName ?? ""}`);

/**
 * Isi keranjang kasir. Layar berubah seketika, lalu server menyusul satu per satu
 * sesuai urutan (scan cepat tidak saling mendahului). Jawaban server selalu berisi
 * keranjang dan total lengkap, dan dipakai begitu antrean kosong.
 */
export default function useCart(initial, pricingParams, onError) {
    const [cart, setCart] = useState(initial);
    const [pending, setPending] = useState(0);
    const server = useRef(initial); // keadaan terakhir menurut server
    const queue = useRef(Promise.resolve());
    const waiting = useRef(0);
    const repriceQueued = useRef(false);
    const params = useRef(pricingParams);
    params.current = pricingParams;
    const fail = useRef(onError);
    fail.current = onError;

    useEffect(() => {
        server.current = initial;
        setCart(initial);
    }, [initial]);

    const run = useCallback((request) => {
        waiting.current++;
        setPending(waiting.current);
        const job = queue.current.then(async () => {
            let ok = true;
            try {
                const response = await request();
                const state = response?.data?.data;
                // Hitung ulang hanya mengirim harga (yang juga punya "items"), jadi kenali keranjang dari "pricing".
                if (state?.pricing) server.current = state;
                else if (state) server.current = { ...server.current, pricing: state };
            } catch (error) {
                ok = false;
                const status = error?.response?.status;
                if (status === 401 || status === 419) window.location.reload();
                fail.current?.(
                    error?.response?.data?.message ||
                        (error?.response ? "Gagal menyimpan. Coba lagi." : "Tidak tersambung ke server.")
                );
            }
            waiting.current--;
            setPending(waiting.current);
            if (waiting.current === 0) setCart(server.current);
            return ok;
        });
        queue.current = job;
        return job;
    }, []);

    // Baris dikenali dari barangnya (dan harga serta namanya, untuk Input Manual), karena nomor baris baru diketahui setelah server menjawab.
    const rowId = (key) => server.current.items.find((item) => item.key === key)?.id;

    const add = (product, unit = null, qty = 1, customPrice = null, itemName = null) => {
        const key = rowKey(product, customPrice, itemName);
        setCart((now) => {
            const row = now.items.find((item) => item.key === key);
            const unitPrice = Number(customPrice ?? unit?.sell_price ?? product.sell_price ?? 0);
            const items = row
                ? now.items.map((item) =>
                      item === row ? { ...item, qty: item.qty + qty, price: (item.price / item.qty) * (item.qty + qty) } : item
                  )
                : [
                      ...now.items,
                      { id: `tmp-${key}`, key, custom_price: customPrice, item_name: itemName, product_id: product.id, title: itemName ?? product.title, unit_code: unit?.code, qty, price: unitPrice * qty },
                  ];
            return { ...now, items };
        });
        return run(() =>
            axios.post(route("transactions.addToCart"), {
                ...params.current,
                product_id: product.id,
                qty,
                unit_id: unit?.unit_id,
                custom_price: customPrice,
                item_name: itemName,
            })
        );
    };

    const setQty = (key, qty) => {
        setCart((now) => ({
            ...now,
            items: now.items.map((item) =>
                item.key === key ? { ...item, qty, price: (item.price / item.qty) * qty } : item
            ),
        }));
        return run(() => {
            const id = rowId(key);
            return id && axios.patch(route("transactions.updateCart", id), { ...params.current, qty });
        });
    };

    const remove = (key) => {
        setCart((now) => ({ ...now, items: now.items.filter((item) => item.key !== key) }));
        return run(() => {
            const id = rowId(key);
            return id && axios.delete(route("transactions.destroyCart", id), { data: params.current });
        });
    };

    const hold = (label) => run(() => axios.post(route("transactions.hold"), { ...params.current, label }));
    const resume = (id) => run(() => axios.post(route("transactions.resume", id), params.current));
    const clearHold = (id) => run(() => axios.delete(route("transactions.clearHold", id), { data: params.current }));

    // Pelanggan, diskon, ongkir, poin, atau voucher berubah: cukup satu hitung ulang di antrean.
    const reprice = useCallback(() => {
        if (repriceQueued.current) return;
        repriceQueued.current = true;
        run(() => {
            repriceQueued.current = false;
            return axios.post(route("transactions.pricing-preview"), params.current);
        });
    }, [run]);

    const clear = () => {
        server.current = { ...server.current, items: [], pricing: { items: [], summary: {} } };
        setCart(server.current);
    };

    return { ...cart, busy: pending > 0, add, setQty, remove, hold, resume, clearHold, reprice, clear };
}
