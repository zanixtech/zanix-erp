import { Head, Link, router, usePage } from '@inertiajs/react';
import { AdjustmentsHorizontalIcon, CheckIcon, ChevronDownIcon, ChevronUpIcon, FunnelIcon, MagnifyingGlassIcon, PlusIcon } from '@heroicons/react/24/outline';
import { useEffect, useRef, useState } from 'react';
import Shell from '../../components/Shell';
import FormField from '../../components/FormField';
import { useT } from '../../lib/i18n';
import type { Field, FieldValue, SharedProps } from '../../lib/types';

type Column = { key: string; label: string; kind: 'text' | 'status' | 'check' | 'link' | 'date' | 'datetime' | 'select' | 'number'; sortable: boolean };
type Status = { label: string; color: 'gray' | 'success' | 'danger' };
type Cell = string | boolean | Status | null;

type Props = SharedProps & {
    docType: { name: string; label: string };
    list: { columns: Column[]; rows: { id: number; url: string; cells: Cell[] }[]; total: number; page: number; perPage: number; lastPage: number };
    filters: Field[];
    search: string | null;
    sort: { key: string | null; dir: 'asc' | 'desc' };
    pageSizes: number[];
    customizeUrl: string | null;
    createUrl: string | null;
};

const badge: Record<Status['color'], string> = {
    gray: 'bg-zanix-paper text-zanix-graphite ring-zanix-orbit',
    success: 'bg-green-50 text-green-800 ring-green-200',
    danger: 'bg-zanix-blush/40 text-zanix-deep-red ring-zanix-blush',
};

