import { Link, router, usePage } from '@inertiajs/react';
import { ArrowRightStartOnRectangleIcon, Bars3Icon, ChevronDownIcon, LanguageIcon, UserCircleIcon, XMarkIcon } from '@heroicons/react/24/outline';
import { useState, type ReactNode } from 'react';
import Icon from './Icon';
import Notices from './Notices';
import { useT } from '../lib/i18n';
import type { SharedProps, SidebarItem } from '../lib/types';

/** React screens open with Inertia; screens still on Filament open as a full page. */
function NavLink({ item, className }: { item: SidebarItem; className: string }) {
    const path = new URL(item.url, window.location.origin).pathname;
    return path === '/next' || path.startsWith('/next/') ? (
        <Link href={item.url} className={className} aria-current={item.active ? 'page' : undefined}>
            {item.label}
        </Link>
    ) : (
        <a href={item.url} className={className} aria-current={item.active ? 'page' : undefined}>
            {item.label}
        </a>
    );
}

function Sidebar() {
    const { sidebar } = usePage<SharedProps>().props;
    const [open, setOpen] = useState<Record<string, boolean>>(() =>
        Object.fromEntries(sidebar.map((g) => [g.key, g.items.some((i) => i.active)])),
    );

    return (
        <nav className="flex flex-col gap-1 p-3" aria-label="Zanix">
            {sidebar.map((group) =>
                group.label === '' ? (
                    <ul key={group.key} className="mb-2 flex flex-col">
                        {group.items.map((item) => (
                            <li key={item.url}>
                                <NavLink
                                    item={item}
                                    className={`block rounded-lg px-3 py-2 text-sm font-medium ${item.active ? 'bg-zanix-blush/40 text-zanix-deep-red' : 'text-zanix-ink hover:bg-zanix-paper'}`}
                                />
                            </li>
                        ))}
                    </ul>
                ) : (
                <div key={group.key}>
                    <button
                        type="button"
                        onClick={() => setOpen((o) => ({ ...o, [group.key]: !o[group.key] }))}
                        className="flex w-full items-center gap-3 rounded-lg px-3 py-2 text-start text-sm font-medium text-zanix-ink hover:bg-zanix-paper"
                        aria-expanded={!!open[group.key]}
                    >
                        <Icon name={group.icon} className="size-5 shrink-0 text-zanix-graphite" />
                        <span className="flex-1">{group.label}</span>
                        <ChevronDownIcon className={`size-4 text-zanix-graphite transition-transform ${open[group.key] ? 'rotate-180' : ''}`} aria-hidden="true" />
                    </button>
                    {open[group.key] && (
                        <ul className="mb-1 ms-8 flex flex-col border-s border-zanix-orbit/60">
                            {group.items.map((item) => (
                                <li key={item.url}>
                                    <NavLink
                                        item={item}
                                        className={`block rounded-e-lg px-3 py-1.5 text-sm ${item.active ? 'bg-zanix-blush/40 font-medium text-zanix-deep-red' : 'text-zanix-graphite hover:bg-zanix-paper hover:text-zanix-ink'}`}
                                    />
                                </li>
                            ))}
                        </ul>
                    )}
                </div>
                ),
            )}
        </nav>
    );
}

