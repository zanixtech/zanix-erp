import { Head, router, useForm, usePage } from '@inertiajs/react';
import { ArrowPathIcon, ClipboardDocumentIcon, PaperAirplaneIcon } from '@heroicons/react/24/outline';
import { useState, type FormEvent } from 'react';
import Shell from '../../../components/Shell';
import { Button } from '../../../components/ui';
import { Badge, Card, Cell, Check, DeleteDialog, Field, FormBar, Row, Select, Table, control } from '../../../components/settings';
import { useT } from '../../../lib/i18n';
import type { Option, SharedProps } from '../../../lib/types';

type Values = { name: string; url: string; doc_type_id: string; is_active: boolean; events: string[] };
type Delivery = { id: number; when: string; event: string; document: string | null; status: string; code: number | null; attempts: number; error: string | null; retryUrl: string | null };
type Props = SharedProps & {
    webhook: (Values & { id: number }) | null;
    secret: string | null;
    deliveries: Delivery[];
    events: Option[];
    docTypes: Option[];
    saveUrl: string;
    testUrl: string | null;
    listUrl: string;
};

/** A webhook: where to send, which documents and events, its signing secret and its last deliveries (spec §4.13). */
export default function WebhookForm() {
    const t = useT();
    const { webhook, secret, deliveries, events, docTypes, saveUrl, testUrl, listUrl } = usePage<Props>().props;
    const form = useForm<Values>({
        name: webhook?.name ?? '',
        url: webhook?.url ?? '',
        doc_type_id: webhook?.doc_type_id ?? '',
        is_active: webhook?.is_active ?? true,
        events: webhook?.events ?? events.map((e) => e.value),
    });
    const [deleting, setDeleting] = useState(false);
    const [busy, setBusy] = useState(false);
    const [copied, setCopied] = useState(false);
    const e = form.errors as Record<string, string | undefined>;
    const title = webhook ? webhook.name : t('New webhook');

    const save = (ev: FormEvent) => {
        ev.preventDefault();
        form.transform((d) => ({ ...d, doc_type_id: d.doc_type_id || null }));
        if (webhook) form.put(saveUrl, { preserveScroll: true });
        else form.post(saveUrl);
    };
    const post = (url: string) => router.post(url, {}, { preserveScroll: true, onStart: () => setBusy(true), onFinish: () => setBusy(false) });
    const toggleEvent = (value: string, on: boolean) => form.setData('events', on ? [...form.data.events, value] : form.data.events.filter((x) => x !== value));
    const statusTone = (s: string) => (s === 'succeeded' ? 'green' : s === 'failed' ? 'red' : 'gray') as 'green' | 'red' | 'gray';

    return (
        <Shell title={title}>
            <Head title={title} />
            <form onSubmit={save} className="space-y-4">
                <Card>
                    <div className="grid gap-4 sm:grid-cols-2">
                        <Field label={t('Name')} required error={e.name}>
                            {(id) => <input id={id} className={control} maxLength={100} placeholder={t('e.g. Online shop')} value={form.data.name} onChange={(ev) => form.setData('name', ev.target.value)} />}
                        </Field>
                        <Field label={t('Address (URL)')} required error={e.url}>
                            {(id) => (
                                <input
                                    id={id}
                                    type="url"
                                    dir="ltr"
                                    className={control}
                                    maxLength={500}
                                    placeholder="https://shop.example.com/zanix-hook"
                                    value={form.data.url}
                                    onChange={(ev) => form.setData('url', ev.target.value)}
                                />
                            )}
                        </Field>
                        <Field label={t('Document type')} error={e.doc_type_id}>
                            {(id) => <Select id={id} value={form.data.doc_type_id} options={docTypes} empty={t('All document types')} onChange={(v) => form.setData('doc_type_id', v)} />}
                        </Field>
                        <div className="pt-6">
                            <Check label={t('Active')} checked={form.data.is_active} onChange={(v) => form.setData('is_active', v)} />
                        </div>
                    </div>
                    <fieldset className="mt-4">
                        <legend className="mb-2 text-sm font-medium text-zanix-ink">
                            {t('Send when a document is')}
                            <span className="ms-0.5 text-zanix-red">*</span>
                        </legend>
                        <div className="flex flex-wrap gap-x-5 gap-y-2">
                            {events.map((ev) => (
                                <Check key={ev.value} label={ev.label} checked={form.data.events.includes(ev.value)} onChange={(on) => toggleEvent(ev.value, on)} />
                            ))}
                        </div>
                        {e.events && <p className="mt-1 text-xs text-zanix-red">{e.events}</p>}
                    </fieldset>
                </Card>
                {secret && (
                    <Card
                        title={t('Signing secret')}
                        description={t(
                            'Each delivery has a header X-Zanix-Signature: sha256=<HMAC-SHA256 of the body with this secret>. Check it on your side to be sure the call came from Zanix.',
                        )}
                    >
                        <div className="flex items-center gap-2">
                            <code dir="ltr" className="flex-1 overflow-x-auto rounded-lg bg-zanix-paper px-3 py-2 font-mono text-xs">
                                {secret}
                            </code>
                            <Button
                                onClick={() => {
                                    void navigator.clipboard?.writeText(secret);
                                    setCopied(true);
                                    setTimeout(() => setCopied(false), 2000);
                                }}
                            >
                                <span className="inline-flex items-center gap-1.5">
                                    <ClipboardDocumentIcon className="size-4" aria-hidden="true" />
                                    {copied ? t('Copied') : t('Copy')}
                                </span>
                            </Button>
                        </div>
                    </Card>
                )}
                <FormBar
                    busy={form.processing}
                    listUrl={listUrl}
                    onDelete={webhook ? () => setDeleting(true) : undefined}
                    extra={
                        testUrl && (
                            <Button disabled={busy || form.isDirty} onClick={() => post(testUrl)}>
                                <span className="inline-flex items-center gap-1.5">
                                    <PaperAirplaneIcon className="size-4" aria-hidden="true" />
                                    {t('Send a test')}
                                </span>
                            </Button>
                        )
                    }
                />
            </form>
            {webhook && (
                <section className="mt-6">
                    <h2 className="mb-2 text-base font-semibold">{t('Deliveries')}</h2>
                    <Table head={[t('When'), t('Event'), t('Document'), t('Status'), t('HTTP'), t('Attempts'), t('Error'), '']} empty={deliveries.length === 0 && t('Nothing sent yet.')}>
                        {deliveries.map((d) => (
                            <Row key={d.id}>
                                <Cell className="whitespace-nowrap tabular-nums">{d.when}</Cell>
                                <Cell>
                                    <Badge>{d.event}</Badge>
                                </Cell>
                                <Cell>{d.document ?? '—'}</Cell>
                                <Cell>
                                    <Badge tone={statusTone(d.status)}>{({ succeeded: t('Delivered'), failed: t('Failed'), pending: t('Waiting') } as Record<string, string>)[d.status] ?? d.status}</Badge>
                                </Cell>
                                <Cell className="tabular-nums">{d.code ?? '—'}</Cell>
                                <Cell className="tabular-nums">{d.attempts}</Cell>
                                <Cell className="max-w-xs truncate text-zanix-graphite" >
                                    <span title={d.error ?? undefined}>{d.error ?? '—'}</span>
                                </Cell>
                                <Cell className="text-end">
                                    {d.retryUrl && (
                                        <button type="button" disabled={busy} className="inline-flex items-center gap-1 text-xs text-zanix-red hover:underline" onClick={() => post(d.retryUrl!)}>
                                            <ArrowPathIcon className="size-3.5" aria-hidden="true" />
                                            {t('Retry')}
                                        </button>
                                    )}
                                </Cell>
                            </Row>
                        ))}
                    </Table>
                </section>
            )}
            {deleting && webhook && <DeleteDialog title={t('Delete :name?', { name: webhook.name })} url={saveUrl} onClose={() => setDeleting(false)} />}
        </Shell>
    );
}
