import { Head, Link, router, usePage } from '@inertiajs/react';
import { Bars3BottomLeftIcon, ChevronRightIcon, DocumentTextIcon, MagnifyingGlassIcon, PlusIcon, Squares2X2Icon } from '@heroicons/react/24/outline';
import { FolderIcon } from '@heroicons/react/24/solid';
import { useEffect, useMemo, useState } from 'react';
import Shell from '../../components/Shell';
import { useT } from '../../lib/i18n';
import type { SharedProps } from '../../lib/types';

type Node = { id: number; parent: number | null; number: string | null; name: string; root: string; type: string | null; group: boolean; enabled: boolean; balance: string; negative: boolean };

type Props = SharedProps & {
    companies: { value: string; label: string }[];
    company: string | null;
    nodes: Node[];
    currency: string | null;
    canCreate: boolean;
    listUrl: string;
    newUrl: string | null;
    rootLabels: Record<string, string>;
};

type Mode = 'tree' | 'tiles';
const MODE_KEY = 'zx-coa-mode';

/** The chart of accounts (spec §5.3): a tree, or folders like on a desktop; balances roll up to every group. */
export default function ChartOfAccounts() {
    const t = useT();
    const { companies, company, nodes, currency, canCreate, listUrl, newUrl, rootLabels } = usePage<Props>().props;
    const [mode, setMode] = useState<Mode>(() => (localStorage.getItem(MODE_KEY) === 'tiles' ? 'tiles' : 'tree'));
    const [search, setSearch] = useState('');

    useEffect(() => localStorage.setItem(MODE_KEY, mode), [mode]);

    const { byId, children } = useMemo(() => {
        const byId = new Map<number, Node>();
        const children = new Map<number, Node[]>();
        nodes.forEach((n) => {
            byId.set(n.id, n);
            const key = n.parent ?? 0;
            children.set(key, [...(children.get(key) ?? []), n]);
        });
        return { byId, children };
    }, [nodes]);
    const kids = (id: number | null) => children.get(id ?? 0) ?? [];

    const q = search.trim().toLowerCase();
    const matchesQuery = (n: Node) => n.name.toLowerCase().includes(q) || (n.number ?? '').toLowerCase().startsWith(q);
    /** Matching accounts plus their ancestors, so the tree shows where they sit. */
    const matches = useMemo(() => {
        if (!q) return null;
        const keep = new Set<number>();
        nodes.forEach((n) => {
            if (!matchesQuery(n)) return;
            for (let id: number | null = n.id, guard = 0; id && guard < 20; id = byId.get(id)?.parent ?? null, guard++) keep.add(id);
        });
        return keep;
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [q, nodes, byId]);

    const url = (n: Node) => `/next/d/account/${n.id}`;
    const subUrl = (n: Node) => (newUrl ? `${newUrl}&parent_account_id=${n.id}&root_type=${encodeURIComponent(n.root)}` : null);
    const label = (n: Node) => (n.number ? `${n.number} · ` : '') + n.name;
    const tools = { kids, matches, url, subUrl, label, canCreate, rootLabels };

    return (
        <Shell title={t('Chart of Accounts')}>
            <Head title={t('Chart of Accounts')} />
            <div className="mb-4 flex flex-wrap items-center gap-2">
                <div className="inline-flex rounded-lg border border-zanix-orbit bg-white p-0.5" role="tablist" aria-label={t('View')}>
                    {(['tree', 'tiles'] as const).map((m) => (
                        <button
                            key={m}
                            type="button"
                            role="tab"
                            aria-selected={mode === m}
                            onClick={() => setMode(m)}
                            className={`inline-flex items-center gap-1.5 rounded-md px-3 py-1.5 text-sm ${mode === m ? 'bg-zanix-red text-white' : 'text-zanix-graphite hover:text-zanix-ink'}`}
                        >
                            {m === 'tree' ? <Bars3BottomLeftIcon className="size-4" aria-hidden="true" /> : <Squares2X2Icon className="size-4" aria-hidden="true" />}
                            {m === 'tree' ? t('Tree') : t('Tiles')}
                        </button>
                    ))}
                </div>
                <label className="relative">
                    <span className="sr-only">{t('Search accounts')}</span>
                    <MagnifyingGlassIcon className="pointer-events-none absolute start-2.5 top-2.5 size-4 text-zanix-graphite" aria-hidden="true" />
                    <input
                        type="search"
                        value={search}
                        onChange={(e) => setSearch(e.target.value)}
                        placeholder={t('Search by name or number')}
                        className="w-64 rounded-lg border border-zanix-orbit bg-white py-2 ps-8 pe-3 text-sm"
                    />
                </label>
                {companies.length > 1 && (
                    <select
                        aria-label={t('Company')}
                        value={company ?? ''}
                        onChange={(e) => router.get('/next/accounting/chart-of-accounts', { company: e.target.value }, { preserveState: false })}
                        className="rounded-lg border border-zanix-orbit bg-white px-3 py-2 text-sm"
                    >
                        {companies.map((c) => (
                            <option key={c.value} value={c.value}>
                                {c.label}
                            </option>
                        ))}
                    </select>
                )}
                <span className="flex-1" />
                <Link href={listUrl} className="px-1 text-sm text-zanix-graphite underline hover:text-zanix-red">
                    {t('List view')}
                </Link>
                {canCreate && newUrl && (
                    <Link href={newUrl} className="inline-flex items-center gap-1.5 rounded-lg bg-zanix-red px-3 py-2 text-sm font-medium text-white hover:bg-zanix-deep-red">
                        <PlusIcon className="size-4" aria-hidden="true" />
                        {t('New account')}
                    </Link>
                )}
            </div>
            {mode === 'tree' ? <Tree {...tools} currency={currency} /> : <Tiles {...tools} byId={byId} search={search} clearSearch={() => setSearch('')} matchesQuery={matchesQuery} nodes={nodes} />}
        </Shell>
    );
}

type Tools = {
    kids: (id: number | null) => Node[];
    matches: Set<number> | null;
    url: (n: Node) => string;
    subUrl: (n: Node) => string | null;
    label: (n: Node) => string;
    canCreate: boolean;
    rootLabels: Record<string, string>;
};

function Tree({ kids, matches, url, subUrl, canCreate, rootLabels, currency }: Tools & { currency: string | null }) {
    const t = useT();
    const [expanded, setExpanded] = useState<Set<number>>(() => new Set(kids(null).map((n) => n.id)));
    const allGroups = () => {
        const ids = new Set<number>();
        const walk = (list: Node[]) => list.forEach((n) => n.group && (ids.add(n.id), walk(kids(n.id))));
        walk(kids(null));
        return ids;
    };
    const rows: { node: Node; depth: number }[] = [];
    const walk = (list: Node[], depth: number) =>
        list.forEach((n) => {
            if (matches && !matches.has(n.id)) return;
            rows.push({ node: n, depth });
            if (n.group && (matches || expanded.has(n.id))) walk(kids(n.id), depth + 1);
        });
    walk(kids(null), 0);
    const toggle = (n: Node) =>
        setExpanded((e) => {
            const next = new Set(e);
            if (next.has(n.id)) next.delete(n.id);
            else next.add(n.id);
            return next;
        });

    return (
        <section className="rounded-2xl border border-zanix-orbit/60 bg-white">
            <div className="flex justify-end gap-3 border-b border-zanix-orbit/40 px-4 py-2 text-sm">
                <button type="button" className="text-zanix-red hover:underline" onClick={() => setExpanded(allGroups())}>
                    {t('Expand all')}
                </button>
                <button type="button" className="text-zanix-red hover:underline" onClick={() => setExpanded(new Set())}>
                    {t('Collapse all')}
                </button>
            </div>
            <div role="tree" aria-label={t('Chart of Accounts')}>
                <div className="grid grid-cols-[1fr_10rem_10rem_11rem] gap-3 border-b border-zanix-orbit/40 px-4 py-2 text-xs font-semibold text-zanix-graphite">
                    <span>{t('Account')}</span>
                    <span>{t('Type')}</span>
                    <span className="text-end">
                        {t('Balance')} {currency && `(${currency})`}
                    </span>
                    <span />
                </div>
                {rows.map(({ node, depth }) => {
                    const open = matches !== null || expanded.has(node.id);
                    return (
                        <div
                            key={node.id}
                            role="treeitem"
                            aria-level={depth + 1}
                            aria-expanded={node.group ? open : undefined}
                            className={`grid grid-cols-[1fr_10rem_10rem_11rem] items-center gap-3 border-b border-zanix-orbit/20 px-4 py-1.5 text-sm hover:bg-zanix-paper ${node.enabled ? '' : 'opacity-60'} ${node.group ? 'font-medium' : ''}`}
                        >
                            <span className="flex min-w-0 items-center gap-1.5" style={{ paddingInlineStart: `${depth * 1.25}rem` }}>
                                {node.group ? (
                                    <button type="button" onClick={() => toggle(node)} aria-label={node.name} className="flex min-w-0 items-center gap-1.5 text-start">
                                        <ChevronRightIcon className={`size-4 shrink-0 text-zanix-graphite transition-transform rtl:-scale-x-100 ${open ? 'rotate-90 rtl:-rotate-90' : ''}`} aria-hidden="true" />
                                        <FolderIcon className="size-4 shrink-0 text-amber-500" aria-hidden="true" />
                                        <Code n={node} />
                                        <span className="truncate">{node.name}</span>
                                    </button>
                                ) : (
                                    <Link href={url(node)} className="flex min-w-0 items-center gap-1.5 hover:text-zanix-red">
                                        <span className="size-4 shrink-0" />
                                        <DocumentTextIcon className="size-4 shrink-0 text-zanix-graphite" aria-hidden="true" />
                                        <Code n={node} />
                                        <span className="truncate">{node.name}</span>
                                    </Link>
                                )}
                                {!node.enabled && <span className="rounded-full bg-zanix-paper px-2 text-xs text-zanix-graphite">{t('Disabled')}</span>}
                            </span>
                            <span className="truncate text-zanix-graphite">{node.type || rootLabels[node.root]}</span>
                            <span className={`text-end tabular-nums ${node.negative ? 'text-zanix-red' : ''}`} dir="ltr">
                                {node.balance}
                            </span>
                            <span className="flex justify-end gap-3 text-xs">
                                <Link href={url(node)} className="text-zanix-red hover:underline">
                                    {t('Open')}
                                </Link>
                                {node.group && canCreate && subUrl(node) && (
                                    <Link href={subUrl(node)!} className="text-zanix-red hover:underline">
                                        {t('Add sub-account')}
                                    </Link>
                                )}
                            </span>
                        </div>
                    );
                })}
                {rows.length === 0 && <p className="px-4 py-6 text-sm text-zanix-graphite">{t('No account matches your search.')}</p>}
            </div>
        </section>
    );
}

function Code({ n }: { n: Node }) {
    return n.number ? <span className="shrink-0 text-xs text-zanix-graphite tabular-nums">{n.number}</span> : null;
}

/** Folders like on a desktop: open a folder to go in, an account to see it; Backspace goes back up. */
function Tiles({
    kids,
    url,
    label,
    byId,
    search,
    clearSearch,
    matchesQuery,
    nodes,
}: Tools & { byId: Map<number, Node>; search: string; clearSearch: () => void; matchesQuery: (n: Node) => boolean; nodes: Node[] }) {
    const t = useT();
    const [folder, setFolder] = useState<number | null>(null);
    const tiles = search.trim() ? nodes.filter(matchesQuery).slice(0, 200) : kids(folder);
    const crumbs: Node[] = [];
    for (let id = folder, guard = 0; id && guard < 20; id = byId.get(id)?.parent ?? null, guard++) crumbs.unshift(byId.get(id)!);

    useEffect(() => {
        const up = (e: KeyboardEvent) => {
            const tag = (e.target as HTMLElement).tagName;
            if (e.key === 'Backspace' && tag !== 'INPUT' && tag !== 'TEXTAREA' && tag !== 'SELECT' && folder) {
                e.preventDefault();
                setFolder(byId.get(folder)?.parent ?? null);
            }
        };
        window.addEventListener('keydown', up);
        return () => window.removeEventListener('keydown', up);
    }, [folder, byId]);

    const open = (n: Node) => {
        if (n.group) {
            setFolder(n.id);
            clearSearch();
        } else {
            router.visit(url(n));
        }
    };

    return (
        <section className="rounded-2xl border border-zanix-orbit/60 bg-white p-4">
            <nav aria-label={t('Breadcrumb')} className="mb-4 flex flex-wrap items-center gap-1 text-sm">
                <button type="button" onClick={() => (setFolder(null), clearSearch())} className={folder ? 'text-zanix-red hover:underline' : 'font-semibold'}>
                    {t('Chart of Accounts')}
                </button>
                {crumbs.map((c) => (
                    <span key={c.id} className="flex items-center gap-1">
                        <ChevronRightIcon className="size-3.5 text-zanix-graphite rtl:-scale-x-100" aria-hidden="true" />
                        <button type="button" onClick={() => (setFolder(c.id), clearSearch())} className={folder === c.id ? 'font-semibold' : 'text-zanix-red hover:underline'}>
                            {label(c)}
                        </button>
                    </span>
                ))}
            </nav>
            <ul className="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-5 xl:grid-cols-6">
                {tiles.map((n) => (
                    <li key={n.id}>
                        <button
                            type="button"
                            onClick={() => open(n)}
                            title={label(n) + (n.balance ? ` — ${n.balance}` : '')}
                            className={`flex h-full w-full flex-col items-center gap-1 rounded-xl border border-transparent p-3 text-center hover:border-zanix-orbit hover:bg-zanix-paper focus:border-zanix-red focus:outline-none ${n.enabled ? '' : 'opacity-60'}`}
                        >
                            {n.group ? <FolderIcon className="size-12 text-amber-500" aria-hidden="true" /> : <DocumentTextIcon className="size-12 text-zanix-graphite" aria-hidden="true" />}
                            {n.number && <span className="text-xs text-zanix-graphite tabular-nums">{n.number}</span>}
                            <span className="line-clamp-2 text-sm">{n.name}</span>
                            {n.balance && (
                                <span className={`text-xs tabular-nums ${n.negative ? 'text-zanix-red' : 'text-zanix-graphite'}`} dir="ltr">
                                    {n.balance}
                                </span>
                            )}
                        </button>
                    </li>
                ))}
            </ul>
            {tiles.length === 0 && <p className="py-6 text-sm text-zanix-graphite">{search ? t('No account matches your search.') : t('This group is empty.')}</p>}
            <p className="mt-4 text-xs text-zanix-graphite">{t('Open a folder to go in, or an account to see it. Backspace goes back.')}</p>
        </section>
    );
}
