import { Head, router, usePage } from '@inertiajs/react';
import { LinkIcon } from '@heroicons/react/24/outline';
import { useState } from 'react';
import Shell from '../../components/Shell';
import { Button, Dialog } from '../../components/ui';
import { Card } from '../../components/settings';
import { useT } from '../../lib/i18n';
import type { SharedProps } from '../../lib/types';

type Props = SharedProps & { available: boolean; linked: boolean; code: string | null; botName: string | null; botUrl: string | null; minutes: number; connectUrl: string };

/** Link your Telegram to the Zanix bot to get alerts there too (spec §4.7). */
export default function Telegram() {
    const t = useT();
    const { available, linked, code, botName, botUrl, minutes, connectUrl } = usePage<Props>().props;
    const [asking, setAsking] = useState(false);
    const [busy, setBusy] = useState(false);
    const go = (method: 'post' | 'delete') => router[method](connectUrl, {}, { onStart: () => setBusy(true), onFinish: () => (setBusy(false), setAsking(false)) });

    return (
        <Shell title={t('Telegram alerts')}>
            <Head title={t('Telegram alerts')} />
            <Card>
                {!available ? (
                    <p className="text-sm">{t("Telegram alerts aren't available yet. Zanix is setting up its Telegram bot.")}</p>
                ) : code ? (
                    <div className="space-y-2 text-sm">
                        <p>
                            {t('1. Open the Zanix bot in Telegram:')}{' '}
                            <a href={botUrl ?? '#'} target="_blank" rel="noopener" className="font-medium text-zanix-red hover:underline">
                                {botName}
                            </a>
                        </p>
                        <p>{t("2. Press Start. If Telegram doesn't send it for you, send this code:")}</p>
                        <p dir="ltr" className="font-mono text-2xl font-semibold tracking-widest">
                            {code}
                        </p>
                        <p className="text-xs text-zanix-graphite">{t('The code works for :minutes minutes. Reload this page after linking.', { minutes })}</p>
                    </div>
                ) : linked ? (
                    <p className="text-sm">{t('Your Telegram is connected. Security alerts (like a sign-in from a new device) are also sent there.')}</p>
                ) : (
                    <p className="text-sm">{t('Get alerts, like a sign-in from a new device, in Telegram too. Click "Connect Telegram" to get a code.')}</p>
                )}
                {available && (
                    <div className="mt-4 flex flex-wrap gap-2">
                        <Button tone="primary" disabled={busy} onClick={() => go('post')}>
                            <span className="inline-flex items-center gap-1.5">
                                <LinkIcon className="size-4" aria-hidden="true" />
                                {linked ? t('Connect again') : t('Connect Telegram')}
                            </span>
                        </Button>
                        {linked && (
                            <Button tone="danger" disabled={busy} onClick={() => setAsking(true)}>
                                {t('Disconnect')}
                            </Button>
                        )}
                    </div>
                )}
            </Card>
            {asking && <Dialog title={t('Disconnect Telegram?')} detail={t('Alerts then only appear in Zanix.')} yes={t('Disconnect')} danger busy={busy} onNo={() => setAsking(false)} onYes={() => go('delete')} />}
        </Shell>
    );
}
