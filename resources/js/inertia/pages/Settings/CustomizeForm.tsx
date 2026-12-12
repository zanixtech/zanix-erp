import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { ArchiveBoxIcon, ArrowDownIcon, ArrowUpIcon, ArrowUturnLeftIcon, Bars3Icon, PencilSquareIcon } from '@heroicons/react/24/outline';
import { useEffect, useState } from 'react';
import DocInput, { type DocValue } from '../../components/DocInput';
import Shell from '../../components/Shell';
import { Badge, Cell, Check, Field, Select, Table, Toolbar, YesNo, control } from '../../components/settings';
import { Button, Dialog } from '../../components/ui';
import { useT } from '../../lib/i18n';
import type { DocFieldDef, Option, SharedProps } from '../../lib/types';

type Values = {
    label: string;
    description: string;
    default_value: string;
    options: string;
    is_required: boolean;
    is_hidden: boolean;
    in_list_view: boolean;
    in_filter: boolean;
    is_indexed: boolean;
};
type FieldRow = {
    id: number;
    fieldname: string;
    label: string;
    type: string;
    typeLabel: string;
    layout: boolean;
    columnBreak: boolean;
    required: boolean;
    hidden: boolean;
    inList: boolean;
    filter: boolean;
    custom: boolean;
    archived: boolean;
    hasColumn: boolean;
    canIndex: boolean;
    filterLocked: boolean;
    editsChoices: boolean;
    values: Values;
    url: string;
};
type Props = SharedProps & {
    docType: { name: string; label: string; allowCustom: boolean };
    removed: boolean;
    fields: FieldRow[];
    fieldTypes: Option[];
    linkTargets: Option[];
    placeAfter: Option[];
    companies: Option[];
    company: string;
    defaultFields: DocFieldDef[];
    companyDefaults: Record<string, Record<string, string>>;
    linkLabels: Record<string, Record<string, string>>;
    urls: { self: string; list: string; links: string; add: string; reorder: string; defaults: string };
};

