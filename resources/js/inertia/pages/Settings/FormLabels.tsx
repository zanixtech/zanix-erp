import { Head, router, usePage } from '@inertiajs/react';
import { CheckIcon } from '@heroicons/react/24/outline';
import { useEffect, useRef, useState } from 'react';
import Shell from '../../components/Shell';
import { Badge, Cell, Pager, Row, SearchBox, Table, Toolbar, control, type PagedList } from '../../components/settings';
import { useT } from '../../lib/i18n';
import type { Option, SharedProps } from '../../lib/types';

type Language = { code: string; name: string; dir: 'ltr' | 'rtl' };
type Label = { id: number; form: string; english: string; custom: boolean; labels: Record<string, string>; zanix: Record<string, string>; saveUrl: string };
type Props = SharedProps & { languages: Language[]; fields: PagedList<Label>; forms: Option[]; filters: { form: string; search: string } };

/** This company's form labels in each language (spec §4.3); an empty box uses Zanix's own translation. */
export default function FormLabels() {
    const t = useT();
    const { languages, fields, forms, filters } = usePage<Props>().props;
    const [q, setQ] = useState(filters.search);
    const [form, setForm] = useState(filters.form);
    const first = useRef(true);

    useEffect(() => {
        if (first.current) {
            first.current = false;
            return;
        }
        const query = Object.fromEntries(Object.entries({ search: q.trim(), form }).filter(([, v]) => v));
        const timer = setTimeout(() => router.get(window.location.pathname, query, { preserveState: true, replace: true }), 350);
        return () => clearTimeout(timer);
    }, [q, form]);

    return (
        <Shell title={t('Form labels')}>
            <Head title={t('Form labels')} />
            <p className="mb-4 text-sm text-zanix-graphite">{t('Translate the labels of your forms. Leave a box empty to use Zanix\'s own translation.')}</p>
            <Toolbar>
                <SearchBox value={q} onChange={setQ} label={t('Search by English label')} />
                <select aria-label={t('Form')} value={form} onChange={(e) => setForm(e.target.value)} className="rounded-lg border border-zanix-orbit bg-white px-3 py-2 text-sm">
                    <option value="">{t('All forms')}</option>
                    {forms.map((f) => (
                        <option key={f.value} value={f.value}>
                            {f.label}
                        </option>
                    ))}
                </select>
            </Toolbar>
            <Table head={[t('Form'), 'English', ...languages.map((l) => l.name)]} empty={fields.rows.length === 0 && t('No labels match.')}>
                {fields.rows.map((f) => (
                    <Row key={f.id}>
                        <Cell className="text-zanix-graphite">{f.form}</Cell>
                        <Cell className="font-medium">
                            {f.english}
                            {f.custom && (
                                <span className="ms-2">
                                    <Badge>{t('Custom field')}</Badge>
                                </span>
                            )}
                        </Cell>
                        {languages.map((l) => (
                            <Cell key={l.code} className="min-w-48">
                                <LabelInput field={f} language={l} />
                            </Cell>
                        ))}
                    </Row>
                ))}
            </Table>
            <Pager list={fields} />
        </Shell>
    );
}

/** Saved as you leave the box; a tick says it is saved, an error says why not. */
function LabelInput({ field, language }: { field: Label; language: Language }) {
    const t = useT();
    const [value, setValue] = useState(field.labels[language.code] ?? '');
    const [saved, setSaved] = useState(field.labels[language.code] ?? '');
    const [state, setState] = useState<'idle' | 'saving' | 'saved' | string>('idle');

    const save = async () => {
        if (value.trim() === saved) return;
        setState('saving');
        const csrf = document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? '';
        try {
            const res = await fetch(field.saveUrl, {
                method: 'PUT',
                headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrf },
                body: JSON.stringify({ locale: language.code, value }),
            });
            const body = await res.json().catch(() => ({}));
            if (!res.ok) {
                setState(body.errors?.value?.[0] ?? body.message ?? t('Not saved. Check your connection and try again.'));
                return;
            }
            setValue(body.value);
            setSaved(body.value);
            setState('saved');
        } catch {
            setState(t('Not saved. Check your connection and try again.'));
        }
    };

    const error = state !== 'idle' && state !== 'saving' && state !== 'saved' ? state : null;
    return (
        <div>
            <div className="relative">
                <input
                    aria-label={t(':label in :language', { label: field.english, language: language.name })}
                    dir={language.dir}
                    value={value}
                    placeholder={field.zanix[language.code]}
                    maxLength={140}
                    onChange={(e) => {
                        setValue(e.target.value);
                        setState('idle');
                    }}
                    onBlur={save}
                    onKeyDown={(e) => e.key === 'Enter' && (e.target as HTMLInputElement).blur()}
                    className={`${control} pe-8 ${error ? 'border-zanix-red' : ''}`}
                />
                {state === 'saved' && <CheckIcon className="absolute end-2 top-2.5 size-4 text-green-700" aria-label={t('Saved')} />}
            </div>
            {error && (
                <p className="mt-1 text-xs text-zanix-red" role="alert">
                    {error}
                </p>
            )}
        </div>
    );
}
