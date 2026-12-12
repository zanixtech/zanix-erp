import { Head, usePage } from "@inertiajs/react";
import { useEffect, useRef, useState } from "react";
import Shell from "../../components/Shell";
import { Card, Cell, Row, Table } from "../../components/settings";
import { useT } from "../../lib/i18n";
import type { SharedProps } from "../../lib/types";

type Money = {
    receivedThisMonth: string;
    receivedLastMonth: string;
    expectedPerMonth: string;
};
type Stats = {
    active: number;
    trial: number;
    endingSoon: number;
    endingSoonText: string;
    readOnly: number;
    newThisMonth: number;
    money?: Money;
};
type Signup = { month: string; label: string; count: number };
type Trial = {
    id: number;
    name: string;
    address: string | null;
    trialEnds: string | null;
    trialEndsIn: string | null;
    signedUp: string | null;
};
type Props = SharedProps & { stats: Stats; signups: Signup[]; trials: Trial[] };

/** The owner portal's dashboard (spec §8.2): headline numbers, new customers per month, trials ending soon. */
export default function OwnerHome() {
    const t = useT();
    const { stats, signups, trials } = usePage<Props>().props;

    return (
        <Shell title={t("Dashboard")}>
            <Head title={t("Dashboard")} />
            <div className="space-y-4">
                <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
                    <Tile
                        label={t("Active customers")}
                        value={String(stats.active)}
                    />
                    <Tile
                        label={t("On trial")}
                        value={String(stats.trial)}
                        description={stats.endingSoonText}
                    />
                    <Tile
                        label={t("Read-only")}
                        value={String(stats.readOnly)}
                        description={t("Trial over or not renewed")}
                    />
                    <Tile
                        label={t("New this month")}
                        value={String(stats.newThisMonth)}
                    />
                    {stats.money && (
                        <>
                            <Tile
                                label={t("Received this month")}
                                value={stats.money.receivedThisMonth}
                                description={t("Last month: :amount", {
                                    amount: stats.money.receivedLastMonth,
                                })}
                            />
                            <Tile
                                label={t("Expected per month")}
                                value={stats.money.expectedPerMonth}
                                description={t(
                                    "From the plans of active customers",
                                )}
                            />
                        </>
                    )}
                </div>

                <Card title={t("New customers per month")}>
                    <SignupsChart months={signups} />
                </Card>

                <section>
                    <h2 className="mb-2 text-base font-semibold text-zanix-ink">
                        {t("Trials ending in the next 14 days")}
                    </h2>
                    <Table
                        head={[
                            t("Customer"),
                            t("Address"),
                            t("Trial ends"),
                            t("Signed up"),
                        ]}
                        empty={
                            trials.length === 0 &&
                            t("No trial ends in the next 14 days")
                        }
                    >
                        {trials.map((trial) => (
                            <Row key={trial.id}>
                                <Cell className="font-medium">
                                    {trial.name}
                                </Cell>
                                <Cell>
                                    <span dir="ltr">
                                        {trial.address ?? "—"}
                                    </span>
                                </Cell>
                                <Cell>
                                    <span className="tabular-nums" dir="ltr">
                                        {trial.trialEnds ?? "—"}
                                    </span>
                                    {trial.trialEndsIn && (
                                        <span className="block text-xs text-zanix-graphite">
                                            {trial.trialEndsIn}
                                        </span>
                                    )}
                                </Cell>
                                <Cell>
                                    <span className="tabular-nums" dir="ltr">
                                        {trial.signedUp ?? "—"}
                                    </span>
                                </Cell>
                            </Row>
                        ))}
                    </Table>
                </section>
            </div>
        </Shell>
    );
}

function Tile({
    label,
    value,
    description,
}: {
    label: string;
    value: string;
    description?: string;
}) {
    return (
        <section className="rounded-2xl border border-zanix-orbit/60 bg-white p-5">
            <div className="text-sm text-zanix-graphite">{label}</div>
            <div
                className="mt-1 text-2xl font-semibold tabular-nums text-zanix-ink"
                dir="ltr"
            >
                {value}
            </div>
            {description && (
                <div className="mt-1 text-xs text-zanix-graphite">
                    {description}
                </div>
            )}
        </section>
    );
}

const BAR = "#3B6FB6"; // a neutral blue: red would read as "bad"
const HEIGHT = 220;
const PAD = { top: 12, bottom: 28, axis: 32 }; // axis: room for the count labels on the start side

/** The smallest of 4, 6, 8, 10, 20, 40, ... at or above the largest count, so the half-way line is a whole number. */
function niceTop(max: number): number {
    if (max <= 4) return 4;
    const magnitude = 10 ** Math.floor(Math.log10(max));
    return (
        [1, 2, 4, 6, 8, 10].map((m) => m * magnitude).find((v) => v >= max) ??
        10 * magnitude
    );
}

