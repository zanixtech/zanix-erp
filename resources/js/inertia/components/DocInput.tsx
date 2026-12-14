import { useEffect, useLayoutEffect, useRef, useState } from 'react';
import { createPortal } from 'react-dom';
import { useT } from '../lib/i18n';
import type { DocFieldDef, Option } from '../lib/types';

export type DocValue = string | number | boolean | null | undefined;

export const control =
    'block w-full rounded-lg border border-zanix-orbit bg-white px-3 py-2 text-sm text-zanix-ink focus:border-zanix-red focus:outline-none focus:ring-2 focus:ring-zanix-red/20 disabled:bg-zanix-paper disabled:text-zanix-graphite';

type Props = {
    id: string;
    field: DocFieldDef;
    value: DocValue;
    onChange: (value: DocValue) => void;
    disabled: boolean;
    invalid?: boolean;
    /** For link fields: where to search, and the chosen record's title. */
    search?: (q: string) => Promise<Option[]>;
    linkLabel?: string;
    compact?: boolean;
};

/**
 * One input for a document field (App\Documents\FormLayout::field), by its
 * metadata field type. The value is kept as typed; DocumentService checks
 * and converts it on save, with the same messages as everywhere else.
 */
export default function DocInput({ id, field, value, onChange, disabled, invalid, search, linkLabel, compact }: Props) {
    const t = useT();
    const text = value === null || value === undefined || typeof value === 'boolean' ? '' : String(value);
    const common = {
        id,
        disabled,
        'aria-invalid': invalid || undefined,
        'aria-label': compact ? field.label : undefined,
        className: `${control} ${invalid ? 'border-zanix-red' : ''}`,
    };

    switch (field.type) {
        case 'check':
            return <input id={id} type="checkbox" disabled={disabled} aria-label={field.label} className="size-4 accent-zanix-red" checked={value === true} onChange={(e) => onChange(e.target.checked)} />;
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
                <LinkInput {...common} value={text} label={linkLabel} search={search} onChange={(v) => onChange(v)} />
            ) : (
                <input {...common} value={linkLabel ?? text} readOnly />
            );
        case 'int':
            return <input {...common} inputMode="numeric" value={text} onChange={(e) => onChange(e.target.value)} />;
        case 'float':
        case 'currency':
            return <input {...common} inputMode="decimal" className={`${common.className} text-end tabular-nums`} value={text} onChange={(e) => onChange(e.target.value)} />;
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

/** A record found by typing; shows the chosen record's title. */
function LinkInput({
    id,
    value,
    label,
    search,
    onChange,
    disabled,
    className,
    ...aria
}: {
    id: string;
    value: string;
    label?: string;
    search: (q: string) => Promise<Option[]>;
    onChange: (value: string | null, label?: string) => void;
    disabled: boolean;
    className: string;
    'aria-invalid'?: boolean;
    'aria-label'?: string;
}) {
    const t = useT();
    const [open, setOpen] = useState(false);
    const [query, setQuery] = useState('');
    const [found, setFound] = useState<Option[] | null>(null);
    const [chosen, setChosen] = useState<string | undefined>(label);
    useEffect(() => setChosen(label), [label]);

    useEffect(() => {
        if (!open) return;
        let live = true;
        const wait = window.setTimeout(() => {
            search(query)
                .then((options) => live && setFound(options))
                .catch(() => live && setFound([]));
        }, 250);
        return () => {
            live = false;
            window.clearTimeout(wait);
        };
    }, [open, query, search]);

    const choose = (option: Option | null) => {
        setOpen(false);
        setQuery('');
        setChosen(option?.label);
        onChange(option?.value ?? null);
    };
    const shown = value ? (chosen ?? value) : '';

    // The list is drawn over the page (not inside the field's box), so a table or a scrolling panel can't cut it off.
    const input = useRef<HTMLInputElement>(null);
    const [place, setPlace] = useState<{ top?: number; bottom?: number; left: number; width: number } | null>(null);
    useLayoutEffect(() => {
        if (!open) return;
        const measure = () => {
            const box = input.current?.getBoundingClientRect();
            if (!box) return;
            // Opens upwards when there isn't room for the list below the field.
            const below = window.innerHeight - box.bottom;
            setPlace(below < 260 && box.top > below
                ? { bottom: window.innerHeight - box.top + 4, left: box.left, width: box.width }
                : { top: box.bottom + 4, left: box.left, width: box.width });
        };
        measure();
        window.addEventListener('scroll', measure, true);
        window.addEventListener('resize', measure);
        return () => {
            window.removeEventListener('scroll', measure, true);
            window.removeEventListener('resize', measure);
        };
    }, [open]);

    return (
        <div className="relative">
            <input
                ref={input}
                id={id}
                role="combobox"
                aria-expanded={open}
                aria-autocomplete="list"
                disabled={disabled}
                className={className}
                placeholder={shown || t('Search…')}
                value={open ? query : shown}
                onFocus={() => {
                    setFound(null);
                    setOpen(true);
                }}
                onBlur={() => window.setTimeout(() => setOpen(false), 150)}
                onChange={(e) => setQuery(e.target.value)}
                {...aria}
            />
            {open && place && createPortal(
                <ul
                    role="listbox"
                    style={{ top: place.top, bottom: place.bottom, left: place.left, width: Math.max(place.width, 224) }}
                    className="fixed z-[60] max-h-64 overflow-auto rounded-lg border border-zanix-orbit bg-white py-1 text-sm shadow-lg"
                >
                    {value && (
                        <li>
                            <button type="button" className="block w-full px-3 py-2 text-start text-zanix-graphite hover:bg-zanix-orbit/30" onMouseDown={(e) => e.preventDefault()} onClick={() => choose(null)}>
                                {t('Clear')}
                            </button>
                        </li>
                    )}
                    {found === null && <li className="px-3 py-2 text-zanix-graphite">{t('Loading')}</li>}
                    {found?.length === 0 && <li className="px-3 py-2 text-zanix-graphite">{t('No matches')}</li>}
                    {found?.map((o) => (
                        <li key={o.value} role="option" aria-selected={o.value === value}>
                            <button type="button" className="block w-full px-3 py-2 text-start hover:bg-zanix-orbit/30" onMouseDown={(e) => e.preventDefault()} onClick={() => choose(o)}>
                                {o.label}
                            </button>
                        </li>
                    ))}
                </ul>,
                document.body,
            )}
        </div>
    );
}
