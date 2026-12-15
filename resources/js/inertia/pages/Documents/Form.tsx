import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { ArrowDownIcon, ArrowPathIcon, ArrowUpIcon, EyeSlashIcon, LanguageIcon, PaperAirplaneIcon, InformationCircleIcon, PencilSquareIcon, PlusIcon, PrinterIcon, TrashIcon } from '@heroicons/react/24/outline';
import { Fragment, useCallback, useEffect, useState, type ReactNode } from 'react';
import Shell from '../../components/Shell';
import DocInput, { type DocValue } from '../../components/DocInput';
import FormField from '../../components/FormField';
import { Button, Dialog } from '../../components/ui';
import { ActivityLog, Attachments, ImageHeader, Summary, type ActivityInfo, type AttachmentInfo, type ImageInfo, type SummaryInfo } from '../../components/DocumentPanels';
import { EmailDialog, MyFormDialog, PrintDialog, TranslateDialog, WhatsAppDialog, type LanguageInfo, type MyFormInfo, type PrintInfo, type SendInfo } from '../../components/DocumentTools';
import { useT } from '../../lib/i18n';
import type { DocFieldDef, Field, FieldValue, FormTab, Option, SharedProps } from '../../lib/types';

type Row = Record<string, DocValue> & { id?: number | null; _key?: string };

/** Each line gets a key of its own, so removing or moving a line never mixes up the others (the server ignores it). */
let lines = 0;
const keyed = (values: Values): Values =>
    Object.fromEntries(Object.entries(values).map(([k, v]) => [k, Array.isArray(v) ? v.map((row) => ({ ...row, _key: `line-${++lines}` })) : v]));
type Translations = Record<string, Record<string, string | null>>;
type Values = Record<string, DocValue | Row[] | Translations>;
type Extras = {
    image: ImageInfo | null;
    myForm: MyFormInfo;
    languages: LanguageInfo[];
    attachments?: AttachmentInfo;
    activity?: ActivityInfo;
    summary?: SummaryInfo | null;
    print?: PrintInfo;
    send?: SendInfo;
    repeatUrl?: string | null;
};
type Tool = 'print' | 'email' | 'whatsapp' | 'myForm' | { translate: DocFieldDef };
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
    extras: Extras;
    urls: { list: string };
};

const badge = {
    gray: 'bg-zanix-paper text-zanix-graphite ring-zanix-orbit',
    success: 'bg-green-50 text-green-800 ring-green-200',
    danger: 'bg-zanix-blush/40 text-zanix-deep-red ring-zanix-blush',
};

