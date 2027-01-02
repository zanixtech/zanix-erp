import { Link } from '@inertiajs/react';
import { PencilSquareIcon, TrashIcon } from '@heroicons/react/24/outline';
import { Fragment, useEffect, useRef, useState, type ReactNode } from 'react';
import { type FormDesignProps, type Currency, type ItemFacts, type Hit, yes, newKey, LABEL, CARD, BOX, TALL, CELL, LINK, Finder, NumberBox, UnitSelect, Labelled, Head, Said, Line, IconButton, Money, Minus, Wrong } from './DesignParts';
import DocInput, { type DocValue } from './DocInput';
import type { Row, Values } from '../pages/Documents/Form';
import { useT } from '../lib/i18n';
import { amount, blank, figure, rounded } from '../lib/numbers';
import type { DocFieldDef } from '../lib/types';

/** What the designs that sell goods (the sales invoice, the quotation, the sales order) share: the currency, the items, the discounts and the totals. */

type RowInfo = { item?: ItemFacts; stock?: string | null; warehouse?: string | null; short?: boolean; out?: { all: string; free: string } | null; expiry?: string | null };

/** What App\Selling\SalesInvoiceScreen::props gives every one of them. */
export type SellingScreen = {
    info: unknown;
    newUrl: string | null;
    formUrl: string;
    currencies: Currency[];
    uses: Record<'companies' | 'warehouses' | 'loyalty' | 'referral' | 'territories' | 'salesPersons' | 'taxes', boolean>;
};

/** What App\Selling\SalesInvoiceScreen::shared works out from the values. */
export type SellingInfo = {
    currency?: number;
    baseCurrency?: number;
    rate?: string;
    priceList?: string | null;
    warehouse?: string | null;
    costCenter?: string | null;
    customer?: { id: number; name: string; owes: string; late: string; lateDays: number } | null;
    rows?: RowInfo[];
    free?: { name: string; qty: string; unit: string | null }[];
    totals?: Record<'before' | 'lines' | 'whole' | 'referral' | 'discounts' | 'quantity' | 'base', string>;
    referralError?: string | null;
    approval?: { reasons: string[]; key: string } | null;
};

type Props = FormDesignProps<SellingScreen, SellingInfo>;

/** Row fields the table itself shows; the rest open under the line. */
const IN_ROW = new Set('item_id item_name qty free_qty free_uom_id uom_id rate discount_percentage discount_amount amount batch_id'.split(' '));

/** A free line the server makes again on every save: from a promotion, or from a line's free quantity. One copied from an order is kept. */
const isMadeAgain = (row: Row) => yes(row.is_free_item) && (yes(row.is_given_free) || (blank(row.quotation_detail_id) && blank(row.so_detail_id) && blank(row.dn_detail_id)));

/** A draft as these designs edit it: without the free lines made again. */
export const withoutFreeLines = (values: Values): Values => ({ ...values, items: ((values.items ?? []) as Row[]).filter((row) => !isMadeAgain(row)) });

/**
 * The values, the currency and what stops saving.
 *
 * @param onCurrency another currency was picked, before its rate is known
 * @param onRate typed amounts go into the new currency: the items and the discount are done here, a design's own amounts there
 */