function UserMenu() {
    const t = useT();
    const { auth, locale } = usePage<SharedProps>().props;
    const [open, setOpen] = useState(false);
    const csrf = document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? '';

    if (!auth.user) return null;

    return (
        <div className="relative">
            <button type="button" onClick={() => setOpen(!open)} className="flex items-center gap-2 rounded-lg px-2 py-1.5 text-sm text-zanix-ink hover:bg-zanix-paper" aria-expanded={open}>
                <UserCircleIcon className="size-6 text-zanix-graphite" aria-hidden="true" />
                <span className="hidden sm:inline">{auth.user.name}</span>
            </button>
            {open && (
                <div className="absolute end-0 z-20 mt-2 w-64 rounded-xl border border-zanix-orbit/60 bg-white p-2 shadow-lg">
                    <p className="truncate px-3 py-2 text-xs text-zanix-graphite">{auth.user.email}</p>
                    <a href="/profile" className="block rounded-lg px-3 py-2 text-sm hover:bg-zanix-paper">
                        {t('Your profile')}
                    </a>
                    {locale.languages.length > 1 && (
                        <label className="flex items-center gap-2 rounded-lg px-3 py-2 text-sm">
                            <LanguageIcon className="size-5 text-zanix-graphite" aria-hidden="true" />
                            <span className="sr-only">{t('Language')}</span>
                            <select
                                className="flex-1 rounded-md border border-zanix-orbit bg-white px-2 py-1 text-sm"
                                value={locale.code}
                                onChange={(e) => router.post('/next/language', { locale: e.target.value })}
                            >
                                {locale.languages.map((l) => (
                                    <option key={l.code} value={l.code}>
                                        {l.name}
                                    </option>
                                ))}
                            </select>
                        </label>
                    )}
                    {/* Filament's sign-out route: a plain form, so the sign-in page loads in full. */}
                    <form method="post" action="/logout">
                        <input type="hidden" name="_token" value={csrf} />
                        <button type="submit" className="flex w-full items-center gap-2 rounded-lg px-3 py-2 text-start text-sm text-zanix-red hover:bg-zanix-paper">
                            <ArrowRightStartOnRectangleIcon className="size-5" aria-hidden="true" />
                            {t('Sign out')}
                        </button>
                    </form>
                </div>
            )}
        </div>
    );
}

/** The frame of every ERP screen: sidebar, top bar with the company and the user menu. */
export default function Shell({ title, children }: { title: string; children: ReactNode }) {
    const t = useT();
    const { app } = usePage<SharedProps>().props;
    const [menu, setMenu] = useState(false);

    return (
        <div className="min-h-screen bg-zanix-paper text-zanix-ink">
            <aside
                className={`fixed inset-y-0 start-0 z-30 w-72 overflow-y-auto border-e border-zanix-orbit/60 bg-white transition-transform lg:translate-x-0 ${menu ? 'translate-x-0' : 'ltr:-translate-x-full rtl:translate-x-full'}`}
            >
                <div className="flex h-16 items-center justify-between border-b border-zanix-orbit/60 px-5">
                    <Link href="/next" className="flex items-center gap-2 font-semibold">
                        <img src="/favicon.svg" alt="" className="size-7" />
                        <span>{app.name}</span>
                    </Link>
                    <button type="button" className="lg:hidden" onClick={() => setMenu(false)} aria-label={t('Close menu')}>
                        <XMarkIcon className="size-6" aria-hidden="true" />
                    </button>
                </div>
                <Sidebar />
            </aside>
            {menu && <div className="fixed inset-0 z-20 bg-zanix-ink/30 lg:hidden" onClick={() => setMenu(false)} aria-hidden="true" />}
            <div className="lg:ps-72">
                <header className="sticky top-0 z-10 flex h-16 items-center gap-3 border-b border-zanix-orbit/60 bg-white/90 px-4 backdrop-blur sm:px-6">
                    <button type="button" className="lg:hidden" onClick={() => setMenu(true)} aria-label={t('Menu')}>
                        <Bars3Icon className="size-6" aria-hidden="true" />
                    </button>
                    <h1 className="flex-1 truncate text-lg font-semibold">{title}</h1>
                    {app.company && <span className="hidden text-sm text-zanix-graphite md:inline">{app.company}</span>}
                    {app.helpUrl && (
                        <a
                            href={app.helpUrl}
                            title={t('Help for this screen')}
                            aria-label={t('Help for this screen')}
                            className="zx-help-button flex size-8 items-center justify-center rounded-full border border-zanix-orbit text-sm font-semibold text-zanix-graphite hover:border-zanix-red hover:text-zanix-red"
                        >
                            ?
                        </a>
                    )}
                    <UserMenu />
                </header>
                <main className="p-4 sm:p-6">{children}</main>
                <Notices />
            </div>
        </div>
    );
}
