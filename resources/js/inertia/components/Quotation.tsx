import { Link } from '@inertiajs/react';
import { CheckIcon } from '@heroicons/react/24/outline';
import { useEffect, useState } from 'react';
import { type FormDesignProps, BOX, CARD, LINK, PLAIN, TALL, BarButton, Card, Choices, Figure, Fold, Labelled, ManagerApproval, Wrong } from './DesignParts';
import { CurrencyFields, DesignHead, ItemsCard, Owes, useSelling, useUnsaved, type SellingInfo, type SellingScreen } from './SellingParts';
import DocInput from './DocInput';
import type { Row, Values } from '../pages/Documents/Form';
import { useT } from '../lib/i18n';
import { blank, figure } from '../lib/numbers';
import type { DocFieldDef } from '../lib/types';

/**
 * The quotation's own form design (Aga, 2027-01-02): the offer, and after it is submitted one question, "Did the
 * customer say yes?". The fields and rules are the doc type's; where the offer stands, the stock and what was made
 * from it come from App\Selling\QuotationScreen, and every step is an action of QuotationController.
 */

export type QuotationScreen = SellingScreen;

export type QuotationInfo = SellingInfo & {
    validTill?: string | null;
    state?: 'draft' | 'waiting' | 'expired' | 'yes' | 'no' | 'done' | 'cancelled';
    made?: { type: 'sales_order' | 'sales_invoice'; name: string; url: string | null; draft: boolean }[];
    /** Asked beside "Make the invoice" when nothing says where the goods are; this user's usual one first. */
    warehouses?: { id: number; name: string }[];
};

/** The fields this design places itself; any other (a custom field) shows under More options. */
const PLACED = new Set(
    (
        'name customer_id new_customer_name new_customer_phone posting_date valid_for valid_till currency_id conversion_rate items total additional_discount_percentage discount_amount referral_code referral_discount ' +
        'net_total total_taxes grand_total status refused_reason sales_person_id base_grand_total total_qty remarks territory_id price_list_id approval_pin approved_by'
    ).split(' '),
);

type Props = FormDesignProps<QuotationScreen, QuotationInfo>;

const DONE = 'bg-[#e3f1e8] text-[#1f5c38]';
const GREY = 'bg-[#f0edec] text-[#5b5354]';
const AMBER = 'bg-[#fff0d9] text-zanix-late';
const MAIN = 'min-h-11 rounded-[10px] bg-zanix-red px-4 text-[15px] font-semibold text-white hover:bg-zanix-deep-red disabled:opacity-50';
const NOTICE = 'flex flex-wrap items-center gap-x-5 gap-y-3 rounded-xl bg-[#fff4e2] px-5 py-4';

