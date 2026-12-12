import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { ArrowDownIcon, ArrowUpIcon, PlusIcon, TrashIcon } from '@heroicons/react/24/outline';
import { useCallback, useState, type ReactNode } from 'react';
import Shell from '../../components/Shell';
import DocInput, { type DocValue } from '../../components/DocInput';
import FormField from '../../components/FormField';
import { useT } from '../../lib/i18n';
import type { DocFieldDef, Field, FieldValue, FormTab, Option, SharedProps } from '../../lib/types';

type Row = Record<string, DocValue> & { id?: number | null; _key?: string };

/** Each line gets a key of its own, so removing or moving a line never mixes up the others (the server ignores it). */
let lines = 0;
const keyed = (values: Values): Values =>
    Object.fromEntries(Object.entries(values).map(([k, v]) => [k, Array.isArray(v) ? v.map((row) => ({ ...row, _key: `line-${++lines}` })) : v]));
type Values = Record<string, DocValue | Row[]>;
type Step = { label: string; confirm?: string; detail?: string; yes?: string };
type Action = { name: string; label: string; fields: Field[] };

type Props = SharedProps & {
    docType: { name: string; label: string; submittable: boolean };
    document: { id: number; title: string; status: { label: string; color: 'gray' | 'success' | 'danger' } | null; amendedFrom: string | null } | null;
    layout: FormTab[];
    values: Values;
    labels: Record<string, Record<string, string>>;
    editable: boolean;
    steps: Partial<Record<'submit' | 'cancel' | 'amend' | 'delete', Step>>;
    actions: Action[];
    urls: { list: string; classic: string };
};

const badge = {
    gray: 'bg-zanix-paper text-zanix-graphite ring-zanix-orbit',
    success: 'bg-green-50 text-green-800 ring-green-200',
    danger: 'bg-zanix-blush/40 text-zanix-deep-red ring-zanix-blush',
};

