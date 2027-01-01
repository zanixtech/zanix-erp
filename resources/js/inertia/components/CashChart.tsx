import { useState } from 'react';
import { short } from '../lib/numbers';
import { useT } from '../lib/i18n';

export type CashDay = { label: string; balance: number; value: string };

const W = 553;
const H = 204;
const LEFT = 44;
const RIGHT = 544;
const TOP = 24;
const BOTTOM = 166;

/** Expected cash day by day: a stepped line, with the lowest day marked and the safe level dashed. Time runs left to right in every language. */
export default function CashChart({ days, lowest, safeLevel, label }: { days: CashDay[]; lowest: number; safeLevel: { amount: number; value: string } | null; label: string }) {
    const t = useT();
    const [at, setAt] = useState<number | null>(null);
    const values = [...days.map((d) => d.balance), ...(safeLevel ? [safeLevel.amount] : [])];
    const high = Math.max(...values);
    const low = Math.min(...values);
    const span = high - low || Math.abs(high) || 1;
    const x = (i: number) => LEFT + (i / (days.length - 1)) * (RIGHT - LEFT);
    const y = (v: number) => BOTTOM - ((v - low) / span) * (BOTTOM - TOP);
    const line = days.map((d, i) => (i === 0 ? `M${x(0)} ${y(d.balance)}` : `H${x(i)} V${y(d.balance)}`)).join(' ');
    const last = days.length - 1;
    // A label at the lowest point only where it doesn't run into the first or the last one.
    const markLowest = lowest > 4 && lowest < last - 4;
    // Its date as well, which is long in some languages; the headline above says it in any case.
    const wide = (i: number) => days[i].label.length * 7;
    const dateLowest = markLowest && x(lowest) - wide(lowest) / 2 > LEFT + wide(0) + 8 && x(lowest) + wide(lowest) / 2 < RIGHT - wide(last) - 8;
    const side = (i: number) => (i < 5 ? 'start' : i > last - 5 ? 'end' : 'middle');

    return (
        <svg
            role="img"
            aria-label={label}
            viewBox={`0 0 ${W} ${H}`}
            className="block h-auto w-full text-[13px] tabular-nums"
            direction="ltr"
            onMouseLeave={() => setAt(null)}
            onMouseMove={(e) => {
                const box = e.currentTarget.getBoundingClientRect();
                const i = Math.round((((e.clientX - box.left) / box.width) * W - LEFT) / ((RIGHT - LEFT) / last));
                setAt(Math.min(last, Math.max(0, i)));
            }}
        >
            {[high, low].filter((v, i, all) => all.indexOf(v) === i).map((v) => (
                <g key={v}>
                    <path d={`M${LEFT} ${y(v)}H${RIGHT}`} className="stroke-zanix-line" />
                    <text x={LEFT - 8} y={y(v) + 4} textAnchor="end" className="fill-zanix-graphite">
                        {short(v)}
                    </text>
                </g>
            ))}
            {safeLevel &&
                days.map((d, i) =>
                    i < last && d.balance < safeLevel.amount ? <rect key={i} x={x(i)} y={y(safeLevel.amount)} width={x(i + 1) - x(i)} height={y(d.balance) - y(safeLevel.amount)} fill="#f0c48a" /> : null,
                )}
            {safeLevel && (
                <>
                    <path d={`M${LEFT} ${y(safeLevel.amount)}H${RIGHT}`} className="stroke-zanix-late" strokeDasharray="4 4" />
                    <text x={RIGHT} y={y(safeLevel.amount) + (y(safeLevel.amount) > BOTTOM - 20 ? -6 : 18)} textAnchor="end" className="fill-zanix-late">
                        {t('Your safe level')}
                    </text>
                </>
            )}
            <path d={line} fill="none" className="stroke-zanix-ink" strokeWidth="2.5" strokeLinejoin="round" />
            <text x={LEFT} y={y(days[0].balance) - 9} className="fill-zanix-ink font-semibold">
                {days[0].value}
            </text>
            {days[last].balance !== days[0].balance && (
                <text x={RIGHT} y={y(days[last].balance) - 9} textAnchor="end" className="fill-zanix-ink font-semibold">
                    {days[last].value}
                </text>
            )}
            {markLowest && (
                <>
                    <circle cx={x(lowest)} cy={y(days[lowest].balance)} r="5" className="fill-zanix-late" stroke="#fff" strokeWidth="2" />
                    <text x={x(lowest)} y={y(days[lowest].balance) + 20} textAnchor="middle" className="fill-zanix-late font-semibold">
                        {days[lowest].value}
                    </text>
                </>
            )}
            {[0, ...(dateLowest ? [lowest] : markLowest ? [] : [Math.round(last / 2)]), last].map((i) => (
                <text key={i} x={x(i)} y={H - 4} textAnchor={side(i)} className="fill-zanix-graphite">
                    {days[i].label}
                </text>
            ))}
            {at !== null && (
                <g className="pointer-events-none">
                    <path d={`M${x(at)} ${TOP - 12}V${BOTTOM}`} className="stroke-zanix-graphite" />
                    <circle cx={x(at)} cy={y(days[at].balance)} r="4" className="fill-zanix-ink" stroke="#fff" strokeWidth="2" />
                    <rect x={Math.min(W - 196, Math.max(0, x(at) - 98))} y="0" width="196" height="24" rx="6" className="fill-zanix-ink" />
                    <text x={Math.min(W - 98, Math.max(98, x(at)))} y="16.5" textAnchor="middle" fill="#fff">
                        {days[at].label}: {days[at].value}
                    </text>
                </g>
            )}
        </svg>
    );
}
