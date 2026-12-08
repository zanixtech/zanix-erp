import { Head, useForm, usePage } from '@inertiajs/react';
import type { FormEvent, ReactNode } from 'react';
import Notices from './Notices';
import { Check, Field, control } from './settings';
import { Button } from './ui';
import { useT } from '../lib/i18n';
import type { SharedProps } from '../lib/types';

/**
 * The sign-in box (spec §4.9): email, password and "keep me signed in". The
 * server (App\Auth\SignIn) checks the password and locks an account after
 * too many wrong tries; its message appears at the email field.
 */
export default function SignInForm({ title, intro, action, footer, message }: { title: string; intro?: string; action: string; footer?: ReactNode; message?: string | null }) {
    const t = useT();
    const { app } = usePage<SharedProps>().props;
    const form = useForm({ email: '', password: '', remember: false });
    const e = form.errors as Record<string, string | undefined>;

    const submit = (ev: FormEvent) => {
        ev.preventDefault();
        form.post(action, { onFinish: () => form.reset('password') });
    };

    return (
        <div className="flex min-h-screen items-center justify-center bg-zanix-paper p-4 text-zanix-ink">
            <Head title={title} />
            <form onSubmit={submit} className="w-full max-w-sm rounded-2xl border border-zanix-orbit/60 bg-white p-6 shadow-sm" noValidate>
                <div className="mb-5 flex flex-col items-center gap-2 text-center">
                    <img src="/favicon.svg" alt="" className="size-10" />
                    {app.company && <p className="text-sm text-zanix-graphite">{app.company}</p>}
                    <h1 className="text-xl font-semibold">{title}</h1>
                    {intro && <p className="text-sm text-zanix-graphite">{intro}</p>}
                </div>
                {message && (
                    <p className="mb-4 rounded-lg border border-zanix-red/30 bg-zanix-blush/30 px-3 py-2 text-sm" role="status">
                        {message}
                    </p>
                )}
                <div className="grid gap-4">
                    <Field label={t('Email')} required error={e.email}>
                        {(id, invalid) => (
                            <input
                                id={id}
                                type="email"
                                autoComplete="username"
                                autoFocus
                                aria-invalid={invalid}
                                className={control}
                                value={form.data.email}
                                onChange={(ev) => form.setData('email', ev.target.value)}
                            />
                        )}
                    </Field>
                    <Field label={t('Password')} required error={e.password}>
                        {(id, invalid) => (
                            <input
                                id={id}
                                type="password"
                                autoComplete="current-password"
                                aria-invalid={invalid}
                                className={control}
                                value={form.data.password}
                                onChange={(ev) => form.setData('password', ev.target.value)}
                            />
                        )}
                    </Field>
                    <Check label={t('Keep me signed in')} checked={form.data.remember} onChange={(on) => form.setData('remember', on)} />
                    <Button tone="primary" type="submit" disabled={form.processing}>
                        {t('Sign in')}
                    </Button>
                </div>
                {footer && <div className="mt-5 text-center text-sm text-zanix-graphite">{footer}</div>}
            </form>
            <Notices />
        </div>
    );
}
