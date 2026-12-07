import { Head, useForm, usePage } from '@inertiajs/react';
import { EyeIcon } from '@heroicons/react/24/outline';
import { useState, type FormEvent } from 'react';
import Shell from '../../../components/Shell';
import { Card, Check, DeleteDialog, Field, FormBar, Select, control } from '../../../components/settings';
import { useT } from '../../../lib/i18n';
import type { Option, SharedProps } from '../../../lib/types';

type Values = { doc_type_id: string; name: string; paper: string; orientation: string; is_default: boolean; template: string; css: string };
type Props = SharedProps & {
    format: (Values & { id: number }) | null;
    starter: string;
    docTypes: Option[];
    papers: Option[];
    orientations: Option[];
    preview: { url: string | null; missing: string | null } | null;
    saveUrl: string;
    listUrl: string;
};

/** A print template: HTML with Twig, run in a sandbox (spec §4.6). */
export default function PrintFormatForm() {
    const t = useT();
    const { format, starter, docTypes, papers, orientations, preview, saveUrl, listUrl } = usePage<Props>().props;
    const form = useForm<Values>({
        doc_type_id: format?.doc_type_id ?? '',
        name: format?.name ?? '',
        paper: format?.paper ?? 'A4',
        orientation: format?.orientation ?? 'P',
        is_default: format?.is_default ?? false,
        template: format?.template ?? starter,
        css: format?.css ?? '',
    });
    const [deleting, setDeleting] = useState(false);
    const e = form.errors as Record<string, string | undefined>;
    const title = format ? format.name : t('New print format');

    const save = (ev: FormEvent) => {
        ev.preventDefault();
        if (format) form.put(saveUrl, { preserveScroll: true });
        else form.post(saveUrl);
    };

    const previewButton = preview && (
        preview.url && !form.isDirty ? (
            <a href={preview.url} target="_blank" rel="noopener" className="inline-flex items-center gap-1.5 rounded-lg border border-zanix-orbit bg-white px-3 py-2 text-sm font-medium hover:border-zanix-red">
                <EyeIcon className="size-4" aria-hidden="true" />
                {t('Preview')}
            </a>
        ) : (
            <span className="text-xs text-zanix-graphite">{preview.missing ?? t('Save first, then preview.')}</span>
        )
    );

    return (
        <Shell title={title}>
            <Head title={title} />
            <form onSubmit={save} className="space-y-4">
                <Card>
                    <div className="grid gap-4 sm:grid-cols-2">
                        <Field label={t('Document type')} required error={e.doc_type_id}>
                            {(id) => <Select id={id} value={form.data.doc_type_id} options={docTypes} empty={t('Choose…')} invalid={!!e.doc_type_id} onChange={(v) => form.setData('doc_type_id', v)} />}
                        </Field>
                        <Field label={t('Name')} required error={e.name}>
                            {(id) => <input id={id} className={control} maxLength={100} value={form.data.name} onChange={(ev) => form.setData('name', ev.target.value)} />}
                        </Field>
                        <Field label={t('Paper')} error={e.paper}>
                            {(id) => <Select id={id} value={form.data.paper} options={papers} onChange={(v) => form.setData('paper', v)} />}
                        </Field>
                        <Field label={t('Orientation')} error={e.orientation}>
                            {(id) => <Select id={id} value={form.data.orientation} options={orientations} onChange={(v) => form.setData('orientation', v)} />}
                        </Field>
                        <Check label={t('Use by default for this document type')} checked={form.data.is_default} onChange={(v) => form.setData('is_default', v)} />
                    </div>
                </Card>
                <Card
                    title={t('Template')}
                    description={t(
                        "HTML with Twig: {{ doc.customer_name }}, {{ label('customer_name') }}, {% for row in doc.items %} ... {% endfor %}. Customer templates run in a sandbox: only safe tags and filters work.",
                    )}
                >
                    <Field label={t('Template')} required error={e.template}>
                        {(id) => (
                            <textarea
                                id={id}
                                dir="ltr"
                                spellCheck={false}
                                rows={22}
                                className={`${control} font-mono text-xs leading-5`}
                                value={form.data.template}
                                onChange={(ev) => form.setData('template', ev.target.value)}
                                onKeyDown={(ev) => {
                                    // Tab indents instead of leaving the editor; Shift+Tab still moves on.
                                    if (ev.key !== 'Tab' || ev.shiftKey) return;
                                    ev.preventDefault();
                                    const el = ev.currentTarget;
                                    const { selectionStart: a, selectionEnd: b, value } = el;
                                    form.setData('template', value.slice(0, a) + '    ' + value.slice(b));
                                    requestAnimationFrame(() => el.setSelectionRange(a + 4, a + 4));
                                }}
                            />
                        )}
                    </Field>
                    <div className="mt-4">
                        <Field label={t('Extra CSS')} error={e.css}>
                            {(id) => <textarea id={id} dir="ltr" spellCheck={false} rows={4} className={`${control} font-mono text-xs`} value={form.data.css} onChange={(ev) => form.setData('css', ev.target.value)} />}
                        </Field>
                    </div>
                </Card>
                <FormBar busy={form.processing} listUrl={listUrl} extra={previewButton} onDelete={format ? () => setDeleting(true) : undefined} />
            </form>
            {deleting && format && <DeleteDialog title={t('Delete :name?', { name: format.name })} url={saveUrl} onClose={() => setDeleting(false)} />}
        </Shell>
    );
}
