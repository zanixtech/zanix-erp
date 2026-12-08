import { Head, Link, useForm, usePage } from '@inertiajs/react';
import { ShieldCheckIcon } from '@heroicons/react/24/outline';
import type { FormEvent } from 'react';
import Shell from '../../components/Shell';
import { Badge, Card, Field, control } from '../../components/settings';
import { Button } from '../../components/ui';
import { useT } from '../../lib/i18n';
import type { SharedProps } from '../../lib/types';

type Props = SharedProps & { profile: { name: string; email: string }; twoFactor: boolean; saveUrl: string; twoFactorUrl: string };

/** Your profile (spec §4.9): name, email and password, and a way to two-factor sign-in. */
export default function Profile() {
    const t = useT();
    const { profile, twoFactor, saveUrl, twoFactorUrl } = usePage<Props>().props;
    const form = useForm({ name: profile.name, email: profile.email, password: '', password_confirmation: '', current_password: '' });
    const e = form.errors as Record<string, string | undefined>;
    const needsCurrent = form.data.password !== '' || form.data.email.trim().toLowerCase() !== profile.email;

    const save = (ev: FormEvent) => {
        ev.preventDefault();
        form.put(saveUrl, { preserveScroll: true, onSuccess: () => form.reset('password', 'password_confirmation', 'current_password') });
    };

    return (
        <Shell title={t('Your profile')}>
            <Head title={t('Your profile')} />
            <div className="grid max-w-2xl gap-6">
                <form onSubmit={save}>
                    <Card title={t('Your details')}>
                        <div className="grid gap-4">
                            <Field label={t('Name')} required error={e.name}>
                                {(id, invalid) => <input id={id} autoComplete="name" aria-invalid={invalid} className={control} value={form.data.name} onChange={(ev) => form.setData('name', ev.target.value)} />}
                            </Field>
                            <Field label={t('Email')} required error={e.email} help={t('You sign in with this email.')}>
                                {(id, invalid) => (
                                    <input id={id} type="email" autoComplete="email" dir="ltr" aria-invalid={invalid} className={control} value={form.data.email} onChange={(ev) => form.setData('email', ev.target.value)} />
                                )}
                            </Field>
                            <Field label={t('New password')} error={e.password} help={t('Leave empty to keep your password.')}>
                                {(id, invalid) => (
                                    <input id={id} type="password" autoComplete="new-password" aria-invalid={invalid} className={control} value={form.data.password} onChange={(ev) => form.setData('password', ev.target.value)} />
                                )}
                            </Field>
                            {form.data.password !== '' && (
                                <Field label={t('New password again')} required error={e.password_confirmation}>
                                    {(id, invalid) => (
                                        <input
                                            id={id}
                                            type="password"
                                            autoComplete="new-password"
                                            aria-invalid={invalid}
                                            className={control}
                                            value={form.data.password_confirmation}
                                            onChange={(ev) => form.setData('password_confirmation', ev.target.value)}
                                        />
                                    )}
                                </Field>
                            )}
                            {needsCurrent && (
                                <Field label={t('Current password')} required error={e.current_password} help={t('To change your email or password, confirm it is you.')}>
                                    {(id, invalid) => (
                                        <input
                                            id={id}
                                            type="password"
                                            autoComplete="current-password"
                                            aria-invalid={invalid}
                                            className={control}
                                            value={form.data.current_password}
                                            onChange={(ev) => form.setData('current_password', ev.target.value)}
                                        />
                                    )}
                                </Field>
                            )}
                        </div>
                        <div className="mt-4">
                            <Button tone="primary" type="submit" disabled={form.processing}>
                                {t('Save')}
                            </Button>
                        </div>
                    </Card>
                </form>
                <Card title={t('Two-factor sign-in')} description={t('After your password, signing in also asks for a code from an authenticator app on your phone, so a stolen password alone is not enough.')}>
                    <div className="flex flex-wrap items-center gap-3">
                        <Badge tone={twoFactor ? 'green' : 'gray'}>{twoFactor ? t('On') : t('Off')}</Badge>
                        <Link href={twoFactorUrl} className="inline-flex items-center gap-1 text-sm text-zanix-red hover:underline">
                            <ShieldCheckIcon className="size-4" aria-hidden="true" />
                            {twoFactor ? t('Manage two-factor sign-in') : t('Set up two-factor sign-in')}
                        </Link>
                    </div>
                </Card>
            </div>
        </Shell>
    );
}
