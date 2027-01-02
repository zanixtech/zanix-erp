import { Link } from '@inertiajs/react';
import { CheckIcon, TrashIcon } from '@heroicons/react/24/outline';
import { Fragment, useEffect, useState } from 'react';
import { type FormDesignProps, type Method, type Entries, newKey, CARD, TALL, CELL, WRONG, LINK, PLAIN, NumberBox, Labelled, Choices, Card, Fold, Fact, Figure, BarButton, IconButton, Money, Wrong, EntriesTable, ManagerApproval, methodsIn, sameMethod } from './DesignParts';
import { CurrencyFields, DesignHead, ItemsCard, Owes, useSelling, useUnsaved, withoutFreeLines, type SellingInfo, type SellingScreen } from './SellingParts';
import type { DocValue } from './DocInput';
import type { Row, Values } from '../pages/Documents/Form';
import { useT } from '../lib/i18n';
import { blank, equalParts, figure, monthsLater, rounded } from '../lib/numbers';
import type { DocFieldDef } from '../lib/types';

/**
 * The sales invoice's own form design (Aga, 2027-01-02). The fields, their words, who may change them and the
 * rules are the doc type's, as on every form: this only lays them out. What it shows beside the values (stock,
 * what the customer owes, the entries) comes worked out from App\Selling\SalesInvoiceScreen.
 */

export type InvoiceScreen = SellingScreen & {
    methods: Method[];
    vans: { id: number; name: string; rep: string | null; company: number }[];
};

export type InvoiceInfo = SellingInfo & {
    terms?: string | null;
    dueDate?: string | null;
    totals?: Record<'paid' | 'left' | 'leftBase', string>;
    method?: number | null;
    schedule?: { due_date: string; amount: string; outstanding: string }[];
    points?: { balance: number; worth: string; value: string; earns: number } | null;
    entries?: Entries | null;
    /** From the order it is for; otherRate: an order whose deposit came in at another exchange rate. */
    deposit?: { amount: string; orders: string[]; otherRate: string | null } | null;
};

