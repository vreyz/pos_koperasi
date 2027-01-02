import React from "react";
import { Link, usePage } from "@inertiajs/react";
import { isSuperAdmin } from "@/Utils/authorization";

export default function LinkItem({
    href,
    icon,
    access,
    title,
    sidebarOpen,
    badge = 0,
    active: isActive = false,
    ...props
}) {
    const { auth } = usePage().props;
    const canAccess = isSuperAdmin(auth) || access === true;

    if (!canAccess) return null;

    // Sidebar selalu biru tua; ikon dan menu aktif memakai warna kelompoknya (menu-colors.css).
    const baseClasses = `
        flex items-center gap-3 rounded-lg
        transition-all duration-200
    `;

    const activeClasses = isActive
        ? "bg-menu text-primary-950 font-semibold"
        : "text-slate-300 font-medium hover:bg-white/10 hover:text-white";

    if (sidebarOpen) {
        return (
            <Link
                href={href}
                aria-current={isActive ? "page" : undefined}
                className={`${baseClasses} ${activeClasses} px-2.5 py-2 text-sm`}
                {...props}
            >
                <span
                    className={
                        isActive ? "text-primary-950" : "text-menu"
                    }
                >
                    {icon}
                </span>
                <span className="truncate">{title}</span>
                {badge > 0 && (
                    <span className="ml-auto shrink-0 rounded-full bg-red-600 px-2 py-0.5 text-xs font-bold text-white">{badge}</span>
                )}
            </Link>
        );
    }

    // Collapsed sidebar
    return (
        <Link
            href={href}
            className={`
                relative w-full flex justify-center rounded-lg py-2.5
                transition-all duration-200
                ${
                    isActive
                        ? "bg-menu text-primary-950"
                        : "text-menu hover:bg-white/10"
                }
            `}
            title={badge > 0 ? `${title} (${badge})` : title}
            {...props}
        >
            {icon}
            {badge > 0 && <span className="absolute right-5 top-2 h-2.5 w-2.5 rounded-full bg-red-600" />}
        </Link>
    );
}
