import { Link, router } from '@inertiajs/react';
import { CheckIcon, MagnifyingGlassIcon, PlusIcon, XMarkIcon } from '@heroicons/react/24/outline';
import { useEffect, useId, useRef, useState, type ReactNode } from 'react';
import { TYPING } from '../lib/choices';
import { useT } from '../lib/i18n';
import type { Option } from '../lib/types';
import { control } from './DocInput';
import { Button, Dialog } from './ui';

/** Pieces the settings screens share: a card, a labelled field, a table, a pager, a search box. */

export { control };

export function Card({ title, description, children, className = '' }: { title?: string; description?: string; children: ReactNode; className?: string }) {
    return (
        <section className={`rounded-2xl border border-zanix-orbit/60 bg-white p-5 ${className}`}>
            {title && <h2 className="text-base font-semibold text-zanix-ink">{title}</h2>}
            {description && <p className="mt-1 text-sm text-zanix-graphite">{description}</p>}
            <div className={title || description ? 'mt-4' : ''}>{children}</div>
        </section>
    );
}

export function Field({ label, error, help, required, children }: { label: string; error?: string; help?: string; required?: boolean; children: (id: string, invalid: boolean) => ReactNode }) {
    const id = useId();
    return (
        <div>
            <label htmlFor={id} className="mb-1 block text-sm font-medium text-zanix-ink">
                {label}
                {required && <span className="ms-0.5 text-zanix-red">*</span>}
            </label>
            {children(id, !!error)}
            {error ? (
                <p className="mt-1 text-xs text-zanix-red" role="alert">
                    {error}
                </p>
            ) : (
                help && <p className="mt-1 text-xs text-zanix-graphite">{help}</p>
            )}
        </div>
    );
}

export function Check({ label, checked, onChange, help, error }: { label: string; checked: boolean; onChange: (on: boolean) => void; help?: string; error?: string }) {
    return (
        <div>
            <label className="inline-flex items-start gap-2 text-sm font-medium text-zanix-ink">
                <input type="checkbox" className="mt-0.5 size-4 accent-zanix-red" checked={checked} onChange={(e) => onChange(e.target.checked)} />
                <span>
                    {label}
                    {help && <span className="block text-xs font-normal text-zanix-graphite">{help}</span>}
                </span>
            </label>
            {error && <p className="mt-1 text-xs text-zanix-red">{error}</p>}
        </div>
    );
}

export function Select({ id, value, options, onChange, empty, invalid }: { id: string; value: string; options: Option[]; onChange: (v: string) => void; empty?: string; invalid?: boolean }) {
    return (
        <select id={id} className={`${control} ${invalid ? 'border-zanix-red' : ''}`} value={value} onChange={(e) => onChange(e.target.value)}>
            {empty !== undefined && <option value="">{empty}</option>}
            {options.map((o) => (
                <option key={o.value} value={o.value}>
                    {o.label}
                </option>
            ))}
        </select>
    );
}

export function Toolbar({ children }: { children: ReactNode }) {
    return <div className="mb-4 flex flex-wrap items-center gap-2">{children}</div>;
}

export function NewButton({ href, label }: { href: string; label: string }) {
    return (
        <Link href={href} className="inline-flex items-center gap-1.5 rounded-lg bg-zanix-red px-3 py-2 text-sm font-medium text-white hover:bg-zanix-deep-red">
            <PlusIcon className="size-4" aria-hidden="true" />
            {label}
        </Link>
    );
}

export function SearchBox({ value, onChange, label }: { value: string; onChange: (v: string) => void; label: string }) {
    return (
        <label className="relative block w-full max-w-sm">
            <span className="sr-only">{label}</span>
            <MagnifyingGlassIcon className="pointer-events-none absolute start-3 top-2.5 size-4 text-zanix-graphite" aria-hidden="true" />
            <input type="search" value={value} placeholder={label} onChange={(e) => onChange(e.target.value)} className={`${control} ps-9`} />
        </label>
    );
}

