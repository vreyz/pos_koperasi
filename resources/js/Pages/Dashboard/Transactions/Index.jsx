import React, { useCallback, useEffect, useMemo, useRef, useState } from "react";
import { Head, router, usePage } from "@inertiajs/react";
import toast from "react-hot-toast";
import { IconCamera, IconChevronLeft, IconLayoutGrid, IconPlayerPause, IconPrinter, IconToolsKitchen2 } from "@tabler/icons-react";
import POSLayout from "@/Layouts/POSLayout";
import { rupiah, useFlashToasts } from "@/Components/Cooperative/ui";
import { longDate } from "@/Components/Cooperative/InvoiceSheet";
import { formatNumberId } from "@/Components/Cooperative/inputs";
import BarcodeScanner from "@/Components/POS/BarcodeScanner";
import CustomerSelect from "@/Components/POS/CustomerSelect";
import HeldTransactions from "@/Components/POS/HeldTransactions";
import CustomPrice from "@/Components/POS/CustomPrice";
import KantinMenu from "@/Components/POS/KantinMenu";
import OpenCashier from "@/Components/POS/OpenCashier";
import ProductPicker from "@/Components/POS/ProductPicker";
import ProductSearch, { useProductIndex } from "@/Components/POS/ProductSearch";
import ShoppingTable from "@/Components/POS/ShoppingTable";
import SplitTenders from "@/Components/POS/SplitTenders";
import useBarcodeScanner from "@/Hooks/useBarcodeScanner";
import useCart, { rowKey } from "@/Hooks/useCart";
import useOfflineSales from "@/Hooks/useOfflineSales";
import { queueTransaction } from "@/Utils/offlineDb";

const EMPTY_TENDER = { method: "", amount: "", cash_received: "", bank_account_id: null };
const ORDER_TYPES = [
    { value: "in_store", label: "Di tempat" },
    { value: "takeaway", label: "Bawa pulang" },
    { value: "delivery", label: "Diantar" },
];
const digits = (event) => event.target.value.replace(/\D/g, "");
const roundUp = (value, step) => Math.ceil(value / step) * step;
const field = "h-9 w-full rounded-lg border border-slate-300 bg-white px-2 text-sm text-slate-900 focus:border-primary-500 focus:ring-2 focus:ring-primary-500/20 dark:border-slate-700 dark:bg-slate-900 dark:text-white";
const label = "mb-1 block text-xs font-medium text-slate-600 dark:text-slate-400";
const payButton = (active) =>
    `h-10 rounded-lg border px-2 text-sm font-semibold ${
        active
            ? "border-primary-600 bg-primary-600 text-white"
            : "border-slate-300 bg-white text-slate-800 hover:border-primary-500 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-100"
    }`;

export default function Index(props) {
    const { activeCashierShift } = usePage().props;
    useFlashToasts();

    return activeCashierShift ? <Cashier {...props} shift={activeCashierShift} /> : <OpenCashier warehouses={props.warehouses} />;
}