/** New, edit or read-only form of any doc type (App\Http\Controllers\Next\DocumentFormController). */
export default function DocumentFormPage() {
    const t = useT();
    const { docType, document, layout, values, labels, editable, steps, actions, extras, urls } = usePage<Props>().props;
    const form = useForm<{ values: Values; image: File | null }>({ values: keyed(values), image: null });
    const [tool, setTool] = useState<Tool | null>(null);
    const [sendMenu, setSendMenu] = useState(false);
    const [tab, setTab] = useState(0);
    const [asking, setAsking] = useState<{ step: keyof Props['steps'] } | { action: Action } | null>(null);
    const base = `/next/d/${docType.name}`;
    const title = document ? document.title : t('New :doctype', { doctype: docType.label });
    const options = { preserveScroll: true, preserveState: 'errors' as const };

    const [fetchedLabels, setFetchedLabels] = useState<Record<string, Record<string, string>>>({});
    const linkLabel = (name: string, value: unknown) => fetchedLabels[name]?.[String(value ?? '')] ?? labels[name]?.[String(value ?? '')];
    const fetching = new Set(
        layout
            .flatMap((tb) => tb.sections.flatMap((s) => s.columns.flat()))
            .map((f) => f.fetchFrom?.split('.')[0])
            .filter((name): name is string => !!name),
    );

    // Fields the form filled in by itself (a territory's warehouse ...): they follow a new choice; ones the user typed are kept.
    const [autoFilled, setAutoFilled] = useState<Set<string>>(new Set());

    const set = (name: string, value: DocValue | Row[] | Translations) => {
        form.setData('values', { ...form.data.values, [name]: value });
        if (autoFilled.has(name)) setAutoFilled((names) => new Set([...names].filter((n) => n !== name)));
        if (!fetching.has(name)) return;
        // Fields filled from the chosen record (ERPNext's "fetch from"), e.g. the customer's territory,
        // and the defaults it brings (e.g. its territory's warehouse and discount account).
        const params = new URLSearchParams({ value: value === null || value === undefined ? '' : String(value) });
        const company = form.data.values.company_id;
        if (typeof company === 'string' || typeof company === 'number') params.set('context[company_id]', String(company));
        fetch(`${base}/fetch/${name}?${params}`, { headers: { Accept: 'application/json' } })
            .then((response) => (response.ok ? response.json() : []))
            .then((fetched: { name: string; value: DocValue; label: string | null; default?: boolean }[]) => {
                if (fetched.length === 0) return;
                const typed = (f: { name: string }) => {
                    const current = form.data.values[f.name];
                    return current !== null && current !== undefined && current !== '' && !autoFilled.has(f.name);
                };
                const apply = fetched.filter((f) => !f.default || !typed(f));
                form.setData((data) => ({ ...data, values: { ...data.values, ...Object.fromEntries(apply.map((f) => [f.name, f.value])) } }));
                setAutoFilled((names) => new Set([...names, ...apply.filter((f) => f.default).map((f) => f.name)]));
                setFetchedLabels((known) => {
                    const more = { ...known };
                    for (const f of fetched) if (f.label && f.value !== null) more[f.name] = { ...more[f.name], [String(f.value)]: f.label };
                    return more;
                });
            })
            .catch(() => undefined);
    };
    const translations = (form.data.values._translations ?? {}) as Translations;
    const error = (path: string) => form.errors[`values.${path}` as keyof typeof form.errors] as string | undefined;

    // Saving with mistakes opens the tab of the first field marked, so it isn't hidden on another tab.
    useEffect(() => {
        const marked = Object.keys(form.errors).map((key) => key.replace(/^values\./, '').split('.')[0]);
        if (marked.length === 0) return;
        const at = layout.findIndex((tb) => tb.sections.some((s) => s.columns.flat().some((f) => marked.includes(f.name))));
        if (at >= 0 && !layout[tab]?.sections.some((s) => s.columns.flat().some((f) => marked.includes(f.name)))) setTab(at);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [form.errors]);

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
                    if ((e.metaKey || e.ctrlKey) && e.key === 'p' && extras.print) {
                        e.preventDefault();
                        setTool('print');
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
                    <ToolButton label={t('My form')} onClick={() => setTool('myForm')}>
                        <EyeSlashIcon className="size-4" />
                    </ToolButton>
                    {extras.repeatUrl && (
                        <Link href={extras.repeatUrl} title={t('Repeat')} className="inline-flex items-center gap-1.5 rounded-lg border border-zanix-orbit bg-white px-3 py-2 text-sm hover:border-zanix-red">
                            <ArrowPathIcon className="size-4" aria-hidden="true" />
                            {t('Repeat')}
                        </Link>
                    )}
                    {extras.send && (
                        <div className="relative">
                            <ToolButton label={t('Send')} onClick={() => setSendMenu(!sendMenu)} expanded={sendMenu}>
                                <PaperAirplaneIcon className="size-4" />
                            </ToolButton>
                            {sendMenu && (
                                <div className="absolute end-0 z-20 mt-1 w-40 rounded-xl border border-zanix-orbit bg-white py-1 text-sm shadow-lg">
                                    {(['email', 'whatsapp'] as const).map((how) => (
                                        <button key={how} type="button" className="block w-full px-3 py-2 text-start hover:bg-zanix-paper" onClick={() => {
                                            setSendMenu(false);
                                            setTool(how);
                                        }}>
                                            {how === 'email' ? t('Email') : t('WhatsApp')}
                                        </button>
                                    ))}
                                </div>
                            )}
                        </div>
                    )}
                    {extras.print && (
                        <ToolButton label={t('Print')} onClick={() => setTool('print')}>
                            <PrinterIcon className="size-4" />
                        </ToolButton>
                    )}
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

                {extras.image && (
                    <ImageHeader
                        image={extras.image}
                        uploadUrl={document ? `${base}/${document.id}/image` : undefined}
                        onPick={document ? undefined : (file) => form.setData('image', file)}
                        picked={form.data.image}
                    />
                )}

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
                        {tb.sections.map((section, s) => {
                            // Tables take the section's whole width, each on its own row; the other fields go in columns under them.
                            const tables = section.columns.flat().filter((f) => f.type === 'table');
                            const columns = section.columns.map((column) => column.filter((f) => f.type !== 'table')).filter((column) => column.length > 0);
                            // One table named like its section ("Items" › Items): the name once, as the heading.
                            const titledTable = tables.length === 1 && tables[0].label === section.label ? tables[0] : null;
                            // Three columns or more: help behind an icon, so the fields of each row line up.
                            const dense = columns.length >= 3;
                            return (
                                <section key={s} className="space-y-4 rounded-2xl border border-zanix-orbit/60 bg-white p-4">
                                    {section.label && (
                                        <h2 className="text-sm font-semibold">
                                            {section.label}
                                            {titledTable?.required && <span className="ms-0.5 text-zanix-red">*</span>}
                                        </h2>
                                    )}
                                    {tables.map((field) => (
                                        <ChildTable
                                            key={field.name}
                                            field={field}
                                            titled={field === titledTable}
                                            rows={(form.data.values[field.name] as Row[] | undefined) ?? []}
                                            onChange={(rows) => set(field.name, rows)}
                                            disabled={!editable || field.readOnly}
                                            error={error}
                                            labels={labels}
                                            search={(f, row) => search(f, field.name, row)}
                                        />
                                    ))}
                                    {columns.length > 0 && (
                                        <div className={`grid gap-4 ${gridColumns(columns.length)}`}>
                                            {columns.map((column, c) => (
                                                <div key={c} className="space-y-4">
                                                    {column.map((field) =>
                                                        field.readOnly && field.type === 'currency' ? (
                                                            <Figure key={field.name} field={field} value={form.data.values[field.name] as DocValue} />
                                                        ) : (
                                                            <Labelled
                                                                key={field.name}
                                                                field={field}
                                                                dense={dense}
                                                                beside={columns.length > 1}
                                                                error={error(field.name)}
                                                                translate={field.translatable && extras.languages.length > 0 ? () => setTool({ translate: field }) : undefined}
                                                            >
                                                                <DocInput
                                                                    id={`f-${field.name}`}
                                                                    field={field}
                                                                    value={form.data.values[field.name] as DocValue}
                                                                    onChange={(v) => set(field.name, v)}
                                                                    disabled={!editable || field.readOnly}
                                                                    invalid={!!error(field.name)}
                                                                    search={field.type === 'link' ? search(field.name) : undefined}
                                                                    linkLabel={linkLabel(field.name, form.data.values[field.name])}
                                                                />
                                                            </Labelled>
                                                        ),
                                                    )}
                                                </div>
                                            ))}
                                        </div>
                                    )}
                                </section>
                            );
                        })}
                    </div>
                ))}
            </form>

            {document && (
                <div className="mt-4 space-y-4">
                    {extras.attachments && <Attachments info={extras.attachments} url={`${base}/${document.id}/attachments`} />}
                    {extras.activity && <ActivityLog info={extras.activity} />}
                </div>
            )}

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
            {tool === 'print' && document && extras.print && <PrintDialog info={extras.print} title={document.title} base={`${base}/${document.id}`} onClose={() => setTool(null)} />}
            {tool === 'email' && document && extras.send && <EmailDialog info={extras.send.email} title={document.title} base={`${base}/${document.id}`} onClose={() => setTool(null)} />}
            {tool === 'whatsapp' && document && extras.send && <WhatsAppDialog info={extras.send.whatsapp} title={document.title} base={`${base}/${document.id}`} onClose={() => setTool(null)} />}
            {tool === 'myForm' && <MyFormDialog info={extras.myForm} docLabel={docType.label} url={`${base}/my-form`} search={(f) => search(f)} onClose={() => setTool(null)} />}
            {tool && typeof tool === 'object' && (
                <TranslateDialog
                    label={tool.translate.label}
                    languages={extras.languages}
                    values={translations[tool.translate.name] ?? {}}
                    onDone={(byLanguage) => set('_translations', { ...translations, [tool.translate.name]: byLanguage })}
                    onClose={() => setTool(null)}
                />
            )}
        </Shell>
    );
}