export function useSelling(props: Props, { onCurrency, onRate }: { onCurrency?: (to: number) => void; onRate?: (into: (v: DocValue) => DocValue) => void } = {}) {
    const { screen, info, document, fields, values, editable, changed, errors } = props;
    // Why it can't be saved yet, and what the server said, stay in the bar until something is changed.
    const [stopped, setStopped] = useState<string | null>(null);
    const [fresh, setFresh] = useState(false);
    const said = JSON.stringify(errors);
    useEffect(() => setFresh(said !== '{}'), [said]);
    const edited = () => (setStopped(null), setFresh(false));
    const set: Props['set'] = (name, v) => (edited(), props.set(name, v));
    const change: Props['change'] = (name, v) => (edited(), props.change(name, v));
    const has = Object.fromEntries(fields.map((f) => [f.name, f])) as Record<string, DocFieldDef | undefined>;
    const value = (name: string) => values[name] as DocValue;
    const text = (name: string) => (blank(value(name)) ? '' : String(value(name)));
    const error = (path: string) => errors[`values.${path}`];
    const rows = (values.items ?? []) as Row[];
    const patch = (next: Record<string, DocValue | Row[]>) => {
        for (const [name, v] of Object.entries(next)) set(name, v);
    };

    // ---- Currency. Typed amounts are changed into the new currency as soon as its rate is known.
    const currency = figure(value('currency_id')) || info.currency || screen.currencies[0]?.id;
    const currencyOf = (id?: number) => screen.currencies.find((c) => c.id === id);
    const cur = currencyOf(currency) ?? { id: 0, code: '', digits: 0 };
    const base = currencyOf(info.baseCurrency) ?? cur;
    const foreign = !!info.baseCurrency && currency !== info.baseCurrency;
    const [changing, setChanging] = useState<{ to: number; from: number } | null>(null);
    const pickCurrency = (to: number) => {
        if (to === currency) return;
        // Changed twice before the first rate came: the amounts are still in the first currency.
        setChanging({ to, from: changing?.from ?? (figure(info.rate) || 1) });
        patch({ currency_id: to, conversion_rate: null });
        onCurrency?.(to);
    };
    const [left, setLeft] = useState(0);
    useEffect(() => {
        if (!changing || info.currency !== changing.to || figure(info.rate) <= 0) return;
        // A rate still being typed ("1" of "1500") isn't the rate yet.
        const typing = window.document.activeElement;
        if (typing?.id === 'f-conversion_rate') {
            const done = () => setLeft((n) => n + 1);
            typing.addEventListener('blur', done, { once: true });
            return () => typing.removeEventListener('blur', done);
        }
        const factor = changing.from / figure(info.rate);
        const into = (v: DocValue) => (blank(v) ? v : rounded(figure(v) * factor, cur.digits));
        setChanging(null);
        if (Math.abs(factor - 1) < 1e-12) return;
        // Prices the form filled in follow the price list by themselves.
        if (rows.some((r) => !blank(r.discount_amount) || (!blank(r.rate) && !props.filled(r, 'rate'))))
            set('items', rows.map((r) => ({ ...r, rate: props.filled(r, 'rate') ? r.rate : into(r.rate), discount_amount: into(r.discount_amount) })));
        if (blank(value('additional_discount_percentage')) && !blank(value('discount_amount'))) set('discount_amount', into(value('discount_amount')));
        onRate?.(into);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [changing, info, left]);

    const money = (v: unknown) => amount(String(blank(v) ? '0' : v));
    const approved = !!props.approvedBy && !blank(value('approved_by_id')) && (blank(value('approved_for')) || !info.approval || value('approved_for') === info.approval.key);

    /** One field of the document: its label above a large box, or its value as text when it can't be changed. */
    const field = (name: string, own: { label?: string; placeholder?: string; className?: string; note?: ReactNode } = {}) => {
        const f = has[name];
        if (!f) return null;
        return (
            <Labelled key={name} label={own.label ?? f.label} htmlFor={`f-${name}`} error={error(name)} className={own.className} note={own.note}>
                {editable && !f.readOnly ? (
                    <DocInput id={`f-${name}`} field={f} value={value(name)} onChange={(v) => change(name, v)} disabled={false} invalid={!!error(name)} search={f.type === 'link' ? props.search(f) : undefined}
                        linkLabel={props.linkLabel(name, value(name))} placeholder={own.placeholder} look={f.type === 'text' ? `${BOX} px-3.5 py-2.5` : TALL} />
                ) : (
                    <span id={`f-${name}`} className="flex min-h-11 items-center whitespace-pre-line text-[15px]">
                        {blank(value(name)) ? '—' : (props.linkLabel(name, value(name)) ?? text(name))}
                    </span>
                )}
            </Labelled>
        );
    };

    return {
        set, change, patch, has, value, text, error, rows, field,
        currency, cur, base, foreign, changing, pickCurrency,
        money, total: text('grand_total') || '0', totals: info.totals,
        approved, askPin: editable && !!info.approval && !approved,
        stopped, setStopped, isSaved: !!document && !changed,
        /** What went wrong, for the bar: why it can't be saved yet, else what the server just said. */
        problem: stopped ?? (fresh ? (Object.values(errors)[0] ?? null) : null),
    };
}
export type Selling = ReturnType<typeof useSelling>;

/** Where the document sits, its name and how far it is, its buttons, and what the server refused. */
export function DesignHead({ props, title, pill }: { props: Props; title: string; pill: string[] }) {
    const t = useT();
    const { document } = props;
    // A mistake in a step's own question (data.*) is said beside it.
    const wrong = [...new Set(Object.entries(props.errors).filter(([key]) => !key.startsWith('data.')).map(([, message]) => message))];

    return (
        <>
            <div>
                <nav className="text-[13px] text-zanix-graphite" aria-label={t('Where you are')}>
                    {props.module} <span aria-hidden="true">/</span>{' '}
                    <Link href={props.listUrl} className="hover:text-zanix-red">
                        {props.docLabel}
                    </Link>
                </nav>
                <div className="mt-2 flex flex-wrap items-center gap-x-3.5 gap-y-2">
                    <h1 className="text-[28px] font-semibold leading-tight tracking-tight">{title}</h1>
                    <span className={`rounded-full px-3 py-1 text-sm font-medium ${pill[1]}`}>{pill[0]}</span>
                    {document?.amendedFrom && <span className="text-sm text-zanix-graphite">{t('Amended from :name', { name: document.amendedFrom })}</span>}
                    <button type="button" onClick={props.openMyForm} className={`${LINK} ms-auto`}>
                        {t('Change this form')}
                    </button>
                </div>
                {document && <div className="mt-2 flex flex-wrap items-center gap-2 empty:hidden">{props.toolbar}</div>}
            </div>

            {wrong.length > 0 && (
                <div role="alert" className="rounded-xl border border-zanix-red/40 bg-zanix-blush/40 p-3 text-sm text-zanix-deep-red">
                    {wrong.map((message) => (
                        <p key={message}>{message}</p>
                    ))}
                </div>
            )}
        </>
    );
}

/** The pill of a document not saved as it stands; null when its own status says it. */
export function useUnsaved({ document, editable, changed }: Pick<Props, 'document' | 'editable' | 'changed'>): string[] | null {
    const t = useT();
    const amber = 'bg-[#fff0d9] text-zanix-late';
    return !document ? [t('Not saved'), amber] : editable && changed ? [t('Changes not saved'), amber] : null;
}

/** The currency and, for another than the company's, its rate. */
export function CurrencyFields({ props, s }: { props: Props; s: Selling }) {
    const t = useT();
    const { screen, info, editable } = props;
    const { has, text, error, set, cur, base, currency, foreign, changing, pickCurrency } = s;

    return (
        <>
            {has.currency_id && (
                <div className="flex flex-[0_1_170px] flex-col gap-1.5">
                    <span id="currency-label" className={LABEL}>
                        {t('Currency')}
                    </span>
                    {!editable ? (
                        <span className="flex min-h-11 items-center text-[15px]">{cur.code}</span>
                    ) : screen.currencies.length > 3 ? (
                        <select aria-labelledby="currency-label" className={TALL} value={currency} onChange={(e) => pickCurrency(Number(e.target.value))}>
                            {screen.currencies.map((c) => (
                                <option key={c.id} value={c.id}>
                                    {c.code}
                                </option>
                            ))}
                        </select>
                    ) : (
                        <div role="group" aria-labelledby="currency-label" className="flex gap-1 rounded-[11px] bg-[#ebe7e6] p-[3px]">
                            {screen.currencies.map((c) => (
                                <button key={c.id} type="button" aria-pressed={c.id === currency} onClick={() => pickCurrency(c.id)} className={`min-h-10 flex-1 rounded-lg px-3 text-[15px] font-medium ${c.id === currency ? 'bg-white shadow-sm' : 'hover:bg-white/50'}`}>
                                    {c.code}
                                </button>
                            ))}
                        </div>
                    )}
                    {error('currency_id') && <Wrong>{error('currency_id')}</Wrong>}
                </div>
            )}
            {foreign && has.conversion_rate && (
                <Labelled label={t('1 :currency in :base', { currency: cur.code, base: base.code })} htmlFor="f-conversion_rate" error={error('conversion_rate')} className="flex-[0_1_140px]">
                    <NumberBox id="f-conversion_rate" value={text('conversion_rate') || (changing ? '' : (info.rate ?? ''))} onChange={(v) => set('conversion_rate', v || null)} disabled={!editable} look={TALL} invalid={!!error('conversion_rate')} />
                </Labelled>
            )}
        </>
    );
}

/** What the customer owes already. */
export function Owes({ props, s }: { props: Props; s: Selling }) {
    const t = useT();
    const { info } = props;
    const { value, base, money } = s;

    return (
        <>
            {info.customer && !blank(value('customer_id')) && info.customer.id === figure(value('customer_id')) && (
                <div className="flex flex-wrap items-center gap-x-5 gap-y-1 rounded-[10px] bg-[#f6f5f4] px-4 py-2.5 text-[15px]">
                    {figure(info.customer.owes) === 0 ? (
                        <span>{t('Owes you nothing now.')}</span>
                    ) : (
                        <span>
                            {figure(info.customer.owes) > 0 ? t('Already owes you') : t('You owe them')} <Money strong code={base.code} value={info.customer.owes.replace('-', '')} />
                        </span>
                    )}
                    {figure(info.customer.late) > 0 && <span className="text-zanix-late">{t(info.customer.lateDays === 1 ? ':amount is 1 day late' : ':amount is :days days late', { amount: money(info.customer.late), days: info.customer.lateDays })}</span>}
                </div>
            )}
        </>
    );
}

/** The items, the free goods, the discounts and the total. The words for the discount on all of it are the document's own. */
export function ItemsCard({ props, s, doctype, words }: { props: Props; s: Selling; doctype: 'sales_invoice' | 'quotation' | 'sales_order'; words: { whole: string; percent: string; amount: string; part: (amount: string) => string } }) {
    const t = useT();
    const { screen, info, editable } = props;
    const { set, patch, has, value, text, error, rows, cur, base, foreign, changing, money, total, totals } = s;
    const wholeOff = figure(totals?.whole);
    const beforeWhole = figure(totals?.before) - figure(totals?.lines);
    const wholeField = has.additional_discount_percentage ?? has.discount_amount;
    const [discountOpen, setDiscountOpen] = useState(false);
    const [givesWhole, percentTyped, amountTyped] = [wholeOff > 0, text('additional_discount_percentage'), blank(value('additional_discount_percentage')) ? text('discount_amount') : ''];
    const freeGiven = (info.rows ?? []).filter((r) => r.out);

    return (
        <section className={`${CARD} flex flex-col gap-3.5`}>
            <h2 className="text-lg font-semibold">{t('Items')}</h2>
            {has.items && <Items {...props} doctype={doctype} field={has.items} rows={rows} cur={cur} error={error} onRows={(next) => set('items', next)} />}
            <div className="flex flex-wrap items-start justify-between gap-x-8 gap-y-4">
                <div className="pt-0.5 text-[15px] text-zanix-graphite">
                    {t(rows.length === 1 ? '1 item, total quantity :quantity' : ':count items, total quantity :quantity', { count: rows.length, quantity: money(totals?.quantity) })}
                    {freeGiven.map((r, i) => (
                        <div key={i} className="mt-1 font-medium text-[#1f5c38]">
                            {t(':count :unit of :item free, not charged', { count: money(r.out!.free), unit: r.item?.unit ?? '', item: r.item?.name ?? '' })}
                        </div>
                    ))}
                    {(info.free ?? []).map((f, i) => (
                        <div key={`rule-${i}`} className="mt-1 font-medium text-[#1f5c38]">
                            {t(':count :unit of :item free, from a promotion', { count: money(f.qty), unit: f.unit ?? '', item: f.name })}
                        </div>
                    ))}
                </div>
                <div className="flex w-full flex-col gap-2.5 sm:w-[380px]">
                    <Line label={t('Before discounts')} value={money(totals?.before)} />
                    {wholeField && editable && !discountOpen && !givesWhole && (
                        <button type="button" className={`${LINK} self-end`} onClick={() => setDiscountOpen(true)}>
                            + {words.whole}
                        </button>
                    )}
                    {wholeField && editable && (discountOpen || givesWhole) && (
                        <div className="flex flex-col gap-1.5">
                            <div className="flex items-center justify-between text-[15px] text-zanix-graphite">
                                {words.whole}
                                {/* 0, not empty: empty brings the territory's usual discount back. */}
                                <button type="button" className={LINK} onClick={() => (setDiscountOpen(false), patch({ additional_discount_percentage: null, discount_amount: '0' }))}>
                                    {t('Remove')}
                                </button>
                            </div>
                            <div className="flex gap-2 text-zanix-graphite">
                                <label className="flex flex-1 items-center gap-2">
                                    <NumberBox id="f-additional_discount_percentage" label={words.percent} look={CELL} placeholder="0" invalid={!!error('additional_discount_percentage')}
                                        value={percentTyped || (wholeOff && beforeWhole ? rounded((wholeOff / beforeWhole) * 100, 2) : '')} onChange={(v) => patch({ additional_discount_percentage: v || null, discount_amount: v ? null : '0' })} />%
                                </label>
                                <label className="flex flex-[1.6] items-center gap-2">
                                    <NumberBox id="f-discount_amount" label={words.amount} look={CELL} placeholder="0" invalid={!!error('discount_amount')}
                                        value={percentTyped ? (wholeOff ? rounded(wholeOff, 3) : '') : amountTyped || (wholeOff ? rounded(wholeOff, 3) : '')} onChange={(v) => patch({ additional_discount_percentage: null, discount_amount: v || '0' })} />
                                    {cur.code}
                                </label>
                            </div>
                            {(error('additional_discount_percentage') ?? error('discount_amount')) && <Wrong>{error('additional_discount_percentage') ?? error('discount_amount')}</Wrong>}
                        </div>
                    )}
                    {has.referral_code && (editable ? screen.uses.referral || !blank(value('referral_code')) : !blank(value('referral_code'))) && (
                        <div className="flex flex-wrap items-center justify-between gap-x-4 gap-y-1">
                            <label className="flex flex-[1_1_200px] items-center justify-between gap-3 text-[15px] text-zanix-graphite">
                                {t('Referral code')}
                                {editable ? (
                                    <input type="text" className={`${CELL} !w-[140px]`} placeholder={t('Optional')} value={text('referral_code')} onChange={(e) => set('referral_code', e.target.value)} aria-invalid={!!error('referral_code') || undefined} />
                                ) : (
                                    <span className="text-zanix-ink">{text('referral_code')}</span>
                                )}
                            </label>
                            {!blank(value('referral_code')) && (
                                <span className={`min-w-20 text-end text-[15px] ${info.referralError ? 'basis-full text-[13px] text-zanix-late' : 'text-[#1f5c38]'}`}>{info.referralError ?? <Minus value={totals?.referral} />}</span>
                            )}
                        </div>
                    )}
                    <Line label={t('Total discounts')} value={<Minus value={totals?.discounts} />} />
                    {[figure(totals?.lines), wholeOff, figure(totals?.referral)].filter((n) => n > 0).length > 1 && (
                        <div className="-mt-2 text-[13px] text-zanix-graphite">
                            {[
                                figure(totals?.lines) > 0 && t('Items :amount', { amount: money(totals?.lines) }),
                                wholeOff > 0 && words.part(money(totals?.whole)),
                                figure(totals?.referral) > 0 && t('referral :amount', { amount: money(totals?.referral) }),
                            ].filter(Boolean).join(', ')}
                        </div>
                    )}
                    {figure(value('total_taxes')) !== 0 && <Line label={t('Taxes')} value={money(value('total_taxes'))} />}
                    <div className="border-t border-[#a39897] pt-2.5">
                        <div className="flex items-baseline justify-between gap-4">
                            <span>{t('Total, :currency', { currency: cur.code })}</span>
                            <bdi dir="ltr" id="f-grand_total" className="text-xl font-semibold tabular-nums">
                                {money(total)}
                            </bdi>
                        </div>
                    </div>
                    {foreign && !changing && (
                        <div className="text-end text-[13px] text-zanix-graphite">
                            = <Money code={base.code} value={rounded(figure(totals?.base), base.digits)} />
                        </div>
                    )}
                    {!editable && props.inWords && <p className="text-sm italic text-zanix-graphite">{props.inWords}</p>}
                </div>
            </div>
        </section>
    );
}

/** The search box and the lines under it. */
function Items({ doctype, field, rows, cur, error, onRows, info, values, editable, errors, hint, search, rowLabels }: Props & { doctype: 'sales_invoice' | 'quotation' | 'sales_order'; field: DocFieldDef; rows: Row[]; cur: Currency; error: (path: string) => string | undefined; onRows: (rows: Row[]) => void }) {
    const t = useT();
    const of = Object.fromEntries((field.rowFields ?? field.columns ?? []).map((f) => [f.name, f])) as Record<string, DocFieldDef | undefined>;
    if (!editable && !rows.some((r) => figure(r.free_qty) > 0)) delete of.free_qty; // read only: no column of nothing
    const [openedRow, setOpenedRow] = useState<string | null>(null);
    // The latest lines, so two quick scans both count.
    const latest = useRef(rows);
    latest.current = rows;
    const put = (next: Row[]) => {
        latest.current = next;
        onRows(next);
    };
    // What is known of each item, kept while the server works out the next answer.
    const known = useRef<Record<number, ItemFacts>>({});
    for (const r of info.rows ?? []) if (r.item) known.current[r.item.id] = r.item;

    const keyOf = (row: Row, i: number) => row._key ?? String(row.id ?? i);
    const changeRow = (i: number, name: string, v: DocValue) =>
        put(
            latest.current.map((row, r) => {
                if (r !== i) return row;
                // Typing one field empties those it takes the place of (a discount as a % or an amount).
                const emptied = Object.entries(field.clears?.[name] ?? {}).filter(([, needs]) => needs === null || !blank(row[needs]));
                return { ...row, ...Object.fromEntries(emptied.map(([k]) => [k, null])), [name]: v };
            }),
        );
    const add = (hit: Hit) => {
        known.current[hit.id] = hit;
        const at = latest.current.findIndex((r) => figure(r.item_id) === hit.id && figure(r.uom_id) === hit.uom && !yes(r.is_free_item));
        if (at >= 0) return put(latest.current.map((r, i) => (i === at ? { ...r, qty: rounded(figure(r.qty) + 1, 6) } : r)));
        const empty = Object.fromEntries((field.rowFields ?? []).map((f) => [f.name, f.type === 'check' ? false : null]));
        put([...latest.current, { ...empty, item_id: hit.id, uom_id: hit.uom, qty: '1', _key: newKey() }]);
    };

    // A mistake in a field that isn't a column opens its line.
    const marked = Object.keys(errors).map((k) => k.match(/^values\.items\.(\d+)\.(.+)$/)).find((m) => m && !IN_ROW.has(m[2]));
    const markedRow = marked ? Number(marked[1]) : -1;
    useEffect(() => {
        if (markedRow >= 0 && rows[markedRow]) setOpenedRow(keyOf(rows[markedRow], markedRow));
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [markedRow, errors]);

    const facts = rows.map((row, i) => {
        const told = info.rows?.[i];
        return { told: told?.item?.id === figure(row.item_id) ? told : undefined, item: known.current[figure(row.item_id)] };
    });
    const batches = !!of.batch_id && facts.some((f, i) => f.item?.batch || !blank(rows[i].batch_id));
    const discount = !!of.discount_percentage || !!of.discount_amount;
    const more = Object.values(of).filter((f): f is DocFieldDef => !!f && !IN_ROW.has(f.name));

    return (
        <>
            {editable && <Finder doctype={doctype} values={values} onPick={add} code={cur.code} />}
            {error('items') && <Wrong>{error('items')}</Wrong>}
            {rows.length === 0 ? (
                <p className="py-3 text-[15px] text-zanix-graphite">{t('No items yet. Scan or type one above.')}</p>
            ) : (
                <div className="relative overflow-x-auto pb-1">
                    <table aria-label={t('Items')} className="w-full table-fixed text-[15px]" style={{ minWidth: editable ? 920 : 640 + (of.free_qty ? 66 : 0) + (batches ? 100 : 0) }}>
                        <thead>
                            <tr className="border-b border-zanix-bar">
                                <Head>{t('Item')}</Head>
                                {batches && <Head width="w-[12%]">{t('Batch')}</Head>}
                                <Head end width="w-[78px]">{t('Quantity')}</Head>
                                {of.free_qty && <Head end width="w-[66px]">{t('Free')}</Head>}
                                <Head width="w-[11%]">{t('Unit')}</Head>
                                <Head end width="w-[12%]">{t('Price, :currency', { currency: cur.code })}</Head>
                                {of.discount_percentage && <Head end width="w-[84px]">{t('Discount, %')}</Head>}
                                {of.discount_amount && <Head end width="w-[10%]">{t('Discount, :currency', { currency: cur.code })}</Head>}
                                <Head end width="w-[12%]">{t('Total, :currency', { currency: cur.code })}</Head>
                                <th className={editable ? 'w-[84px]' : 'w-11'}>
                                    <span className="sr-only">{t('Change')}</span>
                                </th>
                            </tr>
                        </thead>
                        <tbody>
                            {rows.map((row, i) => {
                                const { told, item } = facts[i];
                                const key = keyOf(row, i);
                                const name = item?.name ?? rowLabels['items.item_id']?.[String(row.item_id ?? '')] ?? (blank(row.item_name) ? t('Loading') : String(row.item_name));
                                const gift = yes(row.is_free_item);
                                const list = figure(row.price_list_rate);
                                const off = figure(row.discount_percentage) > 0 || figure(row.discount_amount) > 0;
                                const whole = list * figure(row.qty); // a discount amount is off the row's total
                                const price = off && list > 0 ? String(row.price_list_rate) : blank(row.rate) ? '' : String(row.rate);
                                // The form isn't told a list price until the first answer is back.
                                const noList = blank(row.price_list_rate) && !!told;
                                const text = (k: string) => (blank(row[k]) ? '' : String(row[k]));
                                const at = (k: string) => `items.${i}.${k}`;
                                const units = item?.units ?? [];
                                const label = (k: string) => t(k, { item: name });
                                const may = (k: string) => editable && !gift && !!of[k] && !of[k]!.readOnly;
                                const number = (k: string, aria: string, shown: string, own: { placeholder?: string; disabled?: boolean; title?: string } = {}) =>
                                    may(k) ? (
                                        <NumberBox id={`f-${at(k)}`} label={label(aria)} look={CELL} value={shown} onChange={(v) => changeRow(i, k, v || null)} invalid={!!error(at(k))} {...own} />
                                    ) : (
                                        <Said>{shown === '' ? '' : amount(shown)}</Said>
                                    );
                                const says = Object.keys(errors).filter((k) => k.startsWith(`values.items.${i}.`)).map((k) => errors[k]);
                                return (
                                    <Fragment key={key}>
                                        <tr className="border-b border-[#eeeae9] align-top">
                                            <th scope="row" className="py-2.5 pe-2 text-start font-medium">
                                                <span className="block pt-0.5">{name}</span>
                                                {told?.stock != null && editable && (
                                                    <span className={`block text-[13px] font-normal ${told.short ? 'text-zanix-late' : 'text-zanix-graphite'}`}>
                                                        {told.short ? (told.warehouse ? t('Only :count in :warehouse', { count: amount(told.stock), warehouse: told.warehouse }) : t('Only :count :unit in stock now', { count: amount(told.stock), unit: item?.unit ?? '' })) : t(':count :unit in stock', { count: amount(told.stock), unit: item?.unit ?? '' })}
                                                    </span>
                                                )}
                                                {gift && <span className="block text-[13px] text-[#1f5c38]">{t('Free, not charged')}</span>}
                                                {told?.out && <span className="block text-[13px] text-[#1f5c38]">{t(':all leave stock, :free free', { all: amount(told.out.all), free: amount(told.out.free) })}</span>}
                                                {item?.serial && of.serial_nos && editable && (
                                                    <button type="button" className="min-h-8 text-start text-[13px] font-medium text-zanix-red hover:underline" onClick={() => setOpenedRow(key)}>
                                                        {blank(row.serial_nos) ? t('Add the serial numbers') : t('Serial numbers')}
                                                    </button>
                                                )}
                                                {[...new Set(says)].map((m) => (
                                                    <Wrong key={m}>{m}</Wrong>
                                                ))}
                                            </th>
                                            {batches && (
                                                <td className="py-2.5 pe-2">
                                                    {item?.batch || !blank(row.batch_id) ? (
                                                        <>
                                                            {may('batch_id') ? (
                                                                <DocInput id={`f-${at('batch_id')}`} field={{ ...of.batch_id!, label: label('Batch of :item') }} value={row.batch_id} onChange={(v) => changeRow(i, 'batch_id', v)} disabled={false} invalid={!!error(at('batch_id'))}
                                                                    search={search(of.batch_id!, 'items', row)} linkLabel={rowLabels['items.batch_id']?.[text('batch_id')]} compact look={CELL} placeholder=" " />
                                                            ) : (
                                                                <Said start>{rowLabels['items.batch_id']?.[text('batch_id')] ?? text('batch_id')}</Said>
                                                            )}
                                                            {told?.expiry && <span className="block pt-0.5 text-[13px] text-zanix-graphite">{t('Expires :date', { date: told.expiry })}</span>}
                                                        </>
                                                    ) : (
                                                        <Said start muted>
                                                            {t('None')}
                                                        </Said>
                                                    )}
                                                </td>
                                            )}
                                            <td className="py-2.5 pe-2">{number('qty', 'Quantity of :item', text('qty'))}</td>
                                            {of.free_qty && <td className="py-2.5 pe-2">{gift ? null : number('free_qty', 'Free quantity of :item', text('free_qty'), { placeholder: '0', disabled: !!item?.serial })}</td>}
                                            <td className="py-2.5 pe-2">
                                                {may('uom_id') && units.length > 1 ? (
                                                    <UnitSelect label={label('Unit of :item')} units={units} value={row.uom_id} onChange={(v) => changeRow(i, 'uom_id', v)} />
                                                ) : (
                                                    <Said start>{units.find((u) => u.id === figure(row.uom_id))?.name ?? rowLabels['items.uom_id']?.[text('uom_id')] ?? item?.unit}</Said>
                                                )}
                                                {of.free_uom_id && figure(row.free_qty) > 0 && units.length > 1 && (figure(row.uom_id) !== units[0].id || !blank(row.free_uom_id)) && (
                                                    <label className="block pt-1.5 text-[13px] text-zanix-graphite">
                                                        {t('Free ones in')}
                                                        {may('free_uom_id') ? <UnitSelect label={label('Unit of the free :item')} units={units} value={blank(row.free_uom_id) ? row.uom_id : row.free_uom_id} onChange={(v) => changeRow(i, 'free_uom_id', v)} /> : <Said start>{units.find((u) => u.id === figure(row.free_uom_id))?.name}</Said>}
                                                    </label>
                                                )}
                                            </td>
                                            <td className="py-2.5 pe-2">
                                                {number('rate', 'Price of :item', price)}
                                                {price === '' && hint(row, 'rate') && <span className="block pt-0.5 text-[13px] text-zanix-late">{hint(row, 'rate')}</span>}
                                            </td>
                                            {discount && of.discount_percentage && (
                                                <td className="py-2.5 pe-2">
                                                    {number('discount_percentage', 'Discount percent on :item', figure(row.discount_amount) > 0 && whole > 0 ? rounded((figure(row.discount_amount) / whole) * 100, 2) : text('discount_percentage'), {
                                                        placeholder: '0',
                                                        disabled: noList && blank(row.discount_percentage),
                                                        title: noList ? t('This item has no price in the price list. Type its price with the discount already taken off.') : undefined,
                                                    })}
                                                </td>
                                            )}
                                            {discount && of.discount_amount && (
                                                <td className="py-2.5 pe-2">
                                                    {number('discount_amount', 'Discount amount on :item', figure(row.discount_percentage) > 0 && list > 0 ? rounded((figure(row.discount_percentage) * whole) / 100, 3) : text('discount_amount'), {
                                                        placeholder: '0',
                                                        disabled: noList && blank(row.discount_amount),
                                                        title: noList ? t('This item has no price in the price list. Type its price with the discount already taken off.') : undefined,
                                                    })}
                                                </td>
                                            )}
                                            <td className="py-2.5 pe-2">
                                                <Said strong>{amount(text('amount') || '0')}</Said>
                                            </td>
                                            <td className="whitespace-nowrap py-2.5 text-end">
                                                <IconButton label={label('More about :item')} expanded={openedRow === key} onClick={() => setOpenedRow(openedRow === key ? null : key)}>
                                                    <PencilSquareIcon className="size-5" />
                                                </IconButton>
                                                {editable && (
                                                    <IconButton label={label('Remove :item')} onClick={() => put(latest.current.filter((_, n) => n !== i))}>
                                                        <TrashIcon className="size-5" />
                                                    </IconButton>
                                                )}
                                            </td>
                                        </tr>
                                        {openedRow === key && (
                                            <tr className="border-b border-[#eeeae9]">
                                                <td colSpan={[true, batches, true, of.free_qty, true, true, of.discount_percentage, of.discount_amount, true, true].filter(Boolean).length} className="p-0">
                                                    <div className="my-2 grid gap-3 rounded-xl bg-[#f6f5f4] p-4 sm:grid-cols-2 lg:grid-cols-3">
                                                        {more.filter((f) => (editable ? !f.readOnly && (f.name !== 'serial_nos' || item?.serial || !blank(row.serial_nos)) : !blank(row[f.name]))).map((f) => {
                                                            const linked = rowLabels[`items.${f.name}`]?.[text(f.name)];
                                                            return (
                                                                <Labelled key={f.name} label={f.label} htmlFor={`f-${at(f.name)}`} className={f.type === 'text' ? 'sm:col-span-full' : undefined} error={error(at(f.name))}>
                                                                    {editable && !f.readOnly ? (
                                                                        <DocInput id={`f-${at(f.name)}`} field={f} value={row[f.name]} onChange={(v) => changeRow(i, f.name, v)} disabled={false} invalid={!!error(at(f.name))}
                                                                            search={f.type === 'link' || f.listed ? search(f, 'items', row) : undefined} linkLabel={linked} look={f.type === 'text' ? `${BOX} px-3 py-2` : CELL} />
                                                                    ) : (
                                                                        <span id={`f-${at(f.name)}`} className="text-[15px]">
                                                                            {f.type === 'check' ? (yes(row[f.name]) ? t('Yes') : t('No')) : blank(row[f.name]) ? '—' : (linked ?? (['int', 'float', 'currency'].includes(f.type) ? <bdi dir="ltr">{amount(text(f.name))}</bdi> : text(f.name)))}
                                                                        </span>
                                                                    )}
                                                                </Labelled>
                                                            );
                                                        })}
                                                    </div>
                                                </td>
                                            </tr>
                                        )}
                                    </Fragment>
                                );
                            })}
                        </tbody>
                    </table>
                </div>
            )}
        </>
    );
}
