import { ArrowRightStartOnRectangleIcon } from '@heroicons/react/24/outline';
import { usePage } from '@inertiajs/react';
import type { ReactNode } from 'react';
import Notices from './Notices';
import { useT } from '../lib/i18n';
import type { SharedProps } from '../lib/types';

/** The frame of the customer portal (spec §6.3): the company, who is signed in, and Sign out. No sidebar: there is one screen. */
export default function PortalShell({ title, children }: { title: string; children: ReactNode }) {
    const t = useT();
    const { app, auth } = usePage<SharedProps>().props;
    const csrf = document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? '';

    return (
        <div className="min-h-screen bg-zanix-paper text-zanix-ink">
            <header className="sticky top-0 z-10 flex h-16 items-center gap-3 border-b border-zanix-orbit/60 bg-white/90 px-4 backdrop-blur sm:px-6">
                <img src="/favicon.svg" alt="" className="size-7" />
                <span className="font-semibold">{app.company ?? app.name}</span>
                <span className="flex-1" />
                {auth.portalUser && (
                    <span className="hidden text-sm text-zanix-graphite sm:inline" title={auth.portalUser.email}>
                        {auth.portalUser.name}
                    </span>
                )}
                {/* A plain form, so the sign-in page loads in full. */}
                <form method="post" action="/next/portal/logout">
                    <input type="hidden" name="_token" value={csrf} />
                    <button type="submit" className="flex items-center gap-2 rounded-lg px-2 py-1.5 text-sm text-zanix-red hover:bg-zanix-paper">
                        <ArrowRightStartOnRectangleIcon className="size-5" aria-hidden="true" />
                        {t('Sign out')}
                    </button>
                </form>
            </header>
            <main className="mx-auto max-w-6xl p-4 sm:p-6">
                <h1 className="mb-4 text-lg font-semibold">{title}</h1>
                {children}
            </main>
            <Notices />
        </div>
    );
}
