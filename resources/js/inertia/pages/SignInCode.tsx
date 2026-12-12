import { Head, Link, useForm, usePage } from '@inertiajs/react';
import { useState, type FormEvent } from 'react';
import Notices from '../components/Notices';
import { Field, control } from '../components/settings';
import { Button } from '../components/ui';
import { useT } from '../lib/i18n';
import type { SharedProps } from '../lib/types';

/** The second step of signing in (spec §4.9): the code from the authenticator app, or a recovery code. */
export default function SignInCode() {
    const t = useT();
    const { app, action, backUrl } = usePage<SharedProps & { action: string; backUrl: string }>().props;
    const [recovery, setRecovery] = useState(false);
    const form = useForm({ code: '', recovery_code: '' });
    const e = form.errors as Record<string, string | undefined>;

    const submit = (ev: FormEvent) => {
        ev.preventDefault();
        form.post(action, { onFinish: () => form.reset() });
    };

    const switchTo = (on: boolean) => {
        setRecovery(on);
        form.reset();
        form.clearErrors();
    };

    return (
        <div className="flex min-h-screen items-center justify-center bg-zanix-paper p-4 text-zanix-ink">
            <Head title={t('Two-factor sign-in')} />
            <form onSubmit={submit} className="w-full max-w-sm rounded-2xl border border-zanix-orbit/60 bg-white p-6 shadow-sm" noValidate>
                <div className="mb-5 flex flex-col items-center gap-2 text-center">
                    <img src="/favicon.svg" alt="" className="size-10" />
                    {app.company && <p className="text-sm text-zanix-graphite">{app.company}</p>}
                    <h1 className="text-xl font-semibold">{t('Two-factor sign-in')}</h1>
                    <p className="text-sm text-zanix-graphite">
                        {recovery
                            ? t('Type one of the recovery codes you saved when you set up two-factor sign-in. Each code works once.')
                            : t('Open your authenticator app and type the 6-digit code it shows for Zanix ERP.')}
                    </p>
                </div>
                <div className="grid gap-4">
                    {recovery ? (
                        <Field label={t('Recovery code')} required error={e.recovery_code}>
                            {(id, invalid) => (
                                <input id={id} autoFocus autoComplete="one-time-code" aria-invalid={invalid} className={control} dir="ltr" value={form.data.recovery_code} onChange={(ev) => form.setData('recovery_code', ev.target.value)} />
                            )}
                        </Field>
                    ) : (
                        <Field label={t('Code')} required error={e.code}>
                            {(id, invalid) => (
                                <input
                                    id={id}
                                    autoFocus
                                    inputMode="numeric"
                                    autoComplete="one-time-code"
                                    maxLength={6}
                                    aria-invalid={invalid}
                                    className={`${control} text-center text-lg tracking-[0.4em]`}
                                    dir="ltr"
                                    value={form.data.code}
                                    onChange={(ev) => form.setData('code', ev.target.value)}
                                />
                            )}
                        </Field>
                    )}
                    <Button tone="primary" type="submit" disabled={form.processing}>
                        {t('Sign in')}
                    </Button>
                    <button type="button" className="text-sm text-zanix-red hover:underline" onClick={() => switchTo(!recovery)}>
                        {recovery ? t('Use the code from the app instead') : t('Lost your phone? Use a recovery code')}
                    </button>
                </div>
                <p className="mt-5 text-center text-sm">
                    <Link href={backUrl} className="text-zanix-graphite hover:underline">
                        {t('Back to sign in')}
                    </Link>
                </p>
            </form>
            <Notices />
        </div>
    );
}
