import { Head, useForm, usePage } from '@inertiajs/react';
import type { FormEvent } from 'react';
import Shell from '../../components/Shell';
import { Button } from '../../components/ui';
import { Card } from '../../components/settings';
import { useT } from '../../lib/i18n';
import type { SharedProps } from '../../lib/types';

type Person = { id: number; name: string; email: string; admin: boolean };
type Props = SharedProps & { intro: string; max: number | null; users: Person[]; keep: number[]; saveUrl: string };

/** A waiting downgrade (spec §8.1): who keeps access. The others are switched off, not deleted. */
export default function ChooseUsers() {
    const t = useT();
    const { intro, max, users, keep, saveUrl } = usePage<Props>().props;
    const form = useForm({ keep });
    const over = max !== null && form.data.keep.length > max;

    const save = (e: FormEvent) => {
        e.preventDefault();
        form.post(saveUrl);
    };
    const toggle = (id: number, on: boolean) => form.setData('keep', on ? [...form.data.keep, id] : form.data.keep.filter((k) => k !== id));

    return (
        <Shell title={t('Choose who keeps access')}>
            <Head title={t('Choose who keeps access')} />
            <Card>
                <p className="text-sm">{intro}</p>
                <form onSubmit={save} className="mt-4">
                    <fieldset className="space-y-2">
                        <legend className="sr-only">{t('Choose who keeps access')}</legend>
                        {users.map((u) => (
                            <label key={u.id} className="flex items-center gap-2 text-sm">
                                <input type="checkbox" className="size-4 accent-zanix-red" checked={form.data.keep.includes(u.id)} onChange={(e) => toggle(u.id, e.target.checked)} />
                                <span className="font-medium">{u.name}</span>
                                <span className="text-zanix-graphite">
                                    {u.email}
                                    {u.admin && ` · ${t('administrator')}`}
                                </span>
                            </label>
                        ))}
                    </fieldset>
                    <p className={`mt-3 text-sm ${over ? 'text-zanix-red' : 'text-zanix-graphite'}`} aria-live="polite">
                        {max === null ? t(':count chosen', { count: form.data.keep.length }) : t(':count of :max chosen', { count: form.data.keep.length, max })}
                    </p>
                    {form.errors.keep && (
                        <p className="mt-1 text-sm text-zanix-red" role="alert">
                            {form.errors.keep}
                        </p>
                    )}
                    <div className="mt-4">
                        <Button tone="primary" type="submit" disabled={form.processing}>
                            {t('Keep these users')}
                        </Button>
                    </div>
                </form>
            </Card>
        </Shell>
    );
}
