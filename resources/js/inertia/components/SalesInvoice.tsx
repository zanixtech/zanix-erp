import { Link } from '@inertiajs/react';
import { CheckIcon, ChevronDownIcon, MagnifyingGlassIcon, PencilSquareIcon, TrashIcon } from '@heroicons/react/24/outline';
import { Fragment, useEffect, useRef, useState, type KeyboardEvent, type ReactNode } from 'react';
import { flushSync } from 'react-dom';
import DocInput, { type DocValue } from './DocInput';
import type { Row, Values } from '../pages/Documents/Form';
import type { ChoiceSearch } from '../lib/choices';
import { useT } from '../lib/i18n';
import { amount, blank, equalParts, figure, monthsLater, rounded, typedNumber } from '../lib/numbers';
import type { DocFieldDef } from '../lib/types';

/**
 * The sales invoice's own form design (Aga, 2027-01-02). The fields, their words, who may change them and the
 * rules are the doc type's, as on every form: this only lays them out. What it shows beside the values (stock,
 * what the customer owes, the entries) comes worked out from App\Selling\SalesInvoiceScreen.
 */

type Currency = { id: number; code: string; digits: number };
type Method = { id: number; name: string; account: string | null; company: number; currency: number };
type Unit = { id: number; name: string; factor: string };
type ItemFacts = { id: number; name: string; unit: string; stocked: boolean; batch: boolean; serial: boolean; units: Unit[] };
type RowInfo = { item?: ItemFacts; stock?: string | null; warehouse?: string | null; short?: boolean; out?: { all: string; free: string } | null; expiry?: string | null };
type Hit = ItemFacts & { uom: number; scanned: boolean; price: string | null; inStock: string | null };

export type InvoiceScreen = {
    info: unknown;
    newUrl: string | null;
    formUrl: string;
    currencies: Currency[];
    methods: Method[];
    vans: { id: number; name: string; rep: string | null; company: number }[];
    uses: Record<'companies' | 'warehouses' | 'loyalty' | 'referral' | 'territories' | 'salesPersons' | 'taxes', boolean>;
};

export type InvoiceInfo = {
    currency?: number;
    baseCurrency?: number;
    rate?: string;
    priceList?: string | null;
    warehouse?: string | null;
    costCenter?: string | null;
    terms?: string | null;
    dueDate?: string | null;
    customer?: { id: number; name: string; owes: string; late: string; lateDays: number } | null;
    rows?: RowInfo[];
    free?: { name: string; qty: string; unit: string | null }[];
    totals?: Record<'before' | 'lines' | 'whole' | 'referral' | 'discounts' | 'quantity' | 'base' | 'paid' | 'left' | 'leftBase', string>;
    method?: number | null;
    schedule?: { due_date: string; amount: string; outstanding: string }[];
    points?: { balance: number; worth: string; value: string; earns: number } | null;
    referralError?: string | null;
    approval?: { reasons: string[]; key: string } | null;
    entries?: { rows: { account: string; debit: string; credit: string }[]; posted: boolean } | null;
};

const yes = (value: unknown) => value === true || value === 1 || value === '1';

/** A free line the server makes again on every save: from a promotion, or from a line's free quantity. One copied from an order is kept. */
const isMadeAgain = (row: Row) => yes(row.is_free_item) && (yes(row.is_given_free) || (blank(row.quotation_detail_id) && blank(row.so_detail_id) && blank(row.dn_detail_id)));

/** A draft as this design edits it: without the free lines made again, and with older instalments as planned payments. */
export function opened(values: Values): Values {
    const next: Values = { ...values, items: ((values.items ?? []) as Row[]).filter((row) => !isMadeAgain(row)) };
    const schedule = (values.payment_schedule ?? []) as Row[];
    if (figure(values.instalment_count) < 1 || ((values.planned_payments ?? []) as Row[]).length > 0 || schedule.length === 0) return next;
    const down = !blank(values.paid_now_method_id) && blank(values.paid_now_amount) ? figure(values.down_payment) : 0;
    const parts = down > 0 ? schedule.slice(1) : schedule;
    return {
        ...next,
        ...(down > 0 ? { paid_now_amount: values.down_payment } : {}),
        pay_rest: 'In parts',
        planned_payments: parts.map((p) => ({ due_date: p.due_date, payment_amount: p.payment_amount })),
    };
}

let made = 0;
const newKey = () => `typed-${++made}`;

/** The fields this design places itself; any other (a custom field) shows under More options. */
const PLACED = new Set(
    (
        'name customer_id posting_date due_date currency_id conversion_rate items total additional_discount_percentage discount_amount discount_account_id receivable_account_id net_total total_taxes grand_total ' +
        'outstanding_amount status base_grand_total total_qty approval_pin approved_by pos_review pos_reviewed_by sales_person_id commission_rate total_commission loyalty_balance redeem_points loyalty_amount ' +
        'loyalty_points referral_code referral_discount instalment_count down_payment instalment_start remind_customer paid_now_method_id paid_now_account_id paid_now_amount pay_rest planned_payments ' +
        'free_goods_account_id payment_schedule advances remarks cost_center_id territory_id set_warehouse_id delivery_van_id price_list_id'
    ).split(' '),
);
/** Row fields the table itself shows; the rest open under the line. */
const IN_ROW = new Set('item_id item_name qty free_qty free_uom_id uom_id rate discount_percentage discount_amount amount batch_id'.split(' '));