/** Customize form (spec §4.2): custom fields, labels, order, required, hidden, and company defaults, without code. */
export default function CustomizeForm() {
    const t = useT();
    const { docType, removed, fields, urls } = usePage<Props>().props;
    const [order, setOrder] = useState(fields);
    const [dragging, setDragging] = useState<number | null>(null);
    const [editing, setEditing] = useState<FieldRow | null>(null);
    const [adding, setAdding] = useState(false);
    const [defaults, setDefaults] = useState(false);
    const [removing, setRemoving] = useState<FieldRow | null>(null);

    useEffect(() => setOrder(fields), [fields]);

    const saveOrder = (rows: FieldRow[]) => {
        setOrder(rows);
        router.post(urls.reorder, { order: rows.map((r) => r.fieldname) }, { preserveScroll: true, preserveState: true });
    };
    const move = (from: number, to: number) => {
        if (to < 0 || to >= order.length || from === to) return;
        const rows = [...order];
        const [row] = rows.splice(from, 1);
        rows.splice(to, 0, row);
        saveOrder(rows);
    };
    const title = t('Customize form: :doctype', { doctype: docType.label });

    return (
        <Shell title={title}>
            <Head title={title} />
            <Toolbar>
                <Link href={urls.list} className="text-sm text-zanix-red hover:underline">
                    {t('Back to :doctype', { doctype: docType.label })}
                </Link>
                <span className="flex-1" />
                <label className="inline-flex items-center gap-2 text-sm">
                    <input type="checkbox" className="size-4 accent-zanix-red" checked={removed} onChange={(e) => router.get(urls.self, e.target.checked ? { removed: 1 } : {}, { preserveScroll: true })} />
                    {t('Show removed fields')}
                </label>
                <Button onClick={() => setDefaults(true)}>{t('Company defaults')}</Button>
                {docType.allowCustom && (
                    <Button tone="primary" onClick={() => setAdding(true)}>
                        {t('Add field')}
                    </Button>
                )}
            </Toolbar>
            {!removed && <p className="mb-3 text-xs text-zanix-graphite">{t('Drag a row, or use the arrows, to change where a field sits on the form.')}</p>}
            <Table
                head={['', t('Label'), t('Type'), t('Required'), t('Hidden'), t('In list'), t('Filter'), t('Origin'), '']}
                empty={order.length === 0 && (removed ? t('No removed fields.') : t('This form has no fields.'))}
            >
                {order.map((f, i) => (
                    <tr
                        key={f.id}
                        draggable={!removed}
                        onDragStart={() => setDragging(i)}
                        onDragOver={(e) => e.preventDefault()}
                        onDrop={() => {
                            if (dragging !== null) move(dragging, i);
                            setDragging(null);
                        }}
                        onDragEnd={() => setDragging(null)}
                        className={`border-t border-zanix-orbit/40 ${dragging === i ? 'opacity-40' : ''} ${f.layout ? 'bg-zanix-paper/60' : ''}`}
                    >
                        <Cell className="w-20 whitespace-nowrap">
                            {!removed && (
                                <span className="inline-flex items-center gap-0.5 text-zanix-graphite">
                                    <Bars3Icon className="size-4 cursor-grab" aria-hidden="true" />
                                    <button type="button" className="rounded p-0.5 hover:bg-zanix-paper disabled:opacity-30" disabled={i === 0} onClick={() => move(i, i - 1)} aria-label={t('Move :label up', { label: f.label })}>
                                        <ArrowUpIcon className="size-3.5" aria-hidden="true" />
                                    </button>
                                    <button
                                        type="button"
                                        className="rounded p-0.5 hover:bg-zanix-paper disabled:opacity-30"
                                        disabled={i === order.length - 1}
                                        onClick={() => move(i, i + 1)}
                                        aria-label={t('Move :label down', { label: f.label })}
                                    >
                                        <ArrowDownIcon className="size-3.5" aria-hidden="true" />
                                    </button>
                                </span>
                            )}
                        </Cell>
                        <Cell>
                            <span className={f.layout ? 'font-semibold' : 'font-medium'}>{f.columnBreak ? `— ${f.label}` : f.label}</span>
                            <span className="block font-mono text-xs text-zanix-graphite" dir="ltr">
                                {f.fieldname}
                            </span>
                        </Cell>
                        <Cell>
                            <Badge>{f.typeLabel}</Badge>
                        </Cell>
                        <Cell>
                            <YesNo on={f.required} />
                        </Cell>
                        <Cell>
                            <YesNo on={f.hidden} />
                        </Cell>
                        <Cell>
                            <YesNo on={f.inList} />
                        </Cell>
                        <Cell>
                            <YesNo on={f.filter} />
                        </Cell>
                        <Cell>
                            {f.archived ? <Badge tone="red">{t('Removed')}</Badge> : f.custom ? <Badge tone="green">{t('Custom')}</Badge> : <Badge>{t('Standard')}</Badge>}
                        </Cell>
                        <Cell className="whitespace-nowrap text-end">
                            {!f.archived && !f.columnBreak && (
                                <button type="button" className="me-3 inline-flex items-center gap-1 text-xs text-zanix-red hover:underline" onClick={() => setEditing(f)}>
                                    <PencilSquareIcon className="size-3.5" aria-hidden="true" />
                                    {t('Edit')}
                                </button>
                            )}
                            {f.custom && !f.archived && (
                                <button type="button" className="inline-flex items-center gap-1 text-xs text-zanix-red hover:underline" onClick={() => setRemoving(f)}>
                                    <ArchiveBoxIcon className="size-3.5" aria-hidden="true" />
                                    {t('Remove')}
                                </button>
                            )}
                            {f.custom && f.archived && (
                                <button type="button" className="inline-flex items-center gap-1 text-xs text-zanix-red hover:underline" onClick={() => router.post(`${f.url}/restore`, {}, { preserveScroll: true })}>
                                    <ArrowUturnLeftIcon className="size-3.5" aria-hidden="true" />
                                    {t('Restore')}
                                </button>
                            )}
                        </Cell>
                    </tr>
                ))}
            </Table>
            {adding && <AddFieldDialog onClose={() => setAdding(false)} />}
            {editing && <EditFieldDialog field={editing} onClose={() => setEditing(null)} />}
            {defaults && <CompanyDefaultsDialog onClose={() => setDefaults(false)} />}
            {removing && (
                <Dialog
                    title={t('Remove :label?', { label: removing.label })}
                    detail={t('The field disappears from forms and lists. Its data is kept, and you can restore it later.')}
                    yes={t('Remove')}
                    danger
                    onNo={() => setRemoving(null)}
                    onYes={() => router.delete(removing.url, { preserveScroll: true, onFinish: () => setRemoving(null) })}
                />
            )}
        </Shell>
    );
}

