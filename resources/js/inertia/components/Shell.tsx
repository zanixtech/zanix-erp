import { Banners, UpdatePrompt } from "./ShellNotices";
import { Link, router, usePage } from "@inertiajs/react";
import {
    ArrowRightStartOnRectangleIcon,
    Bars3Icon,
    ChevronDownIcon,
    LanguageIcon,
    UserCircleIcon,
    XMarkIcon,
} from "@heroicons/react/24/outline";
import { useState, type ReactNode } from "react";
import { IconTile } from "./Icon";
import Bell from "./Bell";
import GlobalSearch from "./GlobalSearch";
import Notices from "./Notices";
import { useT } from "../lib/i18n";
import type { SharedProps, SidebarItem } from "../lib/types";

/** A menu page starts loading while the mouse rests on it; not reports and the till, which take the server real work. */
const loadsAhead = (path: string) =>
    !path.startsWith("/next/reports/") && !path.startsWith("/next/pos");

/** Screens open with Inertia; anything outside /next (a file, another site) opens as a full page. */
function NavLink({
    item,
    className,
    children,
}: {
    item: SidebarItem;
    className: string;
    /** In place of the label alone. */
    children?: ReactNode;
}) {
    const path = new URL(item.url, window.location.origin).pathname;
    return path === "/next" || path.startsWith("/next/") ? (
        <Link
            href={item.url}
            className={className}
            aria-current={item.active ? "page" : undefined}
            prefetch={!item.active && loadsAhead(path)}
        >
            {children ?? item.label}
        </Link>
    ) : (
        <a
            href={item.url}
            className={className}
            aria-current={item.active ? "page" : undefined}
        >
            {children ?? item.label}
        </a>
    );
}

function Sidebar() {
    const { sidebar } = usePage<SharedProps>().props;
    const [open, setOpen] = useState<Record<string, boolean>>(() =>
        Object.fromEntries(
            sidebar.map((g) => [g.key, g.items.some((i) => i.active)]),
        ),
    );
    const sections = [...new Set(sidebar.map((g) => g.section))].map((name) => ({
        name,
        general: sidebar.filter((g) => g.section === name && g.label === ""),
        modules: sidebar.filter((g) => g.section === name && g.label !== ""),
    }));
    // Home and All apps first, then Trade and Business, and the settings last, under a line.
    const general = sections.flatMap((s) => s.general.flatMap((g) => g.items));
    const parts = [
        ...sections.filter((s) => s.name !== ""),
        ...sections.filter((s) => s.name === ""),
    ].filter((s) => s.modules.length > 0);

    return (
        <nav className="flex flex-col gap-5 px-3 pt-4 pb-6 text-[15px] font-medium" aria-label="Zanix">
            <ul className="flex flex-col">
                {general.map((item, i) => (
                    <li key={item.url}>
                        <NavLink
                            item={item}
                            className={`flex min-h-11 items-center gap-3 rounded-[10px] px-2 ${item.active ? "bg-zanix-blush/30 text-zanix-deep-red" : "hover:bg-zanix-paper"}`}
                        >
                            <IconTile name={item.icon} module={i === 0 ? "home" : undefined} />
                            {item.label}
                        </NavLink>
                    </li>
                ))}
            </ul>
            {parts.map((part) => (
                <div key={part.name} className={part.name === "" ? "border-t border-zanix-line pt-3" : ""}>
                    {part.name !== "" && (
                        <h2 className="px-3 pb-1.5 text-[13px] text-zanix-graphite">{part.name}</h2>
                    )}
                    {part.modules.map((group) => (
                        <div key={group.key}>
                            <button
                                type="button"
                                onClick={() => setOpen((o) => ({ ...o, [group.key]: !o[group.key] }))}
                                className="flex min-h-11 w-full items-center gap-3 rounded-[10px] px-2 text-start hover:bg-zanix-paper"
                                aria-expanded={!!open[group.key]}
                            >
                                <IconTile name={group.icon} module={group.key} />
                                <span className="flex-1">{group.label}</span>
                                <ChevronDownIcon
                                    className={`size-4 text-zanix-graphite transition-transform ${open[group.key] ? "rotate-180" : ""}`}
                                    aria-hidden="true"
                                />
                            </button>
                            {open[group.key] && (
                                <ul className="ps-[42px] pt-0.5 pb-2 text-sm font-normal">
                                    {group.items.map((item, i) => (
                                        <li key={item.url}>
                                            {item.group && item.group !== group.items[i - 1]?.group && (
                                                <div className="px-2 pt-2.5 pb-0.5 text-[13px] text-zanix-graphite">{item.group}</div>
                                            )}
                                            <NavLink
                                                item={item}
                                                className={`flex min-h-10 items-center rounded-lg px-2 py-1.5 leading-tight ${item.active ? "bg-zanix-blush/30 font-medium text-zanix-deep-red" : "hover:bg-zanix-paper"}`}
                                            />
                                        </li>
                                    ))}
                                </ul>
                            )}
                        </div>
                    ))}
                </div>
            ))}
        </nav>
    );
}