function Labelled({
    field,
    error,
    translate,
    dense = false,
    beside = false,
    children,
}: {
    field: DocFieldDef;
    error?: string;
    translate?: () => void;
    /** Help behind an icon (sections of three columns or more). */
    dense?: boolean;
    /** Next to other columns: a checkbox sits level with their inputs, not their labels. */
    beside?: boolean;
    children: ReactNode;
}) {
    const t = useT();
    if (field.type === 'check') {
        return (
            <div className={beside ? 'md:pt-6' : undefined}>
                <label htmlFor={`f-${field.name}`} className={`flex items-center gap-2 text-sm font-medium ${beside ? 'md:min-h-[38px]' : ''}`}>
                    {children}
                    {field.label}
                    {dense && field.help && <HelpIcon help={field.help} />}
                </label>
                {!dense && field.help && <p className="mt-1 text-xs text-zanix-graphite">{field.help}</p>}
                {error && <p className="mt-1 text-xs text-zanix-red">{error}</p>}
            </div>
        );
    }
    return (
        <div>
            <div className="mb-1 flex items-center gap-2">
                <label htmlFor={`f-${field.name}`} className="flex-1 text-sm font-medium">
                    {field.label}
                    {field.required && <span className="ms-0.5 text-zanix-red">*</span>}
                    {dense && field.help && <HelpIcon help={field.help} />}
                </label>
                {translate && (
                    <button type="button" onClick={translate} title={t('In other languages')} aria-label={t('In other languages')} className="text-zanix-graphite hover:text-zanix-red">
                        <LanguageIcon className="size-4" />
                    </button>
                )}
            </div>
            {children}
            {!dense && field.help && <p className="mt-1 text-xs text-zanix-graphite">{field.help}</p>}
            {error && <p className="mt-1 text-xs text-zanix-red">{error}</p>}
        </div>
    );
}

