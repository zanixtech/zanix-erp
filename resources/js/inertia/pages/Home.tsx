import { Head, Link, router, usePage } from '@inertiajs/react';
import { ArrowDownIcon, ArrowUpIcon } from '@heroicons/react/24/outline';
import { useEffect, useState, type ReactNode } from 'react';
import CashChart, { type CashDay } from '../components/CashChart';
import { IconTile } from '../components/Icon';
import Shell from '../components/Shell';
import { ActionLink, Button, Dialog } from '../components/ui';
import { useT } from '../lib/i18n';
import { short } from '../lib/numbers';
import type { SharedProps, SidebarGroup } from '../lib/types';

type Part = { key: 'cash' | 'customers' | 'suppliers'; label: string; value: string; detail: string; url: string | null };
type Money = { currency: string; company: string; parts: Part[]; settled: { value: string; detail: string | null } | null; rate: { text: string; url: string | null } | null };
type ToDo = { key: string; label: string; detail: string | null; late: boolean; action: string; url: string };
type Forecast = { days: CashDay[]; lowest: number; headline: string; detail: string; warning: string | null; safeLevel: { amount: number; value: string } | null; canSet: boolean; currency: string };
type Sales = { total: string; month: string; compared: string; months: { label: string; total: number; value: string }[]; url: string };
type Bucket = { key: 'not_due' | 'b30' | 'b60' | 'over60'; label: string; amount: number; value: string };
type Owing = { name: string; url: string | null; late: boolean; status: string; amount: string; remindUrl: string | null };
type Widget =
    | { key: 'business_overview'; label: string; data: Money }
    | { key: 'to_do'; label: string; data: { items: ToDo[] } }
    | { key: 'cash_forecast'; label: string; data: Forecast }
    | { key: 'sales_chart'; label: string; data: Sales }
    | { key: 'who_owes'; label: string; data: { currency: string; buckets: Bucket[]; customers: Owing[]; url: string } }
    | { key: 'missing_rates'; label: string; data: { reminders: { text: string; url: string }[] } }
    | { key: 'expiring_batches'; label: string; data: { batches: { text: string; expired: boolean }[]; reportUrl: string } };
type Arranged = { key: string; label: string; show: boolean };

type Props = SharedProps & { today: string; actions: { label: string; url: string }[]; widgets: Widget[]; arrangement: Arranged[] };

/** The home page (spec §4.13): the money, what needs attention, cash ahead, sales and who owes, arranged by each person for themselves. */
export default function Home() {
    const t = useT();
    const { today, actions, widgets, arrangement } = usePage<Props>().props;
    const [arranging, setArranging] = useState(false);
    const attention = attentionRows(widgets, t);
    const warning = widgets.find((w) => w.key === 'cash_forecast')?.data.warning;
    // Reminders have no card of their own: they come first in "Needs attention", where its card is (or first, if it is switched off).
    const cards = widgets.filter((w) => w.key !== 'missing_rates' && w.key !== 'expiring_batches');
    const alone = attention.length > 0 && !cards.some((w) => w.key === 'to_do');

    return (
        <Shell title={t('Home')} ownHeading>
            <Head title={t('Home')} />
            <div className="flex flex-col gap-6 text-[15px] tabular-nums">
                <div className="flex flex-wrap items-center justify-between gap-4">
                    <div>
                        <h1 className="text-[28px] leading-tight font-semibold tracking-tight">{today}</h1>
                        <p className="mt-1.5 text-zanix-graphite">
                            {warning ?? (attention.length === 0 ? t('Nothing waiting for you. Well done!') : attention.length === 1 ? t('One thing needs your attention.') : t(':count things need your attention.', { count: attention.length }))}
                        </p>
                    </div>
                    <div className="flex flex-wrap gap-2">
                        {actions.map((action, i) => (
                            <ActionLink key={action.url} href={action.url} main={i === actions.length - 1}>
                                {action.label}
                            </ActionLink>
                        ))}
                    </div>
                </div>

                <div className="flex flex-wrap items-stretch gap-6">
                    {alone && <Attention title={t('Needs attention')} rows={attention} />}
                    {cards.map((widget) => {
                        switch (widget.key) {
                            case 'business_overview':
                                return <MoneyStrip key={widget.key} money={widget.data} />;
                            case 'to_do':
                                return <Attention key={widget.key} title={widget.label} rows={attention} />;
                            case 'cash_forecast':
                                return <CashAhead key={widget.key} title={widget.label} forecast={widget.data} />;
                            case 'sales_chart':
                                return <SalesCard key={widget.key} title={widget.label} sales={widget.data} />;
                            case 'who_owes':
                                return <WhoOwes key={widget.key} title={widget.label} {...widget.data} />;
                            default:
                                return null;
                        }
                    })}
                </div>

                <button type="button" onClick={() => setArranging(true)} className="-ms-3 min-h-11 self-start rounded-[10px] px-3 font-medium text-zanix-graphite hover:text-zanix-red">
                    {t('Customise home and menu')}
                </button>
            </div>
            {arranging && <ArrangeDialog arrangement={arrangement} onClose={() => setArranging(false)} />}
        </Shell>
    );
}