/** The list of any doc type (App\Http\Controllers\Next\DocumentListController): search, filters, sorting, pages. */
export default function DocumentIndex() {
    const t = useT();
    const { docType, list, filters, search, sort, pageSizes, createUrl, customizeUrl } = usePage<Props>().props;
    const [busy, setBusy] = useState(false);
    const activeFilters = filters.filter((f) => f.value !== null && f.value !== '').length;
    const [showFilters, setShowFilters] = useState(activeFilters > 0);

    /** The list's address with some values changed; any change but the page goes back to page 1. */
    const go = (changes: Record<string, string | number | null>) => {
        const current: Record<string, string | number | null> = {
            q: search,
            sort: sort.key,
            dir: sort.key ? sort.dir : null,
            per_page: list.perPage === pageSizes[0] ? null : list.perPage,
            page: null,
            ...Object.fromEntries(filters.map((f) => [f.name, stringOf(f.value)])),
        };
        const next = { ...current, ...changes };
        const query = Object.fromEntries(Object.entries(next).filter(([, v]) => v !== null && v !== ''));
        router.get(`/next/d/${docType.name}`, query, {
            preserveState: true,
            preserveScroll: !('page' in changes),
            replace: true,
            only: ['list', 'filters', 'search', 'sort'],
            onStart: () => setBusy(true),
            onFinish: () => setBusy(false),
        });
    };

    const sortBy = (column: Column) => {
        if (!column.sortable) return;
        const dir = sort.key === column.key && sort.dir === 'asc' ? 'desc' : 'asc';
        go({ sort: column.key, dir });
    };

    return (
        <Shell title={docType.label}>
            <Head title={docType.label} />
            <div className="mb-4 flex flex-wrap items-center gap-2">
                <SearchBox value={search ?? ''} label={t('Search :doctype', { doctype: docType.label })} onSearch={(q) => go({ q })} />
                <button
                    type="button"
                    onClick={() => setShowFilters(!showFilters)}
                    aria-expanded={showFilters}
                    className={`inline-flex items-center gap-1.5 rounded-lg border bg-white px-3 py-2 text-sm hover:border-zanix-red ${activeFilters ? 'border-zanix-red text-zanix-red' : 'border-zanix-orbit'}`}
                >
                    <FunnelIcon className="size-4" aria-hidden="true" />
                    {t('Filters')}
                    {activeFilters > 0 && <span className="rounded-full bg-zanix-red px-1.5 text-xs text-white">{activeFilters}</span>}
                </button>
                <span className="flex-1" />
                {customizeUrl && (
                    <Link href={customizeUrl} className="inline-flex items-center gap-1.5 rounded-lg border border-zanix-orbit bg-white px-3 py-2 text-sm hover:border-zanix-red">
                        <AdjustmentsHorizontalIcon className="size-4" aria-hidden="true" />
                        {t('Customize form')}
                    </Link>
                )}
                {createUrl && (
                    <Link href={createUrl} className="inline-flex items-center gap-1.5 rounded-lg bg-zanix-red px-3 py-2 text-sm font-medium text-white hover:bg-zanix-deep-red">
                        <PlusIcon className="size-4" aria-hidden="true" />
                        {t('New :doctype', { doctype: docType.label })}
                    </Link>
                )}
            </div>

            {showFilters && filters.length > 0 && (
                <section aria-label={t('Filters')} className="mb-4 rounded-2xl border border-zanix-orbit/60 bg-white p-4">
                    <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                        {filters.map((field) => (
                            <FormField key={field.name} field={field} onChange={(value: FieldValue) => go({ [field.name]: stringOf(value) })} searchUrl={`/next/d/${docType.name}/options/${field.name}`} />
                        ))}
                    </div>
                    {activeFilters > 0 && (
                        <button type="button" className="mt-3 text-sm text-zanix-red hover:underline" onClick={() => go(Object.fromEntries(filters.map((f) => [f.name, null])))}>
                            {t('Clear filters')}
                        </button>
                    )}
                </section>
            )}

            <div className={`rounded-2xl border border-zanix-orbit/60 bg-white transition-opacity ${busy ? 'opacity-50' : ''}`} aria-busy={busy}>
                <div className="overflow-x-auto">
                    <table className="w-full text-sm">
                        <thead className="bg-zanix-paper text-xs text-zanix-graphite">
                            <tr>
                                {list.columns.map((c) => (
                                    <th
                                        key={c.key}
                                        scope="col"
                                        aria-sort={sort.key === c.key ? (sort.dir === 'asc' ? 'ascending' : 'descending') : undefined}
                                        className={`whitespace-nowrap px-3 py-2 font-medium ${c.kind === 'number' ? 'text-end' : 'text-start'}`}
                                    >
                                        {c.sortable ? (
                                            <button type="button" onClick={() => sortBy(c)} className="inline-flex items-center gap-1 hover:text-zanix-ink">
                                                {c.label}
                                                {sort.key === c.key &&
                                                    (sort.dir === 'asc' ? <ChevronUpIcon className="size-3.5" aria-hidden="true" /> : <ChevronDownIcon className="size-3.5" aria-hidden="true" />)}
                                            </button>
                                        ) : (
                                            c.label
                                        )}
                                    </th>
                                ))}
                            </tr>
                        </thead>
                        <tbody>
                            {list.rows.length === 0 && (
                                <tr>
                                    <td colSpan={list.columns.length} className="px-3 py-10 text-center text-zanix-graphite">
                                        {search || activeFilters ? t('Nothing matches this search or these filters.') : t('No :doctype yet.', { doctype: docType.label })}
                                    </td>
                                </tr>
                            )}
                            {list.rows.map((row) => (
                                <tr key={row.id} className="cursor-pointer border-t border-zanix-orbit/40 hover:bg-zanix-paper" onClick={() => router.visit(row.url)}>
                                    {row.cells.map((cell, i) => (
                                        <td key={i} className={`px-3 py-2 ${list.columns[i].kind === 'number' ? 'whitespace-nowrap text-end tabular-nums' : ''}`}>
                                            {i === 0 ? (
                                                <Link href={row.url} className="font-medium text-zanix-ink hover:text-zanix-red" onClick={(e) => e.stopPropagation()}>
                                                    <CellView cell={cell} kind={list.columns[i].kind} />
                                                </Link>
                                            ) : (
                                                <CellView cell={cell} kind={list.columns[i].kind} />
                                            )}
                                        </td>
                                    ))}
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
                <Pager list={list} pageSizes={pageSizes} onPage={(page) => go({ page })} onSize={(per_page) => go({ per_page })} />
            </div>
        </Shell>
    );
}

function CellView({ cell, kind }: { cell: Cell; kind: Column['kind'] }) {
    const t = useT();
    if (kind === 'status' && cell && typeof cell === 'object') {
        return <span className={`rounded-full px-2 py-0.5 text-xs font-medium ring-1 ring-inset ${badge[cell.color]}`}>{cell.label}</span>;
    }
    if (kind === 'check') {
        return cell ? <CheckIcon className="size-4 text-green-700" aria-label={t('Yes')} /> : <span className="text-zanix-orbit" aria-label={t('No')}>—</span>;
    }
    return <>{typeof cell === 'string' ? cell : ''}</>;
}

/** Searches half a second after the last key, or at once on Enter. */
function SearchBox({ value, label, onSearch }: { value: string; label: string; onSearch: (q: string | null) => void }) {
    const [text, setText] = useState(value);
    const timer = useRef<number>(undefined);
    useEffect(() => setText(value), [value]);
    useEffect(() => () => window.clearTimeout(timer.current), []);
    const send = (q: string) => {
        window.clearTimeout(timer.current);
        if (q.trim() !== value) onSearch(q.trim() || null);
    };

    return (
        <label className="relative block w-full max-w-sm">
            <span className="sr-only">{label}</span>
            <MagnifyingGlassIcon className="pointer-events-none absolute start-3 top-2.5 size-4 text-zanix-graphite" aria-hidden="true" />
            <input
                type="search"
                value={text}
                placeholder={label}
                className="block w-full rounded-lg border border-zanix-orbit bg-white py-2 pe-3 ps-9 text-sm focus:border-zanix-red focus:outline-none focus:ring-2 focus:ring-zanix-red/20"
                onChange={(e) => {
                    setText(e.target.value);
                    window.clearTimeout(timer.current);
                    const q = e.target.value;
                    timer.current = window.setTimeout(() => send(q), 500);
                }}
                onKeyDown={(e) => e.key === 'Enter' && send(text)}
            />
        </label>
    );
}

function Pager({ list, pageSizes, onPage, onSize }: { list: Props['list']; pageSizes: number[]; onPage: (page: number) => void; onSize: (size: number) => void }) {
    const t = useT();
    const first = list.total === 0 ? 0 : (list.page - 1) * list.perPage + 1;
    const last = Math.min(list.page * list.perPage, list.total);
    const button = 'rounded-lg border border-zanix-orbit px-3 py-1.5 hover:border-zanix-red disabled:opacity-40 disabled:hover:border-zanix-orbit';

    return (
        <nav aria-label={t('Pages')} className="flex flex-wrap items-center gap-3 border-t border-zanix-orbit/60 px-4 py-3 text-sm text-zanix-graphite">
            <span className="flex-1">{t('Showing :first to :last of :total', { first, last, total: list.total })}</span>
            <label className="inline-flex items-center gap-2">
                {t('Per page')}
                <select className="rounded-lg border border-zanix-orbit px-2 py-1" value={list.perPage} onChange={(e) => onSize(Number(e.target.value))}>
                    {pageSizes.map((size) => (
                        <option key={size} value={size}>
                            {size}
                        </option>
                    ))}
                </select>
            </label>
            <button type="button" className={button} disabled={list.page <= 1} onClick={() => onPage(list.page - 1)}>
                {t('Previous')}
            </button>
            <button type="button" className={button} disabled={list.page >= list.lastPage} onClick={() => onPage(list.page + 1)}>
                {t('Next')}
            </button>
        </nav>
    );
}

function stringOf(value: FieldValue): string | null {
    return value === null || value === undefined || value === '' ? null : String(value);
}
