import { Head, router, usePage } from '@inertiajs/react';
import { ArrowDownTrayIcon, ArrowPathIcon } from '@heroicons/react/24/outline';
import { useState } from 'react';
import Shell from '../../components/Shell';
import { Button } from '../../components/ui';
import { Badge, Card } from '../../components/settings';
import { useT } from '../../lib/i18n';
import type { SharedProps } from '../../lib/types';

type Pending = { count: number; badge: string; required: string | null; what: string; notesHtml: string; running: boolean; updateUrl: string | null };
type Props = SharedProps & { version: string; since: string | null; pending: Pending | null; checkUrl: string };

/** Which version of Zanix this company runs, and the updates waiting (spec §4.8). */
export default function Version() {
    const t = useT();
    const { version, since, pending, checkUrl } = usePage<Props>().props;
    const [busy, setBusy] = useState(false);
    const csrf = document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? '';

    return (
        <Shell title={t('Zanix version')}>
            <Head title={t('Zanix version')} />
            <div className="mb-4">
                <Button disabled={busy} onClick={() => router.post(checkUrl, {}, { onStart: () => setBusy(true), onFinish: () => setBusy(false) })}>
                    <span className="inline-flex items-center gap-1.5">
                        <ArrowPathIcon className="size-4" aria-hidden="true" />
                        {t('Check for updates')}
                    </span>
                </Button>
            </div>
            <div className="space-y-4">
                <Card>
                    <div className="flex flex-wrap items-center gap-4">
                        <div className="flex-1">
                            <p className="text-xs text-zanix-graphite">{t('This company runs')}</p>
                            <p className="text-2xl font-semibold">{t('Zanix :version', { version })}</p>
                            {since && <p className="text-xs text-zanix-graphite">{t('Since :date', { date: since })}</p>}
                        </div>
                        {pending ? <Badge tone="red">{pending.badge}</Badge> : <Badge tone="green">{t('Up to date')}</Badge>}
                    </div>
                </Card>
                {pending && (
                    <Card title={t('Waiting updates')}>
                        {pending.required && <p className="mb-2 text-sm font-semibold text-zanix-red">{pending.required}</p>}
                        <p className="text-sm text-zanix-graphite">{pending.what}</p>
                        {/* Our own release notes: Markdown with HTML escaped on the server. */}
                        <div className="prose prose-sm mt-3 max-w-none" dangerouslySetInnerHTML={{ __html: pending.notesHtml }} />
                        <div className="mt-4">
                            {pending.running ? (
                                <p className="text-sm font-semibold">{t('The update is running now.')}</p>
                            ) : pending.updateUrl ? (
                                // A plain form: the "being updated" page loads in full.
                                <form method="post" action={pending.updateUrl}>
                                    <input type="hidden" name="_token" value={csrf} />
                                    <Button tone="primary" type="submit">
                                        <span className="inline-flex items-center gap-1.5">
                                            <ArrowDownTrayIcon className="size-4" aria-hidden="true" />
                                            {t('Update now')}
                                        </span>
                                    </Button>
                                </form>
                            ) : (
                                <p className="text-sm text-zanix-graphite">{t('Ask an administrator of your company to update.')}</p>
                            )}
                        </div>
                    </Card>
                )}
            </div>
        </Shell>
    );
}
