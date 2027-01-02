import { usePage } from "@inertiajs/react";
import { useTranslation } from "react-i18next";
import {
    IconAlertCircle,
    IconArrowsLeftRight,
    IconBooks,
    IconBox,
    IconBrandWhatsapp,
    IconBuildingStore,
    IconBuildingWarehouse,
    IconCalendarExclamation,
    IconCash,
    IconChartArrowsVertical,
    IconChartBar,
    IconChartBarPopular,
    IconChartInfographic,
    IconCirclePlus,
    IconClipboardCheck,
    IconClockHour6,
    IconCoins,
    IconCreditCard,
    IconCrown,
    IconCurrencyDollar,
    IconFileCertificate,
    IconFileDescription,
    IconFileInvoice,
    IconFileSearch,
    IconFolder,
    IconGift,
    IconId,
    IconLayout2,
    IconLayoutSidebar,
    IconLink,
    IconListDetails,
    IconPigMoney,
    IconReceipt2,
    IconRulerMeasure,
    IconSettings,
    IconShoppingBag,
    IconShoppingCart,
    IconSpeakerphone,
    IconTable,
    IconToolsKitchen2,
    IconTruckDelivery,
    IconTruckReturn,
    IconUserBolt,
    IconUserShield,
    IconUsers,
    IconUsersGroup,
    IconUsersPlus,
    IconWallet,
} from "@tabler/icons-react";
import hasAnyPermission from "./Permission";
import React from "react";

export const menuPath = (href) => {
    try {
        return new URL(href, window.location.origin).pathname;
    } catch {
        return href;
    }
};

/** Menu untuk halaman yang sedang dibuka: alamat yang paling cocok, termasuk halaman di bawahnya (mis. tambah/ubah). */
export const findActiveItem = (sections, url) => {
    const path = menuPath(url);
    return sections
        .flatMap((s) => s.details)
        .filter((d) => {
            const p = menuPath(d.href);
            return path === p || (p !== "/dashboard" && path.startsWith(`${p}/`)) || (d.match && path.startsWith(d.match));
        })
        .sort((a, b) => menuPath(b.href).length - menuPath(a.href).length)[0];
};

