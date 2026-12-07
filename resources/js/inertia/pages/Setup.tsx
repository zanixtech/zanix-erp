import { Head, router, useForm, usePage } from '@inertiajs/react';
import { BeakerIcon, BuildingOfficeIcon, PlusIcon, TrashIcon, UsersIcon } from '@heroicons/react/24/outline';
import { useState, type FormEvent } from 'react';
import Shell from '../components/Shell';
import { Button, Dialog } from '../components/ui';
import { Card, Check, Field, Select, control } from '../components/settings';
import { useT } from '../lib/i18n';
import type { Option, SharedProps } from '../lib/types';

type Owner = { partner_name: string; share_percent: string | number };
type Values = { name: string; tax_id: string | null; taxes_enabled: boolean; currency_id: number | string; stock_valuation_method: string; owners: Owner[]; sample_data: boolean };
type Props = SharedProps & { pending: boolean; values: Values | null; currencies: Option[]; methods: Option[]; finishUrl: string; ownersUrl: string; sampleUrl: string };

/** Setup (spec §5.1): the wizard after signup, then deleting the sample data. */
export default function Setup() {
    const t = useT();
    const { pending } = usePage<Props>().props;
    const title = pending ? t("Welcome to Zanix: let's set up your company") : t('Sample data');

    return (
        <Shell title={title}>
            <Head title={title} />
            {pending ? <Wizard /> : <SampleData />}
        </Shell>
    );
}

