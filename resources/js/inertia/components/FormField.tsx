import { useEffect, useRef, useState } from 'react';
import { TYPING } from '../lib/choices';
import { useT } from '../lib/i18n';
import type { Field, FieldValue, Option } from '../lib/types';

const control =
    'block w-full rounded-lg border border-zanix-orbit bg-white px-3 py-2 text-sm text-zanix-ink focus:border-zanix-red focus:outline-none focus:ring-2 focus:ring-zanix-red/20';

/**
 * One field described by the server (App\Forms\Input::toArray). It shows the
 * value it is given and reports a change; what follows from the change
 * (other options, fields shown or reset) comes back from the server.
 */
export default function FormField({ field, onChange, searchUrl }: { field: Field; onChange: (value: FieldValue) => void; searchUrl?: string }) {
    const id = `field-${field.name}`;

    return (
        <div>
            {field.type !== 'toggle' && (
                <label htmlFor={id} className="mb-1 block text-sm font-medium text-zanix-ink">
                    {field.label}
                    {field.required && <span className="ms-0.5 text-zanix-red">*</span>}
                </label>
            )}
            <Control id={id} field={field} onChange={onChange} searchUrl={searchUrl} />
            {field.help && <p className="mt-1 text-xs text-zanix-graphite">{field.help}</p>}
        </div>
    );
}

function Control({ id, field, onChange, searchUrl }: { id: string; field: Field; onChange: (value: FieldValue) => void; searchUrl?: string }) {
    const t = useT();

    switch (field.type) {
        case 'select':
            return field.link && searchUrl ? (
                <LinkSelect id={id} field={field} onChange={onChange} searchUrl={searchUrl} />
            ) : (
                <select id={id} className={control} value={stringOf(field.value)} required={field.required} onChange={(e) => onChange(e.target.value || null)}>
                    {!field.noEmptyOption && <option value="">{t('Choose…')}</option>}
                    {(field.options ?? []).map((o) => (
                        <option key={o.value} value={o.value}>
                            {o.label}
                        </option>
                    ))}
                </select>
            );
        case 'toggle':
            return (
                <label htmlFor={id} className="mt-6 inline-flex items-center gap-2 text-sm font-medium text-zanix-ink">
                    <input id={id} type="checkbox" className="size-4 accent-zanix-red" checked={field.value === true} onChange={(e) => onChange(e.target.checked)} />
                    {field.label}
                </label>
            );
        case 'date':
            // Sent when a whole date is there, not on every keystroke.
            return <input id={id} type="date" className={control} value={stringOf(field.value)} required={field.required} onChange={(e) => onChange(e.target.value || null)} />;
        case 'file':
            // Sent with the form (e.g. a bank statement's CSV); the server checks the type again.
            return (
                <input
                    id={id}
                    type="file"
                    className={control}
                    accept={field.accept?.join(',')}
                    required={field.required}
                    onChange={(e) => onChange(e.target.files?.[0] ?? null)}
                />
            );
        default:
            return <TypedInput id={id} field={field} onChange={onChange} />;
    }
}

/** Text and numbers: typing stays local and is sent half a second after the last key, or at once on leaving the field (e.g. straight to the button). */
function TypedInput({ id, field, onChange }: { id: string; field: Field; onChange: (value: FieldValue) => void }) {
    const [text, setText] = useState(stringOf(field.value));
    const timer = useRef<number>(undefined);
    const waiting = useRef(false);
    useEffect(() => setText(stringOf(field.value)), [field.value]);
    useEffect(() => () => window.clearTimeout(timer.current), []);

    const props = {
        id,
        className: control,
        value: text,
        required: field.required,
        onChange: (e: { target: { value: string } }) => {
            setText(e.target.value);
            window.clearTimeout(timer.current);
            waiting.current = true;
            timer.current = window.setTimeout(() => {
                waiting.current = false;
                onChange(e.target.value || null);
            }, 500);
        },
        onBlur: () => {
            if (!waiting.current) return;
            waiting.current = false;
            window.clearTimeout(timer.current);
            onChange(text || null);
        },
    };

    if (field.type === 'textarea') {
        return <textarea rows={field.rows ?? 3} maxLength={field.maxLength} {...props} />;
    }

    return (
        <input
            type={field.type === 'email' ? 'email' : 'text'}
            inputMode={field.type === 'number' ? (field.integer ? 'numeric' : 'decimal') : undefined}
            maxLength={field.maxLength}
            {...props}
        />
    );
}

/** A choice of one record, found by typing (e.g. a customer). */
function LinkSelect({ id, field, onChange, searchUrl }: { id: string; field: Field; onChange: (value: FieldValue) => void; searchUrl: string }) {
    const t = useT();
    const chosen = field.options?.find((o) => o.value === stringOf(field.value));
    const [open, setOpen] = useState(false);
    const [query, setQuery] = useState('');
    const [found, setFound] = useState<Option[] | null>(null);

    useEffect(() => {
        if (!open) return;
        const controller = new AbortController();
        const wait = window.setTimeout(() => {
            fetch(`${searchUrl}?q=${encodeURIComponent(query)}`, { headers: { Accept: 'application/json' }, signal: controller.signal })
                .then((r) => (r.ok ? r.json() : []))
                .then(setFound)
                .catch(() => {});
        }, query === '' ? 0 : TYPING);
        return () => {
            window.clearTimeout(wait);
            controller.abort();
        };
    }, [open, query, searchUrl]);

    const choose = (value: string | null) => {
        setOpen(false);
        setQuery('');
        onChange(value);
    };

    return (
        <div className="relative">
            <div className="flex gap-1">
                <input
                    id={id}
                    role="combobox"
                    aria-expanded={open}
                    className={control}
                    placeholder={chosen?.label ?? t('Search…')}
                    value={open ? query : (chosen?.label ?? '')}
                    onFocus={() => setOpen(true)}
                    onBlur={() => window.setTimeout(() => setOpen(false), 150)}
                    onChange={(e) => setQuery(e.target.value)}
                />
                {chosen && !field.required && (
                    <button type="button" className="rounded-lg px-2 text-sm text-zanix-graphite hover:text-zanix-red" aria-label={t('Clear')} onClick={() => choose(null)}>
                        ×
                    </button>
                )}
            </div>
            {open && (
                <ul role="listbox" className="absolute z-20 mt-1 max-h-64 w-full overflow-auto rounded-lg border border-zanix-orbit bg-white py-1 text-sm shadow-lg">
                    {found === null && <li className="px-3 py-2 text-zanix-graphite">{t('Loading')}</li>}
                    {found?.length === 0 && <li className="px-3 py-2 text-zanix-graphite">{t('No matches')}</li>}
                    {found?.map((o) => (
                        <li key={o.value} role="option" aria-selected={o.value === chosen?.value}>
                            <button type="button" className="block w-full px-3 py-2 text-start hover:bg-zanix-orbit/30" onMouseDown={(e) => e.preventDefault()} onClick={() => choose(o.value)}>
                                {o.label}
                            </button>
                        </li>
                    ))}
                </ul>
            )}
        </div>
    );
}

function stringOf(value: FieldValue): string {
    return value === null || value === undefined || typeof value === 'boolean' || value instanceof File ? '' : String(value);
}
