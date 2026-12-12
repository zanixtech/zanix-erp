import { Head, useForm, usePage } from '@inertiajs/react';
import type { FormEvent } from 'react';
import Shell from '../../components/Shell';
import { Button } from '../../components/ui';
import { Card, Check, Field, control } from '../../components/settings';
import { useT } from '../../lib/i18n';
import type { Option, SharedProps } from '../../lib/types';

type Values = { two_factor_for_admins: boolean; two_factor_for_everyone: boolean; two_factor_roles: string[]; idle_timeout_minutes: string };
type Props = SharedProps & { values: Values; roles: Option[]; maxDevices: number; saveUrl: string };

/** Company-wide security choices (spec §4.9): who must use two-factor authentication, and idle sign-out. */
export default function SecuritySettings() {
    const t = useT();
    const { values, roles, maxDevices, saveUrl } = usePage<Props>().props;
    const form = useForm<Values>(values);
    const e = form.errors as Record<string, string | undefined>;

    const save = (ev: FormEvent) => {
        ev.preventDefault();
        form.transform((d) => ({ ...d, two_factor_roles: d.two_factor_roles.map(Number) }));
        form.put(saveUrl, { preserveScroll: true });
    };
    const toggleRole = (id: string, on: boolean) => form.setData('two_factor_roles', on ? [...form.data.two_factor_roles, id] : form.data.two_factor_roles.filter((r) => r !== id));

    return (
        <Shell title={t('Security settings')}>
            <Head title={t('Security settings')} />
            <form onSubmit={save} className="space-y-4">
                <Card
                    title={t('Two-factor authentication')}
                    description={t(
                        'A code from an authenticator app (Google Authenticator, Microsoft Authenticator, Authy ...) is asked for after the password. People who must use it are asked to set it up at their next sign-in.',
                    )}
                >
                    <div className="space-y-3">
                        <Check
                            label={t('Required for administrators')}
                            help={t('Strongly recommended: administrators can change everything.')}
                            checked={form.data.two_factor_for_admins}
                            onChange={(v) => form.setData('two_factor_for_admins', v)}
                        />
                        <Check label={t('Required for everyone')} checked={form.data.two_factor_for_everyone} onChange={(v) => form.setData('two_factor_for_everyone', v)} />
                        {!form.data.two_factor_for_everyone && roles.length > 0 && (
                            <fieldset>
                                <legend className="mb-2 text-sm font-medium">{t('Required for these roles')}</legend>
                                <div className="grid gap-2 sm:grid-cols-2 lg:grid-cols-3">
                                    {roles.map((r) => (
                                        <Check key={r.value} label={r.label} checked={form.data.two_factor_roles.includes(r.value)} onChange={(on) => toggleRole(r.value, on)} />
                                    ))}
                                </div>
                            </fieldset>
                        )}
                    </div>
                </Card>
                <Card title={t('Sessions')}>
                    <div className="max-w-sm">
                        <Field
                            label={t('Sign out after this many minutes without activity')}
                            required
                            error={e.idle_timeout_minutes}
                            help={t('Between 5 and 1440 (one day). Each account can be signed in on at most :max devices at once.', { max: maxDevices })}
                        >
                            {(id) => (
                                <div className="flex items-center gap-2">
                                    <input id={id} type="number" min={5} max={1440} className={control} value={form.data.idle_timeout_minutes} onChange={(ev) => form.setData('idle_timeout_minutes', ev.target.value)} />
                                    <span className="text-sm text-zanix-graphite">{t('minutes')}</span>
                                </div>
                            )}
                        </Field>
                    </div>
                </Card>
                <Button tone="primary" type="submit" disabled={form.processing}>
                    {t('Save')}
                </Button>
            </form>
        </Shell>
    );
}