export default function Quotation(props: Props) {
    const { screen, info, document, fields, values, editable, errors, block, busy, can, act } = props;
    const t = useT();
    const s = useSelling(props);
    const { patch, set, has, value, text, error, rows, field, cur, changing, money, total, totals, approved, askPin, setStopped, isSaved, problem } = s;
    const state = info.state ?? 'draft';
    const made = info.made ?? [];
    const unsaved = useUnsaved(props);
    const pill = unsaved ?? {
        draft: [t('Draft'), 'bg-[#e8eefa] text-[#1d4c91]'],
        waiting: [t('Waiting for the customer'), GREY],
        expired: [t('Expired'), AMBER],
        yes: [t('Said yes'), DONE],
        no: [t('Said no'), GREY],
        done: [made.some((m) => m.type === 'sales_invoice' && !m.draft) ? t('Invoiced') : t('Ordered'), DONE],
        cancelled: [t('Cancelled'), 'bg-zanix-blush/50 text-zanix-deep-red'],
    }[state];

    // ---- Who it is for: a customer, or someone who isn't one yet.
    const newcomer = blank(value('customer_id')) ? text('new_customer_name') : '';
    const who = newcomer || (props.linkLabel('customer_id', value('customer_id')) ?? info.customer?.name ?? '');
    const pickCustomer = (id: string | null) => (props.change('customer_id', id), patch({ new_customer_name: null, new_customer_phone: null }));

    // ---- How long it is good for
    const posting = text('posting_date') || new Date().toISOString().slice(0, 10);
    const validFor = text('valid_for') || (blank(value('valid_till')) ? '' : 'On a date');
    const until = validFor === 'On a date' ? text('valid_till') : (info.validTill ?? text('valid_till'));
    const goodFor = (how: string) => patch(how === 'On a date' ? { valid_for: how, valid_till: until || posting } : { valid_for: how });

    // ---- The customer's answer
    const [answer, setAnswer] = useState<'yes' | 'no' | null>(null);
    const says = answer ?? (state === 'yes' ? 'yes' : null);
    const [phone, setPhone] = useState('');
    const [reason, setReason] = useState('');
    const [warehouse, setWarehouse] = useState('');
    const asksPhone = newcomer !== '' && blank(value('new_customer_phone'));
    // A phone that is already another customer's is asked again.
    const phoneWrong = errors['data.phone'];
    const sayYes = () => {
        setAnswer('yes');
        if (state !== 'yes' && !asksPhone && !phoneWrong) act('saidYes');
    };
    const short = (info.rows ?? []).find((r) => r.short)?.item?.name;
    const open = (type: string) => made.find((m) => m.type === type && m.draft);
    const from = (info.warehouses ?? []).length > 1 ? info.warehouses! : [];
    const refusedFor = has.refused_reason?.options?.find((o) => o.value === value('refused_reason'))?.label;

    // ---- Saving, then submitting
    const missing = (): string | null => {
        if (blank(value('customer_id')) && !newcomer) return t('Choose a customer first.');
        if (rows.length === 0) return t('Add at least one item first.');
        if (changing) return t('Type the exchange rate first.');
        if (validFor === 'On a date' && (until === '' || until < posting)) return t('The offer must end after its date.');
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
        if (marked.split('|').some((n) => ['price_list_id', 'sales_person_id', 'remarks', 'territory_id', ...extra.map((f) => f.name)].includes(n))) setMore(true);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [marked]);

    const message = {
        draft: isSaved ? t('Submitting locks the prices, so you can give it to the customer.') : t('A quotation does not change stock or money.'),
        waiting: t('Waiting for the customer. Nothing leaves your stock.'),
        expired: t("Renew it, or use today's prices."),
        yes: t('Make the invoice or the order next.'),
        no: t('This quotation is closed.'),
        done: '',
        cancelled: '',
    }[state];

    return (
        <div className="flex flex-col gap-5">
            <DesignHead props={props} title={document ? t('Quotation :name', { name: document.title }) : t('New quotation')} pill={pill} />

            {(state === 'yes' || (state === 'waiting' && can.includes('saidYes'))) && (
                <section className={`${CARD} flex flex-col gap-4`}>
                    <h2 className="text-lg font-semibold">{state === 'yes' ? t('The customer said yes') : t('Did the customer say yes?')}</h2>
                    {can.includes('saidNo') && (
                        <div role="group" aria-label={t('Did the customer say yes?')} className="flex flex-wrap gap-3">
                            <Card on={says === 'yes'} onClick={sayYes} title={t('Yes, they agree')} />
                            <Card on={says === 'no'} onClick={() => setAnswer('no')} title={t('No, they refused')} />
                        </div>
                    )}
                    {says === 'yes' && state !== 'yes' && (asksPhone || phoneWrong) && (
                        <div className="flex flex-wrap items-end gap-3">
                            <Labelled label={t('Their phone')} htmlFor="said-yes-phone" error={phoneWrong} className="w-full max-w-60">
                                <input id="said-yes-phone" type="tel" className={TALL} placeholder="07..." value={phone} onChange={(e) => setPhone(e.target.value)} />
                            </Labelled>
                            <button type="button" className={MAIN} disabled={busy || phone.trim() === ''} onClick={() => act('saidYes', { phone })}>
                                {t('Add them as a customer')}
                            </button>
                            <p className="basis-full text-sm text-zanix-graphite">{t(':name becomes a customer now, so Zanix needs their phone number.', { name: newcomer })}</p>
                        </div>
                    )}
                    {says === 'yes' && state === 'yes' && (
                        <div className="flex flex-wrap items-end gap-3">
                            <p className="basis-full text-[15px]">
                                {short ? t('There is not enough :item in stock. Make a sales order, and invoice it when the goods arrive.', { item: short }) : t('Items, prices and discounts are copied. Stock does not change until you submit the invoice.')}
                            </p>
                            {can.includes('makeInvoice') && !open('sales_invoice') && from.length > 0 && (
                                <Labelled label={t('Goods leave from')} htmlFor="invoice-warehouse" error={errors['data.warehouse']} className="w-full max-w-72">
                                    <select id="invoice-warehouse" className={TALL} value={warehouse || String(from[0].id)} onChange={(e) => setWarehouse(e.target.value)}>
                                        {from.map((w) => (
                                            <option key={w.id} value={w.id}>
                                                {w.name}
                                            </option>
                                        ))}
                                    </select>
                                </Labelled>
                            )}
                            {made.map((m) =>
                                m.url ? (
                                    <Link key={m.type + m.name} href={m.url} className={`${MAIN} inline-flex items-center`}>
                                        {t(m.type === 'sales_order' ? 'Open order :name' : 'Open invoice :name', { name: m.name })}
                                    </Link>
                                ) : null,
                            )}
                            {can.includes('makeSalesOrder') && !open('sales_order') && (
                                <button type="button" className={short && made.length === 0 ? MAIN : PLAIN} disabled={busy} onClick={() => act('makeSalesOrder')}>
                                    {t('Make a sales order')}
                                </button>
                            )}
                            {can.includes('makeInvoice') && !open('sales_invoice') && (
                                <button type="button" className={short || made.length > 0 ? PLAIN : MAIN} disabled={busy} onClick={() => act('makeInvoice', from.length > 0 ? { warehouse: warehouse || String(from[0].id) } : {})}>
                                    {t('Make the invoice')}
                                </button>
                            )}
                        </div>
                    )}
                    {says === 'no' && (
                        <div className="flex flex-wrap items-end gap-3">
                            <Labelled label={t('Why did they refuse?')} htmlFor="refused-reason" error={errors['data.reason']} className="w-full max-w-72">
                                <select id="refused-reason" className={TALL} value={reason} onChange={(e) => setReason(e.target.value)}>
                                    <option value="">{t('Not said')}</option>
                                    {(has.refused_reason?.options ?? []).map((o) => (
                                        <option key={o.value} value={o.value}>
                                            {o.label}
                                        </option>
                                    ))}
                                </select>
                            </Labelled>
                            <button type="button" className={MAIN} disabled={busy} onClick={() => act('saidNo', { reason: reason || null })}>
                                {t('Close the quotation')}
                            </button>
                        </div>
                    )}
                </section>
            )}
            {state === 'expired' && (
                <section className={NOTICE}>
                    <div className="flex-[1_1_260px]">
                        <div className="font-semibold">{t('This offer has expired')}</div>
                        <div className="text-sm text-zanix-late">{t('This offer ended on :date. Prices may have changed.', { date: until })}</div>
                    </div>
                    {can.includes('giveMoreDays') && (
                        <button type="button" className={PLAIN} disabled={busy} onClick={() => act('giveMoreDays')}>
                            {t('Give 7 more days')}
                        </button>
                    )}
                    {can.includes('useTodaysPrices') && (
                        <button type="button" className={PLAIN} disabled={busy} onClick={() => act('useTodaysPrices')}>
                            {t("Use today's prices")}
                        </button>
                    )}
                </section>
            )}
            {state === 'no' && (
                <section className={`${CARD} flex flex-wrap items-center justify-between gap-3`}>
                    <span>{refusedFor ? t(':customer said no: :reason.', { customer: info.customer?.name ?? who, reason: refusedFor }) : t(':customer said no.', { customer: info.customer?.name ?? who })}</span>
                    {can.includes('changedTheirMind') && (
                        <button type="button" className={PLAIN} disabled={busy} onClick={() => act('changedTheirMind')}>
                            {t('They changed their mind')}
                        </button>
                    )}
                </section>
            )}
            {state === 'done' && made.length > 0 && (
                <section className={`${CARD} flex flex-wrap items-center gap-x-5 gap-y-1`}>
                    <span>{t('Made from this quotation:')}</span>
                    {made.map((m) => (m.url ? <Link key={m.type + m.name} href={m.url} className={LINK}>{m.name}</Link> : <span key={m.type + m.name}>{m.name}</span>))}
                </section>
            )}

            <div className={props.summary ? 'grid gap-5 xl:grid-cols-[minmax(0,1fr)_280px]' : undefined}>
                <div className="flex min-w-0 flex-col gap-5">
                    <section className={`${CARD} flex flex-col gap-3.5`}>
                        <div className="flex flex-wrap items-start gap-4">
                            <Labelled label={has.customer_id?.label ?? t('Customer')} htmlFor="f-customer_id" error={error('customer_id')} className="min-w-0 flex-[1_1_240px]">
                                {editable && has.customer_id ? (
                                    <DocInput id="f-customer_id" field={has.customer_id} value={newcomer ? 'new' : value('customer_id')} linkLabel={newcomer || props.linkLabel('customer_id', value('customer_id'))} disabled={false} invalid={!!error('customer_id')}
                                        placeholder={t('Name or phone')} look={TALL} search={props.search(has.customer_id)} onChange={(v) => pickCustomer(blank(v) ? null : String(v))}
                                        someoneNew={{ label: (name) => t('":name", not a customer yet', { name }), pick: (name) => (pickCustomer(null), set('new_customer_name', name)) }} />
                                ) : (
                                    <span id="f-customer_id" className="flex min-h-11 items-center text-[15px]">
                                        {who || '—'}
                                    </span>
                                )}
                            </Labelled>
                            {field('posting_date', { className: 'flex-[0_1_175px]' })}
                            <CurrencyFields props={props} s={s} />
                        </div>
                        {newcomer && (
                            <div className="flex flex-wrap items-center gap-x-6 gap-y-3 rounded-[10px] bg-[#f6f5f4] px-4 py-3">
                                <div className="flex-[1_1_280px]">
                                    <div className="font-medium">{t(':name is not a customer yet', { name: newcomer })}</div>
                                    <div className="text-sm text-zanix-graphite">{t('You can still send the offer. Zanix adds them as a customer when they say yes.')}</div>
                                </div>
                                {(editable || !blank(value('new_customer_phone'))) && field('new_customer_phone', { label: t('Their phone'), placeholder: '07...', className: 'w-full max-w-60' })}
                            </div>
                        )}
                        <Owes props={props} s={s} />
                        {has.valid_for && editable ? (
                            <div className="flex flex-col gap-2">
                                <Choices label={t('How long is the offer good for?')}>
                                    {(has.valid_for.options ?? []).map((o) => (
                                        <Card key={o.value} on={validFor === o.value} onClick={() => goodFor(String(o.value))} title={o.label} />
                                    ))}
                                </Choices>
                                <div className="flex flex-wrap items-center gap-3 text-[15px] text-zanix-graphite">
                                    {validFor === 'On a date' ? (
                                        <input id="f-valid_till" type="date" aria-label={t('Ends on')} className={`${BOX} min-h-[46px] max-w-60 px-3.5`} min={posting} value={text('valid_till')} onChange={(e) => patch({ valid_for: 'On a date', valid_till: e.target.value || null })} />
                                    ) : (
                                        until && <span>{t('Until :date', { date: until })}</span>
                                    )}
                                </div>
                                {(error('valid_till') ?? error('valid_for')) && <Wrong>{error('valid_till') ?? error('valid_for')}</Wrong>}
                            </div>
                        ) : (
                            until && <p className={`text-[15px] ${state === 'expired' ? 'text-zanix-late' : 'text-zanix-graphite'}`}>{t('Good until :date', { date: until })}</p>
                        )}
                    </section>

                    <ItemsCard props={props} s={s} doctype="quotation" words={{ whole: t('Discount on the whole quotation'), percent: t('Discount percent on the whole quotation'), amount: t('Discount amount on the whole quotation'), part: (amount) => t('whole quotation :amount', { amount }) }} />

                    <Fold title={t('More options')} detail={[has.price_list_id && (info.priceList ?? t('Price list')), has.sales_person_id && (props.linkLabel('sales_person_id', value('sales_person_id')) ?? t('Sales person')), has.remarks && t('Note for the customer')].filter(Boolean).join(' · ')} open={more} onToggle={() => setMore(!more)}>
                        <div className="flex flex-wrap items-start gap-3">
                            {field('price_list_id', { className: 'min-w-0 flex-[1_1_200px]', placeholder: info.priceList ?? undefined })}
                            {screen.uses.territories && field('territory_id', { label: t('Territory, from the customer'), className: 'min-w-0 flex-[1_1_200px]' })}
                            {screen.uses.salesPersons && field('sales_person_id', { className: 'min-w-0 flex-[1_1_200px]', placeholder: t('None') })}
                            {field('remarks', { label: t('Note printed on the quotation'), className: 'min-w-0 basis-full', placeholder: t('For example: delivery in 3 days') })}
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
                </div>
                {props.summary}
            </div>

            {askPin && has.approval_pin && (
                <ManagerApproval title={t('A manager must approve this quotation')} reasons={info.approval!.reasons} error={error('approval_pin')} busy={busy} onApprove={(pin) => (pin ? save({ approval_pin: pin }) : setStopped(t('Type the manager PIN first.')))} />
            )}
            {approved && editable && <div className={`rounded-xl px-5 py-3 font-medium ${DONE}`}>{t('Approved by :name. Changing the items asks again.', { name: props.approvedBy! })}</div>}

            <aside aria-label={t('Total and next step')} className="sticky bottom-2 z-10 flex flex-wrap items-center gap-x-[18px] gap-y-3 rounded-[14px] bg-zanix-wine px-4 py-3 text-white sm:bottom-4 sm:px-5 sm:py-3.5">
                <Figure label={t('Total')} large>
                    {cur.code} {money(total)}
                </Figure>
                <span className="contents max-sm:hidden">
                    <Figure label={t('Discounts')}>{figure(totals?.discounts) > 0 ? `−${money(totals?.discounts)}` : '0'}</Figure>
                </span>
                <Figure label={t('Good until')}>{until || '—'}</Figure>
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
                            {can.includes('changeOffer') && (
                                <BarButton onClick={() => act('changeOffer')} disabled={busy}>
                                    {t('Change the offer')}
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