function AddFieldDialog({ onClose }: { onClose: () => void }) {
    const t = useT();
    const { docType, fieldTypes, linkTargets, placeAfter, urls } = usePage<Props>().props;
    const form = useForm({
        label: '',
        fieldtype: 'data',
        options: '',
        insert_after: '',
        description: '',
        default_value: '',
        is_required: false,
        in_list_view: false,
        in_filter: false,
        is_indexed: false,
    });
    const e = form.errors as Record<string, string | undefined>;
    const set = form.setData as (key: string, value: unknown) => void;

    return (
        <Dialog
            title={t('Add a custom field to :doctype', { doctype: docType.label })}
            yes={t('Add field')}
            busy={form.processing}
            onNo={onClose}
            onYes={() => form.post(urls.add, { preserveScroll: true, onSuccess: onClose })}
        >
            <div className="max-h-[60vh] space-y-3 overflow-y-auto pe-1">
                <div className="grid grid-cols-2 gap-3">
                    <Field label={t('Label')} required error={e.label}>
                        {(id, invalid) => <input id={id} className={`${control} ${invalid ? 'border-zanix-red' : ''}`} value={form.data.label} maxLength={140} onChange={(x) => set('label', x.target.value)} autoFocus />}
                    </Field>
                    <Field label={t('Type')} required error={e.fieldtype}>
                        {(id, invalid) => <Select id={id} value={form.data.fieldtype} options={fieldTypes} invalid={invalid} onChange={(v) => form.setData({ ...form.data, fieldtype: v, options: '' })} />}
                    </Field>
                </div>
                {form.data.fieldtype === 'select' && (
                    <Field label={t('Choices (one per line)')} required error={e.options}>
                        {(id, invalid) => <textarea id={id} rows={4} className={`${control} ${invalid ? 'border-zanix-red' : ''}`} value={form.data.options} onChange={(x) => set('options', x.target.value)} />}
                    </Field>
                )}
                {form.data.fieldtype === 'link' && (
                    <Field label={t('Links to')} required error={e.options}>
                        {(id, invalid) => <Select id={id} value={form.data.options} options={linkTargets} empty="" invalid={invalid} onChange={(v) => set('options', v)} />}
                    </Field>
                )}
                <Field label={t('Place after')} error={e.insert_after} help={t('Empty puts it at the end of the form.')}>
                    {(id, invalid) => <Select id={id} value={form.data.insert_after} options={placeAfter} empty="" invalid={invalid} onChange={(v) => set('insert_after', v)} />}
                </Field>
                <Field label={t('Help text')} error={e.description}>
                    {(id) => <input id={id} className={control} value={form.data.description} maxLength={500} onChange={(x) => set('description', x.target.value)} />}
                </Field>
                <Field label={t('Default value')} error={e.default_value}>
                    {(id) => <input id={id} className={control} value={form.data.default_value} maxLength={500} onChange={(x) => set('default_value', x.target.value)} />}
                </Field>
                <div className="grid grid-cols-2 gap-2">
                    <Check label={t('Required')} checked={form.data.is_required} onChange={(v) => set('is_required', v)} />
                    <Check label={t('Show in list')} checked={form.data.in_list_view} onChange={(v) => set('in_list_view', v)} />
                    <Check label={t('Use as filter')} help={t('Filters are indexed, so they stay fast with many records.')} checked={form.data.in_filter} onChange={(v) => set('in_filter', v)} />
                    <Check label={t('Fast sorting and search (index)')} checked={form.data.is_indexed} onChange={(v) => set('is_indexed', v)} />
                </div>
            </div>
        </Dialog>
    );
}

