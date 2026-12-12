import { usePage } from '@inertiajs/react';
import { CheckCircleIcon, ExclamationTriangleIcon, InformationCircleIcon, XCircleIcon, XMarkIcon } from '@heroicons/react/24/outline';
import { useEffect, useRef, useState } from 'react';
import { useT } from '../lib/i18n';
import type { Notice, SharedProps } from '../lib/types';

const look = {
    success: { icon: CheckCircleIcon, colour: 'text-green-700' },
    info: { icon: InformationCircleIcon, colour: 'text-sky-700' },
    warning: { icon: ExclamationTriangleIcon, colour: 'text-amber-600' },
    danger: { icon: XCircleIcon, colour: 'text-zanix-red' },
};

/** Messages from the server (App\Notices\Notice::send), each shown once; persistent ones stay until closed. */
export default function Notices() {
    const { notices } = usePage<SharedProps>().props;
    const [shown, setShown] = useState<(Notice & { id: number })[]>([]);

    useEffect(() => {
        if (notices.length) {
            setShown((now) => [...now, ...notices.map((n, i) => ({ ...n, id: Date.now() + i }))]);
        }
    }, [notices]);

    const close = (id: number) => setShown((now) => now.filter((n) => n.id !== id));

    return (
        <div aria-live="polite" className="pointer-events-none fixed end-4 top-20 z-50 flex w-full max-w-sm flex-col gap-2">
            {shown.map((notice) => (
                <Toast key={notice.id} notice={notice} onClose={() => close(notice.id)} />
            ))}
        </div>
    );
}

function Toast({ notice, onClose }: { notice: Notice; onClose: () => void }) {
    const t = useT();
    const { icon: LevelIcon, colour } = look[notice.level];
    const closeLater = useRef(onClose);
    closeLater.current = onClose;

    // Counted from when it appears; other notices arriving don't restart it.
    useEffect(() => {
        if (notice.persistent) return;
        const timer = window.setTimeout(() => closeLater.current(), 6000);
        return () => window.clearTimeout(timer);
    }, [notice.persistent]);

    return (
        <div role={notice.level === 'danger' ? 'alert' : 'status'} className="pointer-events-auto flex gap-3 rounded-xl border border-zanix-orbit/60 bg-white p-4 shadow-lg">
            <LevelIcon className={`size-6 shrink-0 ${colour}`} aria-hidden="true" />
            <div className="min-w-0 flex-1 text-sm">
                <p className="font-medium">{notice.title}</p>
                {notice.body && <p className="mt-1 whitespace-pre-line text-zanix-graphite">{notice.body}</p>}
                {notice.links.length > 0 && (
                    <div className="mt-2 flex flex-wrap gap-3">
                        {notice.links.map((link) => (
                            <a key={link.url} href={link.url} className="font-medium text-zanix-red hover:underline">
                                {link.label}
                            </a>
                        ))}
                    </div>
                )}
            </div>
            <button type="button" onClick={onClose} className="self-start text-zanix-graphite hover:text-zanix-ink" aria-label={t('Close')}>
                <XMarkIcon className="size-5" aria-hidden="true" />
            </button>
        </div>
    );
}
