import { useEffect, useLayoutEffect, useRef, useState, type KeyboardEvent } from 'react';
import { createPortal } from 'react-dom';
import { TYPING, type ChoiceSearch } from '../lib/choices';
import { useT } from '../lib/i18n';
import type { DocFieldDef, Option } from '../lib/types';

export type DocValue = string | number | boolean | null | undefined;

export const control =
    'block w-full rounded-lg border border-zanix-orbit bg-white px-3 py-2 text-sm text-zanix-ink focus:border-zanix-red focus:outline-none focus:ring-2 focus:ring-zanix-red/20 disabled:bg-zanix-paper disabled:text-zanix-graphite';

type SomeoneNew = { label: (typed: string) => string; pick: (typed: string) => void };

type Props = {
    id: string;
    field: DocFieldDef;
    value: DocValue;
    /** For a link, also the chosen record's name. */
    onChange: (value: DocValue, label?: string) => void;
    disabled: boolean;
    invalid?: boolean;
    /** For link fields (and fields whose choices the doc type lists): where to search, and the chosen record's title. */
    search?: ChoiceSearch;
    linkLabel?: string;
    compact?: boolean;
    /** Shown while it is empty. */
    placeholder?: string;
    /** The box's own classes, for a screen with its own design. */
    look?: string;
    /** For a link: what was typed can also be used as it is, as someone with no record yet. */
    someoneNew?: SomeoneNew;
};

/**
 * One input for a document field (App\Documents\FormLayout::field), by its
 * metadata field type. The value is kept as typed; DocumentService checks
 * and converts it on save, with the same messages as everywhere else.
 */
export default function DocInput({ id, field, value, onChange, disabled, invalid, search, linkLabel, compact, placeholder, look, someoneNew }: Props) {
    const t = useT();
    const text = value === null || value === undefined || typeof value === 'boolean' ? '' : String(value);
    const common = {
        id,
        disabled,
        'aria-invalid': invalid || undefined,
        'aria-label': compact ? field.label : undefined,
        placeholder,
        className: `${look ?? control} ${invalid ? '!border-zanix-red' : ''}`,
    };

    // Text whose choices the doc type lists (a payment's open invoices): the same dropdown, keeping the chosen text.
    if (field.listed && search && field.type !== 'link') {
        return <LinkInput {...common} value={text} label={linkLabel} search={search} onChange={onChange} />;
    }

    switch (field.type) {
        case 'check':
            // A tick in a table's cell; a switch on the form.
            if (compact) return <input id={id} type="checkbox" disabled={disabled} aria-label={field.label} className="size-4 accent-zanix-red" checked={value === true} onChange={(e) => onChange(e.target.checked)} />;
            return (
                <span className="relative inline-flex h-6 w-11 shrink-0">
                    <input
                        id={id}
                        type="checkbox"
                        role="switch"
                        disabled={disabled}
                        aria-label={field.label}
                        checked={value === true}
                        onChange={(e) => onChange(e.target.checked)}
                        className="peer absolute inset-0 m-0 cursor-pointer appearance-none rounded-full bg-zanix-orbit transition-colors checked:bg-zanix-red focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-zanix-red/50 focus-visible:ring-offset-2 disabled:cursor-not-allowed disabled:opacity-50"
                    />
                    <span aria-hidden="true" className="pointer-events-none absolute start-0.5 top-0.5 size-5 rounded-full bg-white shadow transition-transform peer-checked:translate-x-5 rtl:peer-checked:-translate-x-5" />
                </span>
            );
        case 'text':
            return <textarea {...common} rows={compact ? 1 : 3} value={text} onChange={(e) => onChange(e.target.value)} />;
        case 'date':
            return <input {...common} type="date" value={text} onChange={(e) => onChange(e.target.value)} />;
        case 'datetime':
            return <input {...common} type="datetime-local" value={text} onChange={(e) => onChange(e.target.value)} />;
        case 'select':
            return (
                <select {...common} value={text} onChange={(e) => onChange(e.target.value)}>
                    <option value="">{compact ? '' : t('Choose…')}</option>
                    {(field.options ?? []).map((o) => (
                        <option key={o.value} value={o.value}>
                            {o.label}
                        </option>
                    ))}
                </select>
            );
        case 'link':
            return search ? (
                <LinkInput {...common} someoneNew={someoneNew} value={text} label={linkLabel} search={search} onChange={onChange} />
            ) : (
                <input {...common} value={linkLabel ?? text} readOnly />
            );
        case 'int':
            return <input {...common} inputMode="numeric" dir="ltr" className={`${common.className} text-right tabular-nums rtl:text-left`} value={text} onChange={(e) => onChange(e.target.value)} />;
        case 'float':
        case 'currency':
            return <input {...common} inputMode="decimal" dir="ltr" className={`${common.className} text-right tabular-nums rtl:text-left`} value={text} onChange={(e) => onChange(e.target.value)} />;
        case 'email':
            return <input {...common} type="email" maxLength={field.maxLength} value={text} onChange={(e) => onChange(e.target.value)} />;
        case 'phone':
            return <input {...common} type="tel" maxLength={field.maxLength} value={text} onChange={(e) => onChange(e.target.value)} />;
        case 'password':
            return <input {...common} type="password" autoComplete="one-time-code" maxLength={field.maxLength} value={text} onChange={(e) => onChange(e.target.value)} />;
        default:
            return <input {...common} maxLength={field.maxLength} value={text} onChange={(e) => onChange(e.target.value)} />;
    }
}

