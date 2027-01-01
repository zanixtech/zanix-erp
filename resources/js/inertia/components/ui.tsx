import { Link } from '@inertiajs/react';
import type { ReactNode } from 'react';
import { useT } from '../lib/i18n';

/** A question in front of the page: what happens, then Go back or the step itself. */
export function Dialog({
    title,
    detail,
    yes,
    danger,
    busy,
    blocked,
    onYes,
    onNo,
    extra,
    children,
}: {
    title: string;
    detail?: string;
    yes: string;
    danger?: boolean;
    busy?: boolean;
    /** Only says why something can't be done: nothing to say yes to. */
    blocked?: boolean;
    onYes: () => void;
    onNo: () => void;
    /** Another way out, shown at the start of the footer (e.g. "Back to the standard layout"). */
    extra?: ReactNode;
    children?: ReactNode;
}) {
    const t = useT();
    return (
        <div className="fixed inset-0 z-40 flex items-center justify-center bg-zanix-ink/30 p-4" onKeyDown={(e) => e.key === 'Escape' && onNo()}>
            <div role="dialog" aria-modal="true" aria-labelledby="dialog-title" className="w-full max-w-md rounded-2xl bg-white p-5 shadow-xl">
                <h2 id="dialog-title" className="text-base font-semibold">
                    {title}
                </h2>
                {detail && <p className="mt-2 text-sm text-zanix-graphite">{detail}</p>}
                {children && <div className="mt-4">{children}</div>}
                <div className="mt-5 flex justify-end gap-2">
                    {extra && <div className="me-auto">{extra}</div>}
                    <Button onClick={onNo} autoFocus>
                        {t('Go back')}
                    </Button>
                    {!blocked && (
                        <Button tone={danger ? 'danger' : 'primary'} onClick={onYes} disabled={busy}>
                            {yes}
                        </Button>
                    )}
                </div>
            </div>
        </div>
    );
}

export function Button({
    tone = 'plain',
    type = 'button',
    children,
    ...props
}: { tone?: 'plain' | 'primary' | 'danger'; type?: 'button' | 'submit'; children: ReactNode; onClick?: () => void; disabled?: boolean; autoFocus?: boolean; form?: string }) {
    const look = {
        plain: 'border border-zanix-orbit bg-white hover:border-zanix-red',
        primary: 'bg-zanix-red text-white hover:bg-zanix-deep-red',
        danger: 'border border-zanix-red/50 bg-white text-zanix-red hover:bg-zanix-blush/30',
    }[tone];
    return (
        <button type={type} className={`rounded-lg px-3 py-2 text-sm font-medium disabled:opacity-50 ${look}`} {...props}>
            {children}
        </button>
    );
}


const ACTION = 'inline-flex min-h-11 shrink-0 items-center justify-center rounded-[10px] text-[15px]';

/** A large button that opens a screen, as on Home and All apps; "main" is the one in red. */
export function ActionLink({ href, main, label, children }: { href: string; main?: boolean; /** Said in full to a screen reader, e.g. which customer. */ label?: string; children: ReactNode }) {
    return (
        <Link href={href} aria-label={label} className={`${ACTION} ${main ? 'bg-zanix-red px-[18px] font-semibold text-white hover:bg-zanix-deep-red' : 'border border-zanix-orbit bg-white px-4 font-medium hover:border-zanix-red'}`}>
            {children}
        </Link>
    );
}