/** New, edit or read-only form of any doc type (App\Http\Controllers\Next\DocumentFormController). */
export default function DocumentFormPage() {
    const t = useT();
    const { docType, document, layout, values, labels, editable, steps, actions, urls } = usePage<Props>().props;
    const form = useForm<{ values: Values }>({ values: keyed(values) });
    const [tab, setTab] = useState(0);
    const [asking, setAsking] = useState<{ step: keyof Props['steps'] } | { action: Action } | null>(null);
    const base = `/next/d/${docType.name}`;
    const title = document ? document.title : t('New :doctype', { doctype: docType.label });
    const options = { preserveScroll: true, preserveState: 'errors' as const };

    const set = (name: string, value: DocValue | Row[]) => form.setData('values', { ...form.data.values, [name]: value });
    const error = (path: string) => form.errors[`values.${path}` as keyof typeof form.errors] as string | undefined;

    /** The form's own values for link filters ("$company_id"): only plain values travel. */
    const search = useCallback(
        (field: string, table?: string, row?: Row) =>
            async (q: string): Promise<Option[]> => {
                const params = new URLSearchParams({ q });
                if (table) params.set('table', table);
                for (const [k, v] of Object.entries(form.data.values)) if (v !== null && v !== undefined && typeof v !== 'object') params.set(`values[${k}]`, String(v));
                for (const [k, v] of Object.entries(row ?? {})) if (v !== null && v !== undefined) params.set(`row[${k}]`, String(v));
                const response = await fetch(`${base}/links/${field}?${params}`, { headers: { Accept: 'application/json' } });
                return response.ok ? response.json() : [];
            },
        [base, form.data.values],
    );

    const save = () => (document ? form.put(`${base}/${document.id}`, options) : form.post(base, options));

    const run = (step: keyof Props['steps']) => {
        setAsking(null);
        if (!document) return;
        if (step === 'delete') return router.delete(`${base}/${document.id}`, options);
        // Submitting saves the draft first, as on the current form.
        router.post(`${base}/${document.id}/${step}`, step === 'submit' && editable ? { values: form.data.values } : {}, options);
    };

    return (
        <Shell title={title}>
            <Head title={title} />
            <form
                onSubmit={(e) => {
                    e.preventDefault();
                    if (editable) save();
                }}
                onKeyDown={(e) => {
                    if ((e.metaKey || e.ctrlKey) && e.key === 's') {
                        e.preventDefault();
                        if (editable) save();
                    }
                }}
            >
                <div className="mb-4 flex flex-wrap items-center gap-2">
                    <Link href={urls.list} className="text-sm text-zanix-graphite hover:text-zanix-red">
                        {docType.label}
                    </Link>
                    <span className="text-zanix-orbit">/</span>
                    {document?.status && <span className={`rounded-full px-2 py-0.5 text-xs font-medium ring-1 ring-inset ${badge[document.status.color]}`}>{document.status.label}</span>}
                    {document?.amendedFrom && <span className="text-xs text-zanix-graphite">{t('Amended from :name', { name: document.amendedFrom })}</span>}
                    <span className="flex-1" />
                    <a href={urls.classic} className="px-1 text-sm text-zanix-graphite underline hover:text-zanix-red">
                        {t('Open in the current interface')}
                    </a>
                    {actions.map((action) => (
                        <Button key={action.name} onClick={() => setAsking({ action })} disabled={form.processing}>
                            {action.label}
                        </Button>
                    ))}
                    {steps.delete && (
                        <Button tone="danger" onClick={() => setAsking({ step: 'delete' })} disabled={form.processing}>
                            {steps.delete.label}
                        </Button>
                    )}
                    {steps.cancel && (
                        <Button tone="danger" onClick={() => setAsking({ step: 'cancel' })} disabled={form.processing}>
                            {steps.cancel.label}
                        </Button>
                    )}
                    {steps.amend && (
                        <Button onClick={() => run('amend')} disabled={form.processing}>
                            {steps.amend.label}
                        </Button>
                    )}
                    {editable && (
                        <Button type="submit" tone={steps.submit ? 'plain' : 'primary'} disabled={form.processing}>
                            {document ? t('Save changes') : t('Save')}
                        </Button>
                    )}
                    {steps.submit && (
                        <Button tone="primary" onClick={() => setAsking({ step: 'submit' })} disabled={form.processing}>
                            {steps.submit.label}
                        </Button>
                    )}
                </div>

                {Object.keys(form.errors).length > 0 && (
                    <div role="alert" className="mb-4 rounded-xl border border-zanix-red/40 bg-zanix-blush/40 p-3 text-sm text-zanix-deep-red">
                        {t('Some values need fixing. The fields are marked below.')}
                    </div>
                )}

                {layout.length > 1 && (
                    <div role="tablist" className="mb-4 flex gap-1 overflow-x-auto border-b border-zanix-orbit/60">
                        {layout.map((tb, i) => (
                            <button
                                key={i}
                                type="button"
                                role="tab"
                                aria-selected={tab === i}
                                onClick={() => setTab(i)}
                                className={`-mb-px whitespace-nowrap border-b-2 px-3 py-2 text-sm ${tab === i ? 'border-zanix-red font-medium text-zanix-ink' : 'border-transparent text-zanix-graphite hover:text-zanix-ink'}`}
                            >
                                {tb.label}
                            </button>
                        ))}
                    </div>
                )}

                {layout.map((tb, i) => (
                    <div key={i} role={layout.length > 1 ? 'tabpanel' : undefined} hidden={i !== tab} className="space-y-4">
                        {tb.sections.map((section, s) => (
                            <section key={s} className="rounded-2xl border border-zanix-orbit/60 bg-white p-4">
                                {section.label && <h2 className="mb-3 text-sm font-semibold">{section.label}</h2>}
                                <div className="grid gap-4" style={{ gridTemplateColumns: `repeat(${section.columns.length}, minmax(0, 1fr))` }}>
                                    {section.columns.map((column, c) => (
                                        <div key={c} className="space-y-4 max-md:col-span-full">
                                            {column.map((field) =>
                                                field.type === 'table' ? (
                                                    <ChildTable
                                                        key={field.name}
                                                        field={field}
                                                        rows={(form.data.values[field.name] as Row[] | undefined) ?? []}
                                                        onChange={(rows) => set(field.name, rows)}
                                                        disabled={!editable || field.readOnly}
                                                        error={error}
                                                        labels={labels}
                                                        search={(f, row) => search(f, field.name, row)}
                                                    />
                                                ) : (
                                                    <Labelled key={field.name} field={field} error={error(field.name)}>
                                                        <DocInput
                                                            id={`f-${field.name}`}
                                                            field={field}
                                                            value={form.data.values[field.name] as DocValue}
                                                            onChange={(v) => set(field.name, v)}
                                                            disabled={!editable || field.readOnly}
                                                            invalid={!!error(field.name)}
                                                            search={field.type === 'link' ? search(field.name) : undefined}
                                                            linkLabel={labels[field.name]?.[String(form.data.values[field.name] ?? '')]}
                                                        />
                                                    </Labelled>
                                                ),
                                            )}
                                        </div>
                                    ))}
                                </div>
                            </section>
                        ))}
                    </div>
                ))}
            </form>

            {asking && 'step' in asking && steps[asking.step] && (
                <Dialog
                    title={steps[asking.step]!.confirm ?? steps[asking.step]!.label}
                    detail={steps[asking.step]!.detail}
                    yes={steps[asking.step]!.yes ?? steps[asking.step]!.label}
                    danger={asking.step !== 'submit'}
                    onYes={() => run(asking.step)}
                    onNo={() => setAsking(null)}
                />
            )}
            {asking && 'action' in asking && document && <ActionDialog action={asking.action} url={`${base}/${document.id}/actions/${asking.action.name}`} onClose={() => setAsking(null)} />}
        </Shell>
    );
}