/** Missing rates and expiring batches first, then the to-dos. */
function attentionRows(widgets: Widget[], t: ReturnType<typeof useT>): ToDo[] {
    return widgets
        .flatMap((w): ToDo[] => {
            if (w.key === 'missing_rates') return w.data.reminders.map((r) => ({ key: r.url, label: t("Enter today's rate"), detail: r.text, late: true, action: t('Enter rate'), url: r.url }));
            if (w.key === 'expiring_batches') return [{ key: w.key, label: w.label, detail: w.data.batches.map((b) => b.text).join('\n'), late: w.data.batches.some((b) => b.expired), action: t('Review'), url: w.data.reportUrl }];
            return [];
        })
        .concat(widgets.flatMap((w) => (w.key === 'to_do' ? w.data.items : [])));
}

/** The narrower cards (attention, sales) and the wider ones (cash, who owes) sit beside each other, and under each other when there is no room. */
function Card({ title, link, wide, children }: { title: string; link?: ReactNode; wide?: boolean; children: ReactNode }) {
    return (
        <section className={`flex min-w-0 flex-col gap-5 rounded-[14px] border border-zanix-line bg-white p-6 max-sm:basis-full max-sm:p-4 ${wide ? 'grow-[1.35] basis-[440px]' : 'grow basis-[380px]'}`}>
            <div className="flex flex-wrap items-baseline justify-between gap-x-4">
                <h2 className="text-lg leading-[38px] font-semibold tracking-tight">{title}</h2>
                {link}
            </div>
            {children}
        </section>
    );
}

const cardLink = 'py-2 font-medium text-zanix-red hover:text-zanix-deep-red';

const SIGN = { cash: '', customers: '+ ', suppliers: '− ' };

function MoneyStrip({ money }: { money: Money }) {
    const t = useT();
    const cell = 'flex grow basis-[190px] flex-col gap-1.5 p-6 max-sm:px-4 max-sm:py-4';
    return (
        <section aria-label={t('Your money in :currency', { currency: money.currency })} className="flex basis-full flex-wrap overflow-hidden rounded-[14px] bg-zanix-wine text-white">
            {money.parts.map((part) => {
                const body = (
                    <>
                        <span className="text-[#f0d3d8]">
                            {money.settled && SIGN[part.key]}
                            {part.label}
                        </span>
                        <span className="text-[26px] leading-tight font-semibold tracking-tight">
                            <bdi dir="ltr">{part.value}</bdi>
                        </span>
                        <span className="text-[13px] text-[#f0d3d8]">{part.detail}</span>
                    </>
                );
                return part.url ? (
                    <Link key={part.key} href={part.url} className={`${cell} hover:bg-white/5`}>
                        {body}
                    </Link>
                ) : (
                    <div key={part.key} className={cell}>
                        {body}
                    </div>
                );
            })}
            {money.settled && (
                <div className={`${cell} grow-[1.3] basis-[230px]`}>
                    <span className="text-[#f7e3e6]">= {t('Once all is settled')}</span>
                    <span className="text-[32px] leading-none font-semibold tracking-tight">
                        <bdi dir="ltr">{money.settled.value}</bdi>
                    </span>
                    {money.settled.detail && <span className="text-[13px] text-[#f7e3e6]">{money.settled.detail}</span>}
                </div>
            )}
            <div className="flex min-h-[52px] basis-full flex-wrap items-center justify-between gap-x-4 border-t border-[#85263a] px-6 py-1 text-[13px] text-[#f0d3d8] max-sm:px-4">
                <span>
                    {money.company} · {money.rate ? money.rate.text : t('Totals in :currency', { currency: money.currency })}
                </span>
                {money.rate?.url && (
                    <Link href={money.rate.url} className="flex min-h-11 items-center font-medium text-white underline underline-offset-[3px]">
                        {t('Update rate')}
                    </Link>
                )}
            </div>
        </section>
    );
}

