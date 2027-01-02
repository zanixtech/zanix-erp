import { Head, Link, router, usePage } from '@inertiajs/react';
import { useCallback, useState } from 'react';
import DocInput, { type DocValue } from '../../components/DocInput';
import Shell from '../../components/Shell';
import { useT } from '../../lib/i18n';
import type { DocFieldDef, Found, SharedProps } from '../../lib/types';

type Option = {
    key: string;
    label: string;
    help: string | null;
    fields: string[];
    always: boolean;
    simple: boolean;
    on: boolean;
    start: { field: DocFieldDef; value: DocValue; label: string | null } | null;
};
type Props = SharedProps & {
    docType: { name: string; label: string; module: string };
    parts: { title: string; options: Option[] }[];
    hidden: string[];
    company: number | null;
    taxesOff: boolean;
};

const BOX = 'block min-h-11 w-full rounded-[10px] border border-[#a39897] bg-white px-3 text-[15px] focus:border-zanix-red focus:outline-none focus:ring-2 focus:ring-zanix-red/20';

/** "My form" as a page of switches, for a doc type with its own design (DocumentController::personalForm). */
export default function MyForm() {
    const t = useT();
    const { docType, parts, hidden, company, taxesOff, errors } = usePage<Props>().props;
    const options = parts.flatMap((p) => p.options);
    const [on, setOn] = useState<Record<string, boolean>>(Object.fromEntries(options.map((o) => [o.key, o.on])));
    const [starts, setStarts] = useState<Record<string, { value: DocValue; label?: string }>>(
        Object.fromEntries(options.flatMap((o) => (o.start ? [[o.start.field.name, { value: o.start.value, label: o.start.label ?? undefined }]] : []))),
    );
    const [message, setMessage] = useState('');
    const [busy, setBusy] = useState(false);
    const base = `/next/d/${docType.name}`;
    const invoice = docType.name === 'sales_invoice';

    const search = useCallback(
        (field: DocFieldDef) => async (q: string): Promise<Found> => {
            const params = new URLSearchParams({ q });
            if (company) params.set('values[company_id]', String(company));
            const response = await fetch(`${base}/links/${field.name}?${params}`, { headers: { Accept: 'application/json' } });
            return response.ok ? response.json() : [];
        },
        [base, company],
    );

    const save = () => {
        // Fields hidden elsewhere that have no switch here stay hidden.
        const switched = new Set(options.flatMap((o) => o.fields));
        router.post(
            `${base}/my-form`,
            {
                hidden: [...hidden.filter((name) => !switched.has(name)), ...options.filter((o) => !on[o.key]).flatMap((o) => o.fields)],
                defaults: Object.fromEntries(Object.entries(starts).map(([name, s]) => [name, s.value ?? null])),
            },
            {
                preserveScroll: true,
                preserveState: true,
                onStart: () => setBusy(true),
                onFinish: () => setBusy(false),
                onSuccess: () => setMessage(t('Saved. Your next one opens this way.')),
                onError: () => setMessage(''),
            },
        );
    };

    return (
        <Shell title={t('My :doctype form', { doctype: docType.label })} ownHeading>
            <Head title={t('My :doctype form', { doctype: docType.label })} />
            <nav aria-label={t('Where you are')} className="text-[13px] text-zanix-graphite">
                {docType.module} <span aria-hidden="true">/</span>{' '}
                <Link href={base} className="hover:text-zanix-red">
                    {docType.label}
                </Link>{' '}
                <span aria-hidden="true">/</span> {t('My form')}
            </nav>
            <h1 className="mt-2 text-[28px] font-semibold leading-tight tracking-tight">{t('My :doctype form', { doctype: docType.label })}</h1>
            <p className="mt-1.5 max-w-[62ch] text-zanix-graphite">{t('Turn on what you want to see. This changes the form for you only.')}</p>

            <div className="mt-6 flex flex-wrap items-start gap-5">
                <div className="flex min-w-0 flex-[2_1_520px] flex-col gap-5">
                    {parts.filter((p) => p.options.length > 0).map((part) => (
                        <section key={part.title} className="min-w-0 rounded-[14px] border border-zanix-line bg-white px-4 pb-2.5 pt-5 sm:px-6">
                            <h2 className="mb-3 text-lg font-semibold">{part.title}</h2>
                            {part.options.map((o) => {
                                const start = o.start && starts[o.start.field.name];
                                const used = start && start.value !== null && start.value !== '' ? (o.start!.field.options?.find((x) => String(x.value) === String(start.value))?.label ?? start.label) : null;
                                const help = !on[o.key] && used ? t('Hidden. Zanix still uses :value.', { value: used }) : o.help;
                                const problem = o.start && (errors as Record<string, string>)[`defaults.${o.start.field.name}`];
                                return (
                                    <div key={o.key} className="flex min-h-11 flex-wrap items-center gap-x-4 gap-y-2 border-t border-[#eeeae9] py-2.5">
                                        <div className="min-w-0 flex-[1_1_200px]">
                                            <span className="block font-medium">{o.label}</span>
                                            {help && <span className="block text-[13px] text-zanix-graphite">{help}</span>}
                                            {problem && <span className="block text-xs text-zanix-red">{problem}</span>}
                                        </div>
                                        {o.start && on[o.key] && (
                                            <div className="flex flex-[1_1_240px] items-center gap-2.5 sm:max-w-[320px]">
                                                <label htmlFor={`start-${o.key}`} className="flex-none text-[13px] text-zanix-graphite">
                                                    {t('Starts as')}
                                                </label>
                                                <div className="min-w-0 flex-1">
                                                    <DocInput
                                                        id={`start-${o.key}`}
                                                        field={o.start.field}
                                                        value={start?.value}
                                                        linkLabel={start?.label}
                                                        placeholder={t('None')}
                                                        disabled={false}
                                                        look={BOX}
                                                        search={o.start.field.type === 'link' ? search(o.start.field) : undefined}
                                                        onChange={(value, label) => {
                                                            setMessage('');
                                                            setStarts((s) => ({ ...s, [o.start!.field.name]: { value, label } }));
                                                        }}
                                                    />
                                                </div>
                                            </div>
                                        )}
                                        {o.always ? (
                                            <span className="w-16 flex-none text-center text-[13px] text-zanix-graphite">{t('Always')}</span>
                                        ) : (
                                            <button
                                                type="button"
                                                role="switch"
                                                aria-checked={on[o.key]}
                                                aria-label={t('Show :option', { option: o.label })}
                                                onClick={() => {
                                                    setMessage('');
                                                    setOn((s) => ({ ...s, [o.key]: !s[o.key] }));
                                                }}
                                                className="h-11 w-16 flex-none py-1.5"
                                            >
                                                <span className={`flex h-8 w-[60px] rounded-full p-1 transition-colors ${on[o.key] ? 'justify-end bg-zanix-red' : 'justify-start bg-[#8f8584]'}`}>
                                                    <span className="size-6 rounded-full bg-white" />
                                                </span>
                                            </button>
                                        )}
                                    </div>
                                );
                            })}
                        </section>
                    ))}
                </div>

                <aside aria-label={t('Your form')} className="sticky top-4 flex flex-[1_1_280px] flex-col gap-4 rounded-[14px] bg-zanix-wine p-6 text-white">
                    <h2 className="text-lg font-semibold">{t(':shown of :all options shown', { shown: options.filter((o) => on[o.key]).length, all: options.length })}</h2>
                    <Said title={t('Always shown')}>{invoice ? t('Customer, date, currency, items, totals, paid now and left to pay') : t('Customer, date, currency, items and totals')}</Said>
                    <Said title={t('Zanix fills these in')}>{invoice ? t('Status, total quantity, commission amount, points earned, approved by, reviewed by') : t('Status, total quantity, approved by')}</Said>
                    {taxesOff && <Said title={t('Off for the whole company')}>{t('Tax')}</Said>}
                    <div className="flex flex-col gap-2.5">
                        <button type="button" disabled={busy} onClick={save} className="min-h-[52px] rounded-[10px] bg-white text-base font-semibold text-zanix-wine hover:bg-zanix-paper disabled:opacity-60">
                            {t('Save my form')}
                        </button>
                        <button
                            type="button"
                            onClick={() => {
                                setOn(Object.fromEntries(options.map((o) => [o.key, o.always || o.simple])));
                                setMessage(t('Simple form chosen. Save to keep it.'));
                            }}
                            className="min-h-11 rounded-[10px] border border-[#a65465] text-[15px] font-medium hover:bg-white/10"
                        >
                            {t('Use the simple form')}
                        </button>
                        <Link href={`${base}/new`} className="flex min-h-11 items-center justify-center font-medium underline underline-offset-[3px]">
                            {t('Back to the form')}
                        </Link>
                    </div>
                    <div role="status" className="text-sm text-[#f0d3d8]">
                        {message}
                    </div>
                </aside>
            </div>
        </Shell>
    );
}

function Said({ title, children }: { title: string; children: string }) {
    return (
        <div>
            <div className="font-semibold">{title}</div>
            <div className="mt-0.5 text-sm text-[#f0d3d8]">{children}</div>
        </div>
    );
}
