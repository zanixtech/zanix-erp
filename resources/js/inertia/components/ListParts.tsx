import { MagnifyingGlassIcon } from '@heroicons/react/24/outline';
import { useEffect, useRef, useState } from 'react';
import { useT } from '../lib/i18n';
import type { FieldValue } from '../lib/types';

/** Searches half a second after the last key, or at once on Enter. */
export function SearchBox({ value, label, hint, large, onSearch }: { value: string; label: string; /** In the empty box; the label when left out. */ hint?: string; large?: boolean; onSearch: (q: string | null) => void }) {
    const [text, setText] = useState(value);
    const timer = useRef<number>(undefined);
    useEffect(() => setText(value), [value]);
    useEffect(() => () => window.clearTimeout(timer.current), []);
    const send = (q: string) => {
        window.clearTimeout(timer.current);
        if (q.trim() !== value) onSearch(q.trim() || null);
    };

    return (
        <label className={`relative block ${large ? 'min-w-0 flex-[1_1_260px]' : 'w-full max-w-sm'}`}>
            <span className="sr-only">{label}</span>
            <MagnifyingGlassIcon className={`pointer-events-none absolute text-zanix-graphite ${large ? 'start-3.5 top-3 size-5' : 'start-3 top-2.5 size-4'}`} aria-hidden="true" />
            <input
                type="search"
                value={text}
                placeholder={hint ?? label}
                className={`block w-full border bg-white focus:border-zanix-red focus:outline-none focus:ring-2 focus:ring-zanix-red/20 ${large ? 'min-h-11 rounded-[10px] border-[#a39897] pe-3.5 ps-11 text-[15px]' : 'rounded-lg border-zanix-orbit py-2 pe-3 ps-9 text-sm'}`}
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

export function Pager({ list, pageSizes, onPage, onSize }: { list: { total: number; page: number; perPage: number; lastPage: number }; pageSizes: number[]; onPage: (page: number) => void; onSize: (size: number) => void }) {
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

/** A filter's value as it stands in the address. */
export function stringOf(value: FieldValue): string | null {
    return value === null || value === undefined || value === '' ? null : String(value);
}
