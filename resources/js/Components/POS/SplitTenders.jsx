import React from "react";
import { rupiah } from "@/Components/Cooperative/ui";
import { formatNumberId } from "@/Components/Cooperative/inputs";

const field = "h-9 w-full rounded-lg border border-slate-300 bg-white px-2 text-sm text-slate-900 dark:border-slate-700 dark:bg-slate-900 dark:text-white";
const digits = (event) => event.target.value.replace(/\D/g, "");

/** Bayar campuran: dua cara bayar untuk satu belanja. */
export default function SplitTenders({ tenders, options, bankAccounts, remaining, onChange }) {
    return (
        <div className="space-y-3">
            {tenders.map((tender, i) => (
                <div key={i} className="space-y-1.5">
                    <div className="grid grid-cols-2 gap-1.5">
                        <select aria-label={`Cara bayar ${i + 1}`} value={tender.method} onChange={(event) => onChange(i, { method: event.target.value, bank_account_id: null })} className={field}>
                            <option value="">Cara bayar {i + 1}</option>
                            {options.map((option) => <option key={option.value} value={option.value}>{option.label}</option>)}
                        </select>
                        <input
                            type="text" inputMode="numeric" aria-label={`Nominal ${i + 1}`} placeholder="Nominal" disabled={!tender.method}
                            value={formatNumberId(tender.amount)} onChange={(event) => onChange(i, { amount: digits(event) })}
                            onFocus={(event) => (i > 0 && !Number(tender.amount) && remaining > 0 ? onChange(i, { amount: String(remaining) }) : event.target.select())}
                            className={`${field} text-right font-semibold tabular-nums disabled:opacity-50`}
                        />
                    </div>
                    {tender.method === "cash" && (
                        <input type="text" inputMode="numeric" aria-label="Uang diterima" placeholder="Uang diterima (opsional)" value={formatNumberId(tender.cash_received)} onChange={(event) => onChange(i, { cash_received: digits(event) })} className={`${field} text-right tabular-nums`} />
                    )}
                    {tender.method === "cash" && Number(tender.cash_received) > Number(tender.amount) && (
                        <p className="text-right text-sm font-semibold text-emerald-700 dark:text-emerald-400">Kembalian {rupiah(tender.cash_received - tender.amount)}</p>
                    )}
                    {tender.method === "bank_transfer" && bankAccounts.length > 0 && (
                        <select aria-label="Rekening tujuan" value={tender.bank_account_id ?? ""} onChange={(event) => onChange(i, { bank_account_id: Number(event.target.value) || null })} className={field}>
                            <option value="">Pilih rekening</option>
                            {bankAccounts.map((bank) => <option key={bank.id} value={bank.id}>{bank.bank_name} - {bank.account_number}</option>)}
                        </select>
                    )}
                </div>
            ))}
            <p className={`text-right text-sm font-semibold ${remaining === 0 ? "text-emerald-700 dark:text-emerald-400" : "text-amber-700 dark:text-amber-400"}`}>
                {remaining === 0 ? "Sudah pas" : remaining > 0 ? `Kurang ${rupiah(remaining)}` : `Kelebihan ${rupiah(-remaining)}`}
            </p>
        </div>
    );
}
