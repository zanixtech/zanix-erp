import { Head, Link, router, usePage } from '@inertiajs/react';
import {
    AdjustmentsHorizontalIcon,
    ArrowDownIcon,
    ArrowTrendingDownIcon,
    ArrowTrendingUpIcon,
    ArrowUpIcon,
    CheckCircleIcon,
    ClockIcon,
    CurrencyDollarIcon,
} from '@heroicons/react/24/outline';
import { useState, type ReactNode } from 'react';
import Shell from '../components/Shell';
import { Button, Dialog } from '../components/ui';
import { useT } from '../lib/i18n';
import type { SharedProps } from '../lib/types';

type Stat = { label: string; value: string; description: string; trend: 'up' | 'down' | null; color: 'success' | 'danger' | 'gray'; url: string | null };
type Month = { label: string; total: number; value: string };
type Widget =
    | { key: 'business_overview'; label: string; data: { heading: string | null; stats: Stat[] } }
    | { key: 'sales_chart'; label: string; data: { description: string | null; months: Month[] } }
    | { key: 'to_do'; label: string; data: { items: { key: string; label: string; url: string }[] } }
    | { key: 'missing_rates'; label: string; data: { reminders: { text: string; url: string }[] } }
    | { key: 'expiring_batches'; label: string; data: { batches: { text: string; expired: boolean }[]; reportUrl: string } };
type Arranged = { key: string; label: string; show: boolean };

type Props = SharedProps & { widgets: Widget[]; arrangement: Arranged[] };

/** The home page: the dashboard (spec §4.13), arranged by each person for themselves. */
export default function Home() {
    const t = useT();
    const { widgets, arrangement } = usePage<Props>().props;
    const [arranging, setArranging] = useState(false);

    return (
        <Shell title={t('Home')}>
            <Head title={t('Home')} />
            {arrangement.length > 1 && (
                <div className="mb-4 flex justify-end">
                    <button
                        type="button"
                        onClick={() => setArranging(true)}
                        className="inline-flex items-center gap-1.5 rounded-lg border border-zanix-orbit bg-white px-3 py-2 text-sm hover:border-zanix-red"
                    >
                        <AdjustmentsHorizontalIcon className="size-4" aria-hidden="true" />
                        {t('Arrange')}
                    </button>
                </div>
            )}
            <div className="space-y-4">
                {widgets.map((widget) => (
                    <WidgetView key={widget.key} widget={widget} />
                ))}
            </div>
            {arranging && <ArrangeDialog arrangement={arrangement} onClose={() => setArranging(false)} />}
        </Shell>
    );
}

function WidgetView({ widget }: { widget: Widget }) {
    switch (widget.key) {
        case 'business_overview':
            return <Overview heading={widget.data.heading} stats={widget.data.stats} />;
        case 'sales_chart':
            return <SalesChart title={widget.label} description={widget.data.description} months={widget.data.months} />;
        case 'to_do':
            return <ToDo title={widget.label} items={widget.data.items} />;
        case 'missing_rates':
            return <MissingRates reminders={widget.data.reminders} />;
        case 'expiring_batches':
            return <ExpiringBatches batches={widget.data.batches} reportUrl={widget.data.reportUrl} />;
    }
}

function Card({ title, icon, children }: { title: string; icon?: ReactNode; children: ReactNode }) {
    return (
        <section className="rounded-2xl border border-zanix-orbit/60 bg-white p-5">
            <h2 className="mb-3 flex items-center gap-2 text-sm font-semibold">
                {icon}
                {title}
            </h2>
            {children}
        </section>
    );
}

const statTone = { success: 'text-green-700', danger: 'text-zanix-red', gray: 'text-zanix-graphite' };

