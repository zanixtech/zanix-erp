import { Link } from '@inertiajs/react';
import { useT } from '../lib/i18n';

type Cell = { text: string; tone?: 'amber' | 'muted'; badge?: keyof typeof badges };
export type OverviewInfo = {
    cards: { label: string; value: string; sub: string; tone: keyof typeof tones }[];
    sections: { title: string; empty: string; url: string; columns: { label: string; amount: boolean }[]; rows: { id: number; name: string; url: string; cells: Cell[] }[] }[];
};

const tones = {
    indigo: 'border-indigo-200 bg-indigo-50 text-indigo-800',
    green: 'border-green-200 bg-green-50 text-green-800',
    amber: 'border-amber-200 bg-amber-50 text-amber-800',
    blue: 'border-blue-200 bg-blue-50 text-blue-800',
    red: 'border-red-200 bg-red-50 text-red-800',
};
const badges = {
    gray: 'bg-zanix-paper text-zanix-graphite ring-zanix-orbit',
    success: 'bg-green-50 text-green-800 ring-green-200',
    warning: 'bg-amber-50 text-amber-800 ring-amber-200',
    danger: 'bg-zanix-blush/40 text-zanix-deep-red ring-zanix-blush',
};

/** A customer's "Connections" tab: the money in cards, then their latest documents (App\Selling\CustomerOverview). */
export function CustomerOverview({ overview }: { overview: OverviewInfo }) {
    const t = useT();
    return (
        <div className="space-y-6">
            <dl className="grid grid-cols-2 gap-3 lg:grid-cols-3 xl:grid-cols-5">
                {overview.cards.map((card) => (
                    <div key={card.label} className={`flex min-w-0 flex-col rounded-2xl border p-4 ${tones[card.tone]}`}>
                        <dt className="text-xs font-semibold uppercase tracking-wide">{card.label}</dt>
                        <dd className="mt-1 break-words text-lg font-semibold tabular-nums">
                            <bdi>{card.value}</bdi>
                        </dd>
                        <dd className="text-xs">
                            <bdi>{card.sub}</bdi>
                        </dd>
                    </div>
                ))}
            </dl>

            {overview.sections.map((section) => (
                <section key={section.title} className="overflow-hidden rounded-2xl border border-zanix-orbit/60 bg-white">
                    <div className="flex items-center justify-between gap-3 px-5 py-3">
                        <h2 className="text-sm font-semibold">{section.title}</h2>
                        {section.rows.length > 0 && (
                            <Link href={section.url} aria-label={`${t('See all')}: ${section.title}`} className="whitespace-nowrap text-sm text-zanix-red hover:underline">
                                {t('See all')} <span aria-hidden="true" className="inline-block rtl:rotate-180">→</span>
                            </Link>
                        )}
                    </div>
                    {section.rows.length === 0 ? (
                        <p className="border-t border-zanix-orbit/60 px-5 py-6 text-sm text-zanix-graphite">{section.empty}</p>
                    ) : (
                        <div className="overflow-x-auto border-t border-zanix-orbit/60">
                            <table className="w-full text-sm">
                                <thead className="bg-zanix-paper text-xs uppercase text-zanix-graphite">
                                    <tr>
                                        {section.columns.map((column) => (
                                            <th key={column.label} scope="col" className={`whitespace-nowrap px-5 py-2 font-medium ${column.amount ? 'text-end' : 'text-start'}`}>
                                                {column.label}
                                            </th>
                                        ))}
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-zanix-orbit/40">
                                    {section.rows.map((row) => (
                                        <tr key={row.id}>
                                            <td className="whitespace-nowrap px-5 py-2.5">
                                                <Link href={row.url} className="font-medium text-zanix-red hover:underline">
                                                    <bdi>{row.name}</bdi>
                                                </Link>
                                            </td>
                                            {row.cells.map((cell, i) => (
                                                <td
                                                    key={i}
                                                    className={`whitespace-nowrap px-5 py-2.5 ${section.columns[i + 1].amount ? 'text-end tabular-nums' : ''} ${cell.tone === 'amber' ? 'font-medium text-amber-700' : cell.tone === 'muted' ? 'text-zanix-graphite' : ''}`}
                                                >
                                                    {cell.badge ? (
                                                        <span className={`rounded-full px-2 py-0.5 text-xs font-medium ring-1 ring-inset ${badges[cell.badge]}`}>{cell.text}</span>
                                                    ) : (
                                                        <bdi>{cell.text}</bdi>
                                                    )}
                                                </td>
                                            ))}
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    )}
                </section>
            ))}
        </div>
    );
}