function Attention({ title, rows }: { title: string; rows: ToDo[] }) {
    const t = useT();
    return (
        <Card title={title}>
            {rows.length === 0 ? (
                <p className="text-zanix-graphite">{t('Nothing waiting for you. Well done!')}</p>
            ) : (
                <ul className="-mt-2 divide-y divide-zanix-line">
                    {rows.map((row) => (
                        <li key={row.key} className="flex items-center justify-between gap-4 py-3">
                            <div className="min-w-0">
                                <div className="font-medium">{row.label}</div>
                                {row.detail && <div className={`text-[13px] whitespace-pre-line ${row.late ? 'text-zanix-late' : 'text-zanix-graphite'}`}>{row.detail}</div>}
                            </div>
                            <ActionLink href={row.url} label={`${row.action}: ${row.label}`}>
                                {row.action}
                            </ActionLink>
                        </li>
                    ))}
                </ul>
            )}
        </Card>
    );
}

function CashAhead({ title, forecast }: { title: string; forecast: Forecast }) {
    const t = useT();
    const [listing, setListing] = useState(false);
    const [setting, setSetting] = useState(false);
    const { days, lowest } = forecast;
    const last = days[days.length - 1];

    return (
        <Card
            wide
            title={title}
            link={
                <button type="button" className={cardLink} onClick={() => setListing(true)}>
                    {t('See every payment')}
                </button>
            }
        >
            <div>
                <div className="text-[26px] leading-tight font-semibold tracking-tight">{forecast.headline}</div>
                <p className="mt-1.5 text-zanix-graphite">
                    {forecast.detail}{' '}
                    {forecast.canSet && (
                        <button type="button" className="font-medium text-zanix-ink underline underline-offset-[3px] hover:text-zanix-red" onClick={() => setSetting(true)}>
                            {forecast.safeLevel ? t('Change your safe level') : t('Set your safe level')}
                        </button>
                    )}
                </p>
            </div>
            <div className="mt-auto">
                <CashChart
                    days={days}
                    lowest={lowest}
                    safeLevel={forecast.safeLevel}
                    label={t('Expected cash in :currency from :from to :to: starts at :start, lowest :lowest on :day, ends at :end.', {
                        currency: forecast.currency, from: days[0].label, to: last.label, start: days[0].value, lowest: days[lowest].value, day: days[lowest].label, end: last.value,
                    })}
                />
            </div>
            {listing && <PaymentsDialog currency={forecast.currency} onClose={() => setListing(false)} />}
            {setting && <SafeLevelDialog current={forecast.safeLevel?.amount ?? null} currency={forecast.currency} onClose={() => setSetting(false)} />}
        </Card>
    );
}

type Entry = { date: string; party: string | null; name: string; url: string | null; in: boolean; amount: string };

