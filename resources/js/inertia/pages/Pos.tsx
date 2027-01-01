import { Head, Link, useForm, usePage } from '@inertiajs/react';
import { useEffect, useMemo, useRef, useSyncExternalStore, type ReactNode } from 'react';
import Shell from '../components/Shell';
import { Card, Field, Select, control } from '../components/settings';
import { Button, Dialog } from '../components/ui';
import { useT } from '../lib/i18n';
import { Till, type TillConfig } from '../lib/pos/till';
import type { Option, SharedProps } from '../lib/types';

type Props = SharedProps & { till: TillConfig | null; profiles: Option[]; newProfileUrl: string | null; openUrl: string };

/** The POS screen (spec §6.4): open a shift, then sell at the till. */
export default function Pos() {
    const t = useT();
    const { till } = usePage<Props>().props;

    return (
        <Shell title={till ? t('Point of Sale') : t('Open a shift')}>
            <Head title={t('Point of Sale')} />
            {till ? <TillScreen cfg={till} /> : <OpenShift />}
        </Shell>
    );
}

function OpenShift() {
    const t = useT();
    const { profiles, newProfileUrl, openUrl } = usePage<Props>().props;
    const form = useForm({ pos_profile_id: profiles[0]?.value ?? '', opening_cash: '' });

    if (!profiles.length) {
        return (
            <Card>
                <p className="text-sm">{t('There is no POS profile yet. Create one under POS → POS Profile (a till: its warehouse and payment methods).')}</p>
                {newProfileUrl && (
                    <Link href={newProfileUrl} className="mt-3 inline-block text-sm font-medium text-zanix-red hover:underline">
                        {t('New POS profile')}
                    </Link>
                )}
            </Card>
        );
    }
    return (
        <Card className="max-w-md">
            <form
                className="space-y-4"
                onSubmit={(e) => {
                    e.preventDefault();
                    form.post(openUrl);
                }}
            >
                <Field label={t('Till')} required error={form.errors.pos_profile_id}>
                    {(id, invalid) => <Select id={id} value={form.data.pos_profile_id} options={profiles} invalid={invalid} onChange={(v) => form.setData('pos_profile_id', v)} />}
                </Field>
                <Field label={t('Cash in the drawer now')} error={form.errors.opening_cash}>
                    {(id, invalid) => (
                        <input
                            id={id}
                            inputMode="decimal"
                            placeholder="0"
                            className={`${control} ${invalid ? 'border-zanix-red' : ''}`}
                            value={form.data.opening_cash}
                            onChange={(e) => form.setData('opening_cash', e.target.value)}
                            autoFocus
                        />
                    )}
                </Field>
                <Button tone="primary" type="submit" disabled={form.processing}>
                    {t('Open shift')}
                </Button>
            </form>
        </Card>
    );
}

const btn = 'rounded-xl border border-zanix-orbit/70 bg-zanix-paper px-3 py-2.5 text-sm font-medium hover:border-zanix-red disabled:cursor-not-allowed disabled:opacity-50';
const primary = 'rounded-xl bg-zanix-red px-3 py-2.5 text-sm font-semibold text-white hover:bg-zanix-deep-red disabled:cursor-not-allowed disabled:opacity-50';
const small = 'w-20 rounded-lg border border-zanix-orbit/70 bg-white px-2 py-1.5 text-end text-sm';

