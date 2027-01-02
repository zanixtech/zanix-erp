import { ChevronDownIcon, MagnifyingGlassIcon } from '@heroicons/react/24/outline';
import { useEffect, useRef, useState, type KeyboardEvent, type ReactNode } from 'react';
import { flushSync } from 'react-dom';
import type { DocValue } from './DocInput';
import type { ChoiceSearch } from '../lib/choices';
import type { DocFieldDef } from '../lib/types';
import type { Row, Values } from '../pages/Documents/Form';
import { useT } from '../lib/i18n';
import { amount, blank, figure, typedNumber } from '../lib/numbers';

/** What the documents with a design of their own (the sales invoice, the sales return) are made of. */

export type Currency = { id: number; code: string; digits: number };
export type Method = { id: number; name: string; account: string | null; company: number; currency: number };
export type Unit = { id: number; name: string; factor: string };
export type ItemFacts = { id: number; name: string; unit: string; stocked: boolean; batch: boolean; serial: boolean; units: Unit[] };
export type Hit = ItemFacts & { uom: number; scanned: boolean; price: string | null; inStock: string | null };
export type Entries = { rows: { account: string; debit: string; credit: string }[]; posted: boolean };

/** What the form page (pages/Documents/Form.tsx) gives a design of its own. */
export type FormDesignProps<Screen, Info> = {
    screen: Screen;
    info: Info;
    docLabel: string;
    module: string;
    listUrl: string;
    document: { id: number; title: string; status: { label: string; color: 'gray' | 'success' | 'danger' } | null; amendedFrom: string | null } | null;
    fields: DocFieldDef[];
    values: Values;
    /** As saved, before anything was typed. */
    approvedBy: string | null;
    editable: boolean;
    changed: boolean;
    busy: boolean;
    set: (name: string, value: DocValue | Row[]) => void;
    change: (name: string, value: DocValue) => void;
    save: (extra?: Values) => void;
    /** The steps this user can take now (DocumentAction names), hidden ones too, and doing one; its answers come back as data.* errors. */
    can: string[];
    act: (name: string, answers?: Record<string, string | null>) => void;
    submit: (() => void) | null;
    print: (() => void) | null;
    openMyForm: () => void;
    errors: Record<string, string>;
    hint: (row: Row, field: string) => string | undefined;
    /** Whether the form filled this row field in (then it follows by itself). */
    filled: (row: Row, field: string) => boolean;
    search: (field: DocFieldDef, table?: string, row?: Row) => ChoiceSearch;
    linkLabel: (name: string, value: unknown) => string | undefined;
    rowLabels: Record<string, Record<string, string>>;
    /** Any field as every other form shows it. */
    block: (field: DocFieldDef) => ReactNode;
    toolbar: ReactNode;
    summary: ReactNode;
    inWords: string | null;
};

export const yes = (value: unknown) => value === true || value === 1 || value === '1';

/** The payment methods that take a currency. */
export const methodsIn = (methods: Method[], currency: number | undefined, company: number) => methods.filter((m) => m.currency === currency && (!company || m.company === company));
/** The method of the same name in another currency, else the first there. */
export const sameMethod = (methods: Method[], to: number, company: number, now: number) => {
    const there = methodsIn(methods, to, company);
    return (there.find((m) => m.name === methods.find((x) => x.id === now)?.name) ?? there[0])?.id ?? null;
};

let made = 0;
export const newKey = () => `typed-${++made}`;

export const LABEL = 'text-[13px] font-medium text-zanix-graphite';
export const CARD = 'min-w-0 rounded-[14px] border border-zanix-line bg-white p-4 sm:p-6';
export const BOX = 'block w-full rounded-[10px] border border-[#a39897] bg-white text-[15px] text-zanix-ink focus:border-zanix-red focus:outline-none focus:ring-2 focus:ring-zanix-red/20 disabled:border-zanix-line disabled:bg-zanix-paper disabled:text-zanix-graphite';
export const TALL = `${BOX} min-h-[46px] px-3.5`;
export const CELL = `${BOX} min-h-11 px-2`;
export const WRONG = '!border-zanix-red';
export const LINK = 'inline-flex min-h-11 items-center text-[15px] font-medium text-zanix-red hover:underline';
export const PLAIN = 'min-h-11 rounded-[10px] border border-zanix-orbit bg-white px-4 text-[15px] font-medium hover:border-zanix-red disabled:opacity-50';