function PaymentsDialog({ currency, onClose }: { currency: string; onClose: () => void }) {
    const t = useT();
    const [entries, setEntries] = useState<Entry[] | null>(null);
    const [failed, setFailed] = useState(false);
    useEffect(() => {
        const gone = new AbortController();
        fetch('/next/cash-forecast', { headers: { Accept: 'application/json' }, signal: gone.signal })
            .then((response) => (response.ok ? response.json() : Promise.reject(new Error(String(response.status)))))
            .then(setEntries)
            .catch(() => !gone.signal.aborted && setFailed(true));
        return () => gone.abort();
    }, []);

    return (
        <Dialog
            title={t('Payments expected in the next 30 days')}
            detail={t('Customers pay on the day an invoice is due. What they are already late with is not counted. Late supplier bills count as paid today. Amounts in :currency.', { currency })}
            yes=""
            blocked
            onYes={onClose}
            onNo={onClose}
        >
            {failed ? (
                <p className="text-sm text-zanix-red">{t("The payments didn't load. Check your connection and open this again.")}</p>
            ) : entries === null ? (
                <p className="text-sm text-zanix-graphite">{t('Loading')}</p>
            ) : entries.length === 0 ? (
                <p className="text-sm text-zanix-graphite">{t('No payments are expected in these days.')}</p>
            ) : (
                <ul className="max-h-[50vh] divide-y divide-zanix-line overflow-y-auto pe-2 text-sm">
                    {entries.map((entry, i) => (
                        <li key={i} className="flex items-baseline gap-3 py-2">
                            <span className="w-20 shrink-0 text-zanix-graphite">{entry.date}</span>
                            <span className="min-w-0 flex-1">
                                <span className="block truncate">{entry.party}</span>
                                {entry.url ? (
                                    <Link href={entry.url} className="text-xs text-zanix-graphite hover:text-zanix-red">
                                        {entry.name}
                                    </Link>
                                ) : (
                                    <span className="text-xs text-zanix-graphite">{entry.name}</span>
                                )}
                            </span>
                            <bdi dir="ltr" className={`font-medium tabular-nums ${entry.in ? '' : 'text-zanix-late'}`}>
                                {entry.in ? '+' : ''}
                                {entry.amount}
                            </bdi>
                        </li>
                    ))}
                </ul>
            )}
        </Dialog>
    );
}

function SafeLevelDialog({ current, currency, onClose }: { current: number | null; currency: string; onClose: () => void }) {
    const t = useT();
    const { errors } = usePage<SharedProps>().props;
    const [amount, setAmount] = useState(current === null ? '' : String(current));
    const [busy, setBusy] = useState(false);
    const save = () =>
        router.post('/next/cash-forecast/safe-level', { amount: amount.replaceAll(',', '').trim() || null }, { preserveScroll: true, onStart: () => setBusy(true), onFinish: () => setBusy(false), onSuccess: onClose });

    return (
        <Dialog title={t('Your safe level')} detail={t('The least you want to keep in cash and bank. Home warns everyone who sees the cash forecast when it would fall below this. Leave it empty for no warning.')} yes={t('Save')} busy={busy} onYes={save} onNo={onClose}>
            <label className="block text-sm font-medium" htmlFor="safe-level">
                {t('Amount in :currency', { currency })}
            </label>
            <input
                id="safe-level"
                inputMode="decimal"
                dir="ltr"
                value={amount}
                onChange={(e) => setAmount(e.target.value)}
                onKeyDown={(e) => e.key === 'Enter' && save()}
                aria-invalid={!!errors.amount || undefined}
                className="mt-1 w-full rounded-lg border border-zanix-orbit bg-white px-3 py-2 text-start"
            />
            {errors.amount && (
                <p role="alert" className="mt-1 text-sm text-zanix-red">
                    {errors.amount}
                </p>
            )}
        </Dialog>
    );
}