/** The till itself; its behaviour is in lib/pos/till.ts. */
function TillScreen({ cfg }: { cfg: TillConfig }) {
    const t = useT();
    const scan = useRef<HTMLInputElement>(null);
    const firstMethod = useRef<HTMLInputElement>(null);
    const pinInput = useRef<HTMLInputElement>(null);
    const customerInput = useRef<HTMLInputElement>(null);
    const printer = useRef<HTMLIFrameElement>(null);
    const tRef = useRef(t);
    tRef.current = t;

    const till = useMemo(
        () =>
            new Till(cfg, (english, replace) => tRef.current(english, replace), {
                focus: (what) =>
                    requestAnimationFrame(() => {
                        const el = { scan, pay: firstMethod, pin: pinInput, customer: customerInput }[what].current;
                        el?.focus();
                        if (what === 'pay') el?.select();
                    }),
                print: (url) => {
                    printer.current?.removeAttribute('srcdoc');
                    if (printer.current) printer.current.src = url;
                },
                printHtml: (html) => {
                    if (printer.current) printer.current.srcdoc = html;
                },
            }),
        [cfg],
    );
    useSyncExternalStore(till.subscribe, till.snapshot);

    useEffect(() => {
        till.start();
        const onKey = (e: KeyboardEvent) => till.key(e);
        window.addEventListener('keydown', onKey);
        return () => {
            window.removeEventListener('keydown', onKey);
            till.stop();
        };
    }, [till]);

    const { cart, mode, quote, returnSale } = till;
    const due = till.due();
    const placeholder = till.awaitSerial
        ? t('Scan the serial number of :item', { item: till.awaitSerial.name })
        : mode === 'price'
          ? t('Scan the item to check its price.')
          : mode === 'return'
            ? returnSale?.noReceipt
                ? t('Scan what comes back')
                : t('Scan the receipt or type the sale number')
            : t('Scan or type a barcode, code or name');
    const scanBorder = till.awaitSerial ? 'border-zanix-red' : mode === 'price' ? 'border-amber-600' : mode === 'return' ? 'border-blue-700' : 'border-zanix-orbit';
    const money = (v: unknown) => till.money(v);

    return (
        <div className="flex min-h-[calc(100vh-8rem)] flex-col gap-3">
            {/* Carts and status */}
            <div className="flex flex-wrap items-center justify-between gap-3">
                <div className="flex flex-wrap gap-1.5" role="tablist" aria-label={t('Carts')}>
                    <span role="tab" aria-selected="true" className="rounded-full bg-zanix-red px-3 py-1.5 text-sm font-medium text-white">
                        {t('Cart')} · {money(due)}
                    </span>
                    {till.held.map((h) => (
                        <button key={h.id} type="button" role="tab" aria-selected="false" className="rounded-full border border-zanix-orbit/70 bg-white px-3 py-1.5 text-sm hover:border-zanix-red" onClick={() => till.resume(h.id)}>
                            {t('Held')} {till.time(h.createdAt)} · {money(till.localTotal(h))}
                        </button>
                    ))}
                </div>
                <div className="flex flex-wrap gap-3 text-xs text-zanix-graphite" role="status">
                    {!till.online && (
                        <span className="font-semibold text-zanix-red">
                            {t('No connection')} · {t('selling in cash; sales are kept here and sent when the internet is back')}
                        </span>
                    )}
                    {till.waiting > 0 && <span className="font-semibold text-amber-800">{t(':count offline sales waiting to be sent', { count: till.waiting })}</span>}
                    <span>{till.status}</span>
                    <span>
                        {cfg.profile.name} · {cfg.shift.name}
                    </span>
                </div>
            </div>

            <div className="grid flex-1 gap-4 lg:grid-cols-[minmax(0,1fr)_22rem]">
                <section className="flex min-w-0 flex-col gap-3">
                    {/* Scan */}
                    <div className="relative">
                        <input
                            ref={scan}
                            type="text"
                            autoComplete="off"
                            spellCheck={false}
                            aria-label={placeholder}
                            placeholder={placeholder}
                            value={till.search}
                            onChange={(e) => till.typed(e.target.value)}
                            onKeyDown={(e) => {
                                if (e.key === 'Enter') {
                                    e.preventDefault();
                                    till.enter();
                                } else if (e.key === 'ArrowDown') {
                                    e.preventDefault();
                                    till.moveSuggestion(1);
                                } else if (e.key === 'ArrowUp') {
                                    e.preventDefault();
                                    till.moveSuggestion(-1);
                                }
                            }}
                            className={`w-full rounded-xl border-2 bg-white px-4 py-3.5 text-xl focus:outline-none focus:ring-2 focus:ring-zanix-red/30 ${scanBorder}`}
                        />
                        {till.suggestions.length > 0 && (
                            <ul role="listbox" className="absolute inset-x-0 top-full z-20 mt-1 rounded-xl border border-zanix-orbit/70 bg-white p-1 shadow-lg">
                                {till.suggestions.map((item, i) => (
                                    <li
                                        key={item.id}
                                        role="option"
                                        aria-selected={i === till.suggestion}
                                        onMouseDown={(e) => {
                                            e.preventDefault();
                                            till.pick(item);
                                        }}
                                        className={`flex cursor-pointer justify-between gap-3 rounded-lg px-3 py-2 ${i === till.suggestion ? 'bg-zanix-paper' : 'hover:bg-zanix-paper'}`}
                                    >
                                        <span>{item.name}</span>
                                        <span className="text-sm text-zanix-graphite">
                                            {item.code} · {money(item.price ?? (item.units ?? []).find((u) => u.price !== null)?.price)}
                                        </span>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </div>

                    {till.message && (
                        <div
                            role={till.message.type === 'error' ? 'alert' : 'status'}
                            className={`rounded-xl px-4 py-2.5 font-medium ${till.message.type === 'error' ? 'bg-zanix-red/10 text-zanix-deep-red' : till.message.type === 'success' ? 'bg-green-50 text-green-800' : 'bg-zanix-paper text-zanix-ink'}`}
                        >
                            {till.message.text}
                        </div>
                    )}

                    {/* Price check */}
                    {till.priceCard && (
                        <Box>
                            <div className="font-semibold">
                                {till.priceCard.item_name}
                                {till.priceCard.uom && ` · ${till.priceCard.uom}`}
                            </div>
                            <div className="text-3xl font-bold">{money(till.priceCard.rate ?? till.priceCard.price)}</div>
                            {Number(till.priceCard.discount_percentage) > 0 && (
                                <div className="text-sm text-zanix-graphite">
                                    {money(till.priceCard.price)} − {Number(till.priceCard.discount_percentage)}%
                                </div>
                            )}
                            {(till.priceCard.free_items || []).map((free, i) => (
                                <div key={i} className="text-sm text-green-700">
                                    + {Number(free.qty)} {free.item_name} ({t('free')})
                                </div>
                            ))}
                            <div className="text-sm text-zanix-graphite">
                                {t('In stock here')}: {till.priceCard.stock === '?' ? '?' : Number(till.priceCard.stock ?? 0)}
                                {till.priceCard.stock_uom && ` ${till.priceCard.stock_uom}`}
                            </div>
                        </Box>
                    )}

                    {/* Return */}
                    {mode === 'return' && !returnSale && (
                        <div>
                            <button type="button" className={btn} onClick={() => till.noReceipt()}>
                                {t('No receipt')}
                            </button>
                        </div>
                    )}
                    {mode === 'return' && returnSale && (
                        <Box>
                            <div className="font-semibold">{[returnSale.name, returnSale.customer, returnSale.posting_date].filter(Boolean).join(' · ')}</div>
                            <table className="w-full text-sm">
                                <tbody>
                                    {returnSale.lines.map((line) => (
                                        <tr key={line.invoice_detail_id} className="border-b border-zanix-orbit/40">
                                            <td className="py-2">
                                                {line.item_name}
                                                {line.uom && <span className="text-zanix-graphite"> · {line.uom}</span>}
                                                {line.serials && line.serials.length > 0 && <span className="text-zanix-graphite"> · {line.serials.join(', ')}</span>}
                                            </td>
                                            <td className="py-2 text-end tabular-nums">{money(line.rate)}</td>
                                            {!returnSale.noReceipt && <td className="py-2 text-end text-zanix-graphite">/ {Number(line.returnable)}</td>}
                                            <td className="py-2 text-end">
                                                <input
                                                    inputMode="decimal"
                                                    className={small}
                                                    aria-label={t('Return :item', { item: line.item_name })}
                                                    placeholder={returnSale.noReceipt ? '' : t('Return')}
                                                    readOnly={returnSale.noReceipt && !!line.serials}
                                                    value={returnSale.noReceipt ? String(line.qty) : (till.returnQty[line.invoice_detail_id] ?? '')}
                                                    onChange={(e) => till.setReturnQty(line, e.target.value)}
                                                />
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                            <div className="flex flex-wrap items-end gap-2">
                                <label className="flex-1 text-sm">
                                    <span className="mb-1 block">{t('Refund with')}</span>
                                    <select className={control} value={till.returnMethod ?? ''} onChange={(e) => till.set('returnMethod', Number(e.target.value))}>
                                        {cfg.methods.map((m) => (
                                            <option key={m.id} value={m.id}>
                                                {m.name}
                                            </option>
                                        ))}
                                    </select>
                                </label>
                                <button type="button" className={`${primary} flex-1`} onClick={() => till.refund()}>
                                    {t('Refund')} {till.returnTotal !== null && money(till.returnTotal)}
                                </button>
                            </div>
                        </Box>
                    )}

                    {/* Cart */}
                    {mode !== 'return' && (
                        <div className="overflow-x-auto rounded-2xl border border-zanix-orbit/60 bg-white">
                            <table className="w-full text-sm">
                                <thead className="text-xs uppercase tracking-wide text-zanix-graphite">
                                    <tr className="border-b border-zanix-orbit/60">
                                        <th className="px-3 py-2 text-start font-semibold">{t('Item')}</th>
                                        <th className="px-3 py-2 text-end font-semibold">{t('Qty')}</th>
                                        <th className="px-3 py-2 text-end font-semibold">{t('Price')}</th>
                                        <th className="px-3 py-2 text-end font-semibold">{t('Disc. %')}</th>
                                        <th className="px-3 py-2 text-end font-semibold">{t('Amount')}</th>
                                        <th />
                                    </tr>
                                </thead>
                                <tbody>
                                    {till.shownLines().map((line) => (
                                        <tr key={line.key} className={`border-b border-zanix-orbit/40 ${line.index === till.lastIndex && !line.free ? 'bg-zanix-paper' : ''}`}>
                                            <td className="px-3 py-2">
                                                {line.name}
                                                {line.free && <span className="text-green-700"> ({t('free')})</span>}
                                                {line.units.length > 0 && line.index >= 0 ? (
                                                    <select
                                                        aria-label={t('Unit of :item', { item: line.name })}
                                                        className="ms-2 rounded-lg border border-zanix-orbit bg-white py-1 ps-2 pe-7 text-sm focus:border-zanix-red focus:outline-none"
                                                        value={line.uomId ?? ''}
                                                        onChange={(e) => till.setUnit(line.index, e.target.value === '' ? null : Number(e.target.value))}
                                                    >
                                                        <option value="">{line.stockUom}</option>
                                                        {line.units.map((u) => (
                                                            <option key={u.id} value={u.id}>
                                                                {u.name} ({u.factor})
                                                            </option>
                                                        ))}
                                                    </select>
                                                ) : (
                                                    line.uom && <span className="text-zanix-graphite"> · {line.uom}</span>
                                                )}
                                            </td>
                                            <td className="px-3 py-2 text-end">
                                                {line.free ? (
                                                    Number(line.qty)
                                                ) : (
                                                    <span className="inline-flex items-center gap-1">
                                                        <Stepper label={t('One less')} onClick={() => till.step(line.index, -1)}>
                                                            −
                                                        </Stepper>
                                                        <input
                                                            key={`${line.key}-${line.qty}`}
                                                            inputMode="decimal"
                                                            className={small}
                                                            aria-label={t('Qty')}
                                                            defaultValue={String(line.qty)}
                                                            onBlur={(e) => e.target.value !== String(line.qty) && till.setQty(line.index, e.target.value)}
                                                            onKeyDown={(e) => e.key === 'Enter' && (e.target as HTMLInputElement).blur()}
                                                        />
                                                        <Stepper label={t('One more')} onClick={() => till.step(line.index, 1)}>
                                                            +
                                                        </Stepper>
                                                    </span>
                                                )}
                                            </td>
                                            <td className="px-3 py-2 text-end tabular-nums">{money(line.rate)}</td>
                                            <td className="px-3 py-2 text-end">
                                                {!line.free && (
                                                    <input
                                                        key={`${line.key}-d${line.discount}`}
                                                        inputMode="decimal"
                                                        className={small}
                                                        aria-label={t('Disc. %')}
                                                        defaultValue={line.discount || ''}
                                                        onBlur={(e) => e.target.value !== (line.discount || '') && till.setDiscount(line.index, e.target.value)}
                                                        onKeyDown={(e) => e.key === 'Enter' && (e.target as HTMLInputElement).blur()}
                                                    />
                                                )}
                                            </td>
                                            <td className="px-3 py-2 text-end tabular-nums">{money(line.amount)}</td>
                                            <td className="px-2 py-2 text-end">
                                                {!line.free && (
                                                    <Stepper label={t('Remove')} onClick={() => till.remove(line.index)}>
                                                        ×
                                                    </Stepper>
                                                )}
                                            </td>
                                        </tr>
                                    ))}
                                    {!cart.lines.length && (
                                        <tr>
                                            <td colSpan={6} className="px-3 py-12 text-center text-zanix-graphite">
                                                {t('Scan an item to start.')}
                                            </td>
                                        </tr>
                                    )}
                                </tbody>
                            </table>
                        </div>
                    )}
                </section>

                <aside className="flex min-w-0 flex-col gap-3">
                    {/* Customer */}
                    <Box>
                        <button type="button" className={`${btn} text-start`} aria-expanded={till.customerSearch} onClick={() => till.openCustomers()}>
                            {t('Customer')}: {cart.customer?.name || cfg.profile.walkInName}
                        </button>
                        {till.customerSearch && (
                            <div>
                                <input
                                    ref={customerInput}
                                    className={control}
                                    placeholder={t('Search customers')}
                                    aria-label={t('Search customers')}
                                    value={till.customerQuery}
                                    onChange={(e) => till.findCustomers(e.target.value)}
                                    onKeyDown={(e) => {
                                        if (e.key === 'Escape') {
                                            e.stopPropagation();
                                            till.closeCustomers();
                                        }
                                    }}
                                />
                                <ul className="mt-1 max-h-56 overflow-auto">
                                    {till.customers.map((c) => (
                                        <li key={c.id}>
                                            <button type="button" className="w-full rounded-lg px-2 py-2 text-start hover:bg-zanix-paper" onClick={() => till.chooseCustomer(c)}>
                                                {c.name}
                                            </button>
                                        </li>
                                    ))}
                                </ul>
                            </div>
                        )}
                        <div className="flex gap-2">
                            <input
                                className={control}
                                placeholder={t('Referral code')}
                                aria-label={t('Referral code')}
                                value={cart.referral}
                                onChange={(e) => till.setExtra('referral', e.target.value)}
                                onBlur={() => till.changed()}
                            />
                            {quote?.loyalty_balance !== null && quote?.loyalty_balance !== undefined && (
                                <input
                                    className={control}
                                    inputMode="numeric"
                                    placeholder={t('Points to spend')}
                                    aria-label={t('Points to spend')}
                                    value={cart.points}
                                    onChange={(e) => till.setExtra('points', e.target.value)}
                                    onBlur={() => till.changed()}
                                />
                            )}
                        </div>
                        {!!quote?.loyalty_balance && (
                            <div className="text-sm text-zanix-graphite">
                                {quote.loyalty_balance} {t('points available')}
                            </div>
                        )}
                    </Box>

                    {/* Totals */}
                    <dl className="grid grid-cols-[1fr_auto] gap-x-3 gap-y-1.5 rounded-2xl bg-white p-4 tabular-nums">
                        <dt>{t('Total')}</dt>
                        <dd className="text-end">{money(quote ? quote.total : till.localTotal(cart))}</dd>
                        {quote && Number(quote.referral_discount) > 0 && (
                            <>
                                <dt>{t('Referral code')}</dt>
                                <dd className="text-end">− {money(quote.referral_discount)}</dd>
                            </>
                        )}
                        {quote && Number(quote.total_taxes) > 0 && (
                            <>
                                <dt>{t('Taxes')}</dt>
                                <dd className="text-end">{money(quote.total_taxes)}</dd>
                            </>
                        )}
                        {quote && Number(quote.loyalty_amount) > 0 && (
                            <>
                                <dt>{t('Points to spend')}</dt>
                                <dd className="text-end">− {money(quote.loyalty_amount)}</dd>
                            </>
                        )}
                        <dt className="text-2xl font-bold">{t('To pay')}</dt>
                        <dd className="text-end text-2xl font-bold">
                            {money(due)} {cfg.currency}
                        </dd>
                    </dl>

                    {/* Payment */}
                    {mode === 'pay' && (
                        <Box>
                            {cfg.methods.map((m, i) => (
                                <label key={m.id} className="flex items-center justify-between gap-3">
                                    <span>{m.name}</span>
                                    <input
                                        ref={i === 0 ? firstMethod : undefined}
                                        inputMode="decimal"
                                        className={`${control} w-40 text-end text-lg`}
                                        value={till.amounts[m.id] ?? ''}
                                        onChange={(e) => till.setAmount(m.id, e.target.value)}
                                        onFocus={(e) => e.target.select()}
                                        onKeyDown={(e) => {
                                            if (e.key === 'Enter') {
                                                e.preventDefault();
                                                till.complete();
                                            }
                                        }}
                                    />
                                </label>
                            ))}
                            <div className="flex gap-2">
                                {till.quickCash().map((v) => (
                                    <button key={v} type="button" className={`${btn} flex-1`} onClick={() => till.setCash(v)}>
                                        {money(v)}
                                    </button>
                                ))}
                            </div>
                            <div className="flex justify-between text-lg">
                                <span>{till.paid() >= due ? t('Change') : t('Left to pay')}</span>
                                <strong className="tabular-nums">{money(Math.abs(till.paid() - due))}</strong>
                            </div>
                            <button type="button" className={`${primary} w-full py-4 text-lg`} disabled={till.busy} onClick={() => till.complete()}>
                                {t('Complete sale')}
                            </button>
                        </Box>
                    )}

                    <div className="mt-auto flex flex-col gap-2">
                        {mode !== 'pay' && (
                            <button type="button" className={`${primary} w-full py-4 text-lg`} disabled={!cart.lines.length} onClick={() => till.startPay()}>
                                {t('Pay')} (F9)
                            </button>
                        )}
                        <div className="grid grid-cols-3 gap-2">
                            <button type="button" className={btn} onClick={() => till.hold()}>
                                {t('Hold')} (F4)
                            </button>
                            <button type="button" className={btn} aria-pressed={mode === 'price'} onClick={() => till.setMode('price')}>
                                {t('Price check')} (F2)
                            </button>
                            <button type="button" className={btn} aria-pressed={mode === 'return'} onClick={() => till.setMode('return')}>
                                {t('Return')} (F8)
                            </button>
                        </div>
                        <button type="button" className="rounded-xl px-3 py-2 text-sm text-zanix-graphite hover:text-zanix-red" onClick={() => till.closeShift()}>
                            {t('Close shift')}
                        </button>
                        <div className="text-center text-xs text-zanix-graphite">{t('F2 price check · F4 hold · F8 return · F9 pay · Esc back')}</div>
                    </div>
                </aside>
            </div>

            {till.pin.open && (
                <div className="fixed inset-0 z-50 grid place-items-center bg-zanix-ink/40 p-4">
                    <div role="dialog" aria-modal="true" aria-labelledby="pin-title" className="flex w-full max-w-sm flex-col gap-3 rounded-2xl bg-white p-5 shadow-xl">
                        <h2 id="pin-title" className="font-semibold">
                            {t('A manager must approve this:')}
                        </h2>
                        <p className="text-sm text-zanix-graphite">{till.pin.reasons}</p>
                        <input
                            ref={pinInput}
                            type="password"
                            inputMode="numeric"
                            autoComplete="one-time-code"
                            aria-label={t('Manager PIN')}
                            placeholder={t('Manager PIN')}
                            className={control}
                            value={till.pin.value}
                            onChange={(e) => till.set('pin', { ...till.pin, value: e.target.value })}
                            onKeyDown={(e) => {
                                if (e.key === 'Enter') {
                                    e.preventDefault();
                                    till.approve();
                                }
                            }}
                        />
                        <div className="flex justify-end gap-2">
                            <Button onClick={() => till.cancelPin()}>{t('Cancel')}</Button>
                            <Button tone="primary" onClick={() => till.approve()}>
                                {t('Approve')}
                            </Button>
                        </div>
                    </div>
                </div>
            )}
            {till.confirmClose && (
                <Dialog
                    title={t('Close shift')}
                    detail={t(':count carts are on hold. Close the shift anyway?', { count: till.held.length })}
                    yes={t('Close shift')}
                    onNo={() => till.set('confirmClose', false)}
                    onYes={() => till.closeShift(true)}
                />
            )}
            <iframe ref={printer} title={t('Receipt')} className="pointer-events-none fixed -start-[9999px] top-0 h-px w-px opacity-0" />
        </div>
    );
}

function Box({ children }: { children: ReactNode }) {
    return <div className="flex flex-col gap-2 rounded-2xl border border-zanix-orbit/60 bg-white p-4">{children}</div>;
}

function Stepper({ label, onClick, children }: { label: string; onClick: () => void; children: ReactNode }) {
    return (
        <button type="button" aria-label={label} title={label} onClick={onClick} className="size-8 rounded-lg border border-zanix-orbit/70 bg-zanix-paper text-base leading-none hover:border-zanix-red">
            {children}
        </button>
    );
}
