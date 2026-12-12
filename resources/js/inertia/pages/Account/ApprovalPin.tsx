import { Head, useForm, usePage } from '@inertiajs/react';
import type { FormEvent } from 'react';
import Shell from '../../components/Shell';
import { Button } from '../../components/ui';
import { Card, Field, control } from '../../components/settings';
import { useT } from '../../lib/i18n';
import type { SharedProps } from '../../lib/types';

type Props = SharedProps & { saveUrl: string };

/** A manager's approval PIN (spec §6.3). */
export default function ApprovalPin() {
    const t = useT();
    const { saveUrl } = usePage<Props>().props;
    const form = useForm({ password: '', pin: '', pin_confirmation: '' });
    const e = form.errors as Record<string, string | undefined>;

    const save = (ev: FormEvent) => {
        ev.preventDefault();
        form.post(saveUrl, { preserveScroll: true, onFinish: () => form.reset() });
    };

    return (
        <Shell title={t('Approval PIN')}>
            <Head title={t('Approval PIN')} />
            <form onSubmit={save}>
                <Card
                    title={t('Your approval PIN')}
                    description={t(
                        "When a cashier gives a bigger discount than allowed, sells over a customer's credit limit, or refunds money, you type this PIN on their screen to approve it. Every approval is recorded under your name. Keep it to yourself.",
                    )}
                >
                    <div className="grid max-w-md gap-4">
                        <Field label={t('Your password')} required error={e.password} help={t('To confirm it is you.')}>
                            {(id) => <input id={id} type="password" autoComplete="current-password" className={control} value={form.data.password} onChange={(ev) => form.setData('password', ev.target.value)} />}
                        </Field>
                        <Field label={t('New PIN')} required error={e.pin}>
                            {(id) => <input id={id} type="password" inputMode="numeric" autoComplete="off" maxLength={8} className={control} value={form.data.pin} onChange={(ev) => form.setData('pin', ev.target.value)} />}
                        </Field>
                        <Field label={t('New PIN again')} required error={e.pin_confirmation}>
                            {(id) => (
                                <input id={id} type="password" inputMode="numeric" autoComplete="off" maxLength={8} className={control} value={form.data.pin_confirmation} onChange={(ev) => form.setData('pin_confirmation', ev.target.value)} />
                            )}
                        </Field>
                    </div>
                    <div className="mt-4">
                        <Button tone="primary" type="submit" disabled={form.processing}>
                            {t('Save PIN')}
                        </Button>
                    </div>
                </Card>
            </form>
        </Shell>
    );
}
