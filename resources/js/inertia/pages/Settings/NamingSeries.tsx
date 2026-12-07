import { Head, useForm, usePage } from '@inertiajs/react';
import { PencilSquareIcon, TrashIcon } from '@heroicons/react/24/outline';
import { useEffect, useState, type FormEvent } from 'react';
import Shell from '../../components/Shell';
import { Button } from '../../components/ui';
import { Cell, Check, DeleteDialog, Field, Row, Select, Table, Toolbar, YesNo, control } from '../../components/settings';
import { useT } from '../../lib/i18n';
import type { Option, SharedProps } from '../../lib/types';

type Values = { doc_type_id: string; company_id: string; pattern: string; is_default: boolean };
type Series = { id: number; docType: string; company: string | null; pattern: string; example: string; isDefault: boolean; values: Values; url: string };
type Props = SharedProps & { series: Series[]; docTypes: Option[]; companies: Option[]; help: string; saveUrl: string; exampleUrl: string };

/** Document numbering per company (spec §4.2): "INV-.YYYY.-.####" gives INV-2026-0001. */
export default function NamingSeries() {
    const t = useT();
    const { series, saveUrl } = usePage<Props>().props;
    const [editing, setEditing] = useState<Series | 'new' | null>(null);
    const [deleting, setDeleting] = useState<Series | null>(null);

    return (
        <Shell title={t('Naming series')}>
            <Head title={t('Naming series')} />
            <Toolbar>
                <span className="flex-1" />
                <Button tone="primary" onClick={() => setEditing('new')}>
                    {t('New naming series')}
                </Button>
            </Toolbar>
            <Table head={[t('Document type'), t('Company'), t('Pattern'), t('Next number looks like'), t('Default'), '']} empty={series.length === 0 && t('No naming series yet.')}>
                {series.map((s) => (
                    <Row key={s.id}>
                        <Cell className="font-medium">{s.docType}</Cell>
                        <Cell className="text-zanix-graphite">{s.company ?? t('All companies')}</Cell>
                        <Cell className="font-mono" >
                            <span dir="ltr">{s.pattern}</span>
                        </Cell>
                        <Cell className="font-mono">
                            <span dir="ltr">{s.example}</span>
                        </Cell>
                        <Cell>
                            <YesNo on={s.isDefault} />
                        </Cell>
                        <Cell className="whitespace-nowrap text-end">
                            <button type="button" className="me-3 inline-flex items-center gap-1 text-xs text-zanix-red hover:underline" onClick={() => setEditing(s)}>
                                <PencilSquareIcon className="size-3.5" aria-hidden="true" />
                                {t('Edit')}
                            </button>
                            <button type="button" className="inline-flex items-center gap-1 text-xs text-zanix-red hover:underline" onClick={() => setDeleting(s)}>
                                <TrashIcon className="size-3.5" aria-hidden="true" />
                                {t('Delete')}
                            </button>
                        </Cell>
                    </Row>
                ))}
            </Table>
            {editing && <SeriesDialog series={editing === 'new' ? null : editing} url={editing === 'new' ? saveUrl : editing.url} onClose={() => setEditing(null)} />}
            {deleting && (
                <DeleteDialog title={t('Delete :name?', { name: deleting.pattern })} detail={t('Documents already numbered keep their numbers.')} url={deleting.url} onClose={() => setDeleting(null)} />
            )}
        </Shell>
    );
}

function SeriesDialog({ series, url, onClose }: { series: Series | null; url: string; onClose: () => void }) {
    const t = useT();
    const { docTypes, companies, help, exampleUrl } = usePage<Props>().props;
    const form = useForm<Values>(series?.values ?? { doc_type_id: '', company_id: '', pattern: '', is_default: false });
    const [preview, setPreview] = useState<{ example: string | null; error: string | null }>({ example: series?.example ?? null, error: null });
    const e = form.errors as Record<string, string | undefined>;

    useEffect(() => {
        if (!form.data.pattern) {
            setPreview({ example: null, error: null });
            return;
        }
        const ctrl = new AbortController();
        const timer = setTimeout(() => {
            fetch(`${exampleUrl}?${new URLSearchParams({ pattern: form.data.pattern, company_id: form.data.company_id })}`, { headers: { Accept: 'application/json' }, signal: ctrl.signal })
                .then((r) => r.json())
                .then(setPreview)
                .catch(() => undefined);
        }, 400);
        return () => {
            clearTimeout(timer);
            ctrl.abort();
        };
    }, [form.data.pattern, form.data.company_id, exampleUrl]);

    const save = (ev: FormEvent) => {
        ev.preventDefault();
        form.transform((d) => ({ ...d, company_id: d.company_id || null }));
        const options = { preserveScroll: true, onSuccess: onClose };
        if (series) form.put(url, options);
        else form.post(url, options);
    };

    return (
        <div className="fixed inset-0 z-40 flex items-center justify-center bg-zanix-ink/30 p-4" onKeyDown={(ev) => ev.key === 'Escape' && onClose()}>
            <form onSubmit={save} role="dialog" aria-modal="true" aria-labelledby="series-title" className="w-full max-w-lg space-y-4 rounded-2xl bg-white p-5 shadow-xl">
                <h2 id="series-title" className="text-base font-semibold">
                    {series ? t('Edit naming series') : t('New naming series')}
                </h2>
                <Field label={t('Document type')} required error={e.doc_type_id}>
                    {(id) => <Select id={id} value={form.data.doc_type_id} options={docTypes} empty={t('Choose…')} invalid={!!e.doc_type_id} onChange={(v) => form.setData('doc_type_id', v)} />}
                </Field>
                <Field label={t('Company')} error={e.company_id}>
                    {(id) => <Select id={id} value={form.data.company_id} options={companies} empty={t('All companies')} onChange={(v) => form.setData('company_id', v)} />}
                </Field>
                <Field
                    label={t('Pattern')}
                    required
                    error={e.pattern ?? preview.error ?? undefined}
                    help={help + (preview.example ? ' ' + t('Example: :example', { example: preview.example }) : '')}
                >
                    {(id) => <input id={id} dir="ltr" className={`${control} font-mono`} maxLength={140} value={form.data.pattern} onChange={(ev) => form.setData('pattern', ev.target.value)} />}
                </Field>
                <Check label={t('Default for this company')} checked={form.data.is_default} onChange={(v) => form.setData('is_default', v)} />
                <div className="flex justify-end gap-2">
                    <Button onClick={onClose}>{t('Go back')}</Button>
                    <Button tone="primary" type="submit" disabled={form.processing}>
                        {t('Save')}
                    </Button>
                </div>
            </form>
        </div>
    );
}