function Wizard() {
    const t = useT();
    const { values, currencies, methods, finishUrl, ownersUrl } = usePage<Props>().props;
    const form = useForm<Values>({ ...values!, tax_id: values!.tax_id ?? '', currency_id: String(values!.currency_id ?? '') });
    const [step, setStep] = useState(0);
    const [problem, setProblem] = useState<string | null>(null);
    const [checking, setChecking] = useState(false);
    const steps = [
        { label: t('Company'), icon: BuildingOfficeIcon },
        { label: t('Owners'), icon: UsersIcon },
        { label: t('Sample data'), icon: BeakerIcon },
    ];

    const companyMissing = !form.data.name.trim() || !form.data.currency_id;
    const next = async () => {
        setProblem(null);
        if (step === 0 && companyMissing) {
            setProblem(t('Fill in the company name and the main currency.'));
            return;
        }
        if (step === 1) {
            if (form.data.owners.some((o) => !String(o.partner_name).trim() || o.share_percent === '')) {
                setProblem(t("Fill in each owner's name and share."));
                return;
            }
            setChecking(true);
            const csrf = document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? '';
            const res = await fetch(ownersUrl, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrf },
                body: JSON.stringify({ owners: form.data.owners }),
            }).catch(() => null);
            setChecking(false);
            if (!res || !res.ok) {
                const body = res ? await res.json().catch(() => null) : null;
                setProblem(body?.errors?.owners?.[0] ?? body?.message ?? t('Something went wrong. Please try again.'));
                return;
            }
        }
        setStep(step + 1);
    };
    const finish = (ev: FormEvent) => {
        ev.preventDefault();
        if (step < steps.length - 1) {
            void next();
            return;
        }
        form.transform((d) => ({ ...d, currency_id: Number(d.currency_id) || null }));
        form.post(finishUrl);
    };
    const setOwner = (i: number, patch: Partial<Owner>) => form.setData('owners', form.data.owners.map((o, j) => (j === i ? { ...o, ...patch } : o)));

    return (
        <form onSubmit={finish} className="space-y-4">
            <ol className="flex flex-wrap gap-2">
                {steps.map((s, i) => (
                    <li key={s.label} aria-current={i === step ? 'step' : undefined} className={`inline-flex items-center gap-1.5 rounded-full px-3 py-1 text-sm ${i === step ? 'bg-zanix-red text-white' : i < step ? 'bg-zanix-paper text-zanix-ink' : 'text-zanix-graphite'}`}>
                        <s.icon className="size-4" aria-hidden="true" />
                        {i + 1}. {s.label}
                    </li>
                ))}
            </ol>
            {step === 0 && (
                <Card>
                    <div className="grid gap-4 sm:grid-cols-2">
                        <Field label={t('Company name')} required help={t('As it should appear on invoices.')}>
                            {(id) => <input id={id} className={control} maxLength={140} value={form.data.name} onChange={(e) => form.setData('name', e.target.value)} />}
                        </Field>
                        <Field label={t('Tax ID')} help={t("The unified tax number issued by the tax office. Leave empty if you don't have one.")}>
                            {(id) => <input id={id} dir="ltr" className={control} maxLength={40} value={form.data.tax_id ?? ''} onChange={(e) => form.setData('tax_id', e.target.value)} />}
                        </Field>
                        <Field label={t('Main currency')} required help={t('Your books are kept in this currency. You can still buy and sell in others.')}>
                            {(id) => <Select id={id} value={String(form.data.currency_id)} options={currencies} empty={t('Choose…')} onChange={(v) => form.setData('currency_id', v)} />}
                        </Field>
                        <Field label={t('Costing method')} required help={t('How the cost of goods sold is worked out. FIFO suits most shops; ask your accountant if unsure.')}>
                            {(id) => <Select id={id} value={form.data.stock_valuation_method} options={methods} onChange={(v) => form.setData('stock_valuation_method', v)} />}
                        </Field>
                        <Check
                            label={t('We charge tax on sales')}
                            help={t('Off: no taxes are added to your documents. You can turn it on later.')}
                            checked={form.data.taxes_enabled}
                            onChange={(v) => form.setData('taxes_enabled', v)}
                        />
                    </div>
                </Card>
            )}
            {step === 1 && (
                <Card
                    description={t(
                        "Who owns the business, and each owner's share of the profit? For example two owners at 50% each. Each owner gets a capital account and a withdrawal account in the chart.",
                    )}
                >
                    <div className="space-y-3">
                        {form.data.owners.map((o, i) => (
                            <div key={i} className="grid items-end gap-3 sm:grid-cols-[1fr_10rem_auto]">
                                <Field label={t('Owner name')} required>
                                    {(id) => <input id={id} className={control} maxLength={140} value={o.partner_name} onChange={(e) => setOwner(i, { partner_name: e.target.value })} />}
                                </Field>
                                <Field label={t('Share (%)')} required>
                                    {(id) => <input id={id} type="number" min="0.001" max="100" step="any" className={control} value={o.share_percent} onChange={(e) => setOwner(i, { share_percent: e.target.value })} />}
                                </Field>
                                <button
                                    type="button"
                                    disabled={form.data.owners.length === 1}
                                    aria-label={t('Remove :name', { name: o.partner_name || t('owner') })}
                                    className="mb-2 text-zanix-graphite hover:text-zanix-red disabled:opacity-30"
                                    onClick={() => form.setData('owners', form.data.owners.filter((_, j) => j !== i))}
                                >
                                    <TrashIcon className="size-5" aria-hidden="true" />
                                </button>
                            </div>
                        ))}
                        <button type="button" className="inline-flex items-center gap-1 text-sm text-zanix-red hover:underline" onClick={() => form.setData('owners', [...form.data.owners, { partner_name: '', share_percent: '' }])}>
                            <PlusIcon className="size-4" aria-hidden="true" />
                            {t('Add another owner')}
                        </button>
                    </div>
                </Card>
            )}
            {step === 2 && (
                <Card>
                    <Check
                        label={t('Add sample items and customers to try things out')}
                        help={t('Eight appliances with prices and barcodes, four customers and a supplier. You can delete them all later from the banner at the top.')}
                        checked={form.data.sample_data}
                        onChange={(v) => form.setData('sample_data', v)}
                    />
                    <p className="mt-4 text-sm text-zanix-graphite">{t('That\'s all. Press "Finish" to start using Zanix. Everything here can be changed later in Settings.')}</p>
                </Card>
            )}
            {problem && (
                <p className="text-sm text-zanix-red" role="alert">
                    {problem}
                </p>
            )}
            <div className="flex gap-2">
                {step > 0 && <Button onClick={() => (setProblem(null), setStep(step - 1))}>{t('Back')}</Button>}
                <Button tone="primary" type="submit" disabled={checking || form.processing}>
                    {step < steps.length - 1 ? t('Next') : t('Finish')}
                </Button>
            </div>
        </form>
    );
}

function SampleData() {
    const t = useT();
    const { sampleUrl } = usePage<Props>().props;
    const [asking, setAsking] = useState(false);
    const [busy, setBusy] = useState(false);

    return (
        <Card title={t('Sample data')}>
            <p className="text-sm">
                {t('This company has the sample items, customers and supplier added during setup. Delete them when you no longer need them. Any that are already used on a document are kept.')}
            </p>
            <div className="mt-4">
                <Button tone="danger" onClick={() => setAsking(true)}>
                    {t('Delete the sample data')}
                </Button>
            </div>
            {asking && (
                <Dialog
                    title={t('Delete the sample data')}
                    yes={t('Delete')}
                    danger
                    busy={busy}
                    onNo={() => setAsking(false)}
                    onYes={() => router.delete(sampleUrl, { onStart: () => setBusy(true), onFinish: () => (setBusy(false), setAsking(false)) })}
                />
            )}
        </Card>
    );
}