/** A field's help behind a small icon: shown on hover, and read out by screen readers. */
function HelpIcon({ help }: { help: string }) {
    return (
        <span title={help} tabIndex={0} className="ms-1 inline-flex align-middle text-zanix-graphite hover:text-zanix-ink focus:text-zanix-ink focus:outline-none">
            <InformationCircleIcon aria-hidden className="size-4" />
            <span className="sr-only">{help}</span>
        </span>
    );
}

/** A worked-out amount (total, outstanding…): a number on its label's line, not a greyed-out box. */
function Figure({ field, value }: { field: DocFieldDef; value: DocValue }) {
    return (
        <div className="flex items-baseline justify-between gap-3 border-b border-zanix-orbit/40 pb-1.5" title={field.help ?? undefined}>
            <span className="text-sm text-zanix-graphite">{field.label}</span>
            <span id={`f-${field.name}`} className="text-sm font-medium tabular-nums text-zanix-ink">
                {blank(value) ? '—' : amount(String(value))}
            </span>
        </div>
    );
}

function blank(value: unknown): boolean {
    return value === null || value === undefined || value === '' || value === false || (Array.isArray(value) && value.length === 0);
}

/** "1234567.500" → "1,234,567.50": thousands grouped, no zeros past what the amount needs (two decimals when it has any). */
function amount(value: string): string {
    const [whole, fraction = ''] = value.split('.');
    const grouped = whole.replace(/\B(?=(\d{3})+(?!\d))/g, ',');
    const kept = fraction.replace(/0+$/, '');
    return kept === '' ? grouped : `${grouped}.${kept.padEnd(2, '0')}`;
}