function UserMenu() {
    const t = useT();
    const { auth, locale, area } = usePage<SharedProps>().props;
    const [open, setOpen] = useState(false);
    const csrf =
        document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')
            ?.content ?? "";

    if (!auth.user) return null;

    return (
        <div className="relative">
            <button
                type="button"
                onClick={() => setOpen(!open)}
                className="flex items-center gap-2 rounded-lg px-2 py-1.5 text-sm text-zanix-ink hover:bg-zanix-paper"
                aria-expanded={open}
            >
                <UserCircleIcon
                    className="size-6 text-zanix-graphite"
                    aria-hidden="true"
                />
                <span className="hidden sm:inline">{auth.user.name}</span>
            </button>
            {open && (
                <div className="absolute end-0 z-20 mt-2 w-64 rounded-xl border border-zanix-orbit/60 bg-white p-2 shadow-lg">
                    <p className="truncate px-3 py-2 text-xs text-zanix-graphite">
                        {auth.user.email}
                    </p>
                    <Link
                        href={area.profile}
                        className="block rounded-lg px-3 py-2 text-sm hover:bg-zanix-paper"
                        onClick={() => setOpen(false)}
                    >
                        {t("Your profile")}
                    </Link>
                    {auth.user.menu.map((item) => (
                        <Link
                            key={item.key}
                            href={item.url}
                            className="block rounded-lg px-3 py-2 text-sm hover:bg-zanix-paper"
                            onClick={() => setOpen(false)}
                        >
                            {item.label}
                        </Link>
                    ))}
                    {area.name === "app" && locale.languages.length > 1 && (
                        <label className="flex items-center gap-2 rounded-lg px-3 py-2 text-sm">
                            <LanguageIcon
                                className="size-5 text-zanix-graphite"
                                aria-hidden="true"
                            />
                            <span className="sr-only">{t("Language")}</span>
                            <select
                                className="flex-1 rounded-md border border-zanix-orbit bg-white px-2 py-1 text-sm"
                                value={locale.code}
                                onChange={(e) =>
                                    router.post("/next/language", {
                                        locale: e.target.value,
                                    })
                                }
                            >
                                {locale.languages.map((l) => (
                                    <option key={l.code} value={l.code}>
                                        {l.name}
                                    </option>
                                ))}
                            </select>
                        </label>
                    )}
                    {/* A plain form, so the sign-in page loads in full. */}
                    <form method="post" action={area.logout}>
                        <input type="hidden" name="_token" value={csrf} />
                        <button
                            type="submit"
                            className="flex w-full items-center gap-2 rounded-lg px-3 py-2 text-start text-sm text-zanix-red hover:bg-zanix-paper"
                        >
                            <ArrowRightStartOnRectangleIcon
                                className="size-5"
                                aria-hidden="true"
                            />
                            {t("Sign out")}
                        </button>
                    </form>
                </div>
            )}
        </div>
    );
}

/** The frame of every ERP screen: sidebar, top bar with the company and the user menu. */
export default function Shell({
    title,
    ownHeading,
    wide,
    children,
}: {
    title: string;
    /** The page shows its own title, so the top bar doesn't repeat it. */
    ownHeading?: boolean;
    /** With its own title, the page still uses the whole width of a large screen. */
    wide?: boolean;
    children: ReactNode;
}) {
    const t = useT();
    const { app, area } = usePage<SharedProps>().props;
    const [menu, setMenu] = useState(false);

    return (
        <div className="min-h-screen bg-zanix-paper text-zanix-ink">
            <aside
                className={`fixed inset-y-0 start-0 z-30 w-64 overflow-y-auto border-e border-zanix-line bg-white transition-transform ${menu ? "translate-x-0" : "max-lg:ltr:-translate-x-full max-lg:rtl:translate-x-full"}`}
            >
                <div className="flex items-center justify-between px-3 pt-4">
                    <Link
                        href={area.home}
                        className="flex min-h-[52px] min-w-0 flex-1 items-center gap-3 rounded-[10px] px-2 hover:bg-zanix-paper"
                    >
                        <img src="/favicon.svg" alt="" className="size-9" />
                        <span className="min-w-0">
                            <span className="block text-[15px] font-semibold">{app.name}</span>
                            {app.company && <span className="block truncate text-[13px] text-zanix-graphite">{app.company}</span>}
                        </span>
                    </Link>
                    <button
                        type="button"
                        className="lg:hidden"
                        onClick={() => setMenu(false)}
                        aria-label={t("Close menu")}
                    >
                        <XMarkIcon className="size-6" aria-hidden="true" />
                    </button>
                </div>
                <Sidebar />
            </aside>
            {menu && (
                <div
                    className="fixed inset-0 z-20 bg-zanix-ink/30 lg:hidden"
                    onClick={() => setMenu(false)}
                    aria-hidden="true"
                />
            )}
            <div className="lg:ps-64">
                <header className="sticky top-0 z-10 flex h-16 items-center gap-3 border-b border-zanix-line bg-white/90 px-4 backdrop-blur sm:px-8">
                    <button
                        type="button"
                        className="lg:hidden"
                        onClick={() => setMenu(true)}
                        aria-label={t("Menu")}
                    >
                        <Bars3Icon className="size-6" aria-hidden="true" />
                    </button>
                    {!ownHeading && (
                        <h1 className={`truncate text-lg font-semibold ${area.name === "app" ? "max-md:flex-1 md:max-w-[40%]" : "flex-1"}`}>
                            {title}
                        </h1>
                    )}
                    {area.name === "app" && <GlobalSearch />}
                    <span className="ms-auto" />
                    {app.helpUrl && (
                        <a
                            href={app.helpUrl}
                            title={t("Help for this screen")}
                            aria-label={t("Help for this screen")}
                            className="zx-help-button flex size-8 items-center justify-center rounded-full border border-zanix-orbit text-sm font-semibold text-zanix-graphite hover:border-zanix-red hover:text-zanix-red"
                        >
                            ?
                        </a>
                    )}
                    <Bell />
                    <UserMenu />
                </header>
                <Banners />
                <main className={ownHeading ? `p-4 sm:p-8 ${wide ? "" : "max-w-[1280px]"}` : "p-4 sm:p-6"}>{children}</main>
                <UpdatePrompt />
                <Notices />
            </div>
        </div>
    );
}