function Labelled({ field, error, children }: { field: DocFieldDef; error?: string; children: ReactNode }) {
    if (field.type === 'check') {
        return (
            <div>
                <label htmlFor={`f-${field.name}`} className="inline-flex items-center gap-2 text-sm font-medium">
                    {children}
                    {field.label}
                </label>
                {field.help && <p className="mt-1 text-xs text-zanix-graphite">{field.help}</p>}
                {error && <p className="mt-1 text-xs text-zanix-red">{error}</p>}
            </div>
        );
    }
    return (
        <div>
            <label htmlFor={`f-${field.name}`} className="mb-1 block text-sm font-medium">
                {field.label}
                {field.required && <span className="ms-0.5 text-zanix-red">*</span>}
            </label>
            {children}
            {field.help && <p className="mt-1 text-xs text-zanix-graphite">{field.help}</p>}
            {error && <p className="mt-1 text-xs text-zanix-red">{error}</p>}
        </div>
    );
}

/** Lines of a document (e.g. invoice items): add, remove and reorder rows; a read-only table shows its rows only. */
function ChildTable({
    field,
    rows,
    onChange,
    disabled,
    error,
    labels,
    search,
}: {
    field: DocFieldDef;
    rows: Row[];
    onChange: (rows: Row[]) => void;
    disabled: boolean;
    error: (path: string) => string | undefined;
    labels: Record<string, Record<string, string>>;
    search: (field: string, row: Row) => (q: string) => Promise<Option[]>;
}) {
    const t = useT();
    const columns = field.columns ?? [];
    if (field.readOnly && rows.length === 0) return null;

    const change = (i: number, name: string, value: DocValue) => onChange(rows.map((row, r) => (r === i ? { ...row, [name]: value } : row)));
    const move = (i: number, by: number) => {
        const next = [...rows];
        [next[i], next[i + by]] = [next[i + by], next[i]];
        onChange(next);
    };

    return (
        <div className="col-span-full">
            <div className="mb-1 text-sm font-medium">
                {field.label}
                {field.required && <span className="ms-0.5 text-zanix-red">*</span>}
            </div>
            {field.help && <p className="mb-1 text-xs text-zanix-graphite">{field.help}</p>}
            {error(field.name) && <p className="mb-1 text-xs text-zanix-red">{error(field.name)}</p>}
            <div className="overflow-x-auto rounded-xl border border-zanix-orbit/60">
                <table className="w-full text-sm">
                    <thead className="bg-zanix-paper text-xs text-zanix-graphite">
                        <tr>
                            <th className="w-10 px-2 py-2 text-start">#</th>
                            {columns.map((c) => (
                                <th key={c.name} scope="col" className={`whitespace-nowrap px-2 py-2 font-medium ${['int', 'float', 'currency'].includes(c.type) ? 'text-end' : 'text-start'}`}>
                                    {c.label}
                                    {c.required && <span className="ms-0.5 text-zanix-red">*</span>}
                                </th>
                            ))}
                            {!disabled && <th className="w-24" />}
                        </tr>
                    </thead>
                    <tbody>
                        {rows.map((row, i) => (
                            <tr key={row._key ?? row.id ?? i} className="border-t border-zanix-orbit/40 align-top">
                                <td className="px-2 py-2 text-zanix-graphite">{i + 1}</td>
                                {columns.map((c) => {
                                    const path = `${field.name}.${i}.${c.name}`;
                                    return (
                                        <td key={c.name} className={`px-1 py-1 ${c.type === 'link' ? 'min-w-56' : ['int', 'float', 'currency'].includes(c.type) ? 'min-w-28' : 'min-w-36'}`}>
                                            <DocInput
                                                id={`f-${path}`}
                                                field={c}
                                                value={row[c.name]}
                                                onChange={(v) => change(i, c.name, v)}
                                                disabled={disabled || c.readOnly}
                                                invalid={!!error(path)}
                                                search={c.type === 'link' ? search(c.name, row) : undefined}
                                                linkLabel={labels[`${field.name}.${c.name}`]?.[String(row[c.name] ?? '')]}
                                                compact
                                            />
                                            {error(path) && <p className="mt-1 text-xs text-zanix-red">{error(path)}</p>}
                                        </td>
                                    );
                                })}
                                {!disabled && (
                                    <td className="whitespace-nowrap px-1 py-1 text-end">
                                        <IconButton label={t('Move up')} onClick={() => move(i, -1)} disabled={i === 0}>
                                            <ArrowUpIcon className="size-4" />
                                        </IconButton>
                                        <IconButton label={t('Move down')} onClick={() => move(i, 1)} disabled={i === rows.length - 1}>
                                            <ArrowDownIcon className="size-4" />
                                        </IconButton>
                                        <IconButton label={t('Remove row')} onClick={() => onChange(rows.filter((_, r) => r !== i))}>
                                            <TrashIcon className="size-4" />
                                        </IconButton>
                                    </td>
                                )}
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>
            {!disabled && (
                <button
                    type="button"
                    className="mt-2 inline-flex items-center gap-1 text-sm font-medium text-zanix-red hover:underline"
                    onClick={() => onChange([...rows, { ...Object.fromEntries(columns.map((c) => [c.name, c.type === 'check' ? false : null])), _key: `line-${++lines}` }])}
                >
                    <PlusIcon className="size-4" aria-hidden="true" />
                    {t('Add row')}
                </button>
            )}
        </div>
    );
}

/** A doc type's own button: asks its questions (App\Forms\Input), then runs on the server. */
function ActionDialog({ action, url, onClose }: { action: Action; url: string; onClose: () => void }) {
    const t = useT();
    const [data, setData] = useState<Record<string, FieldValue>>(Object.fromEntries(action.fields.map((f) => [f.name, f.value ?? null])));
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [busy, setBusy] = useState(false);

    const go = () =>
        router.post(
            url,
            { data },
            {
                preserveScroll: true,
                onStart: () => setBusy(true),
                onFinish: () => setBusy(false),
                onError: (e) => setErrors(e),
                onSuccess: () => onClose(),
            },
        );

    if (action.fields.length === 0) {
        return <Dialog title={action.label} yes={action.label} onYes={go} onNo={onClose} busy={busy} />;
    }

    return (
        <Dialog title={action.label} yes={action.label} onYes={go} onNo={onClose} busy={busy}>
            <div className="space-y-3">
                {action.fields.map((f) => (
                    <div key={f.name}>
                        <FormField field={{ ...f, value: data[f.name] }} onChange={(v) => setData({ ...data, [f.name]: v })} searchUrl={`${url}/options/${f.name}`} />
                        {errors[`data.${f.name}`] && <p className="mt-1 text-xs text-zanix-red">{errors[`data.${f.name}`]}</p>}
                    </div>
                ))}
            </div>
        </Dialog>
    );
}

function Dialog({
    title,
    detail,
    yes,
    danger,
    busy,
    onYes,
    onNo,
    children,
}: {
    title: string;
    detail?: string;
    yes: string;
    danger?: boolean;
    busy?: boolean;
    onYes: () => void;
    onNo: () => void;
    children?: ReactNode;
}) {
    const t = useT();
    return (
        <div className="fixed inset-0 z-40 flex items-center justify-center bg-zanix-ink/30 p-4" onKeyDown={(e) => e.key === 'Escape' && onNo()}>
            <div role="dialog" aria-modal="true" aria-labelledby="dialog-title" className="w-full max-w-md rounded-2xl bg-white p-5 shadow-xl">
                <h2 id="dialog-title" className="text-base font-semibold">
                    {title}
                </h2>
                {detail && <p className="mt-2 text-sm text-zanix-graphite">{detail}</p>}
                {children && <div className="mt-4">{children}</div>}
                <div className="mt-5 flex justify-end gap-2">
                    <Button onClick={onNo} autoFocus>
                        {t('Go back')}
                    </Button>
                    <Button tone={danger ? 'danger' : 'primary'} onClick={onYes} disabled={busy}>
                        {yes}
                    </Button>
                </div>
            </div>
        </div>
    );
}

function Button({
    tone = 'plain',
    type = 'button',
    children,
    ...props
}: { tone?: 'plain' | 'primary' | 'danger'; type?: 'button' | 'submit'; children: ReactNode; onClick?: () => void; disabled?: boolean; autoFocus?: boolean }) {
    const look = {
        plain: 'border border-zanix-orbit bg-white hover:border-zanix-red',
        primary: 'bg-zanix-red text-white hover:bg-zanix-deep-red',
        danger: 'border border-zanix-red/50 bg-white text-zanix-red hover:bg-zanix-blush/30',
    }[tone];
    return (
        <button type={type} className={`rounded-lg px-3 py-2 text-sm font-medium disabled:opacity-50 ${look}`} {...props}>
            {children}
        </button>
    );
}

function IconButton({ label, onClick, disabled, children }: { label: string; onClick: () => void; disabled?: boolean; children: ReactNode }) {
    return (
        <button type="button" aria-label={label} title={label} onClick={onClick} disabled={disabled} className="rounded p-1.5 text-zanix-graphite hover:text-zanix-red disabled:opacity-30">
            {children}
        </button>
    );
}