/** One series, so one colour: this month in red, the months before it quiet. Each bar has its amount above it. */
function SalesCard({ title, sales }: { title: string; sales: Sales }) {
    const t = useT();
    const max = Math.max(0, ...sales.months.map((m) => m.total));
    return (
        <Card
            title={title}
            link={
                <Link href={sales.url} className={cardLink}>
                    {t('Open sales report')}
                </Link>
            }
        >
            <div>
                <div className="text-[26px] leading-tight font-semibold tracking-tight">{t(':amount in :month', { amount: sales.total, month: sales.month })}</div>
                <p className="mt-1.5 text-zanix-graphite">{sales.compared}</p>
            </div>
            <ul aria-label={title} dir="ltr" className="mt-auto grid grid-cols-6 grid-rows-[1fr_auto] gap-x-3 gap-y-2 text-center text-[13px] text-zanix-graphite max-sm:gap-x-1.5">
                {sales.months.map((m, i) => {
                    const now = i === sales.months.length - 1;
                    return (
                        <li key={m.label} className={`row-span-2 grid min-w-0 grid-rows-subgrid ${now ? 'font-semibold text-zanix-ink' : ''}`}>
                            <div className="flex flex-col gap-2 self-end">
                                <span title={m.value} aria-label={m.value}>
                                    {short(m.total)}
                                </span>
                                <span className={`block rounded-t-md ${now ? 'bg-zanix-red' : 'bg-zanix-bar'}`} style={{ height: max > 0 && m.total > 0 ? Math.max(2, (m.total / max) * 220) : 2 }} />
                            </div>
                            <span>{m.label}</span>
                        </li>
                    );
                })}
            </ul>
        </Card>
    );
}

const BUCKET = { not_due: 'bg-zanix-bar', b30: 'bg-[#d98a2b]', b60: 'bg-[#a85a10]', over60: 'bg-[#6b3500]' };