/** A draft as this design edits it: without the free lines made again, and with older instalments as planned payments. */
export function opened(values: Values): Values {
    const next = withoutFreeLines(values);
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

/** The fields this design places itself; any other (a custom field) shows under More options. */
const PLACED = new Set(
    (
        'name customer_id posting_date due_date currency_id conversion_rate items total additional_discount_percentage discount_amount discount_account_id receivable_account_id net_total total_taxes grand_total ' +
        'outstanding_amount deposit_amount status base_grand_total total_qty approval_pin approved_by pos_review pos_reviewed_by sales_person_id commission_rate total_commission loyalty_balance redeem_points loyalty_amount ' +
        'loyalty_points referral_code referral_discount instalment_count down_payment instalment_start remind_customer paid_now_method_id paid_now_account_id paid_now_amount pay_rest planned_payments ' +
        'free_goods_account_id payment_schedule advances remarks cost_center_id territory_id set_warehouse_id delivery_van_id price_list_id'
    ).split(' '),
);

type Props = FormDesignProps<InvoiceScreen, InvoiceInfo>;

export default function SalesInvoice(props: Props) {
    const { screen, info, document, fields, values, editable, errors, block } = props;
    const t = useT();
    const totals = info.totals;
    const planned = (values.planned_payments ?? []) as Row[];
    const s = useSelling(props, {
        onCurrency: (to) => pays !== 'later' && s.set('paid_now_method_id', sameMethod(screen.methods, to, company, figure(value('paid_now_method_id')))),
        onRate: (into) => {
            if (!blank(value('paid_now_amount'))) set('paid_now_amount', into(value('paid_now_amount')));
            if (planned.length > 0) set('planned_payments', planned.map((p) => ({ ...p, payment_amount: into(p.payment_amount) })));
        },
    });
    const { set, change, patch, has, value, text, error, rows, field, currency, cur, base, foreign, changing, money, total, approved, askPin, setStopped, isSaved, problem } = s;

    // ---- Totals
    const left = figure(totals?.left);
    const discounts = figure(totals?.discounts);

    // ---- Payment
    const company = figure(value('company_id'));
    const methods = methodsIn(screen.methods, currency, company);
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
    const submit = () => {
        if (!isSaved) return setStopped(missing() ?? t('Save it first, then submit.'));
        if (askPin) return setStopped(t('A manager must approve it first.'));
        props.submit?.();
    };

    const unsaved = useUnsaved(props);
    const status = document?.status;
    const draft = editable || (!!status && status.color === 'gray');
    const pill = unsaved ?? (status?.color === 'success' ? [status.label, 'bg-[#e3f1e8] text-[#1f5c38]'] : status?.color === 'danger' ? [status.label, 'bg-zanix-blush/50 text-zanix-deep-red'] : [status?.label ?? '', 'bg-[#e8eefa] text-[#1d4c91]']);
    const title = document ? t('Invoice :name', { name: document.title }) : t('New invoice');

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

    const freeGiven = (info.rows ?? []).filter((r) => r.out);

    return (
        <div className="flex flex-col gap-5">
            <DesignHead props={props} title={title} pill={pill} />
            {!blank(value('pos_review')) && has.pos_review && <section className={CARD}>{block(has.pos_review)}</section>}

            {/* A saved invoice has its status, amounts, details and times in one card at its side; below it where there is no room. */}
            <div className={props.summary ? 'grid gap-5 xl:grid-cols-[minmax(0,1fr)_280px]' : undefined}>
            <div className="flex min-w-0 flex-col gap-5">
            <section className={`${CARD} flex flex-col gap-3.5`}>
                <div className="flex flex-wrap items-start gap-4">
                    {field('customer_id', { placeholder: t('Name or phone'), className: 'min-w-0 flex-[1_1_240px]' })}
                    {field('posting_date', { className: 'flex-[0_1_175px]' })}
                    <CurrencyFields props={props} s={s} />
                </div>
                <Owes props={props} s={s} />
            </section>

            <ItemsCard props={props} s={s} doctype="sales_invoice" words={{ whole: t('Discount on the whole invoice'), percent: t('Discount percent on the whole invoice'), amount: t('Discount amount on the whole invoice'), part: (amount) => t('whole invoice :amount', { amount }) }} />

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

                {info.deposit && editable && (
                    <div className="rounded-[10px] bg-[#f6f5f4] px-4 py-2.5 text-[15px]">
                        {info.deposit.otherRate
                            ? t('The deposit of order :name was paid at another exchange rate. Use the rate of the order to take it off, or use it from the payment afterwards.', { name: info.deposit.otherRate })
                            : t('The deposit paid on order :names takes :amount off.', { names: info.deposit.orders.join(', '), amount: `${cur.code} ${money(info.deposit.amount)}` })}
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
                        {pays !== 'all' && !((pays === 'part' || figure(info.deposit?.amount) > 0) && totals && left <= 0) && (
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
                            {figure(value('deposit_amount')) > 0 && (
                                <Fact label={t('Deposit paid')}>
                                    <Money code={cur.code} value={text('deposit_amount')} />
                                </Fact>
                            )}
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
                    {info.entries && <EntriesTable entries={info.entries} code={base.code} />}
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
                <ManagerApproval title={t('A manager must approve this invoice')} reasons={info.approval!.reasons} error={error('approval_pin')} busy={props.busy} onApprove={(pin) => (pin ? save({ approval_pin: pin }) : setStopped(t('Type the manager PIN first.')))} />
            )}
            {approved && draft && <div className="rounded-xl bg-[#e3f1e8] px-5 py-3 font-medium text-[#1f5c38]">{t('Approved by :name. Changing an item, a discount or the payment asks again.', { name: props.approvedBy! })}</div>}

            <aside aria-label={t('Total and next step')} className="sticky bottom-2 z-10 flex flex-wrap items-center gap-x-[18px] gap-y-3 rounded-[14px] bg-zanix-wine px-4 py-3 text-white sm:bottom-4 sm:px-5 sm:py-3.5">
                <Figure label={t('Total')} large>
                    {cur.code} {money(total)}
                </Figure>
                <span className="contents max-sm:hidden">
                    <Figure label={t('Discounts')}>{discounts > 0 ? `−${money(totals?.discounts)}` : '0'}</Figure>
                    {figure(info.points?.value) > 0 && <Figure label={t('Points')}>{money(info.points!.value)}</Figure>}
                    {draft && figure(info.deposit?.amount) > 0 && <Figure label={t('Deposit paid')}>{money(info.deposit!.amount)}</Figure>}
                </span>
                <Figure label={draft ? t('Paid now') : t('Paid')}>{money(draft ? totals?.paid : rounded(Math.max(figure(total) - figure(value('outstanding_amount')), 0), 3))}</Figure>
                <Figure label={t('Left to pay')}>{money(draft ? rounded(Math.max(left, 0), 3) : value('outstanding_amount'))}</Figure>
                <div role="status" className="flex-[1_1_130px] text-sm text-[#f7e3e6]">
                    {problem ?? (!editable ? '' : isSaved ? t('Submit posts it: stock and accounts change.') : t('Save keeps it as a draft. Nothing is posted yet.'))}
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