const LABEL = 'text-[13px] font-medium text-zanix-graphite';
const CARD = 'min-w-0 rounded-[14px] border border-zanix-line bg-white p-4 sm:p-6';
const BOX = 'block w-full rounded-[10px] border border-[#a39897] bg-white text-[15px] text-zanix-ink focus:border-zanix-red focus:outline-none focus:ring-2 focus:ring-zanix-red/20 disabled:border-zanix-line disabled:bg-zanix-paper disabled:text-zanix-graphite';
const TALL = `${BOX} min-h-[46px] px-3.5`;
const CELL = `${BOX} min-h-11 px-2`;
const WRONG = '!border-zanix-red';
const LINK = 'inline-flex min-h-11 items-center text-[15px] font-medium text-zanix-red hover:underline';
const PLAIN = 'min-h-11 rounded-[10px] border border-zanix-orbit bg-white px-4 text-[15px] font-medium hover:border-zanix-red disabled:opacity-50';

type Props = {
    screen: InvoiceScreen;
    info: InvoiceInfo;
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

export default function SalesInvoice(props: Props) {
    const { screen, info, document, fields, values, editable, changed, errors, block } = props;
    const t = useT();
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
    const planned = (values.planned_payments ?? []) as Row[];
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
        if (pays !== 'later') set('paid_now_method_id', sameMethod(to));
    };
    useEffect(() => {
        if (!changing || info.currency !== changing.to || figure(info.rate) <= 0) return;
        const factor = changing.from / figure(info.rate);
        const into = (v: DocValue) => (blank(v) ? v : rounded(figure(v) * factor, cur.digits));
        setChanging(null);
        if (Math.abs(factor - 1) < 1e-12) return;
        // Prices the form filled in follow the price list by themselves.
        if (rows.some((r) => !blank(r.discount_amount) || (!blank(r.rate) && !props.filled(r, 'rate'))))
            set('items', rows.map((r) => ({ ...r, rate: props.filled(r, 'rate') ? r.rate : into(r.rate), discount_amount: into(r.discount_amount) })));
        if (blank(value('additional_discount_percentage')) && !blank(value('discount_amount'))) set('discount_amount', into(value('discount_amount')));
        if (!blank(value('paid_now_amount'))) set('paid_now_amount', into(value('paid_now_amount')));
        if (planned.length > 0) set('planned_payments', planned.map((p) => ({ ...p, payment_amount: into(p.payment_amount) })));
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [changing, info]);

    // ---- Totals
    const totals = info.totals;
    const money = (v: unknown) => amount(String(blank(v) ? '0' : v));
    const total = text('grand_total') || '0';
    const left = figure(totals?.left);
    const discounts = figure(totals?.discounts);
    const wholeOff = figure(totals?.whole);
    const beforeWhole = figure(totals?.before) - figure(totals?.lines);

    // ---- Payment
    const company = figure(value('company_id'));
    const methods = screen.methods.filter((m) => m.currency === currency && (!company || m.company === company));
    const sameMethod = (to: number) => {
        const there = screen.methods.filter((m) => m.currency === to && (!company || m.company === company));
        const now = screen.methods.find((m) => m.id === figure(value('paid_now_method_id')));
        return (there.find((m) => m.name === now?.name) ?? there[0])?.id ?? null;
    };
    const pays = blank(value('paid_now_method_id')) && blank(value('paid_now_amount')) ? 'later' : blank(value('paid_now_amount')) ? 'all' : 'part';
    const noMethod = t('No payment method takes :currency. Add one under Accounting, Payment Methods.', { currency: cur.code });
    const usualMethod = () => figure(value('paid_now_method_id')) || (methods.find((m) => m.id === info.method) ?? methods[0])?.id || null;
    const pay = (how: 'all' | 'part' | 'later') => {
        if (how === pays) return;
        if (how !== 'later' && !usualMethod()) return setStopped(noMethod);
        if (how === 'later') patch({ paid_now_method_id: null, paid_now_amount: null });
        // 0 until an amount is typed: empty would mean all of it.
        else if (how === 'part') patch({ paid_now_method_id: usualMethod(), paid_now_amount: '0' });
        else patch({ paid_now_method_id: usualMethod(), paid_now_amount: null, pay_rest: null, planned_payments: [], instalment_count: null, instalment_start: null, down_payment: null });
    };
    const [terms, setTerms] = useState<{ customer: DocValue; name: string } | null>(null);
    useEffect(() => {
        if (info.terms) setTerms({ customer: value('customer_id'), name: info.terms });
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [info.terms, values.customer_id]);
    const usualTerms = info.terms ?? (terms && terms.customer === value('customer_id') ? terms.name : null);
    const rest = text('pay_rest') || (figure(value('instalment_count')) > 0 ? 'In parts' : info.terms ? 'terms' : 'On a date');
    const posting = text('posting_date') || new Date().toISOString().slice(0, 10);
    const noParts = { planned_payments: [] as Row[], instalment_count: null, instalment_start: null, down_payment: null };
    const due = (how: string) => {
        if (how === rest && !blank(value('pay_rest'))) return;
        if (how === 'terms') patch({ pay_rest: null, due_date: null, ...noParts });
        else if (how === 'On a date') patch({ pay_rest: how, due_date: text('due_date') || info.dueDate || posting, ...noParts });
        else if (how === 'In parts') {
            const halves = left > 0 ? equalParts(left, 2, cur.digits) : [null, null];
            patch({ pay_rest: how, due_date: null, planned_payments: halves.map((a, i) => ({ due_date: monthsLater(posting, i + 1), payment_amount: a, _key: newKey() })) });
        } else patch({ pay_rest: how, ...noParts });
    };
    const inParts = planned.reduce((sum, p) => sum + figure(p.payment_amount), 0);
    const gap = Number((left - inParts).toFixed(Math.max(cur.digits, 3)));
    const setParts = (parts: Row[]) => patch({ planned_payments: parts, ...(blank(value('instalment_count')) ? {} : { instalment_count: null, instalment_start: null }) });
    const [months, setMonths] = useState(text('instalment_count') || '3');
    const [firstDue, setFirstDue] = useState(text('instalment_start') || monthsLater(posting, 1));
    const fillMonths = () => {
        const n = figure(months);
        if (!Number.isInteger(n) || n < 1 || n > 60 || !firstDue) return setStopped(t('Type 1 to 60 months and the first date.'));
        patch({ instalment_count: n, instalment_start: firstDue, planned_payments: equalParts(Math.max(left, 0), n, cur.digits).map((a, i) => ({ due_date: monthsLater(firstDue, i), payment_amount: a, _key: newKey() })) });
    };

    // ---- Approval by a manager
    const [pin, setPin] = useState('');
    const approved = !!props.approvedBy && !blank(value('approved_by_id')) && (blank(value('approved_for')) || !info.approval || value('approved_for') === info.approval.key);
    const askPin = editable && !!info.approval && !approved;

    // ---- Saving, then submitting
    const noWarehouse = !!has.set_warehouse_id && screen.uses.warehouses && value('update_stock') === true && blank(value('set_warehouse_id')) && (info.rows ?? []).length === rows.length && rows.some((r, i) => info.rows![i].item?.id === figure(r.item_id) && info.rows![i].item!.stocked && !info.rows![i].warehouse && blank(r.warehouse_id));
    const missing = (): string | null => {
        if (blank(value('customer_id'))) return t('Choose a customer first.');
        if (rows.length === 0) return t('Add at least one item first.');
        if (changing) return t('Type the exchange rate first.');
        if (noWarehouse) return t('Choose the warehouse the goods leave from, under More options.');
        if (pays !== 'later' && blank(value('paid_now_method_id'))) return methods.length > 0 ? t('Choose the payment method.') : noMethod;
        if (pays === 'part' && figure(value('paid_now_amount')) <= 0) return t('Type the amount paid now, or choose "No, later".');
        if (pays !== 'all' && rest === 'In parts' && totals && (gap !== 0 || (planned.length === 0 && left > 0))) return t('The planned payments must add up to what is left.');
        return null;
    };
    const save = (extra: Values = {}) => {
        const why = missing();
        if (noWarehouse) setMore(true);
        setStopped(why);
        if (!why) props.save(extra);
    };
    const isSaved = !!document && !changed;
    const submit = () => {
        if (!isSaved) return setStopped(missing() ?? t('Save it first, then submit.'));
        if (askPin) return setStopped(t('A manager must approve it first.'));
        props.submit?.();
    };

    const wrong = [...new Set(Object.values(errors))];
    const status = document?.status;
    const draft = editable || (!!status && status.color === 'gray');
    const pill = !document ? [t('Not saved'), 'bg-[#fff0d9] text-zanix-late'] : editable && changed ? [t('Changes not saved'), 'bg-[#fff0d9] text-zanix-late']
        : status?.color === 'success' ? [status.label, 'bg-[#e3f1e8] text-[#1f5c38]'] : status?.color === 'danger' ? [status.label, 'bg-zanix-blush/50 text-zanix-deep-red'] : [status?.label ?? '', 'bg-[#e8eefa] text-[#1d4c91]'];
    const title = document ? t('Invoice :name', { name: document.title }) : t('New invoice');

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

    // ---- More options
    const extra = fields.filter((f) => !PLACED.has(f.name) && f.name !== 'update_stock' && shownExtra(f));
    function shownExtra(f: DocFieldDef) {
        if (f.name === 'company_id') return screen.uses.companies || !!error('company_id');
        if (['tax_template_id', 'taxes'].includes(f.name)) return screen.uses.taxes || !blank(values[f.name]);
        if (f.name === 'payment_terms_template_id') return pays !== 'all' && blank(value('pay_rest'));
        if (!editable && blank(values[f.name])) return false;
        return f.type !== 'table' || editable || ((values[f.name] as Row[] | undefined) ?? []).length > 0;
    }
    const moreNames = ['set_warehouse_id', 'delivery_van_id', 'price_list_id', 'sales_person_id', 'commission_rate', 'remarks', 'territory_id', 'update_stock', ...extra.map((f) => f.name)];
    // ---- Who delivers: one of the vans, or the customer collects.
    const van = value('delivery_van_id');
    const vanName = screen.vans.find((v) => v.id === figure(van))?.name ?? props.linkLabel('delivery_van_id', van) ?? text('delivery_van_id');
    const vans = screen.vans.filter((v) => !company || v.company === company);
    const asksVan = !!has.delivery_van_id && (!blank(van) || (editable && vans.length > 0));
    const moreTitle = [
        has.set_warehouse_id && screen.uses.warehouses && info.warehouse && t('From :warehouse', { warehouse: info.warehouse }),
        asksVan && (blank(van) ? t('Customer collects') : vanName),
        ...['price_list_id', 'sales_person_id', 'remarks'].filter((n) => has[n]).map((n) => ({ price_list_id: info.priceList ?? t('Price list'), sales_person_id: props.linkLabel(n, value(n)) ?? t('Sales person'), remarks: t('Note') })[n]),
    ].filter(Boolean).join(' · ');
    const [more, setMore] = useState(false);
    const [books, setBooks] = useState(false);
    const [accounts, setAccounts] = useState(false);
    const errorKeys = Object.keys(errors).map((k) => k.replace(/^values\./, '').split('.')[0]).join('|');
    useEffect(() => {
        const marked = errorKeys.split('|');
        if (marked.some((n) => moreNames.includes(n))) setMore(true);
        if (marked.some((n) => ['cost_center_id', 'free_goods_account_id'].includes(n))) (setBooks(true), setAccounts(true));
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [errorKeys]);

    const wholeField = has.additional_discount_percentage ?? has.discount_amount;
    const [discountOpen, setDiscountOpen] = useState(false);
    const [givesWhole, percentTyped, amountTyped] = [wholeOff > 0, text('additional_discount_percentage'), blank(value('additional_discount_percentage')) ? text('discount_amount') : ''];
    const freeGiven = (info.rows ?? []).filter((r) => r.out);

    return (
        <div className="flex flex-col gap-5">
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
            {!blank(value('pos_review')) && has.pos_review && <section className={CARD}>{block(has.pos_review)}</section>}

            {/* A saved invoice has its status, amounts, details and times in one card at its side; below it where there is no room. */}
            <div className={props.summary ? 'grid gap-5 xl:grid-cols-[minmax(0,1fr)_280px]' : undefined}>
            <div className="flex min-w-0 flex-col gap-5">
            <section className={`${CARD} flex flex-col gap-3.5`}>
                <div className="flex flex-wrap items-start gap-4">
                    {field('customer_id', { placeholder: t('Name or phone'), className: 'min-w-0 flex-[1_1_240px]' })}
                    {field('posting_date', { className: 'flex-[0_1_175px]' })}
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
                </div>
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
            </section>

            <section className={`${CARD} flex flex-col gap-3.5`}>
                <h2 className="text-lg font-semibold">{t('Items')}</h2>
                {has.items && <Items {...props} field={has.items} rows={rows} cur={cur} error={error} onRows={(next) => set('items', next)} />}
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
                                + {t('Discount on the whole invoice')}
                            </button>
                        )}
                        {wholeField && editable && (discountOpen || givesWhole) && (
                            <div className="flex flex-col gap-1.5">
                                <div className="flex items-center justify-between text-[15px] text-zanix-graphite">
                                    {t('Discount on the whole invoice')}
                                    {/* 0, not empty: empty brings the territory's usual discount back. */}
                                    <button type="button" className={LINK} onClick={() => (setDiscountOpen(false), patch({ additional_discount_percentage: null, discount_amount: '0' }))}>
                                        {t('Remove')}
                                    </button>
                                </div>
                                <div className="flex gap-2 text-zanix-graphite">
                                    <label className="flex flex-1 items-center gap-2">
                                        <NumberBox id="f-additional_discount_percentage" label={t('Discount percent on the whole invoice')} look={CELL} placeholder="0" invalid={!!error('additional_discount_percentage')}
                                            value={percentTyped || (wholeOff && beforeWhole ? rounded((wholeOff / beforeWhole) * 100, 2) : '')} onChange={(v) => patch({ additional_discount_percentage: v || null, discount_amount: v ? null : '0' })} />%
                                    </label>
                                    <label className="flex flex-[1.6] items-center gap-2">
                                        <NumberBox id="f-discount_amount" label={t('Discount amount on the whole invoice')} look={CELL} placeholder="0" invalid={!!error('discount_amount')}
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
                                    wholeOff > 0 && t('whole invoice :amount', { amount: money(totals?.whole) }),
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

            <section className={`${CARD} flex flex-col gap-[18px]`}>
                <h2 className="text-lg font-semibold">{t('Payment')}</h2>
                {has.redeem_points && info.points && (info.points.balance > 0 || figure(value('redeem_points')) > 0) && (
                    <div className="flex flex-wrap items-center gap-x-5 gap-y-2.5 rounded-xl bg-[#f6f5f4] px-4 py-3">
                        <div className="flex-[1_1_260px]">
                            <div className="font-medium">{t(':customer has :points points, worth :amount', { customer: info.customer?.name ?? '', points: money(info.points.balance), amount: `${base.code} ${money(info.points.worth)}` })}</div>
                            <div className="text-[13px] text-zanix-graphite">{t('This sale earns :points points', { points: money(info.points.earns) })}</div>
                        </div>
                        {editable && !foreign ? (
                            <label className="flex items-center gap-2.5">
                                {t('Use points')}
                                <span className="w-[100px]">
                                    <NumberBox id="f-redeem_points" label={t('Points to use')} look={CELL} placeholder="0" value={text('redeem_points')} onChange={(v) => set('redeem_points', v || null)} invalid={!!error('redeem_points')} />
                                </span>
                            </label>
                        ) : (
                            figure(value('redeem_points')) > 0 && <span>{t(':points points used', { points: money(value('redeem_points')) })}</span>
                        )}
                        {figure(value('redeem_points')) > info.points.balance ? (
                            <span className="text-zanix-late">{t('Only :points can be used', { points: money(info.points.balance) })}</span>
                        ) : (
                            figure(info.points.value) > 0 && (
                                <span>
                                    = <Money code={base.code} value={info.points.value} />
                                </span>
                            )
                        )}
                    </div>
                )}

                {editable ? (
                    <>
                        <Choices label={t('Are they paying now?')}>
                            <Card on={pays === 'all'} onClick={() => pay('all')} title={t('Yes, all of it')} />
                            <Card on={pays === 'part'} onClick={() => pay('part')} title={t('Yes, part of it')} />
                            <Card on={pays === 'later'} onClick={() => pay('later')} title={t('No, later')} />
                        </Choices>
                        {pays !== 'later' && (
                            <div className="flex flex-wrap items-start gap-[18px]">
                                {pays === 'part' && (
                                    <Labelled label={t('Amount paid now, :currency', { currency: cur.code })} htmlFor="f-paid_now_amount" error={error('paid_now_amount')} className="max-w-[300px] flex-[1_1_200px]">
                                        <NumberBox id="f-paid_now_amount" look={TALL} value={figure(value('paid_now_amount')) === 0 ? '' : text('paid_now_amount')} placeholder="0" onChange={(v) => set('paid_now_amount', v || '0')} invalid={!!error('paid_now_amount')} />
                                    </Labelled>
                                )}
                                <div className="min-w-0 flex-[3_1_420px]">
                                    <Choices label={t('Payment method')}>
                                        {methods.map((m) => (
                                            <Card key={m.id} on={m.id === figure(value('paid_now_method_id'))} onClick={() => set('paid_now_method_id', m.id)} title={m.name} detail={m.account} />
                                        ))}
                                    </Choices>
                                    {methods.length === 0 && <p className="mt-2 text-sm text-zanix-late">{noMethod}</p>}
                                    {error('paid_now_method_id') && <Wrong>{error('paid_now_method_id')}</Wrong>}
                                </div>
                            </div>
                        )}
                        {pays !== 'all' && !(pays === 'part' && totals && left <= 0) && (
                            <div className="flex flex-col gap-3">
                                <Choices label={t(pays === 'part' ? 'When will they pay the rest?' : 'When will they pay?')}>
                                    {usualTerms && <Card on={rest === 'terms'} onClick={() => due('terms')} title={t('By their terms')} detail={usualTerms} />}
                                    {(has.pay_rest?.options ?? []).map((o) => (
                                        <Card key={o.value} on={rest === o.value} onClick={() => due(String(o.value))} title={o.label} />
                                    ))}
                                </Choices>
                                {error('pay_rest') && <Wrong>{error('pay_rest')}</Wrong>}
                                {rest === 'On a date' ? (
                                    <Labelled label={t('Due date')} htmlFor="f-due_date" error={error('due_date')} className="max-w-60">
                                        <input id="f-due_date" type="date" className={TALL} min={posting} value={text('due_date') || info.dueDate || ''} onChange={(e) => patch({ pay_rest: 'On a date', due_date: e.target.value || null })} />
                                    </Labelled>
                                ) : (
                                    rest !== 'In parts' && info.dueDate && <p className="text-sm text-zanix-graphite">{t('Due on :date', { date: info.dueDate })}</p>
                                )}
                                {rest === 'In parts' && (
                                    <div className="flex flex-col gap-2 rounded-xl bg-[#f6f5f4] px-4 py-3.5">
                                        {has.instalment_count && (
                                            <div className="mb-1 flex flex-wrap items-end gap-x-3 gap-y-2.5 border-b border-zanix-bar pb-3">
                                                <Labelled label={t('Equal monthly payments')} htmlFor="f-instalment_count" error={error('instalment_count')} className="w-[170px]">
                                                    <NumberBox id="f-instalment_count" look={CELL} value={months} onChange={setMonths} />
                                                </Labelled>
                                                <Labelled label={t('First one due')} htmlFor="f-instalment_start" error={error('instalment_start')} className="w-[170px]">
                                                    <input id="f-instalment_start" type="date" className={CELL} value={firstDue} onChange={(e) => setFirstDue(e.target.value)} />
                                                </Labelled>
                                                <button type="button" className={PLAIN} onClick={fillMonths}>
                                                    {t('Fill in the payments')}
                                                </button>
                                            </div>
                                        )}
                                        {planned.map((p, i) => {
                                            const part = (next: Row) => setParts(planned.map((x, n) => (n === i ? { ...x, ...next } : x)));
                                            const bad = error(`planned_payments.${i}.due_date`) ?? error(`planned_payments.${i}.payment_amount`);
                                            return (
                                                <div key={p._key ?? i}>
                                                    <div className="flex flex-wrap items-center gap-x-3 gap-y-2">
                                                        <span className="w-6 text-zanix-graphite">{i + 1}.</span>
                                                        <div className="max-w-[200px] flex-[1_1_150px]">
                                                            <input type="date" className={`${CELL} ${error(`planned_payments.${i}.due_date`) ? WRONG : ''}`} aria-label={t('Date of payment :n', { n: i + 1 })} value={blank(p.due_date) ? '' : String(p.due_date)} onChange={(e) => part({ due_date: e.target.value })} />
                                                        </div>
                                                        <div className="max-w-[200px] flex-[1_1_130px]">
                                                            <NumberBox id={`f-planned-${i}`} look={CELL} label={t('Amount of payment :n', { n: i + 1 })} value={blank(p.payment_amount) ? '' : String(p.payment_amount)} onChange={(v) => part({ payment_amount: v || null })} invalid={!!error(`planned_payments.${i}.payment_amount`)} />
                                                        </div>
                                                        <span className="min-w-[60px] text-zanix-graphite">{left > 0 && figure(p.payment_amount) > 0 ? `${rounded((figure(p.payment_amount) / left) * 100, 2)}%` : ''}</span>
                                                        <IconButton label={t('Remove payment :n', { n: i + 1 })} onClick={() => setParts(planned.filter((_, n) => n !== i))}>
                                                            <TrashIcon className="size-5" />
                                                        </IconButton>
                                                    </div>
                                                    {bad && <Wrong>{bad}</Wrong>}
                                                </div>
                                            );
                                        })}
                                        <div className="flex flex-wrap items-center gap-x-5 gap-y-1">
                                            <button
                                                type="button"
                                                className={LINK}
                                                onClick={() => setParts([...planned, { due_date: monthsLater(String(planned[planned.length - 1]?.due_date || posting), 1), payment_amount: gap > 0 ? rounded(gap, cur.digits) : null, _key: newKey() }])}
                                            >
                                                + {t('Add a payment')}
                                            </button>
                                            {totals && (
                                                <span role="status" className={gap === 0 ? 'text-[#1f5c38]' : 'text-zanix-late'}>
                                                    {gap === 0 ? t('Covers all of it') : gap > 0 ? t(':amount not planned yet', { amount: `${cur.code} ${money(gap)}` }) : t(':amount too much', { amount: `${cur.code} ${money(-gap)}` })}
                                                </span>
                                            )}
                                        </div>
                                    </div>
                                )}
                                {rest === 'In parts' && has.remind_customer && (
                                    <label className="flex min-h-11 items-center gap-3 text-[15px]">
                                        <input type="checkbox" className="size-5 accent-zanix-red" checked={value('remind_customer') === true} onChange={(e) => set('remind_customer', e.target.checked)} />
                                        {t('Email the customer before each payment is due')}
                                    </label>
                                )}
                            </div>
                        )}
                    </>
                ) : (
                    <>
                        <div className="grid gap-4 sm:grid-cols-3">
                            <Fact label={t('Paid now')}>{figure(totals?.paid) > 0 ? <Money code={cur.code} value={totals!.paid} /> : t('Nothing')}</Fact>
                            {!blank(value('paid_now_method_id')) && <Fact label={t('Payment method')}>{props.linkLabel('paid_now_method_id', value('paid_now_method_id')) ?? text('paid_now_method_id')}</Fact>}
                            <Fact label={t('Due date')}>{info.dueDate ?? '—'}</Fact>
                        </div>
                        {['payment_schedule', 'advances'].map((n) => has[n] && !blank(values[n]) && <Fragment key={n}>{block(has[n])}</Fragment>)}
                    </>
                )}
            </section>

            <Fold title={t('More options')} detail={moreTitle} open={more} onToggle={() => setMore(!more)}>
                <div className="flex flex-wrap items-start gap-3">
                    {screen.uses.warehouses && field('set_warehouse_id', { label: t('Goods leave from'), className: 'min-w-0 flex-[1_1_240px]', placeholder: info.warehouse ?? undefined })}
                    {asksVan && editable && (
                        <Labelled label={t('Who delivers?')} htmlFor="f-delivery_van_id" error={error('delivery_van_id')} className="min-w-0 flex-[1_1_240px]">
                            <select id="f-delivery_van_id" className={TALL} value={String(van ?? '')} onChange={(e) => change('delivery_van_id', e.target.value || null)} aria-invalid={!!error('delivery_van_id') || undefined}>
                                <option value="">{t('Customer collects')}</option>
                                {/* One chosen earlier that is no longer offered still shows. */}
                                {!blank(van) && !vans.some((v) => v.id === figure(van)) && <option value={String(van)}>{vanName}</option>}
                                {vans.map((v) => (
                                    <option key={v.id} value={v.id}>
                                        {v.rep ? `${v.name} · ${v.rep}` : v.name}
                                    </option>
                                ))}
                            </select>
                        </Labelled>
                    )}
                    {asksVan && !editable && field('delivery_van_id', { label: t('Who delivers?'), className: 'min-w-0 flex-[1_1_240px]' })}
                    {field('price_list_id', { className: 'min-w-0 flex-[1_1_200px]', placeholder: info.priceList ?? undefined })}
                    {screen.uses.territories && field('territory_id', { label: t('Territory, from the customer'), className: 'min-w-0 flex-[1_1_200px]' })}
                    {screen.uses.salesPersons && field('sales_person_id', { className: 'min-w-0 flex-[1_1_200px]', placeholder: t('None') })}
                    {!blank(value('sales_person_id')) && field('commission_rate', { label: t('Commission, %'), className: 'min-w-0 flex-[1_1_140px]', note: figure(value('total_commission')) > 0 && <>= <Money code={base.code} value={text('total_commission')} /></> })}
                    {field('remarks', { label: t('Note on the invoice'), className: 'min-w-0 basis-full', placeholder: t('Optional') })}
                </div>
                {(extra.length > 0 || has.update_stock) && (
                    <div className="grid gap-4 border-t border-zanix-line pt-4 sm:grid-cols-2">
                        {[...(has.update_stock ? [has.update_stock] : []), ...extra].map((f) => (
                            <div key={f.name} className={f.type === 'table' || f.type === 'text' ? 'sm:col-span-full' : undefined}>
                                {block(f)}
                            </div>
                        ))}
                    </div>
                )}
            </Fold>

            {has.cost_center_id && (
                <Fold title={t('Accounting details')} detail={t('Filled in by Zanix. Open to check or change.')} open={books} onToggle={() => setBooks(!books)}>
                    {(freeGiven.length > 0 || !blank(value('free_goods_account_id'))) && field('free_goods_account_id', { label: t('Account for goods given free'), className: 'max-w-[420px]', placeholder: t('With the cost of goods sold') })}
                    {info.entries && info.entries.rows.length > 0 && (
                        <div className="relative overflow-x-auto">
                            <table className="w-full min-w-[480px] text-[15px]">
                                <caption className="sr-only">{t('Accounting entries')}</caption>
                                <thead>
                                    <tr className="border-b border-zanix-bar">
                                        <Head>{t('Account')}</Head>
                                        <Head end>{t('Debit, :currency', { currency: base.code })}</Head>
                                        <Head end>{t('Credit, :currency', { currency: base.code })}</Head>
                                    </tr>
                                </thead>
                                <tbody>
                                    {info.entries.rows.map((e, i) => (
                                        <tr key={i} className="border-b border-[#eeeae9]">
                                            <th scope="row" className="py-2.5 pe-2 text-start font-medium">
                                                {e.account}
                                            </th>
                                            {[e.debit, e.credit].map((v, n) => (
                                                <td key={n} className="py-2.5 pe-2 text-end tabular-nums">
                                                    {v && <bdi dir="ltr">{money(v)}</bdi>}
                                                </td>
                                            ))}
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                            {!info.entries.posted && <p className="mt-2 text-[13px] text-zanix-graphite">{t('Posted when you submit. The cost of the goods may change until then.')}</p>}
                        </div>
                    )}
                    <div className="flex flex-wrap items-center justify-between gap-2 text-sm text-zanix-graphite">
                        <span>{t('Cost center: :name', { name: info.costCenter ?? t('None') })}</span>
                        {editable && !accounts && (
                            <button type="button" className={LINK} onClick={() => setAccounts(true)}>
                                {t('Change accounts')}
                            </button>
                        )}
                    </div>
                    {accounts && (
                        <div className="flex flex-wrap items-start gap-3">
                            {field('cost_center_id', { className: 'min-w-0 flex-[1_1_240px]', placeholder: info.costCenter ?? undefined })}
                            {freeGiven.length === 0 && blank(value('free_goods_account_id')) && field('free_goods_account_id', { label: t('Account for goods given free'), className: 'min-w-0 flex-[1_1_240px]', placeholder: t('With the cost of goods sold') })}
                            {field('receivable_account_id', { className: 'min-w-0 flex-[1_1_240px]' })}
                            {!blank(value('discount_account_id')) && field('discount_account_id', { className: 'min-w-0 flex-[1_1_240px]' })}
                            <p className="basis-full text-[13px] text-zanix-graphite">{t('The sales account and the cost account of one item are in its row: press the pencil beside it.')}</p>
                        </div>
                    )}
                </Fold>
            )}

            </div>
            {props.summary}
            </div>

            {askPin && has.approval_pin && (
                <section aria-label={t('Manager approval')} className="flex flex-wrap items-center gap-x-5 gap-y-3 rounded-xl bg-[#fff4e2] px-5 py-4">
                    <div className="flex-[1_1_280px]">
                        <div className="font-semibold">{t('A manager must approve this invoice')}</div>
                        {info.approval!.reasons.map((why) => (
                            <div key={why} className="text-sm text-zanix-late">
                                {why}
                            </div>
                        ))}
                        {error('approval_pin') && <Wrong>{error('approval_pin')}</Wrong>}
                    </div>
                    <label className="flex items-center gap-2.5">
                        {t('Manager PIN')}
                        <input type="password" autoComplete="one-time-code" inputMode="numeric" value={pin} onChange={(e) => setPin(e.target.value)} className={`${CELL} !w-[110px] px-3`} />
                    </label>
                    <button type="button" className={`${PLAIN} font-semibold`} disabled={props.busy} onClick={() => (pin ? save({ approval_pin: pin }) : setStopped(t('Type the manager PIN first.')))}>
                        {t('Approve')}
                    </button>
                </section>
            )}
            {approved && draft && <div className="rounded-xl bg-[#e3f1e8] px-5 py-3 font-medium text-[#1f5c38]">{t('Approved by :name. Changing an item, a discount or the payment asks again.', { name: props.approvedBy! })}</div>}

            <aside aria-label={t('Total and next step')} className="sticky bottom-2 z-10 flex flex-wrap items-center gap-x-[18px] gap-y-3 rounded-[14px] bg-zanix-wine px-4 py-3 text-white sm:bottom-4 sm:px-5 sm:py-3.5">
                <Figure label={t('Total')} large>
                    {cur.code} {money(total)}
                </Figure>
                <span className="contents max-sm:hidden">
                    <Figure label={t('Discounts')}>{discounts > 0 ? `−${money(totals?.discounts)}` : '0'}</Figure>
                    {figure(info.points?.value) > 0 && <Figure label={t('Points')}>{money(info.points!.value)}</Figure>}
                </span>
                <Figure label={draft ? t('Paid now') : t('Paid')}>{money(draft ? totals?.paid : rounded(Math.max(figure(total) - figure(value('outstanding_amount')), 0), 3))}</Figure>
                <Figure label={t('Left to pay')}>{money(draft ? rounded(Math.max(left, 0), 3) : value('outstanding_amount'))}</Figure>
                <div role="status" className="flex-[1_1_130px] text-sm text-[#f7e3e6]">
                    {stopped ?? (fresh && wrong.length > 0 ? wrong[0] : !editable ? '' : isSaved ? t('Submit posts it: stock and accounts change.') : t('Save keeps it as a draft. Nothing is posted yet.'))}
                </div>
                <div className="ms-auto flex flex-wrap gap-2.5">
                    {editable && !isSaved && (
                        <>
                            <BarButton main onClick={() => save()} disabled={props.busy}>
                                {t('1. Save')}
                            </BarButton>
                            {(!document || props.submit) && <BarButton onClick={submit}>{t('2. Submit')}</BarButton>}
                        </>
                    )}
                    {editable && isSaved && (
                        <>
                            <span className="flex items-center gap-2 px-3 text-[#f0d3d8]">
                                <CheckIcon className="size-5" aria-hidden="true" />
                                {t('Saved')}
                            </span>
                            {props.submit && (
                                <BarButton main onClick={submit} disabled={props.busy}>
                                    {t('2. Submit')}
                                </BarButton>
                            )}
                        </>
                    )}
                    {!editable && (
                        <>
                            {screen.newUrl && (
                                <Link href={screen.newUrl} className="inline-flex min-h-12 items-center rounded-[10px] border border-[#a65465] px-4 text-base font-medium text-[#f0d3d8] hover:bg-white/10">
                                    {t('New invoice')}
                                </Link>
                            )}
                            {props.print && (
                                <BarButton main onClick={props.print}>
                                    {t('Print')}
                                </BarButton>
                            )}
                        </>
                    )}
                </div>
            </aside>
        </div>
    );
}

/** The search box and the lines under it. */
function Items({ field, rows, cur, error, onRows, info, values, editable, errors, hint, search, rowLabels }: Props & { field: DocFieldDef; rows: Row[]; cur: Currency; error: (path: string) => string | undefined; onRows: (rows: Row[]) => void }) {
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
            {editable && <Finder values={values} onPick={add} code={cur.code} />}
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
                                                        {told.short ? t('Only :count in :warehouse', { count: amount(told.stock), warehouse: told.warehouse ?? '' }) : t(':count :unit in stock', { count: amount(told.stock), unit: item?.unit ?? '' })}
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

/** Scan or type: a barcode adds its item at once, a name offers what was found. */
function Finder({ values, onPick, code }: { values: Values; onPick: (hit: Hit) => void; code: string }) {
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
        const response = await fetch(`/next/d/sales_invoice/items?${params}`, { headers: { Accept: 'application/json' } });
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
function NumberBox({ id, value, onChange, look, label, invalid, disabled, placeholder, title }: { id: string; value: string; onChange: (value: string) => void; look: string; label?: string; invalid?: boolean; disabled?: boolean; placeholder?: string; title?: string }) {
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

function UnitSelect({ label, units, value, onChange }: { label: string; units: Unit[]; value: DocValue; onChange: (id: number) => void }) {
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

function Labelled({ label, htmlFor, error, note, className = '', children }: { label: string; htmlFor: string; error?: string; note?: ReactNode; className?: string; children: ReactNode }) {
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

function Choices({ label, children }: { label: string; children: ReactNode }) {
    return (
        <div role="group" aria-label={label} className="flex flex-col gap-2">
            <div className={LABEL}>{label}</div>
            <div className="flex flex-wrap gap-3">{children}</div>
        </div>
    );
}

/** One answer of a few, as a large card. */
function Card({ on, onClick, title, detail }: { on: boolean; onClick: () => void; title: string; detail?: string | null }) {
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
function Fold({ title, detail, open, onToggle, children }: { title: string; detail?: string; open: boolean; onToggle: () => void; children: ReactNode }) {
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

function Head({ children, end, width = '' }: { children: ReactNode; end?: boolean; width?: string }) {
    return (
        <th scope="col" className={`${width} pb-2 pe-2 align-bottom text-[13px] font-medium text-zanix-graphite ${end ? 'text-end' : 'text-start'}`}>
            {children}
        </th>
    );
}

/** A cell that is only read, level with the boxes beside it. */
function Said({ children, start, strong, muted }: { children: ReactNode; start?: boolean; strong?: boolean; muted?: boolean }) {
    return <span className={`flex min-h-11 items-center tabular-nums ${start ? 'justify-start' : 'justify-end'} ${strong ? 'font-semibold' : ''} ${muted ? 'text-zanix-graphite' : ''}`}>{typeof children === 'string' && !start ? <bdi dir="ltr">{children}</bdi> : children}</span>;
}

function Line({ label, value }: { label: string; value: ReactNode }) {
    return (
        <div className="flex items-baseline justify-between gap-4 text-[15px]">
            <span className="text-zanix-graphite">{label}</span>
            <bdi dir="ltr" className="font-semibold tabular-nums">
                {value}
            </bdi>
        </div>
    );
}

function Fact({ label, children }: { label: string; children: ReactNode }) {
    return (
        <div>
            <div className={LABEL}>{label}</div>
            <div className="mt-1 text-[15px]">{children}</div>
        </div>
    );
}

function Figure({ label, large, children }: { label: string; large?: boolean; children: ReactNode }) {
    return (
        <div className="flex-none">
            <div className="text-[13px] text-[#f0d3d8]">{label}</div>
            <bdi dir="ltr" className={`block font-semibold tabular-nums ${large ? 'text-xl sm:text-[26px] sm:leading-8' : 'text-lg'}`}>
                {children}
            </bdi>
        </div>
    );
}

function BarButton({ main, onClick, disabled, children }: { main?: boolean; onClick: () => void; disabled?: boolean; children: ReactNode }) {
    return (
        <button type="button" onClick={onClick} disabled={disabled} className={`min-h-12 rounded-[10px] border text-base disabled:opacity-60 ${main ? 'border-white bg-white px-5 font-semibold text-zanix-wine hover:bg-zanix-paper' : 'border-[#a65465] px-4 font-medium text-[#f0d3d8] hover:bg-white/10'}`}>
            {children}
        </button>
    );
}

function IconButton({ label, onClick, expanded, children }: { label: string; onClick: () => void; expanded?: boolean; children: ReactNode }) {
    return (
        <button type="button" aria-label={label} title={label} aria-expanded={expanded} onClick={onClick} className={`inline-grid h-11 w-10 place-items-center rounded-[10px] hover:bg-zanix-paper hover:text-zanix-red ${expanded ? 'text-zanix-red' : 'text-zanix-graphite'}`}>
            {children}
        </button>
    );
}

function Money({ code, value, strong }: { code: string; value: string; strong?: boolean }) {
    return (
        <bdi dir="ltr" className={`tabular-nums ${strong ? 'font-semibold' : ''}`}>
            {code} {amount(value)}
        </bdi>
    );
}

function Minus({ value }: { value?: string }) {
    return <>{figure(value) > 0 ? `−${amount(value!)}` : '0'}</>;
}

function Wrong({ children }: { children: ReactNode }) {
    return <p className="mt-1 text-xs font-normal text-zanix-red">{children}</p>;
}
