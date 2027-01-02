import { Link } from '@inertiajs/react';
import { CheckIcon } from '@heroicons/react/24/outline';
import { useEffect, useState } from 'react';
import { type FormDesignProps, type Method, BOX, CARD, LABEL, LINK, PLAIN, TALL, BarButton, Card, Choices, Fact, Figure, Fold, Head, Labelled, Line, ManagerApproval, Minus, Money, NumberBox, Wrong, methodsIn, sameMethod } from './DesignParts';
import { CurrencyFields, DesignHead, ItemsCard, Owes, useSelling, useUnsaved, type Selling, type SellingInfo, type SellingScreen } from './SellingParts';
import DocInput from './DocInput';
import type { Row, Values } from '../pages/Documents/Form';
import { useT } from '../lib/i18n';
import { amount, blank, figure, rounded } from '../lib/numbers';
import type { DocFieldDef } from '../lib/types';

/**
 * The sales order's own form design (Aga, 2027-01-02): what the customer wants and by when, with a deposit if they pay
 * one; after it is submitted, how far it is and the next step. The fields and rules are the doc type's; the progress,
 * the deposit and what was made from it come from App\Selling\SalesOrderScreen, and every step is an action of
 * SalesOrderController.
 */

export type OrderScreen = SellingScreen & { methods: Method[] };

type Share = { percent: number; amount: string; of: string };
type Quantity = { qty: string; unit: string };
type Payment = { name: string; url: string | null; date: string; amount: string; method: string | null };

export type OrderInfo = SellingInfo & {
    deliverBy?: string | null;
    state?: 'draft' | 'to_deliver' | 'part' | 'to_invoice' | 'done' | 'closed' | 'cancelled';
    method?: number | null;
    /** Once submitted. */
    order?: {
        /** null: nothing in it is delivered. */
        delivered: Share | null;
        invoiced: Share;
        rows: { name: string; unit: string; goods: boolean; gift: boolean; qty: string; delivered: string; left: string; rate: string; amount: string; free: (Quantity & { left: string }) | null }[];
        left: Quantity[];
        leftFree: Quantity[];
        short: string | null;
        days: number | null;
        deliversWithNotes: boolean;
        toInvoice: boolean;
        /** Asked beside the next step when nothing says where the goods are; this user's usual one first. */
        warehouses: { id: number; name: string }[];
        quotation: { name: string; url: string | null } | null;
        deposit: (Payment & { left: string; usedOn: string[]; back: Payment | null }) | null;
        made: { type: 'delivery_note' | 'sales_invoice'; name: string; url: string | null; date: string; total: string; draft: boolean; status: string }[];
        closed: { reason: string | null; deposit: 'Use' | 'Keep' | 'Back' | null } | null;
        asksPin: boolean;
    } | null;
};
type Order = NonNullable<OrderInfo['order']>;

/** The fields this design places itself; any other (a custom field) shows under More options. */
const PLACED = new Set(
    (
        'name customer_id posting_date deliver_in delivery_date currency_id conversion_rate items total additional_discount_percentage discount_amount referral_code referral_discount net_total total_taxes grand_total ' +
        'status per_delivered per_billed sales_person_id base_grand_total total_qty remarks territory_id price_list_id set_warehouse_id approval_pin approved_by paid_now_method_id paid_now_amount closed_reason closed_deposit'
    ).split(' '),
);

type Props = FormDesignProps<OrderScreen, OrderInfo>;

const DONE = 'bg-[#e3f1e8] text-[#1f5c38]';
const GREY = 'bg-[#f0edec] text-[#5b5354]';
const BLUE = 'bg-[#e8eefa] text-[#1d4c91]';
const MAIN = 'min-h-11 rounded-[10px] bg-zanix-red px-4 text-[15px] font-semibold text-white hover:bg-zanix-deep-red disabled:opacity-50';