function Cashier({
    shift,
    cart: initialCart,
    customers = [],
    products = [],
    paymentGateways = [],
    defaultPaymentGateway = "cash",
    bankAccounts = [],
    shu = null,
    loyaltyTierOptions = [],
}) {
    const { auth, errors } = usePage().props;
    const offlineScopeKey = `${auth?.user?.id ?? "guest"}:${shift.warehouse_id ?? "none"}`;
    useOfflineSales(offlineScopeKey);

    const [customer, setCustomer] = useState(null);
    const [method, setMethod] = useState(defaultPaymentGateway ?? "cash");
    const [payLater, setPayLater] = useState(false);
    const [dueDate, setDueDate] = useState("");
    const [splitMode, setSplitMode] = useState(false);
    const [tenders, setTenders] = useState([EMPTY_TENDER, EMPTY_TENDER]);
    const [bankAccountId, setBankAccountId] = useState("");
    const [cashInput, setCashInput] = useState("");
    const [discountInput, setDiscountInput] = useState("");
    const [shippingInput, setShippingInput] = useState("");
    const [redeemPointsInput, setRedeemPointsInput] = useState("");
    const [voucherId, setVoucherId] = useState("");
    const [orderType, setOrderType] = useState("in_store");
    const [orderNote, setOrderNote] = useState("");

    const [selected, setSelected] = useState(null); // barang yang disorot di tabel
    const [showOthers, setShowOthers] = useState(false);
    const [customerOpen, setCustomerOpen] = useState(false);
    const [dialog, setDialog] = useState(null); // "products" | "kantin" | "held" | "camera"
    const [paying, setPaying] = useState(false); // layar HP: tampilan barang atau pembayaran
    const [lastScan, setLastScan] = useState("");
    const [submitting, setSubmitting] = useState(false);

    const searchRef = useRef(null);
    const cashRef = useRef(null);
    const submitRef = useRef(null);

    const discount = Number(discountInput) || 0;
    const shipping = Number(shippingInput) || 0;
    const cart = useCart(
        initialCart,
        {
            customer_id: customer?.id ?? null,
            discount,
            shipping_cost: shipping,
            redeem_points: Number(redeemPointsInput) || 0,
            customer_voucher_id: voucherId || null,
        },
        (message) => toast.error(message)
    );
    const { items, held, pricing, busy } = cart;
    const summary = pricing?.summary ?? {};
    const itemCount = items.reduce((total, item) => total + Number(item.qty), 0);

    // Selama server belum menjawab, total digeser sebesar perubahan di layar supaya angkanya langsung ikut.
    const localSubtotal = items.reduce((total, item) => total + Number(item.price), 0);
    const payable = !items.length
        ? 0
        : busy
          ? Math.max(0, Math.round(Number(summary.grand_total ?? 0) + localSubtotal - Number(summary.base_subtotal ?? 0)))
          : Number(summary.grand_total ?? 0);

    const isCash = !payLater && !splitMode && method === "cash";
    const cash = isCash ? Number(cashInput) || 0 : payable;
    const usesShu = !payLater && (splitMode ? tenders.some((tender) => tender.method === "shu") : method === "shu");
    const needsCustomer = payLater || usesShu || (!splitMode && method === "potong_gaji");

    // --- Kursor kembali ke kotak scan (bukan di HP, supaya papan ketik tidak muncul terus) ---
    const focusSearch = useCallback(() => {
        if (window.matchMedia("(pointer: fine)").matches) searchRef.current?.focus();
    }, []);
    useEffect(focusSearch, [focusSearch]);

    // --- Barang ---
    const index = useProductIndex(products);
    const kantinProducts = useMemo(() => products.filter((product) => product.is_kantin), [products]);

    const [asking, setAsking] = useState(null); // menu harga bebas yang menunggu nama dan harganya diketik
    const addProduct = (product, unit = null, qty = 1, customPrice = null, itemName = null) => {
        if (product.open_price && customPrice === null) return setAsking({ product, qty });
        setSelected(rowKey(product, customPrice, itemName));
        cart.add(product, unit, qty, customPrice, itemName);
    };
    const unknownCode = (code) => {
        setLastScan(`Tidak ditemukan: ${code}`);
        toast.error(`Barang tidak ada atau stoknya habis: ${code}`);
    };
    const scanCode = (code) => {
        const choice = index.find(code);
        if (!choice) return unknownCode(code);
        addProduct(choice.product, choice.unit);
        setLastScan(choice.product.title);
    };
    useBarcodeScanner(scanCode, { enabled: !dialog && !asking });

    const removeRow = (key) => {
        const i = items.findIndex((item) => item.key === key);
        if (i < 0) return;
        setSelected(items[i + 1]?.key ?? items[i - 1]?.key ?? null);
        cart.remove(key);
    };
    const moveRow = (step) => {
        if (!items.length) return;
        const i = items.findIndex((item) => item.key === selected);
        setSelected(items[i < 0 ? items.length - 1 : Math.min(items.length - 1, Math.max(0, i + step))].key);
    };
    const editQty = () => {
        const row = items.find((item) => item.key === selected) ?? items[items.length - 1];
        if (!row) return;
        setSelected(row.key);
        document.querySelector(`[data-qty="${row.key}"]`)?.focus();
    };

    const holdCart = async () => {
        if (!items.length) return toast.error("Belum ada barang untuk ditahan");
        if (await cart.hold(customer?.name?.slice(0, 50) ?? null)) {
            toast.success("Belanja ditahan");
            setCustomer(null);
            setCashInput("");
        }
        focusSearch();
    };
    const resumeCart = async (holdId) => {
        if (await cart.resume(holdId)) setDialog(null);
        focusSearch();
    };

    // --- Total dihitung ulang server saat pelanggan, diskon, ongkir, poin, atau voucher berubah ---
    const firstRun = useRef(true);
    useEffect(() => {
        if (firstRun.current) {
            firstRun.current = false;
            return;
        }
        cart.reprice();
    }, [customer?.id, discount, shipping, redeemPointsInput, voucherId]);

    useEffect(() => {
        if (!customer?.is_loyalty_member) {
            setRedeemPointsInput("");
            setVoucherId("");
        }
    }, [customer]);
    useEffect(() => {
        if (voucherId && !busy && !(pricing?.eligible_vouchers || []).some((voucher) => String(voucher.id) === String(voucherId))) setVoucherId("");
    }, [pricing, voucherId, busy]);

    // --- Cara bayar ---
    const { mainMethods, otherMethods } = useMemo(() => {
        const gateways = paymentGateways.filter((gateway) => gateway?.value && gateway.value !== "cash");
        const qris = gateways.some((gateway) => gateway.value === "qris") ? "qris" : "qris_manual";
        return {
            mainMethods: [
                { value: "cash", label: "Tunai" },
                { value: qris, label: "QRIS" },
                { value: "potong_gaji", label: "Potong Gaji" },
                { value: "shu", label: "Tukar SHU" },
            ],
            otherMethods: [
                { value: "card", label: "Kartu Debit/Kredit" },
                ...gateways.filter((gateway) => gateway.value !== "qris").map((gateway) => (gateway.value === "bank_transfer" ? { ...gateway, label: "Transfer" } : gateway)),
            ],
        };
    }, [paymentGateways]);

    const chooseMethod = (value) => {
        setSplitMode(false);
        setPayLater(false);
        setMethod(value);
        setShowOthers(false);
        if (value === "cash") setTimeout(() => cashRef.current?.focus());
        if (["potong_gaji", "shu"].includes(value) && !customer) setCustomerOpen(true);
    };
    const chooseSplit = () => {
        setPayLater(false);
        setSplitMode(true);
        setTenders([{ ...EMPTY_TENDER, method: "cash" }, EMPTY_TENDER]);
        setShowOthers(false);
    };
    const choosePayLater = () => {
        setSplitMode(false);
        setMethod("cash");
        setPayLater(true);
        setShowOthers(false);
        if (!customer) setCustomerOpen(true);
    };
    const otherActive = splitMode ? "Campuran" : payLater ? "Bayar Nanti" : otherMethods.find((option) => option.value === method)?.label;

    const activeTenders = tenders.filter((tender) => tender.method && Number(tender.amount) > 0);
    const splitRemaining = payable - activeTenders.reduce((total, tender) => total + Number(tender.amount), 0);

    const quickCash = payable > 0 ? [...new Set([payable, ...[10000, 20000, 50000, 100000].map((step) => roundUp(payable, step))])].sort((a, b) => a - b) : [];

    // --- Tukar SHU ---
    const shuRight = shu?.rights?.[customer?.id] ?? 0;
    const shuUsed = shu?.used?.[customer?.id] ?? 0;
    const shuLeft = shuRight - shuUsed;
    const shuAmount = splitMode ? activeTenders.filter((tender) => tender.method === "shu").reduce((total, tender) => total + Number(tender.amount), 0) : payable;

    // --- Bayar ---
    const problem = () => {
        if (!items.length) return "Belum ada barang";
        if (payLater && !customer) return "Pilih pelanggan dulu untuk bayar nanti";
        if (usesShu && !customer) return "Pilih nama pemilik SHU dulu";
        if (usesShu && shu?.final && shuAmount > shuLeft) return `Sisa SHU hanya ${rupiah(Math.max(0, shuLeft))}. Sisanya pakai Bayar Campuran`;
        if (needsCustomer && !customer) return "Pilih pegawai dulu untuk potong gaji";
        if (payLater && !dueDate) return "Isi tanggal jatuh tempo";
        if (isCash && cash < payable) return cashInput ? `Uang kurang ${rupiah(payable - cash)}` : "Isi uang diterima";
        if (!splitMode && !payLater && method === "bank_transfer" && !bankAccountId) return "Pilih rekening tujuan";
        if (splitMode) {
            if (activeTenders.length < 2) return "Isi dua cara bayar";
            if (splitRemaining !== 0) return splitRemaining > 0 ? `Kurang ${rupiah(splitRemaining)}` : `Kelebihan ${rupiah(-splitRemaining)}`;
            if (activeTenders.some((tender) => tender.method === "bank_transfer" && !tender.bank_account_id)) return "Pilih rekening tujuan transfer";
            if (activeTenders.some((tender) => tender.method === "cash" && tender.cash_received && Number(tender.cash_received) < Number(tender.amount))) return "Uang diterima kurang dari bagian tunai";
            if (!navigator.onLine) return "Bayar campuran tidak bisa saat offline";
        } else if (!navigator.onLine && !payLater && !["cash", "bank_transfer"].includes(method)) {
            return "Saat offline hanya bisa Tunai, Transfer, atau Bayar Nanti";
        }
        return null;
    };

    const resetPayment = () => {
        setCustomer(null);
        setMethod(defaultPaymentGateway ?? "cash");
        setPayLater(false);
        setDueDate("");
        setSplitMode(false);
        setBankAccountId("");
        setCashInput("");
        setDiscountInput("");
        setShippingInput("");
        setRedeemPointsInput("");
        setVoucherId("");
        setOrderType("in_store");
        setOrderNote("");
        setPaying(false);
    };

    const submit = () => {
        if (busy || submitting) return;
        const reason = problem();
        if (reason) {
            toast.error(reason);
            if (isCash && items.length) cashRef.current?.focus();
            else if (needsCustomer && !customer) setCustomerOpen(true);
            return;
        }

        const payment = {
            customer_id: customer?.id ?? null,
            discount,
            redeem_points: Number(redeemPointsInput) || 0,
            customer_voucher_id: voucherId || null,
            shipping_cost: shipping,
            grand_total: payable,
            cash,
            bank_account_id: !splitMode && !payLater && method === "bank_transfer" ? Number(bankAccountId) : null,
            pay_later: payLater,
            due_date: payLater ? dueDate : null,
            order_type: orderType,
            note: orderNote || null,
        };

        if (!navigator.onLine) {
            queueTransaction(
                {
                    ...payment,
                    client_uuid: crypto.randomUUID(),
                    payment_method: payLater ? "pay_later" : method,
                    payment_gateway: null,
                    items: items.map((item) => ({ product_id: item.product_id, unit_id: item.unit_id ?? null, qty: Number(item.qty), custom_price: item.custom_price ?? null, item_name: item.item_name ?? null })),
                },
                offlineScopeKey
            ).then(() => {
                cart.clear();
                resetPayment();
                toast.success("Transaksi disimpan offline. Akan dikirim saat online.");
            });
            return;
        }

        setSubmitting(true);
        router.post(
            route("transactions.store"),
            {
                ...payment,
                change: isCash ? cash - payable : 0,
                tenders: splitMode
                    ? activeTenders.map((tender) => ({
                          method: tender.method,
                          amount: Number(tender.amount),
                          cash_received: tender.method === "cash" ? Number(tender.cash_received || tender.amount) : null,
                          bank_account_id: tender.method === "bank_transfer" ? tender.bank_account_id : null,
                      }))
                    : null,
                payment_gateway: splitMode || payLater || method === "cash" ? null : method,
            },
            {
                onSuccess: (page) => !page.props.flash?.error && resetPayment(),
                onError: (failed) => toast.error(Object.values(failed)[0] || "Gagal menyimpan transaksi"),
                onFinish: () => setSubmitting(false),
            }
        );
    };

    // --- Tombol cepat: berlaku di mana pun kursor berada ---
    useEffect(() => {
        const handle = (event) => {
            const actions = {
                F1: () => { setDialog(null); setPaying(false); setTimeout(() => searchRef.current?.focus()); },
                F2: editQty,
                F3: () => { setPaying(true); setCustomerOpen(true); },
                F4: () => setDialog("products"),
                F6: holdCart,
                F7: () => setDialog("held"),
                F8: () => kantinProducts.length && setDialog(dialog === "kantin" ? null : "kantin"),
                F9: submit,
            };
            if (actions[event.key]) {
                event.preventDefault();
                // Selama Daftar Barang atau isian harga terbuka tombol cepat diam: pilihannya belum masuk belanja.
                if (!event.repeat && !asking && dialog !== "products") actions[event.key]();
            } else if (dialog !== "products" && event.key === "Delete" && event.target === document.body && selected) {
                removeRow(selected);
            }
        };
        window.addEventListener("keydown", handle);
        return () => window.removeEventListener("keydown", handle);
    });

    const closeDialog = () => {
        setDialog(null);
        focusSearch();
    };

    const extras = [
        ["Promo", -summary.promo_discount_total],
        ["Voucher", -summary.voucher_discount_total],
        ["Tukar poin", -summary.loyalty_discount_total],
        ["Diskon", -summary.manual_discount_total],
        ["Ongkos kirim", summary.shipping_cost],
        ["PPN", summary.tax_total],
    ].filter(([, amount]) => Number(amount));
    const change = cash - payable;
    const side = "flex h-11 shrink-0 items-center gap-1.5 rounded-lg border border-slate-300 bg-white px-3 text-sm font-semibold text-slate-700 hover:border-primary-500 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-200";

    return (
        <>
            <Head title="Transaksi" />

            <div className="flex h-full flex-col">
                <div className="flex min-h-0 flex-1">
                    {/* Kiri: barang yang dibeli */}
                    <section className={`min-w-0 flex-1 flex-col ${paying ? "hidden lg:flex" : "flex"}`}>
                        <div className="flex gap-2 border-b border-slate-200 bg-slate-50 p-2 dark:border-slate-800 dark:bg-slate-950">
                            <ProductSearch index={index} inputRef={searchRef} onPick={addProduct} onUnknown={unknownCode} onMoveRow={moveRow} onDeleteRow={() => selected && removeRow(selected)} />
                            <button type="button" onClick={() => { setLastScan(""); setDialog("camera"); }} aria-label="Scan dengan kamera" title="Scan barcode atau QR dengan kamera" className={`${side} lg:hidden`}>
                                <IconCamera size={20} />
                            </button>
                            <button type="button" onClick={() => setDialog("products")} aria-label="Daftar Barang" className={side}>
                                <IconLayoutGrid size={18} />
                                <span className="hidden sm:inline">Daftar Barang</span>
                            </button>
                            {kantinProducts.length > 0 && (
                                <button type="button" onClick={() => setDialog("kantin")} className={side}>
                                    <IconToolsKitchen2 size={18} />
                                    <span className="hidden sm:inline">Menu Kantin</span>
                                </button>
                            )}
                        </div>
                        <ShoppingTable
                            items={items}
                            pricing={pricing}
                            busy={busy}
                            selected={selected}
                            onSelect={setSelected}
                            onQty={cart.setQty}
                            onRemove={removeRow}
                            onScan={scanCode}
                            onDone={focusSearch}
                        />
                        <div className="flex items-center gap-3 border-t border-slate-200 bg-white p-2 dark:border-slate-800 dark:bg-slate-900 lg:hidden">
                            <div className="min-w-0 flex-1">
                                <p className="text-xs text-slate-500">{itemCount} barang</p>
                                <p className="truncate text-2xl font-bold tabular-nums text-slate-900 dark:text-white">{rupiah(payable)}</p>
                            </div>
                            <button type="button" aria-label="Tahan belanja" onClick={items.length ? holdCart : () => setDialog("held")} className={side}>
                                <IconPlayerPause size={18} />
                                {held.length > 0 && held.length}
                            </button>
                            <button type="button" disabled={!items.length} onClick={() => setPaying(true)} className="h-11 rounded-lg bg-primary-600 px-5 text-base font-semibold text-white disabled:opacity-40">Bayar</button>
                        </div>
                    </section>

                    {/* Kanan: total dan pembayaran */}
                    <aside className={`w-full min-w-0 flex-col border-slate-200 bg-slate-50 dark:border-slate-800 dark:bg-slate-950 lg:w-[340px] lg:flex-none lg:border-l xl:w-[380px] ${paying ? "flex" : "hidden lg:flex"}`}>
                        <div className="border-b border-slate-200 bg-white px-3 py-2 dark:border-slate-800 dark:bg-slate-900">
                            <div className="flex items-center justify-between text-sm text-slate-600 dark:text-slate-400">
                                <button type="button" onClick={() => setPaying(false)} className="-ml-1 flex h-9 items-center gap-1 font-medium text-primary-600 dark:text-primary-400 lg:hidden"><IconChevronLeft size={18} /> Barang</button>
                                <span className="hidden font-medium lg:inline">Total</span>
                                <span>{itemCount} barang</span>
                            </div>
                            <p aria-live="polite" className="text-right text-[42px] font-bold leading-tight tabular-nums text-slate-900 dark:text-white">{rupiah(payable)}</p>
                            {extras.length > 0 && !busy && (
                                <dl className="mt-1 space-y-0.5 text-xs text-slate-600 dark:text-slate-400">
                                    <div className="flex justify-between"><dt>Jumlah harga barang</dt><dd className="tabular-nums">{rupiah(summary.base_subtotal)}</dd></div>
                                    {extras.map(([name, amount]) => (
                                        <div key={name} className="flex justify-between"><dt>{name}</dt><dd className="tabular-nums">{amount < 0 ? "-" : "+"}{rupiah(Math.abs(amount))}</dd></div>
                                    ))}
                                </dl>
                            )}
                        </div>

                        <div className="min-h-0 flex-1 space-y-3 overflow-y-auto p-3">
                            <CustomerSelect customers={customers} selected={customer} onSelect={setCustomer} open={customerOpen} onOpenChange={setCustomerOpen} required={needsCustomer} error={errors?.customer_id} tierOptions={loyaltyTierOptions} />

                            <div data-tour="pos-payment" className="space-y-1.5">
                                <div className="grid grid-cols-2 gap-1.5">
                                    {mainMethods.map((option) => (
                                        <button key={option.value} type="button" onClick={() => chooseMethod(option.value)} className={payButton(!payLater && !splitMode && method === option.value)}>{option.label}</button>
                                    ))}
                                    <button type="button" aria-expanded={showOthers} onClick={() => setShowOthers(!showOthers)} className={`${payButton(Boolean(otherActive))} col-span-2`}>{otherActive ?? "Lainnya"}</button>
                                </div>
                                {showOthers && (
                                    <div className="grid grid-cols-2 gap-1.5 rounded-lg bg-slate-200/70 p-1.5 dark:bg-slate-800">
                                        {otherMethods.map((option) => <button key={option.value} type="button" onClick={() => chooseMethod(option.value)} className={payButton(false)}>{option.label}</button>)}
                                        <button type="button" onClick={chooseSplit} className={payButton(false)}>Bayar Campuran</button>
                                        <button type="button" onClick={choosePayLater} className={payButton(false)}>Bayar Nanti (Nota)</button>
                                    </div>
                                )}
                            </div>

                            {isCash && (
                                <div className="space-y-1.5">
                                    <label className="block">
                                        <span className={label}>Uang diterima</span>
                                        <input
                                            ref={cashRef}
                                            type="text"
                                            inputMode="numeric"
                                            value={formatNumberId(cashInput)}
                                            onChange={(event) => setCashInput(digits(event))}
                                            onFocus={(event) => event.target.select()}
                                            onKeyDown={(event) => {
                                                if (event.key !== "Enter") return;
                                                // 8 angka atau lebih berarti scanner menembak saat kursor di sini, bukan uang.
                                                if (cashInput.length >= 8) {
                                                    scanCode(cashInput);
                                                    setCashInput("");
                                                } else submitRef.current?.focus();
                                            }}
                                            placeholder="0"
                                            className="h-12 w-full rounded-lg border border-slate-300 bg-white px-3 text-right text-2xl font-semibold tabular-nums text-slate-900 focus:border-primary-500 focus:ring-2 focus:ring-primary-500/20 dark:border-slate-700 dark:bg-slate-900 dark:text-white"
                                        />
                                    </label>
                                    <div className="grid grid-cols-3 gap-1.5">
                                        {quickCash.map((amount, i) => (
                                            <button key={amount} type="button" onClick={() => { setCashInput(String(amount)); submitRef.current?.focus(); }} className="h-9 rounded-lg border border-slate-300 bg-white text-xs font-semibold tabular-nums text-slate-700 hover:border-primary-500 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-200">
                                                {i === 0 ? "Uang pas" : formatNumberId(amount)}
                                            </button>
                                        ))}
                                    </div>
                                    <div className="flex items-baseline justify-between pt-1">
                                        <span className="text-sm text-slate-600 dark:text-slate-400">{cashInput && change < 0 ? "Kurang" : "Kembalian"}</span>
                                        <span className={`text-3xl font-bold tabular-nums ${!cashInput || !payable ? "text-slate-400" : change < 0 ? "text-amber-700 dark:text-amber-400" : "text-emerald-700 dark:text-emerald-400"}`}>
                                            {rupiah(cashInput && payable ? Math.abs(change) : 0)}
                                        </span>
                                    </div>
                                </div>
                            )}

                            {!payLater && !splitMode && method === "qris_manual" && <p className="text-sm text-slate-600 dark:text-slate-400">Pelanggan scan QRIS koperasi. Cek uangnya sudah masuk, baru tekan Bayar.</p>}
                            {usesShu && customer && (
                                <dl className="space-y-1 rounded-lg border border-slate-200 bg-white p-3 text-sm text-slate-700 dark:border-slate-800 dark:bg-slate-900 dark:text-slate-300">
                                    {[
                                        [`Jumlah SHU ${(shu?.periods ?? []).map((p) => p.year).join(" + ")}`, shuRight],
                                        ["Sudah ditukar", shuUsed],
                                        ["Belanja ini", shuAmount],
                                    ].map(([name, amount]) => (
                                        <div key={name} className="flex justify-between"><dt>{name}</dt><dd className="tabular-nums">{rupiah(amount)}</dd></div>
                                    ))}
                                    <div className={`flex items-baseline justify-between border-t border-slate-200 pt-1 font-semibold dark:border-slate-800 ${shuLeft < shuAmount ? "text-amber-700 dark:text-amber-400" : "text-emerald-700 dark:text-emerald-400"}`}>
                                        <dt>{shuLeft < shuAmount ? "SHU kurang" : "Sisa SHU setelah ini"}</dt>
                                        <dd className="text-xl tabular-nums">{rupiah(Math.abs(shuLeft - shuAmount))}</dd>
                                    </div>
                                    <p className="pt-1 text-xs text-slate-500 dark:text-slate-400">
                                        {shu?.periods?.length ? shu.periods.map((p) => `SHU ${p.year} berlaku sampai ${longDate(p.expires_at)}`).join(". ") : "Tidak ada SHU yang masih berlaku"}
                                    </p>
                                    {!shu?.final && <p className="pt-1 text-xs text-amber-700 dark:text-amber-400">SHU ini belum disahkan. Angkanya masih bisa berubah dan belum membatasi kasir.</p>}
                                </dl>
                            )}
                            {!payLater && !splitMode && method === "bank_transfer" && (
                                <label className="block">
                                    <span className={label}>Rekening tujuan</span>
                                    <select value={bankAccountId} onChange={(event) => setBankAccountId(event.target.value)} className={field}>
                                        <option value="">Pilih rekening</option>
                                        {bankAccounts.map((bank) => <option key={bank.id} value={bank.id}>{bank.bank_name} - {bank.account_number}</option>)}
                                    </select>
                                </label>
                            )}
                            {payLater && (
                                <label className="block">
                                    <span className={label}>Tanggal jatuh tempo</span>
                                    <input type="date" value={dueDate} onChange={(event) => setDueDate(event.target.value)} className={field} />
                                </label>
                            )}
                            {splitMode && (
                                <SplitTenders
                                    tenders={tenders}
                                    options={[...mainMethods, ...otherMethods].filter((option) => option.value !== "potong_gaji")}
                                    bankAccounts={bankAccounts}
                                    remaining={splitRemaining}
                                    onChange={(i, patch) => setTenders((now) => now.map((tender, n) => (n === i ? { ...tender, ...patch } : tender)))}
                                />
                            )}

                            <details className="rounded-lg border border-slate-200 bg-white dark:border-slate-800 dark:bg-slate-900">
                                <summary className="cursor-pointer px-3 py-2 text-sm font-medium text-slate-700 dark:text-slate-300">Diskon, catatan, pengiriman</summary>
                                <div className="space-y-2.5 px-3 pb-3">
                                    <label className="block">
                                        <span className={label}>Diskon (Rp)</span>
                                        <input type="text" inputMode="numeric" placeholder="0" value={formatNumberId(discountInput)} onChange={(event) => setDiscountInput(digits(event))} className={`${field} text-right tabular-nums`} />
                                    </label>
                                    <label className="block">
                                        <span className={label}>Catatan</span>
                                        <input type="text" maxLength={1000} placeholder="Opsional" value={orderNote} onChange={(event) => setOrderNote(event.target.value)} className={field} />
                                    </label>
                                    <label className="block">
                                        <span className={label}>Tipe pesanan</span>
                                        <select value={orderType} onChange={(event) => { setOrderType(event.target.value); if (event.target.value !== "delivery") setShippingInput(""); }} className={field}>
                                            {ORDER_TYPES.map((type) => <option key={type.value} value={type.value}>{type.label}</option>)}
                                        </select>
                                    </label>
                                    {orderType === "delivery" && (
                                        <label className="block">
                                            <span className={label}>Ongkos kirim (Rp)</span>
                                            <input type="text" inputMode="numeric" placeholder="0" value={formatNumberId(shippingInput)} onChange={(event) => setShippingInput(digits(event))} className={`${field} text-right tabular-nums`} />
                                        </label>
                                    )}
                                    {customer?.is_loyalty_member && (
                                        <label className="block">
                                            <span className={label}>Tukar poin (ada {summary.available_loyalty_points ?? 0})</span>
                                            <input type="text" inputMode="numeric" placeholder="0" value={redeemPointsInput} onChange={(event) => setRedeemPointsInput(digits(event))} className={`${field} text-right tabular-nums`} />
                                        </label>
                                    )}
                                    {(pricing?.eligible_vouchers || []).length > 0 && (
                                        <label className="block">
                                            <span className={label}>Voucher</span>
                                            <select value={voucherId} onChange={(event) => setVoucherId(event.target.value)} className={field}>
                                                <option value="">Tanpa voucher</option>
                                                {pricing.eligible_vouchers.map((voucher) => <option key={voucher.id} value={voucher.id}>{voucher.code} - {voucher.name}</option>)}
                                            </select>
                                        </label>
                                    )}
                                </div>
                            </details>
                        </div>

                        <div className="border-t border-slate-200 bg-white p-3 dark:border-slate-800 dark:bg-slate-900">
                            <button
                                ref={submitRef}
                                type="button"
                                onClick={submit}
                                disabled={!items.length || submitting}
                                className="flex h-14 w-full items-center justify-center gap-2 rounded-lg bg-primary-600 text-lg font-bold text-white hover:bg-primary-700 focus:outline-none focus:ring-4 focus:ring-primary-500/40 disabled:cursor-not-allowed disabled:opacity-40"
                            >
                                <IconPrinter size={20} />
                                {submitting ? "Menyimpan…" : "Bayar dan cetak"}
                                <kbd className="hidden rounded bg-white/20 px-1.5 py-0.5 text-xs font-semibold lg:block">F9</kbd>
                            </button>
                        </div>
                    </aside>
                </div>

                <div className="hidden flex-none items-center gap-1 border-t border-slate-200 bg-white px-2 py-1 text-xs text-slate-600 dark:border-slate-800 dark:bg-slate-900 dark:text-slate-400 lg:flex">
                    {[
                        ["F2", "Jumlah", editQty],
                        ["Del", "Hapus", () => selected && removeRow(selected)],
                        ["F4", "Daftar Barang", () => setDialog("products")],
                        ["F6", "Tahan", holdCart],
                        ["F7", `Daftar Tahan${held.length ? ` (${held.length})` : ""}`, () => setDialog("held")],
                        ...(kantinProducts.length ? [["F8", "Menu Kantin", () => setDialog("kantin")]] : []),
                    ].map(([key, name, action]) => (
                        <button key={key} type="button" tabIndex={-1} onClick={action} className="flex items-center gap-1.5 rounded px-2 py-1 hover:bg-slate-100 dark:hover:bg-slate-800">
                            <kbd className="rounded bg-slate-100 px-1.5 py-0.5 font-semibold text-slate-700 dark:bg-slate-800 dark:text-slate-200">{key}</kbd>
                            {name}
                        </button>
                    ))}
                </div>
            </div>

            {dialog === "products" && <ProductPicker index={index} items={items} onAdd={(picks) => picks.forEach(({ choice, qty }) => addProduct(choice.product, choice.unit, qty))} onClose={closeDialog} />}
            {dialog === "kantin" && !asking && <KantinMenu products={kantinProducts} items={items} onPick={(product) => addProduct(product)} onClose={closeDialog} />}
            {asking && (
                <CustomPrice
                    product={asking.product}
                    onSubmit={(name, price) => {
                        addProduct(asking.product, null, asking.qty, price, name);
                        setAsking(null);
                        if (!dialog) focusSearch();
                    }}
                    onClose={() => {
                        setAsking(null);
                        if (!dialog) focusSearch();
                    }}
                />
            )}
            {dialog === "held" && <HeldTransactions held={held} hasActiveCart={items.length > 0} onResume={resumeCart} onDelete={cart.clearHold} onClose={closeDialog} />}
            {dialog === "camera" && (
                <BarcodeScanner onScan={scanCode} onClose={closeDialog}>
                    <div className="flex items-baseline justify-between gap-3">
                        <span className="min-w-0 truncate text-sm">{lastScan || "Belum ada barang"}</span>
                        <span className="shrink-0 text-lg font-bold tabular-nums">{rupiah(payable)}</span>
                    </div>
                </BarcodeScanner>
            )}
        </>
    );
}

Index.layout = (page) => <POSLayout children={page} />;