function WhoOwes({ title, currency, buckets, customers, url }: { title: string; currency: string; buckets: Bucket[]; customers: Owing[]; url: string }) {
    const t = useT();
    const head = 'border-b border-zanix-line pb-2 text-[13px] font-medium text-zanix-graphite';
    return (
        <Card
            wide
            title={title}
            link={
                <Link href={url} className={cardLink}>
                    {t('All customers')}
                </Link>
            }
        >
            {customers.length === 0 ? (
                <p className="text-zanix-graphite">{t('No customer owes you anything.')}</p>
            ) : (
                <>
                    <div className="flex flex-col gap-3">
                        <div aria-hidden="true" className="flex h-3.5 gap-[3px]">
                            {buckets.filter((b) => b.amount > 0).map((b) => (
                                <div key={b.key} className={`min-w-1 rounded ${BUCKET[b.key]}`} style={{ flex: `${b.amount} 1 0` }} />
                            ))}
                        </div>
                        <dl className="flex flex-wrap gap-3">
                            {buckets.map((b) => (
                                <div key={b.key} className="grow basis-[100px]">
                                    <dt className="flex items-center gap-1.5 text-[13px] text-zanix-graphite">
                                        <span aria-hidden="true" className={`size-2.5 rounded-[3px] ${BUCKET[b.key]}`} />
                                        {b.label}
                                    </dt>
                                    <dd className={`font-semibold ${b.amount > 0 ? '' : 'text-zanix-graphite'}`}>{b.value}</dd>
                                </div>
                            ))}
                        </dl>
                    </div>
                    <div className="relative overflow-x-auto">
                        <table className="w-full text-start">
                            <thead>
                                <tr>
                                    <th scope="col" className={`${head} text-start`}>{t('Customer')}</th>
                                    <th scope="col" className={`${head} text-start max-sm:hidden`}>{t('Status')}</th>
                                    <th scope="col" className={`${head} text-end`}>{t('Amount, :currency', { currency })}</th>
                                    <th scope="col" className={head}>
                                        <span className="sr-only">{t('Remind')}</span>
                                    </th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-zanix-line">
                                {customers.map((c, i) => (
                                    <tr key={c.url ?? i} className="h-14">
                                        <th scope="row" className="py-2 pe-3 text-start font-medium">
                                            {c.url ? (
                                                <Link href={c.url} className="hover:text-zanix-red">
                                                    {c.name}
                                                </Link>
                                            ) : (
                                                c.name
                                            )}
                                            <span className={`block text-[13px] sm:hidden ${c.late ? 'text-zanix-late' : 'text-zanix-graphite'}`}>{c.status}</span>
                                        </th>
                                        <td className={`pe-3 max-sm:hidden ${c.late ? 'text-zanix-late' : 'text-zanix-graphite'}`}>{c.status}</td>
                                        <td className="text-end">{c.amount}</td>
                                        <td className="ps-3 text-end">
                                            {c.remindUrl && (
                                                <ActionLink href={c.remindUrl} label={t('Remind :name', { name: c.name })}>
                                                    {t('Remind')}
                                                </ActionLink>
                                            )}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                </>
            )}
        </Card>
    );
}

/** The home page's cards and the sidebar's modules, each person's own. A module moves inside its part of the menu. */
function ArrangeDialog({ arrangement, onClose }: { arrangement: Arranged[]; onClose: () => void }) {
    const t = useT();
    const { sidebar } = usePage<Props>().props;
    const [rows, setRows] = useState(arrangement);
    const [modules, setModules] = useState<SidebarGroup[]>(sidebar.filter((g) => g.label !== ''));
    const [busy, setBusy] = useState(false);
    const options = { preserveScroll: true, onStart: () => setBusy(true), onFinish: () => setBusy(false), onSuccess: onClose };
    const list = 'divide-y divide-zanix-orbit/40 rounded-xl border border-zanix-orbit/60';

    return (
        <Dialog
            title={t('Customise home and menu')}
            detail={t("Change the order; switch off what you don't want to see. Only you see this arrangement.")}
            yes={t('Save')}
            busy={busy}
            onNo={onClose}
            onYes={() => router.post('/next/dashboard', { widgets: rows.map(({ key, show }) => ({ key, show })), modules: modules.map((m) => m.key) }, options)}
            extra={<Button onClick={() => router.delete('/next/dashboard', options)}>{t('Back to the standard layout')}</Button>}
        >
            <div className="max-h-[55vh] space-y-4 overflow-y-auto pe-1">
                <section>
                    <h3 className="mb-2 text-sm font-semibold">{t('Home')}</h3>
                    <ul className={list}>
                        {rows.map((row, i) => (
                            <li key={row.key} className="flex items-center gap-2 px-3 py-2 text-sm">
                                <label className="flex flex-1 items-center gap-2">
                                    <input
                                        type="checkbox"
                                        className="size-4 accent-zanix-red"
                                        checked={row.show}
                                        onChange={(e) => setRows(rows.map((r) => (r.key === row.key ? { ...r, show: e.target.checked } : r)))}
                                    />
                                    {row.label}
                                </label>
                                <Move up={i > 0} down={i < rows.length - 1} onMove={(by) => setRows(swap(rows, i, by))} />
                            </li>
                        ))}
                    </ul>
                </section>
                {modules.length > 1 && (
                    <section>
                        <h3 className="mb-2 text-sm font-semibold">{t('Menu')}</h3>
                        <ul className={list}>
                            {modules.map((m, i) => (
                                <li key={m.key} className="flex items-center gap-2 px-3 py-2 text-sm">
                                    <IconTile name={m.icon} module={m.key} />
                                    <span className="flex-1">{m.label}</span>
                                    <Move up={modules[i - 1]?.section === m.section} down={modules[i + 1]?.section === m.section} onMove={(by) => setModules(swap(modules, i, by))} />
                                </li>
                            ))}
                        </ul>
                    </section>
                )}
            </div>
        </Dialog>
    );
}

function swap<T>(list: T[], i: number, by: number): T[] {
    const next = [...list];
    [next[i], next[i + by]] = [next[i + by], next[i]];
    return next;
}

function Move({ up, down, onMove }: { up: boolean; down: boolean; onMove: (by: number) => void }) {
    const t = useT();
    const look = 'rounded p-1 text-zanix-graphite hover:text-zanix-red disabled:opacity-30';
    return (
        <>
            <button type="button" className={look} disabled={!up} onClick={() => onMove(-1)} aria-label={t('Move up')}>
                <ArrowUpIcon className="size-4" />
            </button>
            <button type="button" className={look} disabled={!down} onClick={() => onMove(1)} aria-label={t('Move down')}>
                <ArrowDownIcon className="size-4" />
            </button>
        </>
    );
}