export default function SalesOrder(props: Props) {
    const { screen, info, document, fields, values, editable, errors, block, busy, can, act } = props;
    const t = useT();
    const s = useSelling(props, {
        onCurrency: (to) => pays && s.set('paid_now_method_id', sameMethod(screen.methods, to, company, figure(value('paid_now_method_id')))),
        onRate: (into) => {
            if (figure(value('paid_now_amount')) > 0) set('paid_now_amount', into(value('paid_now_amount')));
        },
    });
    const { patch, set, has, value, text, error, rows, field, currency, cur, changing, money, total, totals, approved, askPin, setStopped, isSaved, problem } = s;
    const state = info.state ?? 'draft';
    const order = info.order ?? null;
    const unsaved = useUnsaved(props);
    const pill = unsaved ?? {
        draft: [t('Draft'), BLUE],
        to_deliver: [t('To deliver'), GREY],
        part: [t('Part delivered'), BLUE],
        to_invoice: [t('To invoice'), GREY],
        done: [t('Done'), DONE],
        closed: [t('Closed'), GREY],
        cancelled: [t('Cancelled'), 'bg-zanix-blush/50 text-zanix-deep-red'],
    }[state];

    // ---- When they want it
    const posting = text('posting_date') || new Date().toISOString().slice(0, 10);
    const wanted = text('deliver_in') || (blank(value('delivery_date')) ? '' : 'On a date');
    const by = wanted === 'On a date' ? text('delivery_date') : (info.deliverBy ?? text('delivery_date'));
    const want = (when: string) => patch(when === 'On a date' ? { deliver_in: when, delivery_date: by || posting } : { deliver_in: when });

    // ---- The deposit
    const company = figure(value('company_id'));
    const methods = methodsIn(screen.methods, currency, company);
    const pays = !blank(value('paid_now_method_id')) || !blank(value('paid_now_amount'));
    const noMethod = t('No payment method takes :currency. Add one under Accounting, Payment Methods.', { currency: cur.code });
    const payDeposit = (yes: boolean) => {
        if (yes === pays) return;
        const method = (methods.find((m) => m.id === info.method) ?? methods[0])?.id;
        if (yes && !method) return setStopped(noMethod);
        patch(yes ? { paid_now_method_id: method!, paid_now_amount: '0' } : { paid_now_method_id: null, paid_now_amount: null });
    };
    const deposit = pays ? figure(value('paid_now_amount')) : 0;
    const share = figure(total) > 0 && deposit > 0 ? rounded((deposit / figure(total)) * 100, 1) : null;

    // ---- Saving, then submitting
    const missing = (): string | null => {
        if (blank(value('customer_id'))) return t('Choose a customer first.');
        if (rows.length === 0) return t('Add at least one item first.');
        if (changing) return t('Type the exchange rate first.');
        if (wanted === 'On a date' && by === '') return t('Choose the day the customer wants the goods.');
        if (wanted === 'On a date' && by < posting) return t("The delivery date can't be before the order date.");
        if (pays && blank(value('paid_now_method_id'))) return methods.length > 0 ? t('Choose the payment method.') : noMethod;
        if (pays && deposit <= 0) return t('Type the deposit, or choose "No".');
        return null;
    };
    const save = (extra: Values = {}) => {
        const why = missing();
        setStopped(why);
        if (!why) props.save(extra);
    };
    const submit = () => {
        if (!isSaved) return setStopped(missing() ?? t('Save it first, then submit.'));
        if (askPin) return setStopped(t('A manager must approve it first.'));
        props.submit?.();
    };

    // ---- More options
    const shownExtra = (f: DocFieldDef) => {
        if (f.name === 'company_id') return screen.uses.companies || !!error('company_id');
        if (['tax_template_id', 'taxes'].includes(f.name)) return screen.uses.taxes || !blank(values[f.name]);
        if (!editable && blank(values[f.name])) return false;
        return f.type !== 'table' || editable || ((values[f.name] as Row[] | undefined) ?? []).length > 0;
    };
    const extra = fields.filter((f) => !PLACED.has(f.name) && shownExtra(f));
    const [more, setMore] = useState(false);
    const marked = Object.keys(errors).map((k) => k.replace(/^values\./, '').split('.')[0]).join('|');
    useEffect(() => {
        if (marked.split('|').some((n) => ['set_warehouse_id', 'price_list_id', 'sales_person_id', 'remarks', 'territory_id', ...extra.map((f) => f.name)].includes(n))) setMore(true);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [marked]);
    const hasMore = editable || !!order || ['set_warehouse_id', 'price_list_id', 'sales_person_id', 'remarks', 'territory_id'].some((n) => !blank(value(n))) || extra.length > 0;
    const moreOptions = hasMore && (
        <Fold title={t('More options')} detail={[has.set_warehouse_id && screen.uses.warehouses && (info.warehouse ?? t('Warehouse')), has.price_list_id && (info.priceList ?? t('Price list')), has.sales_person_id && (props.linkLabel('sales_person_id', value('sales_person_id')) ?? t('Sales person')), has.remarks && t('Note')].filter(Boolean).join(' · ')} open={more} onToggle={() => setMore(!more)}>
            <div className="flex flex-wrap items-start gap-3">
                {screen.uses.warehouses && field('set_warehouse_id', { label: t('Goods leave from'), className: 'min-w-0 flex-[1_1_200px]', placeholder: info.warehouse ?? undefined })}
                {field('price_list_id', { className: 'min-w-0 flex-[1_1_200px]', placeholder: info.priceList ?? undefined })}
                {screen.uses.territories && field('territory_id', { label: t('Territory, from the customer'), className: 'min-w-0 flex-[1_1_200px]' })}
                {screen.uses.salesPersons && field('sales_person_id', { className: 'min-w-0 flex-[1_1_200px]', placeholder: t('None') })}
                {field('remarks', { label: t('Note on the order'), className: 'min-w-0 basis-full', placeholder: t('Optional') })}
            </div>
            {extra.length > 0 && (
                <div className="grid gap-4 border-t border-zanix-line pt-4 sm:grid-cols-2">
                    {extra.map((f) => (
                        <div key={f.name} className={f.type === 'table' || f.type === 'text' ? 'sm:col-span-full' : undefined}>
                            {block(f)}
                        </div>
                    ))}
                </div>
            )}
        </Fold>
    );

    const message = {
        draft: isSaved ? (pays ? t('Submitting confirms the order and records the deposit.') : t('Submitting confirms the order.')) : pays ? t('The deposit is recorded when you submit.') : t('An order does not change stock or money.'),
        to_deliver: order?.deposit ? t('Confirmed, and the deposit is recorded.') : t('Confirmed. Nothing is delivered yet.'),
        part: '',
        to_invoice: '',
        done: '',
        closed: t('This order is closed.'),
        cancelled: '',
    }[state];
    const stillOwed = editable ? pays : !!order?.deposit && !order.closed && order.invoiced.percent === 0;
    const given = editable ? deposit : figure(order?.deposit?.amount);

    return (
        <div className="flex flex-col gap-5">
            <DesignHead props={props} title={document ? t('Order :name', { name: document.title }) : t('New order')} pill={pill} />

            {order && <Progress order={order} state={state} code={cur.code} money={money} busy={busy} can={can} act={act} error={errors['data.warehouse']} />}

            <div className={props.summary ? 'grid gap-5 xl:grid-cols-[minmax(0,1fr)_280px]' : undefined}>
                <div className="flex min-w-0 flex-col gap-5">
                    {order ? (
                        <>
                            <Ordered props={props} s={s} order={order} by={by} />
                            {(order.deposit || order.made.length > 0) && <Made order={order} code={cur.code} />}
                            {can.includes('closeOrder') && <CloseOrder order={order} code={cur.code} money={money} methods={methods} reasons={has.closed_reason?.options ?? []} usual={info.method ?? null} errors={errors} busy={busy} act={act} />}
                        </>
                    ) : (
                        <>
                            <section className={`${CARD} flex flex-col gap-3.5`}>
                                <div className="flex flex-wrap items-start gap-4">
                                    <Labelled label={has.customer_id?.label ?? t('Customer')} htmlFor="f-customer_id" error={error('customer_id')} className="min-w-0 flex-[1_1_240px]">
                                        {editable && has.customer_id ? (
                                            <DocInput id="f-customer_id" field={has.customer_id} value={value('customer_id')} linkLabel={props.linkLabel('customer_id', value('customer_id'))} disabled={false} invalid={!!error('customer_id')}
                                                placeholder={t('Name or phone')} look={TALL} search={props.search(has.customer_id)} onChange={(v) => s.change('customer_id', v)} />
                                        ) : (
                                            <span id="f-customer_id" className="flex min-h-11 items-center text-[15px]">
                                                {props.linkLabel('customer_id', value('customer_id')) ?? info.customer?.name ?? '—'}
                                            </span>
                                        )}
                                    </Labelled>
                                    {field('posting_date', { className: 'flex-[0_1_175px]' })}
                                    <CurrencyFields props={props} s={s} />
                                </div>
                                <Owes props={props} s={s} />
                                {has.deliver_in && editable ? (
                                    <div className="flex flex-col gap-2">
                                        <Choices label={t('When do they want it?')}>
                                            {(has.deliver_in.options ?? []).map((o) => (
                                                <Card key={o.value} on={wanted === o.value} onClick={() => want(String(o.value))} title={o.label} />
                                            ))}
                                        </Choices>
                                        <div className="flex flex-wrap items-center gap-3 text-[15px] text-zanix-graphite">
                                            {wanted === 'On a date' ? (
                                                <input id="f-delivery_date" type="date" aria-label={t('Deliver on')} className={`${BOX} min-h-[46px] max-w-60 px-3.5`} min={posting} value={text('delivery_date')} onChange={(e) => patch({ deliver_in: 'On a date', delivery_date: e.target.value || null })} />
                                            ) : (
                                                by && <span>{t('By :date', { date: by })}</span>
                                            )}
                                        </div>
                                        {(error('delivery_date') ?? error('deliver_in')) && <Wrong>{error('delivery_date') ?? error('deliver_in')}</Wrong>}
                                    </div>
                                ) : (
                                    by && <p className="text-[15px] text-zanix-graphite">{t('Deliver by :date', { date: by })}</p>
                                )}
                            </section>

                            <ItemsCard props={props} s={s} doctype="sales_order" words={{ whole: t('Discount on the whole order'), percent: t('Discount percent on the whole order'), amount: t('Discount amount on the whole order'), part: (amount) => t('whole order :amount', { amount }) }} />

                            {has.paid_now_method_id && (editable || pays) && (
                                <section className={`${CARD} flex flex-col gap-3.5`}>
                                    <div>
                                        <h2 className="text-lg font-semibold">{editable ? t('Are they paying a deposit?') : t('Their deposit')}</h2>
                                        <p className="text-[15px] text-zanix-graphite">{t('Part of the price, paid before the goods arrive.')}</p>
                                    </div>
                                    {editable ? (
                                        <>
                                            <div role="group" aria-label={t('Are they paying a deposit?')} className="flex flex-wrap gap-3">
                                                <Card on={!pays} onClick={() => payDeposit(false)} title={t('No')} />
                                                <Card on={pays} onClick={() => payDeposit(true)} title={t('Yes')} />
                                            </div>
                                            {pays && (
                                                <div className="flex flex-wrap items-start gap-[18px]">
                                                    <Labelled label={t('Deposit, :currency', { currency: cur.code })} htmlFor="f-paid_now_amount" error={error('paid_now_amount')} note={share && t(':percent% of the order', { percent: share })} className="max-w-[300px] flex-[1_1_200px]">
                                                        <NumberBox id="f-paid_now_amount" look={TALL} value={deposit === 0 ? '' : text('paid_now_amount')} placeholder="0" onChange={(v) => set('paid_now_amount', v || '0')} invalid={!!error('paid_now_amount')} />
                                                    </Labelled>
                                                    <div className="min-w-0 flex-[3_1_420px]">
                                                        <Choices label={t('Payment method')}>
                                                            {methods.map((m) => (
                                                                <Card key={m.id} on={m.id === figure(value('paid_now_method_id'))} onClick={() => set('paid_now_method_id', m.id)} title={m.name} detail={m.account} />
                                                            ))}
                                                        </Choices>
                                                        {methods.length === 0 && <p className="mt-2 text-sm text-zanix-late">{noMethod}</p>}
                                                        {error('paid_now_method_id') && <Wrong>{error('paid_now_method_id')}</Wrong>}
                                                    </div>
                                                    <p className="basis-full text-sm text-zanix-graphite">{t('It comes off their invoice. Until then it stays on their account as credit.')}</p>
                                                </div>
                                            )}
                                        </>
                                    ) : (
                                        <div className="grid gap-4 sm:grid-cols-3">
                                            <Fact label={t('Their deposit')}>
                                                <Money code={cur.code} value={text('paid_now_amount')} />
                                            </Fact>
                                            <Fact label={t('Payment method')}>{props.linkLabel('paid_now_method_id', value('paid_now_method_id')) ?? '—'}</Fact>
                                        </div>
                                    )}
                                </section>
                            )}
                        </>
                    )}
                    {moreOptions}
                </div>
                {props.summary}
            </div>

            {askPin && has.approval_pin && (
                <ManagerApproval title={t('A manager must approve this order')} reasons={info.approval!.reasons} error={error('approval_pin')} busy={busy} onApprove={(pin) => (pin ? save({ approval_pin: pin }) : setStopped(t('Type the manager PIN first.')))} />
            )}
            {approved && editable && <div className={`rounded-xl px-5 py-3 font-medium ${DONE}`}>{t('Approved by :name. Changing the items asks again.', { name: props.approvedBy! })}</div>}

            <aside aria-label={t('Total and next step')} className="sticky bottom-2 z-10 flex flex-wrap items-center gap-x-[18px] gap-y-3 rounded-[14px] bg-zanix-wine px-4 py-3 text-white sm:bottom-4 sm:px-5 sm:py-3.5">
                <Figure label={t('Total')} large>
                    {cur.code} {money(total)}
                </Figure>
                <span className="contents max-sm:hidden">
                    <Figure label={t('Discounts')}>{figure(totals?.discounts) > 0 ? `−${money(totals?.discounts)}` : '0'}</Figure>
                    <Figure label={t('Deliver by')}>{by || '—'}</Figure>
                </span>
                {stillOwed && (
                    <>
                        <Figure label={t('Their deposit')}>{money(given)}</Figure>
                        <Figure label={t('Left to pay')}>{money(rounded(Math.max(figure(total) - given, 0), 3))}</Figure>
                    </>
                )}
                <div role="status" className="flex-[1_1_130px] text-sm text-[#f7e3e6]">
                    {problem ?? message}
                </div>
                <div className="ms-auto flex flex-wrap gap-2.5">
                    {editable && !isSaved && (
                        <>
                            <BarButton main onClick={() => save()} disabled={busy}>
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
                                <BarButton main onClick={submit} disabled={busy}>
                                    {t('2. Submit')}
                                </BarButton>
                            )}
                        </>
                    )}
                    {!editable && (
                        <>
                            {can.includes('changeOrder') && (
                                <BarButton onClick={() => act('changeOrder')} disabled={busy}>
                                    {t('Change the order')}
                                </BarButton>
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

const listed = (quantities: Quantity[], money: (v: unknown) => string) => quantities.map((q) => `${money(q.qty)} ${q.unit}`.trim()).join(' + ');

/** How much is delivered and invoiced, and what to do next. */
function Progress({ order, state, code, money, busy, can, act, error }: { order: Order; state: string; code: string; money: (v: unknown) => string; busy: boolean; error?: string } & Pick<Props, 'can' | 'act'>) {
    const t = useT();
    const open = (type: string) => order.made.find((m) => m.type === type && m.draft && m.url);
    const [delivery, invoice] = [open('delivery_note'), open('sales_invoice')];
    const started = (order.delivered?.percent ?? 0) > 0;
    const left = [listed(order.left, money), order.leftFree.length > 0 ? t(':quantity free', { quantity: listed(order.leftFree, money) }) : ''].filter(Boolean).join(' + ');
    const [title, detail, late] =
        state === 'closed'
            ? [t('This order is closed'), [order.closed?.reason && `${order.closed.reason}.`, left && t(':quantity will not be delivered.', { quantity: left }), order.deposit && kept(order, code, money, t)].filter(Boolean).join(' '), false]
            : state === 'done'
              ? [t('This order is done'), order.delivered ? t('All of it is delivered and invoiced.') : t('All of it is invoiced.'), false]
              : left
                ? [
                      t(':quantity still to deliver', { quantity: left }),
                      [
                          order.short ? (started ? t('There is not enough :item in stock.', { item: order.short }) : t('There is not enough :item in stock. Buy more before the delivery, or deliver a part now.', { item: order.short })) : t('Everything is in stock, so you can deliver it now.'),
                          order.days !== null && (order.days < 0 ? t(order.days === -1 ? 'It is 1 day late.' : 'It is :count days late.', { count: -order.days }) : order.days === 0 ? t('Promised today.') : order.days === 1 ? t('Promised tomorrow.') : t('Promised in :count days.', { count: order.days })),
                      ].filter(Boolean).join(' '),
                      !!order.short || (order.days ?? 0) < 0,
                  ]
                : order.delivered
                  ? [t('All of it is delivered'), t('The invoice is next.'), false]
                  : [t('Nothing in this order needs a delivery'), t('The invoice is next.'), false];

    const steps: { key: string; label: string; url?: string; first: boolean }[] = [];
    if (invoice) steps.push({ key: 'invoice', label: t('Open invoice :name', { name: invoice.name }), url: invoice.url!, first: true });
    else if (can.includes('invoiceDelivered')) steps.push({ key: 'invoiceDelivered', label: t('Invoice what was delivered'), first: true });
    else if (can.includes('makeInvoice')) steps.push({ key: 'makeInvoice', label: order.invoiced.percent > 0 ? t('Invoice the rest') : t('Make the invoice'), first: !order.deliversWithNotes || !left });
    if (delivery && state !== 'closed') steps.push({ key: 'delivery', label: t('Open delivery :name', { name: delivery.name }), url: delivery.url!, first: false });
    else if (order.deliversWithNotes && can.includes('makeDeliveryNote')) steps.push({ key: 'makeDeliveryNote', label: started ? t('Deliver the rest') : t('Deliver it'), first: false });
    const [warehouse, setWarehouse] = useState('');
    const from = order.warehouses.length > 1 && steps.some((step) => step.key === 'makeDeliveryNote' || (step.key === 'makeInvoice' && !order.deliversWithNotes)) ? order.warehouses : [];
    // One step stands out: what was delivered is invoiced first, else the goods go out.
    const main = (steps.find((step) => step.first) ?? steps[steps.length - 1])?.key;

    return (
        <section aria-label={t('How far it is')} className={`${CARD} flex flex-col gap-4`}>
            <div className="flex flex-wrap gap-x-8 gap-y-4">
                {order.delivered && <Bar label={t('Delivered :percent%', { percent: order.delivered.percent })} share={order.delivered} code={code} />}
                <Bar label={t('Invoiced :percent%', { percent: order.invoiced.percent })} share={order.invoiced} code={code} />
            </div>
            <div className={`flex flex-wrap gap-x-5 gap-y-3 border-t border-zanix-line pt-4 ${from.length > 0 ? 'items-end' : 'items-center'}`}>
                <div className="flex-[1_1_260px]">
                    <h2 className="font-semibold">{title}</h2>
                    <p className={`text-sm ${late ? 'text-zanix-late' : 'text-zanix-graphite'}`}>{detail}</p>
                </div>
                {from.length > 0 && (
                    <Labelled label={t('Goods leave from')} htmlFor="next-warehouse" error={error} className="w-full max-w-60">
                        <select id="next-warehouse" className={TALL} value={warehouse || String(from[0].id)} onChange={(e) => setWarehouse(e.target.value)}>
                            {from.map((w) => (
                                <option key={w.id} value={w.id}>
                                    {w.name}
                                </option>
                            ))}
                        </select>
                    </Labelled>
                )}
                {steps.map((step) =>
                    step.url ? (
                        <Link key={step.key} href={step.url} className={`${step.key === main ? MAIN : PLAIN} inline-flex items-center`}>
                            {step.label}
                        </Link>
                    ) : (
                        <button key={step.key} type="button" className={step.key === main ? MAIN : PLAIN} disabled={busy} onClick={() => act(step.key, from.length > 0 && step.key !== 'invoiceDelivered' ? { warehouse: warehouse || String(from[0].id) } : {})}>
                            {step.label}
                        </button>
                    ),
                )}
                {can.includes('openAgain') && (
                    <button type="button" className={PLAIN} disabled={busy} onClick={() => act('openAgain')}>
                        {t('Open it again')}
                    </button>
                )}
            </div>
        </section>
    );
}

/** What became of a closed order's deposit. */
function kept(order: Order, code: string, money: (v: unknown) => string, t: ReturnType<typeof useT>): string {
    const { back, left, usedOn } = order.deposit!;
    if (back) return t('The deposit of :amount was given back.', { amount: `${code} ${money(back.amount)}` });
    if (order.closed?.deposit === 'Use') return figure(left) > 0 ? t('The deposit comes off the invoice.') : t('The deposit was used on :names.', { names: usedOn.join(', ') });
    return figure(left) > 0 ? t('The deposit of :amount stays as their credit.', { amount: `${code} ${money(left)}` }) : '';
}

function Bar({ label, share, code }: { label: string; share: Share; code: string }) {
    const t = useT();
    return (
        <div className="min-w-0 flex-[1_1_280px]">
            <div className="flex flex-wrap items-baseline justify-between gap-x-4">
                <span className="font-semibold">{label}</span>
                <span className="text-sm text-zanix-graphite">
                    {t(':count of :total', { count: `${code} ${amount(share.amount)}`, total: `${code} ${amount(share.of)}` })}
                </span>
            </div>
            <div aria-hidden="true" className="mt-2 h-2.5 overflow-hidden rounded-full bg-[#ebe7e6]">
                <div className={`h-full rounded-full ${share.percent >= 100 ? 'bg-[#2e7d4f]' : 'bg-zanix-red'}`} style={{ width: `${share.percent}%` }} />
            </div>
        </div>
    );
}

/** What was ordered: who, when, and each item with what is left of it. */
function Ordered({ props, s, order, by }: { props: Props; s: Selling; order: Order; by: string }) {
    const t = useT();
    const { info, screen } = props;
    const { value, text, money, cur, total, totals } = s;
    const open = !order.closed;
    const cell = 'border-b border-[#eeeae9] py-2.5 pe-2 align-top';

    return (
        <section className={`${CARD} flex flex-col gap-4`}>
            <div className="grid grid-cols-2 gap-4 sm:grid-cols-3 xl:grid-cols-6">
                <Fact label={t('Customer')}>{info.customer?.name ?? props.linkLabel('customer_id', value('customer_id')) ?? '—'}</Fact>
                <Fact label={t('Order date')}>{text('posting_date')}</Fact>
                <Fact label={t('Deliver by')}>{by || '—'}</Fact>
                {screen.uses.warehouses && info.warehouse && <Fact label={t('From')}>{info.warehouse}</Fact>}
                {order.quotation && <Fact label={t('Quotation')}>{order.quotation.url ? <Link href={order.quotation.url} className="text-zanix-red hover:underline">{order.quotation.name}</Link> : order.quotation.name}</Fact>}
                {order.deposit && (
                    <Fact label={t('Deposit paid')}>
                        <Money code={cur.code} value={order.deposit.amount} />
                    </Fact>
                )}
            </div>
            <div className="relative overflow-x-auto">
                <table aria-label={t('Items')} className="w-full min-w-[640px] text-[15px] tabular-nums">
                    <thead>
                        <tr className="border-b border-zanix-bar">
                            <Head>{t('Item')}</Head>
                            <Head end>{t('Ordered')}</Head>
                            <Head end>{t('Delivered')}</Head>
                            <Head end>{t('Left')}</Head>
                            <Head end>{t('Price, :currency', { currency: cur.code })}</Head>
                            <Head end>{t('Total, :currency', { currency: cur.code })}</Head>
                        </tr>
                    </thead>
                    <tbody>
                        {order.rows.map((r, i) => (
                            <tr key={i}>
                                <th scope="row" className={`${cell} text-start font-normal`}>
                                    <span className="block font-medium">{r.name}</span>
                                    {r.free && <span className="block text-[13px] text-[#1f5c38]">{open && figure(r.free.left) > 0 ? t(':count :unit more are free, :left left', { count: money(r.free.qty), unit: r.free.unit, left: money(r.free.left) }) : t(':count :unit more are free', { count: money(r.free.qty), unit: r.free.unit })}</span>}
                                    {r.gift && <span className="block text-[13px] text-[#1f5c38]">{t('Free')}</span>}
                                </th>
                                <td className={`${cell} text-end whitespace-nowrap`}>
                                    {money(r.qty)} <span className="text-[13px] text-zanix-graphite">{r.unit}</span>
                                </td>
                                <td className={`${cell} text-end`}>{r.goods ? money(r.delivered) : '—'}</td>
                                <td className={`${cell} text-end ${open && figure(r.left) > 0 ? 'font-semibold text-zanix-late' : ''}`}>{r.goods ? (open ? money(r.left) : '0') : '—'}</td>
                                <td className={`${cell} text-end`}>{money(r.rate)}</td>
                                <td className={`${cell} text-end font-semibold`}>{money(r.amount)}</td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>
            <div className="flex flex-wrap items-start justify-between gap-x-8 gap-y-3">
                <span className="text-[15px] text-zanix-graphite">{order.rows.length === 1 ? t('1 item') : t(':count items', { count: order.rows.length })}</span>
                <div className="flex w-full flex-col gap-2.5 sm:w-[340px]">
                    {figure(totals?.discounts) > 0 && <Line label={t('Total discounts')} value={<Minus value={totals?.discounts} />} />}
                    {figure(value('total_taxes')) !== 0 && <Line label={t('Taxes')} value={money(value('total_taxes'))} />}
                    <div className="flex items-baseline justify-between gap-4 border-t border-[#a39897] pt-2.5">
                        <span>{t('Total, :currency', { currency: cur.code })}</span>
                        <bdi dir="ltr" id="f-grand_total" className="text-xl font-semibold tabular-nums">
                            {money(total)}
                        </bdi>
                    </div>
                    {props.inWords && <p className="text-sm italic text-zanix-graphite">{props.inWords}</p>}
                </div>
            </div>
        </section>
    );
}

/** The money and the documents that belong to it, each a line that opens it. */
function Made({ order, code }: { order: Order; code: string }) {
    const t = useT();
    const { deposit, closed } = order;
    const waiting = closed?.deposit === 'Use' ? t('Comes off the invoice') : closed?.deposit ? t('Stays as their credit') : t('Comes off the first invoice');
    const line = (key: string, name: string, url: string | null, date: string, amount: string, about: string | null, says: string) => (
        <div key={key} className="grid grid-cols-2 items-center gap-x-4 gap-y-0.5 border-t border-[#eeeae9] py-2.5 text-[15px] sm:grid-cols-[1.6fr_0.7fr_1.2fr_1.2fr]">
            {url ? <Link href={url} className={`${LINK} !min-h-0`}>{name}</Link> : <span className="font-medium">{name}</span>}
            <span className="text-zanix-graphite max-sm:text-end">{date}</span>
            <span>
                <Money code={code} value={amount} />
                {about && `, ${about}`}
            </span>
            <span className="text-zanix-graphite max-sm:text-end">{says}</span>
        </div>
    );

    return (
        <section className={`${CARD} flex flex-col gap-2`}>
            <h2 className="text-lg font-semibold">{t('Deposit, deliveries and invoices')}</h2>
            <div>
                {deposit && line('deposit', t('Deposit :name', { name: deposit.name }), deposit.url, deposit.date, deposit.amount, deposit.method, deposit.usedOn.length > 0 ? t('Used on :names', { names: deposit.usedOn.join(', ') }) : deposit.back ? t('Given back') : waiting)}
                {deposit?.back && line('back', t('Payment :name', { name: deposit.back.name }), deposit.back.url, deposit.back.date, deposit.back.amount, deposit.back.method, t('Given back to the customer'))}
                {order.made.map((m) => line(m.type + m.name, t(m.type === 'delivery_note' ? 'Delivery :name' : 'Invoice :name', { name: m.name }), m.url, m.date, m.total, null, m.status))}
            </div>
        </section>
    );
}

/** The customer doesn't want the rest: what happens to the deposit, and why. */
function CloseOrder({ order, code, money, methods, reasons, usual, errors, busy, act }: { order: Order; code: string; money: (v: unknown) => string; methods: Method[]; reasons: NonNullable<DocFieldDef['options']>; usual: number | null; errors: Record<string, string>; busy: boolean; act: Props['act'] }) {
    const t = useT();
    const [asking, setAsking] = useState(false);
    const [deposit, setDeposit] = useState<'Use' | 'Keep' | 'Back' | null>(null);
    const [method, setMethod] = useState(String((methods.find((m) => m.id === usual) ?? methods[0])?.id ?? ''));
    const [pin, setPin] = useState('');
    const [reason, setReason] = useState('');
    const [wrong, setWrong] = useState<string | null>(null);
    const left = figure(order.deposit?.left);
    const said = errors['data.deposit'] ?? errors['data.reason'];
    const choose = (what: 'Use' | 'Keep' | 'Back') => (setDeposit(what), setWrong(null));
    const close = () => {
        const why = left > 0 && !deposit ? t('Choose what happens to the deposit.') : deposit === 'Back' && order.asksPin && pin.trim() === '' ? t('Type the manager PIN first.') : null;
        setWrong(why);
        if (!why) act('closeOrder', { reason: reason || null, ...(left > 0 ? { deposit, ...(deposit === 'Back' ? { method, pin: pin || null } : {}) } : {}) });
    };

    if (!asking)
        return (
            <section className={`${CARD} flex flex-wrap items-center justify-between gap-3`}>
                <span className="text-[15px] text-zanix-graphite">{t('Does the customer not want the rest?')}</span>
                <button type="button" className={PLAIN} onClick={() => setAsking(true)}>
                    {t('Close the order')}
                </button>
            </section>
        );

    return (
        <section className={`${CARD} flex flex-col gap-4`}>
            <div>
                <h2 className="text-lg font-semibold">{t('Close this order?')}</h2>
                <p className="text-[15px] text-zanix-graphite">{t('The goods that are left will not be delivered. What was delivered stays.')}</p>
            </div>
            {left > 0 && (
                <div role="group" aria-label={t('What happens to the deposit?')} className="flex flex-col gap-2">
                    <div className={LABEL}>{t('They paid a deposit, and :amount of it is left. What happens to it?', { amount: `${code} ${money(order.deposit!.left)}` })}</div>
                    <div className="flex flex-wrap gap-3">
                        {order.toInvoice && <Card on={deposit === 'Use'} onClick={() => choose('Use')} title={t('Use it on the invoice')} detail={t('For the goods they already have')} />}
                        <Card on={deposit === 'Keep'} onClick={() => choose('Keep')} title={t('Keep it as credit')} detail={t('For their next order')} />
                        <Card on={deposit === 'Back'} onClick={() => choose('Back')} title={t('Give it back')} detail={order.asksPin ? t('A manager must approve it') : null} />
                    </div>
                </div>
            )}
            {deposit === 'Back' && (
                <div className="flex flex-wrap items-start gap-3">
                    <Labelled label={t('Pay it from')} htmlFor="close-method" error={errors['data.method']} className="w-full max-w-72">
                        <select id="close-method" className={TALL} value={method} onChange={(e) => setMethod(e.target.value)}>
                            {methods.map((m) => (
                                <option key={m.id} value={m.id}>
                                    {m.account ? `${m.name} · ${m.account}` : m.name}
                                </option>
                            ))}
                        </select>
                    </Labelled>
                    {order.asksPin && (
                        <Labelled label={t('Manager PIN')} htmlFor="close-pin" error={errors['data.pin']} className="w-full max-w-44">
                            <input id="close-pin" type="password" autoComplete="off" inputMode="numeric" className={TALL} value={pin} onChange={(e) => (setPin(e.target.value), setWrong(null))} />
                        </Labelled>
                    )}
                </div>
            )}
            <div className="flex flex-wrap items-end gap-3">
                <Labelled label={t('Why?')} htmlFor="close-reason" className="w-full max-w-72">
                    <select id="close-reason" className={TALL} value={reason} onChange={(e) => setReason(e.target.value)}>
                        <option value="">{t('Not said')}</option>
                        {reasons.map((o) => (
                            <option key={o.value} value={o.value}>
                                {o.label}
                            </option>
                        ))}
                    </select>
                </Labelled>
                <button type="button" className={MAIN} disabled={busy} onClick={close}>
                    {t('Yes, close it')}
                </button>
                <button type="button" className={PLAIN} onClick={() => setAsking(false)}>
                    {t('Keep it open')}
                </button>
            </div>
            {(wrong ?? said) && (
                <div role="alert">
                    <Wrong>{wrong ?? said}</Wrong>
                </div>
            )}
        </section>
    );
}
