import React, { useEffect, useState } from "react";
import { usePage } from "@inertiajs/react";
import { IconChevronDown } from "@tabler/icons-react";
import LinkItem from "@/Components/Dashboard/LinkItem";
import Menu, { findActiveItem } from "@/Utils/Menu";

export default function Sidebar({ sidebarOpen }) {
    const { url, props } = usePage();
    const { auth, storeProfile, appVersion } = props;
    const sections = Menu()
        .map((s) => ({ ...s, details: s.details.filter((d) => d.permissions) }))
        .filter((s) => s.details.length > 0);
    const active = findActiveItem(sections, url);

    // Satu kelompok terbuka sekaligus; yang memuat halaman saat ini terbuka sendiri.
    const activeSection = sections.find((s) => s.icon && s.details.includes(active))?.title;
    const [openSection, setOpenSection] = useState(activeSection);
    useEffect(() => {
        if (activeSection) setOpenSection(activeSection);
    }, [activeSection, url]);

    const storeName = storeProfile?.name || "KASIR";
    const storeLogo = storeProfile?.logo || null;
    // Inisial seperti lambang di halaman login: "Koperasi Kaban Jawara" → "KJ".
    const words = storeName.replace(/^koperasi\s+/i, "").split(/\s+/).filter(Boolean);
    const storeInitial =
        ((words[0]?.[0] ?? "") + (words[1]?.[0] ?? "")).toUpperCase() ||
        auth?.user?.name?.charAt(0)?.toUpperCase() ||
        "K";
    const emblem = "shrink-0 rounded-full bg-accent-500 ring-2 ring-accent-500 ring-offset-2 ring-offset-primary-950 flex items-center justify-center";

    return (
        <div
            className={`
                ${sidebarOpen ? "translate-x-0 w-[260px]" : "-translate-x-full w-[260px]"}
                md:translate-x-0 ${sidebarOpen ? "md:w-[260px]" : "md:w-[80px]"}
                fixed md:relative inset-y-0 left-0 z-40
                flex h-screen flex-col overflow-hidden md:sticky md:top-0 md:self-stretch md:shrink-0
                border-r border-white/5
                kawung-navy text-slate-300
                transition-all duration-300 ease-in-out
            `}
        >
            {/* Logo */}
            <div className="flex items-center justify-center h-14 border-b border-white/10">
                {sidebarOpen ? (
                    <div className="flex w-full min-w-0 items-center gap-3 px-4">
                        {storeLogo ? (
                            <img
                                src={storeLogo}
                                alt={storeName}
                                className="w-9 h-9 shrink-0 rounded-full object-cover ring-2 ring-accent-500"
                            />
                        ) : (
                            <div className={`w-9 h-9 ${emblem}`}>
                                <span className="text-primary-950 font-extrabold text-xs tracking-tight">
                                    {storeInitial}
                                </span>
                            </div>
                        )}
                        {/* Nama panjang (mis. "Koperasi Kaban Jawara") turun ke 2 baris, tidak terpotong. */}
                        <span title={storeName} className={`min-w-0 font-bold leading-tight text-white line-clamp-2 break-words ${storeName.length > 14 ? "text-sm" : "text-lg"}`}>
                            {storeName}
                        </span>
                    </div>
                ) : (
                    storeLogo ? (
                        <img
                            src={storeLogo}
                            alt={storeName}
                            className="w-8 h-8 rounded-full object-cover ring-2 ring-accent-500"
                        />
                    ) : (
                        <div className={`w-8 h-8 ${emblem}`}>
                            <span className="text-primary-950 font-extrabold text-[11px]">
                                {storeInitial}
                            </span>
                        </div>
                    )
                )}
            </div>

            {/* Navigation */}
            <nav className="dashboard-scrollbar min-h-0 flex-1 overflow-y-auto py-2">
                {sections.map((section) => {
                    const open = !section.icon || openSection === section.title;
                    const current = section.details.includes(active);
                    return (
                        <div key={section.title} data-section={section.key} className={section.icon ? "" : "mb-1 border-b border-white/10 pb-1"}>
                            {section.icon && (
                                <button
                                    type="button"
                                    onClick={() => setOpenSection(open ? null : section.title)}
                                    aria-expanded={open}
                                    title={section.title}
                                    className={`flex w-full items-center gap-3 py-1.5 text-sm font-semibold transition-colors hover:bg-white/5 hover:text-white ${sidebarOpen ? "px-4" : "justify-center"} ${current || open ? "text-white" : "text-slate-200"}`}
                                >
                                    <span className={`flex h-8 w-8 shrink-0 items-center justify-center rounded-lg transition-colors ${current || open ? "bg-menu text-primary-950" : "bg-menu/20 text-menu"}`}>{section.icon}</span>
                                    {sidebarOpen && (
                                        <>
                                            <span className="text-left leading-tight">{section.title}</span>
                                            <IconChevronDown size={16} className={`ml-auto shrink-0 transition-transform ${open ? "rotate-180" : ""}`} />
                                        </>
                                    )}
                                </button>
                            )}
                            {open && (
                                <div className={section.icon && sidebarOpen ? "mb-2 ml-8 mr-2 mt-0.5 border-l-2 border-menu pl-1.5" : "px-2"}>
                                    {section.details.map((detail) => (
                                        <LinkItem
                                            key={detail.href}
                                            title={detail.title}
                                            icon={detail.icon}
                                            href={detail.href}
                                            badge={detail.badge}
                                            active={detail === active}
                                            access={detail.permissions}
                                            sidebarOpen={sidebarOpen}
                                        />
                                    ))}
                                </div>
                            )}
                        </div>
                    );
                })}
            </nav>

            {/* Version/Footer */}
            {sidebarOpen && (
                <div className="px-4 py-2 border-t border-white/10">
                    <p className="text-[10px] text-slate-500 text-center">
                        Point of Sales {appVersion}
                    </p>
                </div>
            )}
        </div>
    );
}
