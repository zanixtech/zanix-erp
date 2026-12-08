import { Head, router, usePage } from '@inertiajs/react';
import { ComputerDesktopIcon } from '@heroicons/react/24/outline';
import { useState } from 'react';
import Shell from '../../components/Shell';
import { Button } from '../../components/ui';
import { useT } from '../../lib/i18n';
import type { SharedProps } from '../../lib/types';

type Device = { id: number; device: string; lastActive: string; ip: string | null; signOutUrl: string };
type Props = SharedProps & { intro: string; sessions: Device[] };

/** After signing in on one device too many (spec §4.9): sign out another to continue here, or cancel. */
export default function DeviceLimit() {
    const t = useT();
    const { intro, sessions } = usePage<Props>().props;
    const [busy, setBusy] = useState(false);
    const csrf = document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? '';

    return (
        <Shell title={t('You are signed in on too many devices')}>
            <Head title={t('You are signed in on too many devices')} />
            <p className="mb-4 text-sm text-zanix-graphite">{intro}</p>
            <ul className="space-y-3">
                {sessions.map((s) => (
                    <li key={s.id} className="flex flex-wrap items-center gap-3 rounded-2xl border border-zanix-orbit/60 bg-white p-4">
                        <ComputerDesktopIcon className="size-6 text-zanix-graphite" aria-hidden="true" />
                        <div className="flex-1">
                            <p className="font-medium">{s.device}</p>
                            <p className="text-xs text-zanix-graphite">
                                {t('Last active :time', { time: s.lastActive })} · <span dir="ltr">{s.ip}</span>
                            </p>
                        </div>
                        <Button tone="danger" disabled={busy} onClick={() => router.delete(s.signOutUrl, { onStart: () => setBusy(true), onFinish: () => setBusy(false) })}>
                            {t('Sign out this device')}
                        </Button>
                    </li>
                ))}
            </ul>
            {/* Signing out loads the sign-in page in full. */}
            <form method="post" action="/next/logout" className="mt-6">
                <input type="hidden" name="_token" value={csrf} />
                <Button type="submit">{t('Cancel and sign me out')}</Button>
            </form>
        </Shell>
    );
}
