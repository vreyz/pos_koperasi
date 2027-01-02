import React, { useEffect, useLayoutEffect, useState } from "react";
import { usePage } from "@inertiajs/react";
import {
    IconLayout2,
    IconMenu2,
    IconMoon,
    IconSun,
    IconSearch,
    IconQuestionMark,
} from "@tabler/icons-react";
import AuthDropdown from "@/Components/Dashboard/AuthDropdown";
import LanguageSwitcher from "@/Components/Dashboard/LanguageSwitcher";
import OutletSwitcher from "@/Components/Dashboard/OutletSwitcher";
import Menu, { findActiveItem } from "@/Utils/Menu";
import Notification from "@/Components/Dashboard/Notification";
import { useTour } from "@/Hooks/useTour";
import i18n from "@/i18n";

export default function Navbar({ toggleSidebar, themeSwitcher, darkMode }) {
    const { url, props } = usePage();
    const { auth, storeProfile } = props;
    const { start: startTour, isActive: tourActive } = useTour("dashboard");
    // Termasuk menu yang disembunyikan, supaya judul dan warnanya tetap benar bila halamannya dibuka.
    const sections = Menu({ includeHidden: true });
    const activeItem = findActiveItem(sections, url);
    const section = sections.find((s) => s.details.includes(activeItem)) || sections[0];
    const currentTitle = activeItem?.title || "Dashboard";

    // Warna kelompok menu dipasang di <html> supaya dialog (di luar halaman) ikut berwarna.
    useLayoutEffect(() => {
        document.documentElement.dataset.section = section.key;
        return () => {
            delete document.documentElement.dataset.section;
        };
    }, [section.key]);

    const storeName = storeProfile?.name || "KASIR";
    const storeInitial = storeName?.charAt(0)?.toUpperCase() || "K";

    const [isMobile, setIsMobile] = useState(false);

    useEffect(() => {
        const handleResize = () => setIsMobile(window.innerWidth <= 768);
        window.addEventListener("resize", handleResize);
        handleResize();
        return () => window.removeEventListener("resize", handleResize);
    }, []);

    return (
        <header
            className="sticky top-0 z-30 h-14 flex items-center justify-between px-4 md:px-6
            bg-white dark:bg-slate-900
            border-b-[3px] border-section
            transition-colors duration-200"
        >
            {/* Left Section */}
            <div className="flex items-center gap-4">
                {/* Sidebar Toggle */}
                <button
                    onClick={toggleSidebar}
                    className="flex p-2 rounded-lg text-slate-500 hover:text-slate-700 hover:bg-slate-100 dark:text-slate-400 dark:hover:text-slate-200 dark:hover:bg-slate-800 transition-colors"
                    title="Toggle Sidebar"
                >
                    <IconMenu2 size={20} strokeWidth={1.5} />
                </button>

                {/* Mobile Logo */}
                <div className="md:hidden flex items-center gap-2">
                    <div className="w-7 h-7 rounded-full bg-accent-500 flex items-center justify-center">
                        <span className="text-primary-950 font-extrabold text-xs">{storeInitial}</span>
                    </div>
                    <span className="text-lg font-bold text-slate-800 dark:text-white">
                        {storeName}
                    </span>
                </div>

                {/* Current Page Title */}
                <div className="hidden md:flex items-center">
                    <div className="w-px h-6 bg-slate-200 dark:bg-slate-700 mr-4" />
                    <span className="mr-3 flex h-8 w-8 shrink-0 items-center justify-center rounded-lg bg-section text-white">
                        {section.icon || <IconLayout2 size={20} strokeWidth={1.5} />}
                    </span>
                    <div>
                        {section.icon && (
                            <p className="text-[11px] font-semibold leading-tight text-section dark:text-menu">{section.title}</p>
                        )}
                        <h1 className="text-base font-semibold leading-tight text-slate-800 dark:text-slate-200">
                            {currentTitle}
                        </h1>
                    </div>
                </div>
            </div>

            {/* Right Section */}
            <div className="flex items-center gap-2">
                <OutletSwitcher outlet={auth?.currentOutlet} outlets={auth?.outlets} locked={auth?.outletLocked} />
                {/* Tour Guide */}
                <button
                    onClick={startTour}
                    disabled={tourActive}
                    className="p-2.5 rounded-xl text-slate-500 hover:text-slate-700 hover:bg-slate-100 dark:text-slate-400 dark:hover:text-slate-200 dark:hover:bg-slate-800 transition-colors disabled:opacity-50"
                    title={i18n.t("tour.button")}
                >
                    <IconQuestionMark size={20} strokeWidth={1.5} />
                </button>

                {/* Language Switcher */}
                <LanguageSwitcher />

                {/* Theme Toggle */}
                <button
                    onClick={themeSwitcher}
                    className="p-2.5 rounded-xl text-slate-500 hover:text-slate-700 hover:bg-slate-100 dark:text-slate-400 dark:hover:text-slate-200 dark:hover:bg-slate-800 transition-colors"
                    title={darkMode ? "Light Mode" : "Dark Mode"}
                >
                    {darkMode ? (
                        <IconSun
                            size={20}
                            strokeWidth={1.5}
                            className="text-amber-500"
                        />
                    ) : (
                        <IconMoon size={20} strokeWidth={1.5} />
                    )}
                </button>

                {/* Notifications */}
                <Notification />

                {/* Divider */}
                <div className="w-px h-8 bg-slate-200 dark:bg-slate-700 mx-1" />

                {/* User Dropdown */}
                <AuthDropdown auth={auth} isMobile={isMobile} />
            </div>
        </header>
    );
}