/** A plain table; rows with a url open on click. */
export function Table({ head, children, empty }: { head: ReactNode[]; children: ReactNode; empty?: string | false }) {
    return (
        <div className="overflow-x-auto rounded-2xl border border-zanix-orbit/60 bg-white">
            <table className="w-full text-sm">
                <thead className="bg-zanix-paper text-start text-xs text-zanix-graphite">
                    <tr>
                        {head.map((h, i) => (
                            <th key={i} scope="col" className="px-3 py-2 text-start font-semibold">
                                {h}
                            </th>
                        ))}
                    </tr>
                </thead>
                <tbody>
                    {children}
                    {empty && (
                        <tr>
                            <td colSpan={head.length} className="px-3 py-10 text-center text-zanix-graphite">
                                {empty}
                            </td>
                        </tr>
                    )}
                </tbody>
            </table>
        </div>
    );
}

export function Row({ url, children }: { url?: string; children: ReactNode }) {
    return (
        <tr className={`border-t border-zanix-orbit/40 ${url ? 'cursor-pointer hover:bg-zanix-paper' : ''}`} onClick={url ? () => router.visit(url) : undefined}>
            {children}
        </tr>
    );
}

export function Cell({ children, className = '' }: { children?: ReactNode; className?: string }) {
    return <td className={`px-3 py-2 align-top ${className}`}>{children}</td>;
}

export function YesNo({ on }: { on: boolean }) {
    const t = useT();
    return on ? <CheckIcon className="size-4 text-green-700" aria-label={t('Yes')} /> : <span className="text-zanix-orbit" aria-label={t('No')}>—</span>;
}

export function Badge({ children, tone = 'gray' }: { children: ReactNode; tone?: 'gray' | 'green' | 'red' }) {
    const look = { gray: 'bg-zanix-paper text-zanix-graphite', green: 'bg-green-50 text-green-800', red: 'bg-zanix-blush/40 text-zanix-red' }[tone];
    return <span className={`inline-block rounded-full px-2 py-0.5 text-xs ${look}`}>{children}</span>;
}

export type PagedList<T> = { rows: T[]; page: number; lastPage: number; total: number; from: number; to: number };

/** Previous / next under a long list; the rest of the query stays. */
export function Pager({ list }: { list: PagedList<unknown> }) {
    const t = useT();
    if (list.total === 0) return null;
    const go = (page: number) => {
        const url = new URL(window.location.href);
        url.searchParams.set('page', String(page));
        router.get(url.pathname + url.search, {}, { preserveScroll: false });
    };
    return (
        <nav aria-label={t('Pages')} className="mt-3 flex items-center gap-3 text-sm text-zanix-graphite">
            <span className="flex-1">{t('Showing :first to :last of :total', { first: list.from, last: list.to, total: list.total })}</span>
            <Button disabled={list.page <= 1} onClick={() => go(list.page - 1)}>
                {t('Previous')}
            </Button>
            <Button disabled={list.page >= list.lastPage} onClick={() => go(list.page + 1)}>
                {t('Next')}
            </Button>
        </nav>
    );
}

/** Save, and a way back to the list; Delete when the record exists. */
export function FormBar({ busy, listUrl, onDelete, extra }: { busy: boolean; listUrl: string; onDelete?: () => void; extra?: ReactNode }) {
    const t = useT();
    return (
        <div className="sticky bottom-0 mt-6 flex flex-wrap items-center gap-2 border-t border-zanix-orbit/60 bg-zanix-paper/90 py-3 backdrop-blur">
            <Button tone="primary" type="submit" disabled={busy}>
                {t('Save')}
            </Button>
            <Link href={listUrl} className="rounded-lg border border-zanix-orbit bg-white px-3 py-2 text-sm font-medium hover:border-zanix-red">
                {t('Back to the list')}
            </Link>
            {extra}
            {onDelete && (
                <span className="ms-auto">
                    <Button tone="danger" onClick={onDelete}>
                        {t('Delete')}
                    </Button>
                </span>
            )}
        </div>
    );
}