/** Menu samping, dikelompokkan menurut pekerjaan. Kelompok tanpa ikon selalu terbuka. `key` menentukan warnanya (menu-colors.css). */
export default function Menu({ includeHidden = false } = {}) {
    const { t } = useTranslation();
    const { props } = usePage();
    const hidden = includeHidden ? [] : props.hiddenMenus || [];
    const item = (title, href, Icon, permission, extra = {}) => ({
        title,
        href,
        icon: <Icon size={20} strokeWidth={1.5} />,
        permissions: hasAnyPermission([].concat(permission)),
        ...extra,
    });

    const sections = [
        {
            key: "home",
            title: t("sidebar.sections.home"),
            details: [
                item(t("sidebar.items.dashboard"), route("dashboard"), IconLayout2, "dashboard-access"),
                item("Kedaluwarsa Barang", route("product-expiry.index"), IconCalendarExclamation, ["products-access", "product-expiry-edit"], { badge: (props.expiryAlert?.expired || 0) + (props.expiryAlert?.soon || 0) }),
            ],
        },
        {
            key: "shop",
            title: t("sidebar.sections.shop"),
            icon: <IconBuildingStore size={20} strokeWidth={1.5} />,
            details: [
                item(t("sidebar.items.transactions"), route("transactions.index"), IconShoppingCart, "transactions-access"),
                item(t("sidebar.items.transactionHistory"), route("transactions.history"), IconClockHour6, ["transactions-access", "transactions-view"]),
                item(t("sidebar.items.cashierShifts"), route("cashier-shifts.index"), IconWallet, "cashier-shifts-access"),
                item(t("sidebar.items.salesReturns"), route("sales-returns.index"), IconFileCertificate, "sales-returns-access"),
                item(t("sidebar.items.receivables"), route("receivables.index"), IconFileInvoice, "receivables-access"),
                item(t("sidebar.items.customers"), route("customers.index"), IconUsersPlus, "customers-access"),
                item(t("sidebar.items.agingReminders"), route("aging.index"), IconChartBar, "receivables-access"),
                item("Rekap Kantin", route("accounting.kantin"), IconBooks, ["accounting-access", "kantin-manage"]),
                item(t("sidebar.items.discountApproval"), route("discount-approvals.pending"), IconAlertCircle, "discounts-approve"),
                item(t("sidebar.items.dineOrders"), route("dine-orders.index"), IconToolsKitchen2, "dine-orders-access"),
                item(t("sidebar.items.dineTables"), route("dine-tables.index"), IconTable, "dine-tables-access"),
                item(t("sidebar.items.dineAreas"), route("dine-areas.index"), IconFolder, "dine-tables-access"),
            ],
        },
        {
            key: "stock",
            title: t("sidebar.sections.stock"),
            icon: <IconBox size={20} strokeWidth={1.5} />,
            details: [
                item(t("sidebar.items.products"), route("products.index"), IconBox, "products-access"),
                item(t("sidebar.items.categories"), route("categories.index"), IconFolder, "categories-access"),
                item(t("sidebar.items.priceLists"), route("price-lists.index"), IconListDetails, "price-lists-access"),
                item(t("sidebar.items.stockOpname"), route("stock-opnames.index"), IconFileDescription, "stock-opnames-access"),
                item(t("sidebar.items.stockMutations"), route("stock-mutations.index"), IconChartArrowsVertical, "stock-mutations-access"),
                item(t("sidebar.items.stockTransfers"), route("stock-transfers.index"), IconArrowsLeftRight, "stock-transfers-access"),
            ],
        },
        {
            key: "purchasing",
            title: t("sidebar.sections.purchasing"),
            icon: <IconTruckDelivery size={20} strokeWidth={1.5} />,
            details: [
                item(t("sidebar.items.purchaseOrders"), route("purchase-orders.index"), IconClipboardCheck, "purchase-orders-access"),
                item(t("sidebar.items.goodsReceiving"), route("goods-receivings.index"), IconTruckDelivery, "goods-receivings-access"),
                item("Konsinyasi (titipan)", route("consignments.index"), IconTruckDelivery, ["products-access", "consignments-move", "consignments-pay"]),
                item(t("sidebar.items.supplierReturns"), route("supplier-returns.index"), IconTruckReturn, "supplier-returns-access"),
                item(t("sidebar.items.supplierPayables"), route("payables.index"), IconCurrencyDollar, ["payables-access", "payables-view"]),
                item(t("sidebar.items.suppliers"), route("suppliers.index"), IconBuildingWarehouse, ["suppliers-access", "suppliers-view"]),
            ],
        },
        {
            key: "cooperative",
            title: t("sidebar.sections.cooperative"),
            icon: <IconUsersGroup size={20} strokeWidth={1.5} />,
            details: [
                item(t("sidebar.items.employees"), route("employees.index"), IconId, "employees-access"),
                item(t("sidebar.items.board"), route("board.index"), IconUsersGroup, "board-access"),
            ],
        },
        {
            key: "savingsShu",
            title: t("sidebar.sections.savingsShu"),
            icon: <IconPigMoney size={20} strokeWidth={1.5} />,
            details: [
                item(t("sidebar.items.savings"), route("savings.index"), IconPigMoney, "savings-access"),
                item(t("sidebar.items.nameLinks"), route("name-links.index"), IconLink, "employees-access"),
                item(t("sidebar.items.shu"), route("shu.index"), IconCoins, "shu-access"),
            ],
        },
        {
            key: "financing",
            title: t("sidebar.sections.financing"),
            icon: <IconCash size={20} strokeWidth={1.5} />,
            details: [
                item(t("sidebar.items.financingDana"), route("financing.index", "dana"), IconCash, "financing-access", { match: "/dashboard/financing-" }),
                item(t("sidebar.items.financingBarang"), route("financing.index", "barang"), IconShoppingBag, "financing-access"),
                item(t("sidebar.items.deductions"), route("deductions.index"), IconReceipt2, "deductions-access"),
            ],
        },
        {
            key: "accounting",
            title: t("sidebar.sections.accounting"),
            icon: <IconBooks size={20} strokeWidth={1.5} />,
            details: [
                item("Catat Kejadian", route("accounting.record"), IconBooks, "accounting-create"),
                item("Jurnal", route("accounting.journals"), IconBooks, "accounting-access"),
                item("Buku Besar", route("accounting.ledger"), IconBooks, "accounting-access"),
                item("Neraca Saldo", route("accounting.trial-balance"), IconBooks, "accounting-access"),
                item("Laporan Keuangan", route("accounting.reports"), IconBooks, "accounting-access"),
                item("COA & Pengaturan", route("accounting.accounts"), IconBooks, "accounting-access"),
                item("Saldo Awal", route("accounting.opening"), IconBooks, "accounting-access"),
                item(t("sidebar.items.salesReport"), route("reports.sales.index"), IconChartArrowsVertical, "reports-access"),
                item(t("sidebar.items.profitReport"), route("reports.profits.index"), IconChartBarPopular, "profits-access"),
                item(t("sidebar.items.advancedInsights"), route("reports.insights.index"), IconChartBar, "reports-access"),
            ],
        },
        {
            key: "promo",
            title: t("sidebar.sections.promo"),
            icon: <IconUsers size={20} strokeWidth={1.5} />,
            details: [
                item(t("sidebar.items.members"), route("members.index"), IconCrown, "customers-access"),
                item(t("sidebar.items.pricePromos"), route("pricing-rules.index"), IconChartInfographic, "pricing-rules-access"),
                item(t("sidebar.items.customerVouchers"), route("customer-vouchers.index"), IconCreditCard, "customer-vouchers-access"),
                item(t("sidebar.items.loyalty"), route("settings.loyalty"), IconGift, "settings-manage"),
                item(t("sidebar.items.customerSegments"), route("customer-segments.index"), IconUsers, "customer-segments-access"),
                item(t("sidebar.items.crmCampaigns"), route("crm-campaigns.index"), IconSpeakerphone, "crm-campaigns-access"),
                item(t("sidebar.items.crmReminders"), route("crm-reminders.index"), IconClockHour6, "crm-reminders-access"),
                item(t("sidebar.items.whatsApp"), route("settings.whatsapp"), IconBrandWhatsapp, "whatsapp-settings-access"),
            ],
        },
        {
            key: "settings",
            title: t("sidebar.sections.settings"),
            icon: <IconSettings size={20} strokeWidth={1.5} />,
            details: [
                item(t("sidebar.items.storeProfile"), route("settings.store"), IconBuildingStore, "settings-manage"),
                item(t("sidebar.items.outlets"), route("settings.outlets.index"), IconBuildingStore, "outlets-access"),
                item(t("sidebar.items.bankAccounts"), route("settings.bank-accounts.index"), IconCreditCard, "payment-settings-access"),
                item(t("sidebar.items.units"), route("settings.units.index"), IconRulerMeasure, "units-access"),
                item(t("sidebar.items.warehouses"), route("settings.warehouses.index"), IconBuildingWarehouse, "warehouses-access"),
                item(t("sidebar.items.paymentGateway"), route("settings.payments.edit"), IconCreditCard, "payment-settings-access"),
                item(t("sidebar.items.salesTarget"), route("settings.target"), IconChartInfographic, "settings-manage"),
                item(t("sidebar.items.menuSettings"), route("settings.menus"), IconLayoutSidebar, "menu-settings"),
                item(t("sidebar.items.usersList"), route("users.index"), IconTable, "users-access"),
                item(t("sidebar.items.usersCreate"), route("users.create"), IconCirclePlus, "users-create"),
                item(t("sidebar.items.roles"), route("roles.index"), IconUserShield, "roles-access"),
                item(t("sidebar.items.permissions"), route("permissions.index"), IconUserBolt, "permissions-access"),
                item(t("sidebar.items.auditLogs"), route("audit-logs.index"), IconFileSearch, "audit-logs-access"),
            ],
        },
    ];

    if (hidden.length === 0) {
        return sections;
    }

    // Menu yang disembunyikan lewat Pengaturan → Tampilan Menu.
    return sections
        .map((section) => ({ ...section, details: section.details.filter((d) => !hidden.includes(menuPath(d.href))) }))
        .filter((section) => section.details.length > 0);
}
