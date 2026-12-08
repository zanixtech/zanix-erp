import { Head, Link, useForm, usePage } from '@inertiajs/react';
import { ArrowDownTrayIcon, ClipboardDocumentIcon, ShieldCheckIcon } from '@heroicons/react/24/outline';
import { useState, type FormEvent } from 'react';
import Shell from '../../components/Shell';
import { Badge, Card, Field, control } from '../../components/settings';
import { Button, Dialog } from '../../components/ui';
import { useT } from '../../lib/i18n';
import type { SharedProps } from '../../lib/types';

type Props = SharedProps & {
    enabled: boolean;
    required: boolean;
    recoveryCodesLeft: number;
    setup: { secret: string; qr: string } | null;
    recoveryCodes: string[] | null;
    continueUrl: string | null;
    urls: { profile: string; twoFactor: string; recoveryCodes: string };
};

function CodeInput({ id, invalid, value, onChange }: { id: string; invalid: boolean; value: string; onChange: (v: string) => void }) {
    return (
        <input
            id={id}
            inputMode="numeric"
            autoComplete="one-time-code"
            maxLength={6}
            dir="ltr"
            aria-invalid={invalid}
            className={`${control} max-w-40 text-center text-lg tracking-[0.4em]`}
            value={value}
            onChange={(e) => onChange(e.target.value)}
        />
    );
}

/** Recovery codes, shown once: copy or download them before going on. */
function RecoveryCodes({ codes, continueUrl }: { codes: string[]; continueUrl: string | null }) {
    const t = useT();
    const [copied, setCopied] = useState(false);
    const text = codes.join('\n');
    const download = () => {
        const a = document.createElement('a');
        a.href = URL.createObjectURL(new Blob([text + '\n'], { type: 'text/plain' }));
        a.download = 'zanix-recovery-codes.txt';
        a.click();
        URL.revokeObjectURL(a.href);
    };

    return (
        <Card title={t('Your recovery codes')} description={t('Keep these somewhere safe, away from your phone. If you lose your phone, each code signs you in once. They are shown only now.')}>
            <ul className="grid grid-cols-1 gap-1 rounded-xl bg-zanix-paper p-4 font-mono text-sm sm:grid-cols-2" dir="ltr">
                {codes.map((c) => (
                    <li key={c}>{c}</li>
                ))}
            </ul>
            <div className="mt-4 flex flex-wrap items-center gap-2">
                <Button onClick={() => navigator.clipboard?.writeText(text).then(() => setCopied(true))}>
                    <span className="inline-flex items-center gap-1">
                        <ClipboardDocumentIcon className="size-4" aria-hidden="true" />
                        {copied ? t('Copied') : t('Copy')}
                    </span>
                </Button>
                <Button onClick={download}>
                    <span className="inline-flex items-center gap-1">
                        <ArrowDownTrayIcon className="size-4" aria-hidden="true" />
                        {t('Download')}
                    </span>
                </Button>
                {continueUrl && (
                    <Link href={continueUrl} className="ms-auto rounded-lg bg-zanix-red px-4 py-2 text-sm font-medium text-white hover:bg-zanix-deep-red">
                        {t('I have saved them, continue')}
                    </Link>
                )}
            </div>
        </Card>
    );
}

function SetUp({ setup, required, url }: { setup: { secret: string; qr: string }; required: boolean; url: string }) {
    const t = useT();
    const form = useForm({ code: '' });
    const submit = (ev: FormEvent) => {
        ev.preventDefault();
        form.post(url, { preserveScroll: true, onFinish: () => form.reset() });
    };

    return (
        <form onSubmit={submit}>
            <Card title={t('Set up two-factor sign-in')}>
                {required && (
                    <p className="mb-4 rounded-lg border border-zanix-red/30 bg-zanix-blush/30 px-3 py-2 text-sm" role="status">
                        {t('Your company requires two-factor sign-in for your account. Set it up to continue.')}
                    </p>
                )}
                <ol className="grid gap-5 text-sm">
                    <li>
                        <p className="font-medium">{t('1. Install an authenticator app on your phone')}</p>
                        <p className="text-zanix-graphite">{t('For example Google Authenticator or Microsoft Authenticator.')}</p>
                    </li>
                    <li>
                        <p className="font-medium">{t('2. Scan this code with the app')}</p>
                        <img src={setup.qr} alt={t('QR code for your authenticator app')} className="mt-2 size-44 rounded-lg border border-zanix-orbit/60 bg-white p-2" />
                        <p className="mt-2 text-zanix-graphite">
                            {t('Can\'t scan it? Type this key in the app instead:')}{' '}
                            <code className="select-all rounded bg-zanix-paper px-1.5 py-0.5 font-mono" dir="ltr">
                                {setup.secret}
                            </code>
                        </p>
                    </li>
                    <li>
                        <Field label={t('3. Type the 6-digit code the app shows')} required error={form.errors.code}>
                            {(id, invalid) => <CodeInput id={id} invalid={invalid} value={form.data.code} onChange={(v) => form.setData('code', v)} />}
                        </Field>
                    </li>
                </ol>
                <div className="mt-4">
                    <Button tone="primary" type="submit" disabled={form.processing}>
                        {t('Turn on two-factor sign-in')}
                    </Button>
                </div>
            </Card>
        </form>
    );
}

