import { Head, useForm, usePage } from '@inertiajs/react';
import type { FormEvent } from 'react';
import Shell from '../../components/Shell';
import { Button } from '../../components/ui';
import { Card, Field, Select, control } from '../../components/settings';
import { useT } from '../../lib/i18n';
import type { Option, SharedProps } from '../../lib/types';

type Values = { mode: string; host: string; port: string; encryption: string; username: string; password: string; from_address: string; from_name: string };
type Props = SharedProps & { values: Values; hasPassword: boolean; modes: { value: string; label: string; description: string }[]; encryptions: Option[]; saveUrl: string; testUrl: string };

/** How this company sends email (spec §4.7): its own account, Zanix's, or none. Never a silent fallback. */
export default function EmailSettings() {
    const t = useT();
    const { values, hasPassword, modes, encryptions, saveUrl, testUrl } = usePage<Props>().props;
    const form = useForm<Values>(values);
    const e = form.errors as Record<string, string | undefined>;
    const own = form.data.mode === 'own';
    const done = { preserveScroll: true, onSuccess: () => form.setData('password', '') };

    const save = (ev: FormEvent) => {
        ev.preventDefault();
        form.put(saveUrl, done);
    };

    return (
        <Shell title={t('Email')}>
            <Head title={t('Email')} />
            <form onSubmit={save} className="space-y-4">
                <Card title={t('How should this company send email?')}>
                    <fieldset className="space-y-3">
                        <legend className="sr-only">{t('How should this company send email?')}</legend>
                        {modes.map((m) => (
                            <label key={m.value} className="flex items-start gap-2 text-sm">
                                <input type="radio" name="mode" className="mt-0.5 size-4 accent-zanix-red" checked={form.data.mode === m.value} onChange={() => form.setData('mode', m.value)} />
                                <span>
                                    <span className="font-medium">{m.label}</span>
                                    <span className="block text-xs text-zanix-graphite">{m.description}</span>
                                </span>
                            </label>
                        ))}
                    </fieldset>
                    {e.mode && <p className="mt-2 text-xs text-zanix-red">{e.mode}</p>}
                </Card>
                {own && (
                    <Card title={t('Your email account')} description={t('Your email provider gives these details (often under "SMTP" or "outgoing mail").')}>
                        <div className="grid gap-4 sm:grid-cols-2">
                            <Field label={t('Server (SMTP host)')} required error={e.host}>
                                {(id) => <input id={id} dir="ltr" className={control} placeholder="smtp.example.com" value={form.data.host} onChange={(ev) => form.setData('host', ev.target.value)} />}
                            </Field>
                            <Field label={t('Port')} required error={e.port}>
                                {(id) => <input id={id} dir="ltr" inputMode="numeric" className={control} value={form.data.port} onChange={(ev) => form.setData('port', ev.target.value)} />}
                            </Field>
                            <Field label={t('Security')} error={e.encryption}>
                                {(id) => <Select id={id} value={form.data.encryption} options={encryptions} onChange={(v) => form.setData('encryption', v)} />}
                            </Field>
                            <Field label={t('User name')} error={e.username}>
                                {(id) => <input id={id} dir="ltr" autoComplete="off" className={control} value={form.data.username} onChange={(ev) => form.setData('username', ev.target.value)} />}
                            </Field>
                            <Field
                                label={t('Password')}
                                error={e.password}
                                help={hasPassword ? t('Leave empty to keep the saved password. Stored encrypted.') : t('Stored encrypted.')}
                            >
                                {(id) => <input id={id} type="password" autoComplete="new-password" className={control} value={form.data.password} onChange={(ev) => form.setData('password', ev.target.value)} />}
                            </Field>
                            <Field label={t('Send from address')} required error={e.from_address}>
                                {(id) => <input id={id} type="email" dir="ltr" className={control} value={form.data.from_address} onChange={(ev) => form.setData('from_address', ev.target.value)} />}
                            </Field>
                            <Field label={t('Send from name')} error={e.from_name}>
                                {(id) => <input id={id} className={control} placeholder={t('e.g. your company name')} value={form.data.from_name} onChange={(ev) => form.setData('from_name', ev.target.value)} />}
                            </Field>
                        </div>
                    </Card>
                )}
                <div className="flex flex-wrap gap-2">
                    <Button tone="primary" type="submit" disabled={form.processing}>
                        {t('Save')}
                    </Button>
                    <Button disabled={form.processing} onClick={() => form.post(testUrl, done)}>
                        {t('Save and send a test email to me')}
                    </Button>
                </div>
            </form>
        </Shell>
    );
}
