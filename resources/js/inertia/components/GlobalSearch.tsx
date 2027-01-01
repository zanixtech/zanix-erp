import { router } from '@inertiajs/react';
import { MagnifyingGlassIcon } from '@heroicons/react/24/outline';
import { useEffect, useRef, useState, type KeyboardEvent } from 'react';
import { TYPING } from '../lib/choices';
import { useT } from '../lib/i18n';

type Found = { label: string; items: { label: string; url: string }[] };

/** The search box on top of every ERP screen (App\Navigation\GlobalSearch): pages, customers, items and documents. */
export default function GlobalSearch() {
    const t = useT();
    const [query, setQuery] = useState('');
    const [found, setFound] = useState<Found[] | null>(null);
    const [failed, setFailed] = useState(false);
    const [open, setOpen] = useState(false);
    const [active, setActive] = useState(0);
    const closing = useRef<number | undefined>(undefined);
    const words = query.trim();
    const items = (found ?? []).flatMap((group) => group.items);

    useEffect(() => {
        setFound(null);
        setFailed(false);
        setActive(0);
        if (words.length < 2) return;
        const gone = new AbortController();
        const timer = window.setTimeout(() => {
            fetch(`/next/search?${new URLSearchParams({ q: words })}`, { headers: { Accept: 'application/json' }, signal: gone.signal })
                .then((response) => (response.ok ? response.json() : Promise.reject(new Error(String(response.status)))))
                .then(setFound)
                .catch(() => !gone.signal.aborted && setFailed(true));
        }, TYPING);
        return () => {
            window.clearTimeout(timer);
            gone.abort();
        };
    }, [words]);

    const go = (url: string) => {
        setOpen(false);
        setQuery('');
        router.visit(url);
    };
    const onKeyDown = (e: KeyboardEvent) => {
        if (e.key === 'Escape') setOpen(false);
        if (items.length === 0) return;
        if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
            e.preventDefault();
            setActive((i) => (i + (e.key === 'ArrowDown' ? 1 : -1) + items.length) % items.length);
        } else if (e.key === 'Enter' && items[active]) {
            e.preventDefault();
            go(items[active].url);
        }
    };
    const shown = open && words.length >= 2;
    let i = -1;

    return (
        <div className="relative min-w-0 max-w-[520px] flex-1 max-md:flex-none max-md:basis-11 max-md:focus-within:flex-1">
            <MagnifyingGlassIcon className="pointer-events-none absolute start-3 top-1/2 size-[18px] -translate-y-1/2 text-zanix-graphite" aria-hidden="true" />
            <input
                type="search"
                role="combobox"
                aria-label={t('Search')}
                aria-expanded={shown}
                aria-controls="global-search"
                aria-activedescendant={shown && items.length > 0 ? `global-search-${active}` : undefined}
                placeholder={t('Find a customer, invoice, item or page')}
                autoComplete="off"
                value={query}
                onChange={(e) => {
                    setQuery(e.target.value);
                    setOpen(true);
                }}
                onFocus={() => {
                    window.clearTimeout(closing.current);
                    setOpen(true);
                }}
                onBlur={() => {
                    closing.current = window.setTimeout(() => setOpen(false), 150);
                }}
                onKeyDown={onKeyDown}
                className="h-11 w-full rounded-[10px] border border-zanix-orbit bg-white ps-10 pe-3 text-[15px] placeholder:text-zanix-graphite max-md:not-focus:placeholder:text-transparent"
            />
            {shown && (
                <div id="global-search" role="listbox" aria-label={t('Search')} className="absolute inset-x-0 top-full z-30 mt-1 max-h-[70vh] overflow-auto rounded-xl border border-zanix-line bg-white py-2 shadow-lg" onMouseDown={(e) => e.preventDefault()}>
                    {failed && <p className="px-4 py-2 text-sm text-zanix-graphite">{t("The search didn't answer. Check your connection and type again.")}</p>}
                    {!failed && found === null && <p className="px-4 py-2 text-sm text-zanix-graphite">{t('Loading')}</p>}
                    {found !== null && items.length === 0 && <p className="px-4 py-2 text-sm text-zanix-graphite">{t('No matches')}</p>}
                    {(found ?? []).map((group) => (
                        <div key={group.label} role="group" aria-label={group.label}>
                            <div className="px-4 pt-2 pb-1 text-[13px] font-medium text-zanix-graphite">{group.label}</div>
                            {group.items.map((item) => {
                                i += 1;
                                const at = i;
                                return (
                                    <div
                                        key={item.url}
                                        id={`global-search-${at}`}
                                        role="option"
                                        aria-selected={at === active}
                                        onMouseEnter={() => setActive(at)}
                                        onClick={() => go(item.url)}
                                        className={`cursor-pointer truncate px-4 py-2 text-sm ${at === active ? 'bg-zanix-orbit/30' : ''}`}
                                    >
                                        {item.label}
                                    </div>
                                );
                            })}
                        </div>
                    ))}
                </div>
            )}
        </div>
    );
}
