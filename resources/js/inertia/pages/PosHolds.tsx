import { Head, Link, router, usePage } from '@inertiajs/react';
import { ArrowPathIcon, CheckIcon } from '@heroicons/react/24/outline';
import { useState } from 'react';
import Shell from '../components/Shell';
import { Cell, Row, Table } from '../components/settings';
import { Dialog } from '../components/ui';
import { useT } from '../lib/i18n';
import type { SharedProps } from '../lib/types';

type Sale = { id: number; soldAt: string | null; shift: string; what: string; cash: string | null; error: string; retryUrl: string; resolveUrl: string };
type Props = SharedProps & { sales: Sale[]; reviewUrl: string };

/** Offline till sales that couldn't be recorded (spec §6.4: never lost): fix the reason, then Retry. */
export default function PosHolds() {
    const t = useT();
    const { sales, reviewUrl } = usePage<Props>().props;
    const [resolving, setResolving] = useState<Sale | null>(null);
    const [busy, setBusy] = useState<number | null>(null);

    return (
        <Shell title={t('Offline sales to review')}>
            <Head title={t('Offline sales to review')} />
            <p className="mb-4 max-w-3xl text-sm text-zanix-graphite">
                {t('Sales a till made offline that couldn\'t be recorded when it came back online. Fix the reason (for example receive the stock or open the year), then Retry; or record the sale yourself and mark it resolved.')}{' '}
                <Link href={reviewUrl} className="text-zanix-red hover:underline">
                    {t('Sales that were recorded but need a look (stock went below zero) are in Till Sales to Review.')}
                </Link>
            </p>
            <Table head={[t('Sold'), t('Shift'), t('What was sold'), t('Cash taken'), t('Why it was held'), '']} empty={sales.length === 0 && t('No offline sales are waiting.')}>
                {sales.map((s) => (
                    <Row key={s.id}>
                        <Cell className="whitespace-nowrap">{s.soldAt}</Cell>
                        <Cell className="whitespace-nowrap text-zanix-graphite">{s.shift}</Cell>
                        <Cell>{s.what}</Cell>
                        <Cell className="whitespace-nowrap text-end tabular-nums">{s.cash}</Cell>
                        <Cell className="text-zanix-deep-red">{s.error}</Cell>
                        <Cell className="whitespace-nowrap text-end">
                            <button
                                type="button"
                                disabled={busy === s.id}
                                className="me-3 inline-flex items-center gap-1 text-xs text-zanix-red hover:underline disabled:opacity-50"
                                onClick={() => router.post(s.retryUrl, {}, { preserveScroll: true, onStart: () => setBusy(s.id), onFinish: () => setBusy(null) })}
                            >
                                <ArrowPathIcon className="size-3.5" aria-hidden="true" />
                                {t('Retry')}
                            </button>
                            <button type="button" className="inline-flex items-center gap-1 text-xs text-zanix-red hover:underline" onClick={() => setResolving(s)}>
                                <CheckIcon className="size-3.5" aria-hidden="true" />
                                {t('Mark resolved')}
                            </button>
                        </Cell>
                    </Row>
                ))}
            </Table>
            {resolving && (
                <Dialog
                    title={t('Mark resolved?')}
                    detail={t('Only when the sale was recorded some other way.')}
                    yes={t('Mark resolved')}
                    onNo={() => setResolving(null)}
                    onYes={() => router.post(resolving.resolveUrl, {}, { preserveScroll: true, onFinish: () => setResolving(null) })}
                />
            )}
        </Shell>
    );
}