/** "Delete?" before deleting; the server says how it went. */
export function DeleteDialog({ title, detail, url, onClose }: { title: string; detail?: string; url: string; onClose: () => void }) {
    const t = useT();
    const [busy, setBusy] = useState(false);
    return (
        <Dialog
            title={title}
            detail={detail}
            yes={t('Delete')}
            danger
            busy={busy}
            onNo={onClose}
            onYes={() =>
                router.delete(url, {
                    onStart: () => setBusy(true),
                    onFinish: () => {
                        setBusy(false);
                        onClose();
                    },
                })
            }
        />
    );
}

/** Choose several records, searching as you type (e.g. the warehouses a user is limited to). */
export function MultiSearch({ id, chosen, onChange, searchUrl }: { id: string; chosen: Option[]; onChange: (chosen: Option[]) => void; searchUrl: string }) {
    const t = useT();
    const [q, setQ] = useState('');
    const [open, setOpen] = useState(false);
    const [found, setFound] = useState<Option[]>([]);
    const box = useRef<HTMLDivElement>(null);

    useEffect(() => {
        if (!open) return;
        const ctrl = new AbortController();
        const timer = setTimeout(() => {
            fetch(`${searchUrl}?search=${encodeURIComponent(q)}`, { headers: { Accept: 'application/json' }, signal: ctrl.signal })
                .then((r) => (r.ok ? r.json() : []))
                .then((rows: Option[]) => setFound(rows))
                .catch(() => undefined);
        }, q === '' ? 0 : TYPING);
        return () => {
            clearTimeout(timer);
            ctrl.abort();
        };
    }, [q, open, searchUrl]);

    useEffect(() => {
        const away = (e: MouseEvent) => box.current && !box.current.contains(e.target as Node) && setOpen(false);
        document.addEventListener('mousedown', away);
        return () => document.removeEventListener('mousedown', away);
    }, []);

    const has = new Set(chosen.map((c) => c.value));
    return (
        <div ref={box} className="relative">
            <div className={`${control} flex flex-wrap items-center gap-1.5`}>
                {chosen.map((c) => (
                    <span key={c.value} className="inline-flex items-center gap-1 rounded-full bg-zanix-paper px-2 py-0.5 text-xs">
                        {c.label}
                        <button type="button" aria-label={t('Remove :name', { name: c.label })} onClick={() => onChange(chosen.filter((x) => x.value !== c.value))}>
                            <XMarkIcon className="size-3.5" aria-hidden="true" />
                        </button>
                    </span>
                ))}
                <input
                    id={id}
                    value={q}
                    onChange={(e) => setQ(e.target.value)}
                    onFocus={() => setOpen(true)}
                    onKeyDown={(e) => e.key === 'Escape' && setOpen(false)}
                    placeholder={chosen.length ? '' : t('No limit')}
                    className="min-w-24 flex-1 border-0 p-0 text-sm focus:outline-none focus:ring-0"
                    autoComplete="off"
                />
            </div>
            {open && (
                <ul role="listbox" className="absolute z-20 mt-1 max-h-60 w-full overflow-auto rounded-lg border border-zanix-orbit bg-white py-1 text-sm shadow-lg">
                    {found.filter((f) => !has.has(f.value)).map((f) => (
                        <li key={f.value}>
                            <button
                                type="button"
                                role="option"
                                aria-selected={false}
                                className="block w-full px-3 py-1.5 text-start hover:bg-zanix-paper"
                                onClick={() => {
                                    onChange([...chosen, f]);
                                    setQ('');
                                }}
                            >
                                {f.label}
                            </button>
                        </li>
                    ))}
                    {found.filter((f) => !has.has(f.value)).length === 0 && <li className="px-3 py-1.5 text-zanix-graphite">{t('Nothing found.')}</li>}
                </ul>
            )}
        </div>
    );
}