/** One column on phones, two on tablets, all of them on wide screens. */
function gridColumns(count: number): string {
    const wide: Record<number, string> = { 2: 'md:grid-cols-2', 3: 'md:grid-cols-2 xl:grid-cols-3', 4: 'md:grid-cols-2 xl:grid-cols-4', 5: 'md:grid-cols-2 xl:grid-cols-5', 6: 'md:grid-cols-3 xl:grid-cols-6' };
    return `grid-cols-1 ${wide[Math.min(count, 6)] ?? ''}`;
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
    titled = false,
}: {
    /** The section's heading already names it. */
    titled?: boolean;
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
    // Like ERPNext's grid: the table shows some fields; a row opens to show all of them.
    const rowFields = field.rowFields ?? columns;
    const more = rowFields.length > columns.length;
    const [opened, setOpened] = useState<number | null>(null);
    if (field.readOnly && rows.length === 0) return null;

    const input = (c: DocFieldDef, i: number, compact: boolean) => {
        const path = `${field.name}.${i}.${c.name}`;
        return (
            <>
                <DocInput
                    id={`f-${path}${compact ? '' : '-open'}`}
                    field={c}
                    value={rows[i][c.name]}
                    onChange={(v) => change(i, c.name, v)}
                    disabled={disabled || c.readOnly}
                    invalid={!!error(path)}
                    search={c.type === 'link' ? search(c.name, rows[i]) : undefined}
                    linkLabel={labels[`${field.name}.${c.name}`]?.[String(rows[i][c.name] ?? '')]}
                    compact={compact}
                />
                {error(path) && <p className="mt-1 text-xs text-zanix-red">{error(path)}</p>}
            </>
        );
    };

    const change = (i: number, name: string, value: DocValue) => onChange(rows.map((row, r) => (r === i ? { ...row, [name]: value } : row)));
    const move = (i: number, by: number) => {
        const next = [...rows];
        [next[i], next[i + by]] = [next[i + by], next[i]];
        onChange(next);
    };

    return (
        <div className="col-span-full">
            {!titled && (
                <div className="mb-1 text-sm font-medium">
                    {field.label}
                    {field.required && <span className="ms-0.5 text-zanix-red">*</span>}
                </div>
            )}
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
                            {(!disabled || more) && <th className="w-24" />}
                        </tr>
                    </thead>
                    <tbody>
                        {rows.map((row, i) => (
                            <Fragment key={row._key ?? row.id ?? i}>
                            <tr className="border-t border-zanix-orbit/40 align-top">
                                <td className="px-2 py-2 text-zanix-graphite">{i + 1}</td>
                                {columns.map((c) => (
                                    <td key={c.name} className={`px-1 py-1 ${c.type === 'link' ? 'min-w-56' : ['int', 'float', 'currency'].includes(c.type) ? 'min-w-28' : 'min-w-36'}`}>
                                        {input(c, i, true)}
                                    </td>
                                ))}
                                {(!disabled || more) && (
                                    <td className="whitespace-nowrap px-1 py-1 text-end">
                                        {more && (
                                            <IconButton label={t('Edit row')} onClick={() => setOpened(opened === i ? null : i)} pressed={opened === i}>
                                                <PencilSquareIcon className="size-4" />
                                            </IconButton>
                                        )}
                                        {!disabled && (
                                        <>
                                        <IconButton label={t('Move up')} onClick={() => move(i, -1)} disabled={i === 0}>
                                            <ArrowUpIcon className="size-4" />
                                        </IconButton>
                                        <IconButton label={t('Move down')} onClick={() => move(i, 1)} disabled={i === rows.length - 1}>
                                            <ArrowDownIcon className="size-4" />
                                        </IconButton>
                                        <IconButton label={t('Remove row')} onClick={() => { setOpened(null); onChange(rows.filter((_, r) => r !== i)); }}>
                                            <TrashIcon className="size-4" />
                                        </IconButton>
                                        </>
                                        )}
                                    </td>
                                )}
                            </tr>
                            {opened === i && (
                                <tr className="bg-zanix-paper/60">
                                    <td colSpan={columns.length + 2} className="px-4 py-4">
                                        <div className="mb-3 flex items-center justify-between">
                                            <span className="text-sm font-medium">{t('Row :n', { n: i + 1 })}</span>
                                            <button type="button" className="text-sm text-zanix-graphite hover:text-zanix-red" onClick={() => setOpened(null)}>
                                                {t('Close')}
                                            </button>
                                        </div>
                                        <div className="grid gap-x-4 gap-y-3 sm:grid-cols-2 lg:grid-cols-3">
                                            {rowFields.map((c) => (
                                                <div key={c.name} className={c.type === 'text' ? 'sm:col-span-full' : ''}>
                                                    <label htmlFor={`f-${field.name}.${i}.${c.name}-open`} className="mb-1 block text-xs font-medium text-zanix-graphite">
                                                        {c.label}
                                                        {c.required && <span className="ms-0.5 text-zanix-red">*</span>}
                                                    </label>
                                                    {input(c, i, false)}
                                                    {c.help && <p className="mt-1 text-xs text-zanix-graphite">{c.help}</p>}
                                                </div>
                                            ))}
                                        </div>
                                    </td>
                                </tr>
                            )}
                            </Fragment>
                        ))}
                    </tbody>
                </table>
            </div>
            {!disabled && (
                <button
                    type="button"
                    className="mt-2 inline-flex items-center gap-1 text-sm font-medium text-zanix-red hover:underline"
                    onClick={() => onChange([...rows, { ...Object.fromEntries(rowFields.map((c) => [c.name, c.type === 'check' ? false : null])), _key: `line-${++lines}` }])}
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
                forceFormData: Object.values(data).some((v) => v instanceof File),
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

function ToolButton({ label, onClick, expanded, children }: { label: string; onClick: () => void; expanded?: boolean; children: ReactNode }) {
    return (
        <button
            type="button"
            onClick={onClick}
            aria-expanded={expanded}
            className="inline-flex items-center gap-1.5 rounded-lg border border-zanix-orbit bg-white px-3 py-2 text-sm hover:border-zanix-red"
        >
            {children}
            {label}
        </button>
    );
}

function IconButton({ label, onClick, disabled, pressed, children }: { label: string; onClick: () => void; disabled?: boolean; pressed?: boolean; children: ReactNode }) {
    return (
        <button
            type="button"
            aria-label={label}
            title={label}
            aria-pressed={pressed}
            onClick={onClick}
            disabled={disabled}
            className={`rounded p-1.5 hover:text-zanix-red disabled:opacity-30 ${pressed ? 'text-zanix-red' : 'text-zanix-graphite'}`}
        >
            {children}
        </button>
    );
}