/** The choice that uses what was typed. */
const NEW = '_new';

/** A record found by typing; shows the chosen record's title. */
function LinkInput({
    id,
    value,
    label,
    search,
    onChange,
    disabled,
    className,
    placeholder,
    someoneNew,
    ...aria
}: {
    id: string;
    value: string;
    label?: string;
    search: ChoiceSearch;
    onChange: (value: string | null, label?: string) => void;
    disabled: boolean;
    className: string;
    placeholder?: string;
    someoneNew?: SomeoneNew;
    'aria-invalid'?: boolean;
    'aria-label'?: string;
}) {
    const t = useT();
    const [open, setOpen] = useState(false);
    const [query, setQuery] = useState('');
    const [found, setFound] = useState<Option[] | null>(null);
    // What the doc type says when there is nothing to choose ("Select a customer first").
    const [empty, setEmpty] = useState<string | null>(null);
    const [active, setActive] = useState(-1);
    const [chosen, setChosen] = useState<string | undefined>(label);
    useEffect(() => setChosen(label), [label]);

    // The latest search, so a parent re-render (another field typed) doesn't restart the search or lose the highlight.
    const showing = useRef<{ active: number; entries: (Option | null)[] }>({ active: -1, entries: [] });
    const searchRef = useRef(search);
    searchRef.current = search;
    useEffect(() => {
        if (!open) return;
        let live = true;
        // The first record found is highlighted, not "Clear" above it: Enter must never empty the field by surprise.
        const first = (found: Option[]) => (found.length === 0 && !(someoneNew && query.trim()) ? -1 : value ? 1 : 0);
        // What the page remembers is there at once; the server is asked when that may not be all.
        const known = searchRef.current.known?.(query);
        if (known) {
            setEmpty(known.empty ?? null);
            // None here, but the server may know some: still loading, not "No matches".
            setFound(known.found.length > 0 || known.final ? known.found : null);
            setActive(first(known.found));
            if (known.final) return;
        }
        const wait = window.setTimeout(() => {
            searchRef
                .current(query)
                .then((answer) => {
                    if (!live) return;
                    const options = Array.isArray(answer) ? answer : answer.options;
                    setEmpty(Array.isArray(answer) ? null : (answer.empty ?? null));
                    // The highlighted choice stays highlighted when the server's answer replaces what was shown.
                    const now = showing.current;
                    const marked = now.active >= 0 ? now.entries[now.active] : undefined;
                    const at = marked ? options.findIndex((o) => o.value === marked.value) : -1;
                    const clear = now.entries[0] === null ? 1 : 0;
                    setFound(options);
                    setActive(at >= 0 ? at + clear : first(options));
                })
                // What was shown from memory stays when the server can't be reached.
                .catch(() => live && !known?.found.length && (setEmpty(null), setFound([])));
        }, query === '' ? 0 : TYPING);
        return () => {
            live = false;
            window.clearTimeout(wait);
        };
    }, [open, query]);

    // Closing a moment after leaving the field (so a click on an option lands); coming back cancels it.
    const closing = useRef<number | undefined>(undefined);
    useEffect(() => () => window.clearTimeout(closing.current), []);

    const close = () => {
        setOpen(false);
        setQuery('');
        setActive(-1);
    };
    const choose = (option: Option | null) => {
        close();
        if (option?.value === NEW) return someoneNew!.pick(query.trim());
        setChosen(option?.display ?? option?.label);
        onChange(option?.value ?? null, option?.display ?? option?.label);
    };
    const shown = value ? (chosen ?? value) : '';
    // Only once the search is back, so Enter never adds someone who was about to be found.
    const typedNew: Option | null = someoneNew && found && query.trim() ? { value: NEW, label: someoneNew.label(query.trim()) } : null;
    // "Clear" first when there is a value, then what was found; arrows move through all of them.
    const entries: (Option | null)[] = [...(value ? [null] : []), ...(found ?? []), ...(typedNew ? [typedNew] : [])];
    showing.current = { active, entries };
    const listId = `${id}-list`;
    const optionId = (i: number) => `${id}-option-${i}`;

    const onKeyDown = (e: KeyboardEvent<HTMLInputElement>) => {
        if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
            e.preventDefault();
            if (!open) {
                setFound(null);
                setOpen(true);
                return;
            }
            if (entries.length === 0) return;
            const step = e.key === 'ArrowDown' ? 1 : -1;
            setActive((i) => (i + step + entries.length) % entries.length);
        } else if (e.key === 'Enter') {
            // Enter picks the highlighted record; it never saves the document from here.
            e.preventDefault();
            if (open && active >= 0 && active < entries.length) choose(entries[active]);
            else if (!open) {
                setFound(null);
                setOpen(true);
            }
        } else if (e.key === 'Escape' && open) {
            e.preventDefault();
            e.stopPropagation();
            close();
        } else if (e.key === 'Tab' && open) {
            close();
        }
    };

    // The list is drawn over the page (not inside the field's box), so a table or a scrolling panel can't cut it off.
    const input = useRef<HTMLInputElement>(null);
    const list = useRef<HTMLUListElement>(null);
    const [place, setPlace] = useState<{ top?: number; bottom?: number; left: number; width: number } | null>(null);
    useLayoutEffect(() => {
        if (!open) return;
        const measure = (e?: Event) => {
            // Scrolling the list itself doesn't move it.
            if (e && list.current && e.target instanceof Node && list.current.contains(e.target)) return;
            const box = input.current?.getBoundingClientRect();
            if (!box) return;
            // The field scrolled out of sight: the list goes too.
            if (box.bottom < 0 || box.top > window.innerHeight) {
                close();
                return;
            }
            const width = Math.min(Math.max(box.width, 224), window.innerWidth - 16);
            // Lined up with the field's start: its left edge, or its right edge in a right-to-left language; kept on screen.
            const rtl = getComputedStyle(input.current!).direction === 'rtl';
            const left = Math.min(Math.max(rtl ? box.right - width : box.left, 8), window.innerWidth - width - 8);
            // Opens upwards when there isn't room for the list below the field.
            const below = window.innerHeight - box.bottom;
            setPlace(below < 260 && box.top > below ? { bottom: window.innerHeight - box.top + 4, left, width } : { top: box.bottom + 4, left, width });
        };
        measure();
        window.addEventListener('scroll', measure, true);
        window.addEventListener('resize', measure);
        return () => {
            window.removeEventListener('scroll', measure, true);
            window.removeEventListener('resize', measure);
        };
    }, [open]);
    useEffect(() => {
        if (open && active >= 0) document.getElementById(optionId(active))?.scrollIntoView({ block: 'nearest' });
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [active, open]);

    return (
        <div className="relative">
            <input
                ref={input}
                id={id}
                role="combobox"
                aria-expanded={open}
                aria-autocomplete="list"
                aria-controls={open ? listId : undefined}
                aria-activedescendant={open && active >= 0 && active < entries.length ? optionId(active) : undefined}
                disabled={disabled}
                className={className}
                placeholder={shown || (placeholder ?? t('Search…'))}
                value={open ? query : shown}
                onFocus={() => {
                    window.clearTimeout(closing.current);
                    if (open) return;
                    setFound(null);
                    setOpen(true);
                }}
                onClick={() => {
                    // After a pick or Escape the field still has the cursor: a click opens it again.
                    if (open) return;
                    setFound(null);
                    setOpen(true);
                }}
                onBlur={() => {
                    closing.current = window.setTimeout(close, 150);
                }}
                onKeyDown={onKeyDown}
                onChange={(e) => {
                    // Typing into a closed field starts a new search, not an edit of the chosen record's name.
                    setQuery(open ? e.target.value : ((e.nativeEvent as InputEvent).data ?? ''));
                    if (!open) {
                        setFound(null);
                        setOpen(true);
                    }
                }}
                {...aria}
            />
            {open && place && createPortal(
                <ul
                    ref={list}
                    id={listId}
                    role="listbox"
                    aria-label={aria['aria-label']}
                    style={{ top: place.top, bottom: place.bottom, left: place.left, width: place.width }}
                    className="fixed z-[60] max-h-64 overflow-auto rounded-lg border border-zanix-orbit bg-white py-1 text-sm shadow-lg"
                >
                    {entries.map((o, i) => (
                        <li
                            key={o ? o.value : '_clear'}
                            id={optionId(i)}
                            role="option"
                            aria-selected={i === active}
                            className={`cursor-pointer px-3 py-2 text-start ${i === active ? 'bg-zanix-orbit/40' : 'hover:bg-zanix-orbit/30'} ${o ? '' : 'text-zanix-graphite'} ${o && o.value === value ? 'font-medium' : ''}`}
                            onMouseDown={(e) => e.preventDefault()}
                            onMouseEnter={() => setActive(i)}
                            onClick={() => choose(o)}
                        >
                            {o ? o.label : t('Clear')}
                        </li>
                    ))}
                    {found === null && <li className="px-3 py-2 text-zanix-graphite">{t('Loading')}</li>}
                    {found?.length === 0 && !typedNew && <li className="px-3 py-2 text-zanix-graphite">{empty ?? t('No matches')}</li>}
                </ul>,
                document.body,
            )}
        </div>
    );
}
