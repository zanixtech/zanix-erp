import { Head, Link, router, usePage } from '@inertiajs/react';
import { PlusIcon } from '@heroicons/react/24/outline';
import { useState } from 'react';
import Shell from '../../components/Shell';
import { Dialog } from '../../components/ui';
import { useT } from '../../lib/i18n';
import type { SharedProps } from '../../lib/types';

type Lead = {
    id: number;
    name: string;
    organisation: string | null;
    value: string | null;
    owner: string | null;
    followUp: string | null;
    due: 'late' | 'today' | null;
    lostReason: string | null;
    url: string;
};
type Stage = { stage: string; label: string; count: number; total: string | null; leads: Lead[] };
type Props = SharedProps & { mine: boolean; canMove: boolean; newUrl: string; stages: Stage[] };

const LOST = 'Lost';

/** The leads pipeline (spec §4.12): drag a card to another column, or use "Move to"; Lost asks why. */
export default function Pipeline() {
    const t = useT();
    const { mine, canMove, newUrl, stages } = usePage<Props>().props;
    const [dragged, setDragged] = useState<{ id: number; from: string } | null>(null);
    const [over, setOver] = useState<string | null>(null);
    const [asking, setAsking] = useState<{ lead: Lead } | null>(null);
    const [reason, setReason] = useState('');
    const [busy, setBusy] = useState(false);

    const move = (lead: Lead, stage: string, why?: string) =>
        router.post(`/next/crm/pipeline/${lead.id}/move`, { stage, reason: why ?? null }, {
            preserveScroll: true,
            onStart: () => setBusy(true),
            onFinish: () => {
                setBusy(false);
                setAsking(null);
                setReason('');
            },
        });
    const moveTo = (lead: Lead, stage: string) => {
        if (stage === LOST) setAsking({ lead });
        else move(lead, stage);
    };
    const find = (id: number) => stages.flatMap((s) => s.leads).find((l) => l.id === id);

    return (
        <Shell title={t('Pipeline')}>
            <Head title={t('Pipeline')} />
            <div className="mb-4 flex flex-wrap items-center gap-3">
                <label className="inline-flex items-center gap-2 text-sm">
                    <input
                        type="checkbox"
                        checked={mine}
                        onChange={(e) => router.get('/next/crm/pipeline', e.target.checked ? { mine: 1 } : {}, { preserveScroll: true })}
                        className="rounded border-zanix-orbit text-zanix-red"
                    />
                    {t('Only my leads')}
                </label>
                <span className="flex-1" />
                <Link href={newUrl} className="inline-flex items-center gap-1.5 rounded-lg bg-zanix-red px-3 py-2 text-sm font-medium text-white hover:bg-zanix-deep-red">
                    <PlusIcon className="size-4" aria-hidden="true" />
                    {t('New lead')}
                </Link>
            </div>
            <div className="flex gap-3 overflow-x-auto pb-4">
                {stages.map((s) => (
                    <section
                        key={s.stage}
                        aria-label={s.label}
                        onDragOver={(e) => {
                            if (!dragged || dragged.from === s.stage) return;
                            e.preventDefault();
                            setOver(s.stage);
                        }}
                        onDragLeave={() => setOver((o) => (o === s.stage ? null : o))}
                        onDrop={(e) => {
                            e.preventDefault();
                            const lead = dragged && find(dragged.id);
                            setOver(null);
                            setDragged(null);
                            if (lead && dragged.from !== s.stage) moveTo(lead, s.stage);
                        }}
                        className={`flex w-72 shrink-0 flex-col rounded-2xl border p-3 ${over === s.stage ? 'border-zanix-red bg-zanix-red/5' : 'border-zanix-orbit/60 bg-zanix-paper'}`}
                    >
                        <header className="mb-3 flex items-baseline justify-between gap-2">
                            <h2 className="font-semibold text-zanix-ink">
                                {s.label} <span className="text-sm font-normal text-zanix-graphite">({s.count})</span>
                            </h2>
                            {s.total && (
                                <span className="text-xs text-zanix-graphite tabular-nums" dir="ltr">
                                    {s.total}
                                </span>
                            )}
                        </header>
                        <ul className="flex min-h-16 flex-col gap-2">
                            {s.leads.map((lead) => (
                                <li
                                    key={lead.id}
                                    draggable={canMove && !busy}
                                    onDragStart={(e) => {
                                        e.dataTransfer.effectAllowed = 'move';
                                        e.dataTransfer.setData('text/plain', String(lead.id));
                                        setDragged({ id: lead.id, from: s.stage });
                                    }}
                                    onDragEnd={() => {
                                        setDragged(null);
                                        setOver(null);
                                    }}
                                    className={`rounded-xl border border-zanix-orbit/60 bg-white p-3 text-sm shadow-sm ${canMove ? 'cursor-grab' : ''} ${dragged?.id === lead.id ? 'opacity-50' : ''}`}
                                >
                                    <Link href={lead.url} className="font-medium text-zanix-ink hover:text-zanix-red">
                                        {lead.name}
                                    </Link>
                                    {lead.organisation && <p className="text-zanix-graphite">{lead.organisation}</p>}
                                    <div className="mt-1 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-zanix-graphite">
                                        {lead.value && (
                                            <span className="tabular-nums" dir="ltr">
                                                {lead.value}
                                            </span>
                                        )}
                                        {lead.owner && <span>{lead.owner}</span>}
                                        {lead.followUp && (
                                            <span className={lead.due === 'late' ? 'font-medium text-zanix-red' : lead.due === 'today' ? 'font-medium text-amber-700' : ''}>
                                                {t('Follow up :date', { date: lead.followUp })}
                                            </span>
                                        )}
                                    </div>
                                    {lead.lostReason && <p className="mt-1 text-xs italic text-zanix-graphite">{lead.lostReason}</p>}
                                    {canMove && (
                                        <label className="mt-2 flex items-center gap-2 text-xs text-zanix-graphite">
                                            {t('Move to')}
                                            <select
                                                value=""
                                                disabled={busy}
                                                onChange={(e) => e.target.value && moveTo(lead, e.target.value)}
                                                className="min-w-0 flex-1 rounded-md border border-zanix-orbit bg-white px-2 py-1 text-xs"
                                            >
                                                <option value="">—</option>
                                                {stages
                                                    .filter((o) => o.stage !== s.stage)
                                                    .map((o) => (
                                                        <option key={o.stage} value={o.stage}>
                                                            {o.label}
                                                        </option>
                                                    ))}
                                            </select>
                                        </label>
                                    )}
                                </li>
                            ))}
                        </ul>
                    </section>
                ))}
            </div>
            {asking && (
                <Dialog
                    title={t('Why was this lead lost?')}
                    detail={asking.lead.name}
                    yes={t('Mark as lost')}
                    danger
                    busy={busy || !reason.trim()}
                    onYes={() => reason.trim() && move(asking.lead, LOST, reason.trim())}
                    onNo={() => {
                        setAsking(null);
                        setReason('');
                    }}
                >
                    <label className="block text-sm">
                        <span className="sr-only">{t('Lost reason')}</span>
                        <textarea
                            autoFocus
                            rows={3}
                            maxLength={500}
                            value={reason}
                            onChange={(e) => setReason(e.target.value)}
                            className="mt-2 w-full rounded-lg border border-zanix-orbit px-3 py-2"
                        />
                    </label>
                </Dialog>
            )}
        </Shell>
    );
}