function Manage({ codesLeft, urls }: { codesLeft: number; urls: Props['urls'] }) {
    const t = useT();
    const [asking, setAsking] = useState<'codes' | 'off' | null>(null);
    const [useRecovery, setUseRecovery] = useState(false);
    const form = useForm({ code: '', recovery_code: '' });
    const e = form.errors as Record<string, string | undefined>;
    const close = () => {
        setAsking(null);
        setUseRecovery(false);
        form.reset();
        form.clearErrors();
    };
    const go = () => {
        const options = { preserveScroll: true, onSuccess: close };
        if (asking === 'codes') form.post(urls.recoveryCodes, options);
        else form.delete(urls.twoFactor, options);
    };

    return (
        <Card title={t('Two-factor sign-in')}>
            <div className="flex flex-wrap items-center gap-3 text-sm">
                <Badge tone="green">
                    <span className="inline-flex items-center gap-1">
                        <ShieldCheckIcon className="size-3.5" aria-hidden="true" />
                        {t('On')}
                    </span>
                </Badge>
                <span className="text-zanix-graphite">{t(':count recovery codes left', { count: codesLeft })}</span>
            </div>
            <div className="mt-4 flex flex-wrap gap-2">
                <Button onClick={() => setAsking('codes')}>{t('New recovery codes')}</Button>
                <Button tone="danger" onClick={() => setAsking('off')}>
                    {t('Turn off two-factor sign-in')}
                </Button>
            </div>
            {asking && (
                <Dialog
                    title={asking === 'codes' ? t('Make new recovery codes?') : t('Turn off two-factor sign-in?')}
                    detail={asking === 'codes' ? t('Your old recovery codes stop working.') : t('Signing in will need only your password. If your company requires two-factor sign-in, you will be asked to set it up again.')}
                    yes={asking === 'codes' ? t('Make new codes') : t('Turn off')}
                    danger={asking === 'off'}
                    busy={form.processing}
                    onNo={close}
                    onYes={go}
                >
                    {asking === 'off' && useRecovery ? (
                        <Field label={t('Recovery code')} required error={e.recovery_code}>
                            {(id, invalid) => <input id={id} dir="ltr" autoFocus aria-invalid={invalid} className={control} value={form.data.recovery_code} onChange={(ev) => form.setData('recovery_code', ev.target.value)} />}
                        </Field>
                    ) : (
                        <Field label={t('Code from your authenticator app')} required error={e.code}>
                            {(id, invalid) => <CodeInput id={id} invalid={invalid} value={form.data.code} onChange={(v) => form.setData('code', v)} />}
                        </Field>
                    )}
                    {asking === 'off' && (
                        <button
                            type="button"
                            className="mt-2 text-xs text-zanix-red hover:underline"
                            onClick={() => {
                                setUseRecovery(!useRecovery);
                                form.reset();
                                form.clearErrors();
                            }}
                        >
                            {useRecovery ? t('Use the code from the app instead') : t('Lost your phone? Use a recovery code')}
                        </button>
                    )}
                </Dialog>
            )}
        </Card>
    );
}

/** Two-factor sign-in with an authenticator app (spec §4.9). */
export default function TwoFactor() {
    const t = useT();
    const { enabled, required, recoveryCodesLeft, setup, recoveryCodes, continueUrl, urls } = usePage<Props>().props;

    return (
        <Shell title={t('Two-factor sign-in')}>
            <Head title={t('Two-factor sign-in')} />
            <div className="grid max-w-2xl gap-6">
                <p className="text-sm text-zanix-graphite">
                    {t('After your password, signing in also asks for a code from an authenticator app on your phone, so a stolen password alone is not enough.')}{' '}
                    <Link href={urls.profile} className="text-zanix-red hover:underline">
                        {t('Back to your profile')}
                    </Link>
                </p>
                {recoveryCodes && <RecoveryCodes codes={recoveryCodes} continueUrl={continueUrl} />}
                {enabled ? <Manage codesLeft={recoveryCodesLeft} urls={urls} /> : setup && <SetUp setup={setup} required={required} url={urls.twoFactor} />}
            </div>
        </Shell>
    );
}