function EditFieldDialog({ field, onClose }: { field: FieldRow; onClose: () => void }) {
    const t = useT();
    const form = useForm<Values>(field.values);
    const e = form.errors as Record<string, string | undefined>;
    const set = form.setData as (key: string, value: unknown) => void;

    return (
        <Dialog title={t('Edit :label', { label: field.label })} yes={t('Save')} busy={form.processing} onNo={onClose} onYes={() => form.put(field.url, { preserveScroll: true, onSuccess: onClose })}>
            <div className="max-h-[60vh] space-y-3 overflow-y-auto pe-1">
                <Field label={t('Label (English)')} required error={e.label} help={t('Kurdish and Arabic labels are set in Form labels.')}>
                    {(id, invalid) => <input id={id} className={`${control} ${invalid ? 'border-zanix-red' : ''}`} value={form.data.label} maxLength={140} onChange={(x) => set('label', x.target.value)} autoFocus />}
                </Field>
                {field.hasColumn && (
                    <>
                        <Field label={t('Help text')} error={e.description}>
                            {(id) => <input id={id} className={control} value={form.data.description} maxLength={500} onChange={(x) => set('description', x.target.value)} />}
                        </Field>
                        <Field label={t('Default value for everyone')} error={e.default_value}>
                            {(id) => <input id={id} className={control} value={form.data.default_value} maxLength={500} onChange={(x) => set('default_value', x.target.value)} />}
                        </Field>
                        {field.editsChoices && (
                            <Field label={t('Choices (one per line)')} error={e.options}>
                                {(id, invalid) => <textarea id={id} rows={4} className={`${control} ${invalid ? 'border-zanix-red' : ''}`} value={form.data.options} onChange={(x) => set('options', x.target.value)} />}
                            </Field>
                        )}
                        <div className="grid grid-cols-2 gap-2">
                            <Check label={t('Required')} error={e.is_required} checked={form.data.is_required} onChange={(v) => set('is_required', v)} />
                            <Check label={t('Hidden for everyone')} help={t('Only optional fields can be hidden.')} error={e.is_hidden} checked={form.data.is_hidden} onChange={(v) => set('is_hidden', v)} />
                            <Check label={t('Show in list')} checked={form.data.in_list_view} onChange={(v) => set('in_list_view', v)} />
                            {field.filterLocked ? (
                                <p className="text-xs text-zanix-graphite">{t('This standard field has no index yet, so it cannot be a filter.')}</p>
                            ) : (
                                <Check label={t('Use as filter')} error={e.in_filter} checked={form.data.in_filter} onChange={(v) => set('in_filter', v)} />
                            )}
                            {field.canIndex && <Check label={t('Fast sorting and search (index)')} checked={form.data.is_indexed} onChange={(v) => set('is_indexed', v)} />}
                        </div>
                    </>
                )}
            </div>
        </Dialog>
    );
}

/** Default values for everyone in one company; a user's own default wins. */
function CompanyDefaultsDialog({ onClose }: { onClose: () => void }) {
    const t = useT();
    const { companies, company, defaultFields, companyDefaults, linkLabels, urls } = usePage<Props>().props;
    const valuesOf = (id: string): Record<string, DocValue> =>
        Object.fromEntries(defaultFields.map((f) => [f.name, f.type === 'check' ? companyDefaults[id]?.[f.name] === '1' : (companyDefaults[id]?.[f.name] ?? null)]));
    const [companyId, setCompanyId] = useState(company);
    const [values, setValues] = useState(() => valuesOf(company));
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);

    const search = (field: string) => async (q: string): Promise<Option[]> => {
        const res = await fetch(`${urls.links}/${field}?${new URLSearchParams({ q })}`, { headers: { Accept: 'application/json' } });
        return res.ok ? res.json() : [];
    };
    const save = () =>
        router.put(
            urls.defaults,
            { company_id: companyId, defaults: values },
            {
                preserveScroll: true,
                onStart: () => setBusy(true),
                onFinish: () => setBusy(false),
                onError: (errors) => setError(Object.values(errors)[0] ?? null),
                onSuccess: onClose,
            },
        );

    return (
        <Dialog title={t('Company defaults')} detail={t('Default values for everyone in one company. A user\'s own default wins.')} yes={t('Save')} busy={busy} onNo={onClose} onYes={save}>
            <div className="max-h-[60vh] space-y-3 overflow-y-auto pe-1">
                <Field label={t('Company')} required error={error ?? undefined}>
                    {(id) => (
                        <Select
                            id={id}
                            value={companyId}
                            options={companies}
                            onChange={(v) => {
                                setCompanyId(v);
                                setValues(valuesOf(v));
                            }}
                        />
                    )}
                </Field>
                <div className="grid grid-cols-2 gap-3">
                    {defaultFields.map((f) => (
                        <div key={f.name} className={f.type === 'text' ? 'col-span-2' : ''}>
                            <label htmlFor={`cdef-${f.name}`} className="mb-1 block text-xs font-medium">
                                {f.label}
                            </label>
                            <DocInput
                                id={`cdef-${f.name}`}
                                field={f}
                                value={values[f.name]}
                                onChange={(v) => setValues({ ...values, [f.name]: v })}
                                disabled={false}
                                search={f.type === 'link' ? search(f.name) : undefined}
                                linkLabel={f.type === 'link' && values[f.name] ? linkLabels[f.name]?.[String(values[f.name])] : undefined}
                            />
                        </div>
                    ))}
                </div>
            </div>
        </Dialog>
    );
}
