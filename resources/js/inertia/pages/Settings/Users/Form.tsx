import { Head, useForm, usePage } from '@inertiajs/react';
import { useState, type FormEvent } from 'react';
import Shell from '../../../components/Shell';
import { Card, Check, Field, FormBar, MultiSearch, Select, control } from '../../../components/settings';
import { useT } from '../../../lib/i18n';
import type { Option, SharedProps } from '../../../lib/types';

type UserValues = { id: number; name: string; email: string; locale: string; default_company_id: string; is_active: boolean; is_admin: boolean; roles: string[] };
type Restrictable = { name: string; label: string; chosen: Option[]; searchUrl: string };
type Props = SharedProps & {
    user: UserValues | null;
    languages: Option[];
    companies: Option[];
    roles: Option[];
    restrictable: Restrictable[];
    saveUrl: string;
    listUrl: string;
};

/** A user's account, roles and restrictions (spec §4.11); every change goes to the security log. */
export default function UserForm() {
    const t = useT();
    const { user, languages, companies, roles, restrictable, saveUrl, listUrl } = usePage<Props>().props;
    const [chosen, setChosen] = useState<Record<string, Option[]>>(() => Object.fromEntries(restrictable.map((r) => [r.name, r.chosen])));
    const form = useForm({
        name: user?.name ?? '',
        email: user?.email ?? '',
        password: '',
        locale: user?.locale ?? 'en',
        default_company_id: user?.default_company_id ?? '',
        is_active: user?.is_active ?? true,
        is_admin: user?.is_admin ?? false,
        roles: user?.roles ?? ([] as string[]),
    });
    const e = form.errors as Record<string, string | undefined>;
    const title = user ? user.name : t('New user');

    const save = (ev: FormEvent) => {
        ev.preventDefault();
        form.transform((data) => ({
            ...data,
            default_company_id: data.default_company_id || null,
            roles: data.roles.map(Number),
            restrictions: Object.fromEntries(Object.entries(chosen).map(([k, v]) => [k, v.map((o) => Number(o.value))])),
        }));
        const options = { preserveScroll: true, onSuccess: () => form.setData('password', '') };
        if (user) form.put(saveUrl, options);
        else form.post(saveUrl, options);
    };
    const toggleRole = (id: string, on: boolean) => form.setData('roles', on ? [...form.data.roles, id] : form.data.roles.filter((r) => r !== id));

    return (
        <Shell title={title}>
            <Head title={title} />
            <form onSubmit={save} className="space-y-4">
                <Card title={t('Account')}>
                    <div className="grid gap-4 sm:grid-cols-2">
                        <Field label={t('Full name')} required error={e.name}>
                            {(id) => <input id={id} className={control} value={form.data.name} maxLength={140} onChange={(ev) => form.setData('name', ev.target.value)} />}
                        </Field>
                        <Field label={t('Email')} required error={e.email} help={t('People sign in with their email.')}>
                            {(id) => <input id={id} type="email" className={control} value={form.data.email} maxLength={190} onChange={(ev) => form.setData('email', ev.target.value)} />}
                        </Field>
                        <Field label={t('Language')} error={e.locale}>
                            {(id) => <Select id={id} value={form.data.locale} options={languages} onChange={(v) => form.setData('locale', v)} />}
                        </Field>
                        <Field label={t('Default company')} error={e.default_company_id}>
                            {(id) => <Select id={id} value={form.data.default_company_id} options={companies} empty="—" onChange={(v) => form.setData('default_company_id', v)} />}
                        </Field>
                        <Field
                            label={user ? t('Set a new password') : t('Password')}
                            required={!user}
                            error={e.password}
                            help={user ? t('Leave empty to keep the current password.') : t('At least 10 characters.')}
                        >
                            {(id) => <input id={id} type="password" autoComplete="new-password" className={control} value={form.data.password} onChange={(ev) => form.setData('password', ev.target.value)} />}
                        </Field>
                        <div className="space-y-3 pt-6">
                            <Check label={t('Can sign in')} checked={form.data.is_active} error={e.is_active} onChange={(v) => form.setData('is_active', v)} />
                            <Check
                                label={t('Administrator')}
                                help={t('Full access to everything, including users, roles and settings.')}
                                checked={form.data.is_admin}
                                error={e.is_admin}
                                onChange={(v) => form.setData('is_admin', v)}
                            />
                        </div>
                    </div>
                </Card>
                <Card title={t('Roles')} description={t("What this user may do. Administrators don't need roles.")}>
                    {roles.length === 0 ? (
                        <p className="text-sm text-zanix-graphite">{t('No roles yet. Create roles first.')}</p>
                    ) : (
                        <div className="grid gap-2 sm:grid-cols-2 lg:grid-cols-3">
                            {roles.map((r) => (
                                <Check key={r.value} label={r.label} checked={form.data.roles.includes(r.value)} onChange={(on) => toggleRole(r.value, on)} />
                            ))}
                        </div>
                    )}
                    {e.roles && <p className="mt-2 text-xs text-zanix-red">{e.roles}</p>}
                </Card>
                <Card title={t('Restrictions')} description={t('Limit which records this user sees. Leave empty for no limit.')}>
                    <div className="grid gap-4 sm:grid-cols-2">
                        {restrictable.map((r) => (
                            <Field key={r.name} label={r.label} error={e[`restrictions.${r.name}`]}>
                                {(id) => <MultiSearch id={id} chosen={chosen[r.name] ?? []} searchUrl={r.searchUrl} onChange={(list) => setChosen((c) => ({ ...c, [r.name]: list }))} />}
                            </Field>
                        ))}
                    </div>
                </Card>
                <FormBar busy={form.processing} listUrl={listUrl} />
            </form>
        </Shell>
    );
}