function Overview({ heading, stats }: { heading: string | null; stats: Stat[] }) {
    return (
        <section>
            {heading && <h2 className="mb-2 text-sm font-semibold text-zanix-graphite">{heading}</h2>}
            <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
                {stats.map((stat) => {
                    const body = (
                        <>
                            <div className="text-sm text-zanix-graphite">{stat.label}</div>
                            <div className="mt-1 text-2xl font-semibold tabular-nums" dir="ltr">
                                {stat.value}
                            </div>
                            <div className={`mt-1 flex items-center gap-1 text-xs ${statTone[stat.color]}`}>
                                {stat.trend === 'up' && <ArrowTrendingUpIcon className="size-4" aria-hidden="true" />}
                                {stat.trend === 'down' && <ArrowTrendingDownIcon className="size-4" aria-hidden="true" />}
                                {stat.description}
                            </div>
                        </>
                    );
                    const box = 'block rounded-2xl border border-zanix-orbit/60 bg-white p-4';
                    return stat.url ? (
                        <Link key={stat.label} href={stat.url} className={`${box} hover:border-zanix-red`}>
                            {body}
                        </Link>
                    ) : (
                        <div key={stat.label} className={box}>
                            {body}
                        </div>
                    );
                })}
            </div>
        </section>
    );
}

/** One series, so one colour and no legend; each bar shows its month and amount on hover or keyboard focus. */
function SalesChart({ title, description, months }: { title: string; description: string | null; months: Month[] }) {
    const t = useT();
    const [hover, setHover] = useState<number | null>(null);
    const max = Math.max(0, ...months.map((m) => m.total));
    const top = niceTop(max);
    const ticks = [0, top / 2, top];

    return (
        <Card title={title}>
            {description && <p className="-mt-2 mb-3 text-xs text-zanix-graphite">{description}</p>}
            <div dir="ltr">
                <div className="flex h-56 gap-2">
                    <div className="relative w-12 text-end text-[11px] text-zanix-graphite tabular-nums" aria-hidden="true">
                        {ticks.map((v) => (
                            <span key={v} className="absolute end-0 translate-y-1/2" style={{ bottom: `${(v / top) * 100}%` }}>
                                {short(v)}
                            </span>
                        ))}
                    </div>
                    <div className="relative flex-1">
                        {ticks.map((v) => (
                            <div key={v} className="absolute inset-x-0 border-t border-zanix-orbit/30" style={{ bottom: `${(v / top) * 100}%` }} aria-hidden="true" />
                        ))}
                        <ul className="absolute inset-0 flex items-end gap-0.5" aria-label={title}>
                            {months.map((m, i) => (
                                <li key={m.label} className="relative flex h-full flex-1 items-end justify-center">
                                    <button
                                        type="button"
                                        aria-label={`${m.label}: ${m.value}`}
                                        className="flex h-full w-full items-end justify-center focus:outline-none focus-visible:ring-2 focus-visible:ring-zanix-ink"
                                        onMouseEnter={() => setHover(i)}
                                        onMouseLeave={() => setHover(null)}
                                        onFocus={() => setHover(i)}
                                        onBlur={() => setHover(null)}
                                    >
                                        <span
                                            className={`block w-full max-w-8 rounded-t bg-zanix-red transition-opacity ${hover === null || hover === i ? '' : 'opacity-50'}`}
                                            style={{ height: `${(m.total / top) * 100}%`, minHeight: m.total > 0 ? 2 : 0 }}
                                        />
                                    </button>
                                    {hover === i && (
                                        <span className="pointer-events-none absolute bottom-full z-10 mb-1 whitespace-nowrap rounded-lg bg-zanix-ink px-2 py-1 text-xs text-white shadow">
                                            {m.label}: <span className="tabular-nums">{m.value}</span>
                                        </span>
                                    )}
                                </li>
                            ))}
                        </ul>
                    </div>
                </div>
                <div className="ms-14 mt-1 flex gap-0.5 text-[11px] text-zanix-graphite" aria-hidden="true">
                    {months.map((m, i) => (
                        <span key={m.label} className="flex-1 truncate text-center">
                            {(months.length - 1 - i) % 2 === 0 ? m.label : ''}
                        </span>
                    ))}
                </div>
            </div>
            {max === 0 && <p className="mt-2 text-xs text-zanix-graphite">{t('No sales in these months yet.')}</p>}
        </Card>
    );
}

/** A round number at or above the largest month, so the scale reads cleanly. */
function niceTop(max: number): number {
    if (max <= 0) return 1;
    const step = 10 ** Math.floor(Math.log10(max));
    return Math.ceil(max / step / 2) * step * 2;
}

function short(v: number): string {
    return new Intl.NumberFormat('en', { notation: 'compact', maximumFractionDigits: 1 }).format(v);
}

