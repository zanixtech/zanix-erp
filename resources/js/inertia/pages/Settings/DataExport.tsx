import { Head, router, usePage } from '@inertiajs/react';
import { ArrowDownTrayIcon } from '@heroicons/react/24/outline';
import { useState } from 'react';
import Shell from '../../components/Shell';
import { Button } from '../../components/ui';
import { Card } from '../../components/settings';
import { useT } from '../../lib/i18n';
import type { SharedProps } from '../../lib/types';

type Export = { name: string; size: string; made: string; url: string };
type Props = SharedProps & { intro: string; exports: Export[]; prepareUrl: string };

/** Export all data (spec §8.3): one ZIP with every record and file, made in the background. */
export default function DataExport() {
    const t = useT();
    const { intro, exports, prepareUrl } = usePage<Props>().props;
    const [busy, setBusy] = useState(false);

    return (
        <Shell title={t('Export all data')}>
            <Head title={t('Export all data')} />
            <div className="space-y-4">
                <Card>
                    <p className="text-sm">{intro}</p>
                    <div className="mt-4">
                        <Button tone="primary" disabled={busy} onClick={() => router.post(prepareUrl, {}, { onStart: () => setBusy(true), onFinish: () => setBusy(false) })}>
                            <span className="inline-flex items-center gap-1.5">
                                <ArrowDownTrayIcon className="size-4" aria-hidden="true" />
                                {t('Prepare an export')}
                            </span>
                        </Button>
                    </div>
                </Card>
                {exports.length > 0 && (
                    <Card title={t('Ready to download')}>
                        <ul className="space-y-2 text-sm">
                            {exports.map((x) => (
                                <li key={x.name}>
                                    <a href={x.url} className="font-medium text-zanix-red hover:underline">
                                        {x.name}
                                    </a>{' '}
                                    <span className="text-zanix-graphite">
                                        {x.made} · {x.size}
                                    </span>
                                </li>
                            ))}
                        </ul>
                    </Card>
                )}
            </div>
        </Shell>
    );
}