/** Scan or type: a barcode adds its item at once, a name offers what was found. */
export function Finder({ doctype, values, onPick, code }: { doctype: 'sales_invoice' | 'sales_return' | 'quotation' | 'sales_order' | 'delivery_note'; values: Values; onPick: (hit: Hit) => void; code: string }) {
    const t = useT();
    const [typed, setTyped] = useState('');
    const [hits, setHits] = useState<Hit[] | null>(null);
    const [active, setActive] = useState(0);
    const [failed, setFailed] = useState<string | null>(null);
    const input = useRef<HTMLInputElement>(null);
    const now = useRef('');
    now.current = typed;

    const ask = async (q: string): Promise<Hit[]> => {
        const params = new URLSearchParams({ q });
        for (const name of ['company_id', 'customer_id', 'set_warehouse_id', 'price_list_id', 'currency_id', 'posting_date']) if (!blank(values[name])) params.set(`values[${name}]`, String(values[name]));
        const response = await fetch(`/next/d/${doctype}/items?${params}`, { headers: { Accept: 'application/json' } });
        if (!response.ok) throw new Error(String(response.status));
        return response.json();
    };
    useEffect(() => {
        const q = typed.trim();
        setFailed(null);
        if (q === '') return setHits(null);
        let live = true;
        const timer = window.setTimeout(() => {
            ask(q)
                .then((found) => live && (setHits(found), setActive(0)))
                .catch(() => live && setFailed(t('The items could not be loaded. Check the connection and try again.')));
        }, 180);
        return () => {
            live = false;
            window.clearTimeout(timer);
        };
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [typed]);

    const pick = (hit: Hit) => {
        onPick(hit);
        setTyped('');
        setHits(null);
        input.current?.focus();
    };
    const onKeyDown = (e: KeyboardEvent<HTMLInputElement>) => {
        if ((e.key === 'ArrowDown' || e.key === 'ArrowUp') && hits?.length) {
            e.preventDefault();
            setActive((i) => (i + (e.key === 'ArrowDown' ? 1 : -1) + hits.length) % hits.length);
        } else if (e.key === 'Escape') {
            setTyped('');
        } else if (e.key === 'Enter') {
            e.preventDefault();
            const q = typed.trim();
            if (q === '') return;
            // A scanner types and presses Enter faster than the list comes: this asks for exactly what was scanned,
            // and the box is free for the next scan meanwhile.
            const shown = hits?.[active];
            if (shown && !/^\d{5,}$/.test(q)) return pick(shown);
            setTyped('');
            setHits(null);
            ask(q)
                .then((found) => {
                    const hit = found.find((h) => h.scanned) ?? (found.length === 1 ? found[0] : undefined);
                    if (hit) onPick(hit);
                    else if (now.current === '') found.length > 0 ? setTyped(q) : setFailed(t('No item has the name or barcode ":text".', { text: q }));
                })
                .catch(() => setFailed(t('The items could not be loaded. Check the connection and try again.')));
        }
    };

    return (
        <div>
            <div className="relative">
                <MagnifyingGlassIcon className="pointer-events-none absolute start-3.5 top-1/2 size-5 -translate-y-1/2 text-zanix-graphite" aria-hidden="true" />
                <input
                    ref={input}
                    id="f-items"
                    type="text"
                    role="combobox"
                    autoComplete="off"
                    aria-label={t('Add an item')}
                    aria-expanded={!!hits?.length}
                    aria-controls="items-found"
                    aria-activedescendant={hits?.length ? `found-${active}` : undefined}
                    placeholder={t('Scan a barcode or type an item name')}
                    className={`${TALL} ps-11`}
                    value={typed}
                    onChange={(e) => setTyped(e.target.value)}
                    onKeyDown={onKeyDown}
                />
            </div>
            {typed.trim() !== '' && hits && (
                <div id="items-found" role="listbox" aria-label={t('Items')} className="mt-1.5 rounded-xl border border-zanix-line bg-white p-1.5">
                    {hits.length === 0 && <p className="px-3 py-2.5 text-[15px] text-zanix-graphite">{t('No item has the name or barcode ":text".', { text: typed.trim() })}</p>}
                    {hits.map((h, i) => (
                        <button
                            key={h.id}
                            id={`found-${i}`}
                            type="button"
                            role="option"
                            aria-selected={i === active}
                            onMouseEnter={() => setActive(i)}
                            onClick={() => pick(h)}
                            className={`flex min-h-12 w-full items-center justify-between gap-3 rounded-lg px-3 py-1.5 text-start text-[15px] ${i === active ? 'bg-[#f6f5f4]' : ''}`}
                        >
                            <span>
                                <span className="block font-medium">{h.name}</span>
                                {h.inStock !== null && <span className="block text-[13px] text-zanix-graphite">{t(':count :unit in stock', { count: amount(h.inStock), unit: h.unit })}</span>}
                            </span>
                            <span className="whitespace-nowrap">{h.price === null ? <span className="text-[13px] text-zanix-graphite">{t('No price')}</span> : <Money code={code} value={h.price} />}</span>
                        </button>
                    ))}
                </div>
            )}
            {failed && (
                <p role="alert" className="mt-1.5 text-sm text-zanix-late">
                    {failed}
                </p>
            )}
        </div>
    );
}

/** A number, grouped while it is only read and plain while it is typed. */
export function NumberBox({ id, value, onChange, look, label, invalid, disabled, placeholder, title }: { id: string; value: string; onChange: (value: string) => void; look: string; label?: string; invalid?: boolean; disabled?: boolean; placeholder?: string; title?: string }) {
    const [typing, setTyping] = useState<string | null>(null);
    const plain = /^-?\d+\.\d+$/.test(value) ? value.replace(/\.?0+$/, '') : value;
    return (
        <input
            id={id}
            type="text"
            inputMode="decimal"
            dir="ltr"
            autoComplete="off"
            aria-label={label}
            aria-invalid={invalid || undefined}
            disabled={disabled}
            placeholder={placeholder}
            title={title}
            className={`${look} text-right tabular-nums rtl:text-left ${invalid ? WRONG : ''}`}
            value={typing ?? (/^-?\d+(\.\d+)?$/.test(plain) ? amount(plain) : plain)}
            onFocus={(e) => {
                // Without its commas the box would lose what Tab selected, and typing would add to the old number.
                flushSync(() => setTyping(plain));
                e.target.select();
            }}
            onBlur={() => setTyping(null)}
            onChange={(e) => {
                setTyping(e.target.value);
                onChange(typedNumber(e.target.value));
            }}
        />
    );
}

export function UnitSelect({ label, units, value, onChange }: { label: string; units: Unit[]; value: DocValue; onChange: (id: number) => void }) {
    return (
        <select aria-label={label} className={`${CELL} !px-1`} value={blank(value) ? String(units[0].id) : String(value)} onChange={(e) => onChange(Number(e.target.value))}>
            {units.map((u) => (
                <option key={u.id} value={u.id}>
                    {figure(u.factor) === 1 ? u.name : `${u.name} (${amount(u.factor)})`}
                </option>
            ))}
        </select>
    );
}

export function Labelled({ label, htmlFor, error, note, className = '', children }: { label: string; htmlFor: string; error?: string; note?: ReactNode; className?: string; children: ReactNode }) {
    return (
        <div className={`flex flex-col gap-1.5 ${className}`}>
            <label htmlFor={htmlFor} className={LABEL}>
                {label}
            </label>
            {children}
            {note && <span className="text-[13px] text-zanix-graphite">{note}</span>}
            {error && <Wrong>{error}</Wrong>}
        </div>
    );
}

export function Choices({ label, children }: { label: string; children: ReactNode }) {
    return (
        <div role="group" aria-label={label} className="flex flex-col gap-2">
            <div className={LABEL}>{label}</div>
            <div className="flex flex-wrap gap-3">{children}</div>
        </div>
    );
}

/** One answer of a few, as a large card. */
export function Card({ on, onClick, title, detail }: { on: boolean; onClick: () => void; title: string; detail?: string | null }) {
    return (
        <button type="button" aria-pressed={on} onClick={onClick} className={`flex min-h-[52px] min-w-0 max-w-[420px] flex-[1_1_140px] items-start gap-2.5 rounded-xl border-[1.5px] px-3.5 py-3 text-start text-[15px] ${on ? 'border-zanix-red bg-[#fff6f7]' : 'border-[#cfc8c7] bg-white hover:border-zanix-graphite'}`}>
            <span aria-hidden="true" className={`mt-0.5 size-[18px] flex-none rounded-full bg-white ${on ? 'border-[5px] border-zanix-red' : 'border-[1.5px] border-[#8f8584]'}`} />
            <span className="min-w-0">
                <span className="block font-semibold">{title}</span>
                {detail && <span className="block text-[13px] text-zanix-graphite">{detail}</span>}
            </span>
        </button>
    );
}

/** A part that stays closed until it is needed. */
export function Fold({ title, detail, open, onToggle, children }: { title: string; detail?: string; open: boolean; onToggle: () => void; children: ReactNode }) {
    return (
        <section className="rounded-xl border border-zanix-line bg-[#faf9f8]">
            <button type="button" aria-expanded={open} onClick={onToggle} className="flex min-h-14 w-full items-center gap-3 rounded-xl px-4 py-2 text-start">
                <span className="min-w-0 flex-1">
                    <span className="block text-[15px] font-medium">{title}</span>
                    {detail && <span className="block text-[13px] text-zanix-graphite">{detail}</span>}
                </span>
                <ChevronDownIcon className={`size-5 flex-none transition-transform ${open ? 'rotate-180' : ''}`} aria-hidden="true" />
            </button>
            {open && <div className="flex flex-col gap-3 px-4 pb-4 pt-1">{children}</div>}
        </section>
    );
}

export function Head({ children, end, width = '' }: { children: ReactNode; end?: boolean; width?: string }) {
    return (
        <th scope="col" className={`${width} pb-2 pe-2 align-bottom text-[13px] font-medium text-zanix-graphite ${end ? 'text-end' : 'text-start'}`}>
            {children}
        </th>
    );
}

/** A cell that is only read, level with the boxes beside it. */
export function Said({ children, start, strong, muted }: { children: ReactNode; start?: boolean; strong?: boolean; muted?: boolean }) {
    return <span className={`flex min-h-11 items-center tabular-nums ${start ? 'justify-start' : 'justify-end'} ${strong ? 'font-semibold' : ''} ${muted ? 'text-zanix-graphite' : ''}`}>{typeof children === 'string' && !start ? <bdi dir="ltr">{children}</bdi> : children}</span>;
}

export function Line({ label, value }: { label: string; value: ReactNode }) {
    return (
        <div className="flex items-baseline justify-between gap-4 text-[15px]">
            <span className="text-zanix-graphite">{label}</span>
            <bdi dir="ltr" className="font-semibold tabular-nums">
                {value}
            </bdi>
        </div>
    );
}

export function Fact({ label, children }: { label: string; children: ReactNode }) {
    return (
        <div>
            <div className={LABEL}>{label}</div>
            <div className="mt-1 text-[15px]">{children}</div>
        </div>
    );
}

export function Figure({ label, large, children }: { label: string; large?: boolean; children: ReactNode }) {
    return (
        <div className="flex-none">
            <div className="text-[13px] text-[#f0d3d8]">{label}</div>
            <bdi dir="ltr" className={`block font-semibold tabular-nums ${large ? 'text-xl sm:text-[26px] sm:leading-8' : 'text-lg'}`}>
                {children}
            </bdi>
        </div>
    );
}

export function BarButton({ main, onClick, disabled, children }: { main?: boolean; onClick: () => void; disabled?: boolean; children: ReactNode }) {
    return (
        <button type="button" onClick={onClick} disabled={disabled} className={`min-h-12 rounded-[10px] border text-base disabled:opacity-60 ${main ? 'border-white bg-white px-5 font-semibold text-zanix-wine hover:bg-zanix-paper' : 'border-[#a65465] px-4 font-medium text-[#f0d3d8] hover:bg-white/10'}`}>
            {children}
        </button>
    );
}

export function IconButton({ label, onClick, expanded, children }: { label: string; onClick: () => void; expanded?: boolean; children: ReactNode }) {
    return (
        <button type="button" aria-label={label} title={label} aria-expanded={expanded} onClick={onClick} className={`inline-grid h-11 w-10 place-items-center rounded-[10px] hover:bg-zanix-paper hover:text-zanix-red ${expanded ? 'text-zanix-red' : 'text-zanix-graphite'}`}>
            {children}
        </button>
    );
}

export function Money({ code, value, strong }: { code: string; value: string; strong?: boolean }) {
    return (
        <bdi dir="ltr" className={`tabular-nums ${strong ? 'font-semibold' : ''}`}>
            {code} {amount(value)}
        </bdi>
    );
}

export function Minus({ value }: { value?: string }) {
    return <>{figure(value) > 0 ? `−${amount(value!)}` : '0'}</>;
}

export function Wrong({ children }: { children: ReactNode }) {
    return <p className="mt-1 text-xs font-normal text-zanix-red">{children}</p>;
}

/** The entries in the books: posted, or as submitting would post them. */
export function EntriesTable({ entries, code }: { entries: Entries; code: string }) {
    const t = useT();
    if (entries.rows.length === 0) return null;
    return (
        <div className="relative overflow-x-auto">
            <table className="w-full min-w-[480px] text-[15px]">
                <caption className="sr-only">{t('Accounting entries')}</caption>
                <thead>
                    <tr className="border-b border-zanix-bar">
                        <Head>{t('Account')}</Head>
                        <Head end>{t('Debit, :currency', { currency: code })}</Head>
                        <Head end>{t('Credit, :currency', { currency: code })}</Head>
                    </tr>
                </thead>
                <tbody>
                    {entries.rows.map((e, i) => (
                        <tr key={i} className="border-b border-[#eeeae9]">
                            <th scope="row" className="py-2.5 pe-2 text-start font-medium">
                                {e.account}
                            </th>
                            {[e.debit, e.credit].map((v, n) => (
                                <td key={n} className="py-2.5 pe-2 text-end tabular-nums">
                                    {v && <bdi dir="ltr">{amount(v)}</bdi>}
                                </td>
                            ))}
                        </tr>
                    ))}
                </tbody>
            </table>
            {!entries.posted && <p className="mt-2 text-[13px] text-zanix-graphite">{t('Posted when you submit. The cost of the goods may change until then.')}</p>}
        </div>
    );
}

/** Why a manager must approve, and where they type their PIN. */
export function ManagerApproval({ title, reasons, error, busy, onApprove }: { title: string; reasons: string[]; error?: string; busy: boolean; onApprove: (pin: string) => void }) {
    const t = useT();
    const [pin, setPin] = useState('');
    return (
        <section aria-label={t('Manager approval')} className="flex flex-wrap items-center gap-x-5 gap-y-3 rounded-xl bg-[#fff4e2] px-5 py-4">
            <div className="flex-[1_1_280px]">
                <div className="font-semibold">{title}</div>
                {reasons.map((why) => (
                    <div key={why} className="text-sm text-zanix-late">
                        {why}
                    </div>
                ))}
                {error && <Wrong>{error}</Wrong>}
            </div>
            <label className="flex items-center gap-2.5">
                {t('Manager PIN')}
                <input type="password" autoComplete="one-time-code" inputMode="numeric" value={pin} onChange={(e) => setPin(e.target.value)} className={`${CELL} !w-[110px] px-3`} />
            </label>
            <button type="button" className={`${PLAIN} font-semibold`} disabled={busy} onClick={() => onApprove(pin)}>
                {t('Approve')}
            </button>
        </section>
    );
}
