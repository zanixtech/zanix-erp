import { Head, router, usePage } from '@inertiajs/react';
import { ComputerDesktopIcon } from '@heroicons/react/24/outline';
import { useState } from 'react';
import Shell from '../../components/Shell';
import { Button, Dialog } from '../../components/ui';
import { Badge } from '../../components/settings';
import { useT } from '../../lib/i18n';
import type { SharedProps } from '../../lib/types';

type Device = { id: number; device: string; lastActive: string; ip: string | null; signedIn: string; current: boolean; signOutUrl: string | null };
type Props = SharedProps & { sessions: Device[]; signOutOthersUrl: string };

/** Where you're signed in (spec §4.9): your devices, and signing out the others. */
export default function Sessions() {
    const t = useT();
    const { sessions, signOutOthersUrl } = usePage<Props>().props;
    const [asking, setAsking] = useState(false);
    const [busy, setBusy] = useState(false);
    const send = (url: string) => router.delete(url, { preserveScroll: true, onStart: () => setBusy(true), onFinish: () => (setBusy(false), setAsking(false)) });

    return (
        <Shell title={t("Where you're signed in")}>
            <Head title={t("Where you're signed in")} />
            {sessions.length > 1 && (
                <div className="mb-4">
                    <Button tone="danger" onClick={() => setAsking(true)}>
                        {t('Sign out all other devices')}
                    </Button>
                </div>
            )}
            <ul className="space-y-3">
                {sessions.map((s) => (
                    <li key={s.id} className="flex flex-wrap items-center gap-3 rounded-2xl border border-zanix-orbit/60 bg-white p-4">
                        <ComputerDesktopIcon className="size-6 text-zanix-graphite" aria-hidden="true" />
                        <div className="flex-1">
                            <p className="font-medium">
                                {s.device} {s.current && <Badge tone="green">{t('This device')}</Badge>}
                            </p>
                            <p className="text-xs text-zanix-graphite">
                                {t('Signed in :time', { time: s.signedIn })} · {t('Last active :time', { time: s.lastActive })} · <span dir="ltr">{s.ip}</span>
                            </p>
                        </div>
                        {s.signOutUrl && (
                            <Button disabled={busy} onClick={() => send(s.signOutUrl!)}>
                                {t('Sign out')}
                            </Button>
                        )}
                    </li>
                ))}
            </ul>
            {asking && <Dialog title={t('Sign out all other devices')} detail={t('They need to sign in again.')} yes={t('Sign them out')} danger busy={busy} onNo={() => setAsking(false)} onYes={() => send(signOutOthersUrl)} />}
        </Shell>
    );
}