/** A bar whose top corners are rounded (4px) and whose foot sits square on the baseline. */
function barPath(x: number, y: number, width: number, base: number): string {
    const r = Math.min(4, width / 2, base - y);
    return `M${x},${base}V${y + r}Q${x},${y} ${x + r},${y}H${x + width - r}Q${x + width},${y} ${x + width},${y + r}V${base}Z`;
}

/** New customers per month: one series, so the card title names it and there is no legend. */
function SignupsChart({ months }: { months: Signup[] }) {
    const t = useT();
    const { locale } = usePage<SharedProps>().props;
    const rtl = locale.dir === "rtl";
    const box = useRef<HTMLDivElement>(null);
    const [width, setWidth] = useState(640);
    const [hover, setHover] = useState<number | null>(null);

    useEffect(() => {
        const el = box.current;
        if (!el) return;
        const observer = new ResizeObserver(([entry]) =>
            setWidth(Math.max(240, Math.floor(entry.contentRect.width))),
        );
        observer.observe(el);
        return () => observer.disconnect();
    }, []);

    const top = niceTop(Math.max(0, ...months.map((m) => m.count)));
    const ticks = [0, top / 2, top];
    const plotStart = rtl ? 0 : PAD.axis;
    const plotWidth = width - PAD.axis;
    const base = HEIGHT - PAD.bottom;
    const plotHeight = base - PAD.top;
    const slot = plotWidth / Math.max(1, months.length);
    const barWidth = Math.min(28, Math.max(4, slot * 0.55));
    const y = (v: number) => base - (v / top) * plotHeight;
    // Months read in the page's direction: oldest at the start, this month at the end.
    const slotX = (i: number) =>
        plotStart + (rtl ? months.length - 1 - i : i) * slot;
    // Narrow screens: label every other month so they don't collide.
    const labelEvery = slot < 44 ? 2 : 1;
    const shown = hover === null ? null : months[hover];

    return (
        <div ref={box} className="relative">
            <svg
                width={width}
                height={HEIGHT}
                className="block"
                role="group"
                aria-label={t("New customers per month")}
            >
                {ticks.map((v) => (
                    <g key={v} aria-hidden="true">
                        <line
                            x1={plotStart}
                            x2={plotStart + plotWidth}
                            y1={y(v)}
                            y2={y(v)}
                            stroke="currentColor"
                            className={
                                v === 0
                                    ? "text-zanix-orbit"
                                    : "text-zanix-orbit/40"
                            }
                        />
                        <text
                            x={rtl ? plotWidth + 6 : PAD.axis - 6}
                            y={y(v)}
                            dy="0.32em"
                            textAnchor={rtl ? "start" : "end"}
                            direction="ltr"
                            className="fill-zanix-graphite text-[11px] tabular-nums"
                        >
                            {v}
                        </text>
                    </g>
                ))}
                {months.map((m, i) => {
                    const x = slotX(i);
                    const barX = x + (slot - barWidth) / 2;
                    return (
                        <g key={m.month}>
                            {m.count > 0 && (
                                <path
                                    d={barPath(
                                        barX,
                                        y(m.count),
                                        barWidth,
                                        base,
                                    )}
                                    fill={BAR}
                                    opacity={
                                        hover === null || hover === i ? 1 : 0.55
                                    }
                                    aria-hidden="true"
                                />
                            )}
                            {(i % labelEvery ===
                                (months.length - 1) % labelEvery ||
                                hover === i) && (
                                <text
                                    x={x + slot / 2}
                                    y={base + 18}
                                    textAnchor="middle"
                                    className="fill-zanix-graphite text-[11px]"
                                    aria-hidden="true"
                                >
                                    {m.label}
                                </text>
                            )}
                            {/* The hit target is the whole column, bigger than the bar. */}
                            <rect
                                x={x}
                                y={PAD.top}
                                width={slot}
                                height={plotHeight}
                                fill="transparent"
                                tabIndex={0}
                                role="img"
                                aria-label={`${m.label}: ${t("New customers: :count", { count: m.count })}`}
                                className="cursor-default focus:outline-none"
                                onMouseEnter={() => setHover(i)}
                                onMouseLeave={() => setHover(null)}
                                onFocus={() => setHover(i)}
                                onBlur={() => setHover(null)}
                            />
                        </g>
                    );
                })}
            </svg>
            {shown && hover !== null && (
                <div
                    role="tooltip"
                    className="pointer-events-none absolute z-10 -translate-x-1/2 whitespace-nowrap rounded-lg bg-zanix-ink px-2.5 py-1.5 text-xs text-white shadow"
                    style={{
                        left: Math.min(
                            width - 70,
                            Math.max(70, slotX(hover) + slot / 2),
                        ),
                        top: Math.max(0, y(shown.count) - 48),
                    }}
                >
                    <div className="font-semibold">{shown.label}</div>
                    <div>
                        {t("New customers: :count", { count: shown.count })}
                    </div>
                </div>
            )}
        </div>
    );
}