function ToDo({ title, items }: { title: string; items: { key: string; label: string; url: string }[] }) {
    const t = useT();
    return (
        <Card title={title} icon={<CheckCircleIcon className="size-5 text-zanix-graphite" aria-hidden="true" />}>
            {items.length === 0 ? (
                <p className="text-sm text-zanix-graphite">{t('Nothing waiting for you. Well done!')}</p>
            ) : (
                <ul className="space-y-2 text-sm">
                    {items.map((item) => (
                        <li key={item.key}>
                            <Link href={item.url} className="text-zanix-red hover:underline">
                                {item.label}
                            </Link>
                        </li>
                    ))}
                </ul>
            )}
        </Card>
    );
}

function Reminder({ title, icon, children }: { title: string; icon: ReactNode; children: ReactNode }) {
    return (
        <section role="status" className="rounded-2xl border border-amber-300 bg-amber-50 p-4 text-amber-900">
            <h2 className="mb-2 flex items-center gap-2 text-sm font-semibold">
                {icon}
                {title}
            </h2>
            {children}
        </section>
    );
}

function MissingRates({ reminders }: { reminders: { text: string; url: string }[] }) {
    const t = useT();
    return (
        <Reminder title={t("Enter today's exchange rates")} icon={<CurrencyDollarIcon className="size-5" aria-hidden="true" />}>
            <ul className="space-y-2 text-sm">
                {reminders.map((r) => (
                    <li key={r.url} className="flex flex-wrap items-center gap-3">
                        <span className="flex-1">{r.text}</span>
                        <Link href={r.url} className="rounded-lg bg-amber-700 px-2.5 py-1 text-xs font-medium text-white hover:bg-amber-800">
                            {t("Enter today's rate")}
                        </Link>
                    </li>
                ))}
            </ul>
        </Reminder>
    );
}

function ExpiringBatches({ batches, reportUrl }: { batches: { text: string; expired: boolean }[]; reportUrl: string }) {
    const t = useT();
    return (
        <Reminder title={t('Batches expiring soon')} icon={<ClockIcon className="size-5" aria-hidden="true" />}>
            <ul className="list-disc space-y-1 ps-5 text-sm">
                {batches.map((b) => (
                    <li key={b.text} className={b.expired ? 'font-medium' : ''}>
                        {b.text}
                    </li>
                ))}
            </ul>
            <Link href={reportUrl} className="mt-2 inline-block text-sm underline">
                {t('Open Batch Balance')}
            </Link>
        </Reminder>
    );
}

function ArrangeDialog({ arrangement, onClose }: { arrangement: Arranged[]; onClose: () => void }) {
    const t = useT();
    const [rows, setRows] = useState(arrangement);
    const move = (i: number, by: number) => {
        const next = [...rows];
        [next[i], next[i + by]] = [next[i + by], next[i]];
        setRows(next);
    };
    const options = { preserveScroll: true, onSuccess: onClose };

    return (
        <Dialog
            title={t('Arrange your dashboard')}
            detail={t("Change the order; switch off what you don't want to see. Only you see this arrangement.")}
            yes={t('Save')}
            onNo={onClose}
            onYes={() => router.post('/next/dashboard', { widgets: rows.map(({ key, show }) => ({ key, show })) }, options)}
            extra={<Button onClick={() => router.delete('/next/dashboard', options)}>{t('Back to the standard layout')}</Button>}
        >
            <ul className="divide-y divide-zanix-orbit/40 rounded-xl border border-zanix-orbit/60">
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
                        <button type="button" className="rounded p-1 text-zanix-graphite hover:text-zanix-red disabled:opacity-30" disabled={i === 0} onClick={() => move(i, -1)} aria-label={t('Move up')}>
                            <ArrowUpIcon className="size-4" />
                        </button>
                        <button
                            type="button"
                            className="rounded p-1 text-zanix-graphite hover:text-zanix-red disabled:opacity-30"
                            disabled={i === rows.length - 1}
                            onClick={() => move(i, 1)}
                            aria-label={t('Move down')}
                        >
                            <ArrowDownIcon className="size-4" />
                        </button>
                    </li>
                ))}
            </ul>
        </Dialog>
    );
}
