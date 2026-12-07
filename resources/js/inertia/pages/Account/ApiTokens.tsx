import { Head, Link, useForm, usePage } from '@inertiajs/react';
import { ClipboardDocumentIcon, KeyIcon } from '@heroicons/react/24/outline';
import { useState, type FormEvent } from 'react';
import Shell from '../../components/Shell';
import { Button } from '../../components/ui';
import { Card, Cell, DeleteDialog, Field, Row, Select, Table, control } from '../../components/settings';
import { useT } from '../../lib/i18n';
import type { Option, SharedProps } from '../../lib/types';

type Token = { id: number; name: string; created: string | null; lastUsed: string | null; expires: string | null; revokeUrl: string };
type Props = SharedProps & { newToken: string | null; apiUrl: string; docsUrl: string; expiries: Option[]; tokens: Token[]; createUrl: string };

/** Personal API tokens (spec §4.13): another program uses Zanix as you, with your permissions. */
export default function ApiTokens() {
    const t = useT();
    const { newToken, apiUrl, docsUrl, expiries, tokens, createUrl } = usePage<Props>().props;
    const form = useForm({ name: '', expires: '90' });
    const [revoking, setRevoking] = useState<Token | null>(null);
    const [copied, setCopied] = useState(false);
    const e = form.errors as Record<string, string | undefined>;

    const create = (ev: FormEvent) => {
        ev.preventDefault();
        form.post(createUrl, { preserveScroll: true, onSuccess: () => form.reset('name') });
    };

    return (
        <Shell title={t('API tokens')}>
            <Head title={t('API tokens')} />
            <p className="mb-4 text-sm text-zanix-graphite">
                {t('A token lets another program use Zanix as you, with your permissions. Keep tokens secret; revoke any you no longer use.')}{' '}
                <span dir="ltr">{apiUrl}</span> ·{' '}
                <Link href={docsUrl} className="text-zanix-red hover:underline">
                    {t('API documentation')}
                </Link>
            </p>
            {newToken && (
                <div className="mb-4 rounded-2xl border border-green-300 bg-green-50 p-4" role="status">
                    <p className="text-sm font-semibold">{t('Your new token (shown only once; copy it now):')}</p>
                    <div className="mt-2 flex items-center gap-2">
                        <code dir="ltr" className="flex-1 overflow-x-auto rounded-lg bg-white px-3 py-2 font-mono text-xs">
                            {newToken}
                        </code>
                        <Button
                            onClick={() => {
                                void navigator.clipboard?.writeText(newToken);
                                setCopied(true);
                            }}
                        >
                            <span className="inline-flex items-center gap-1.5">
                                <ClipboardDocumentIcon className="size-4" aria-hidden="true" />
                                {copied ? t('Copied') : t('Copy')}
                            </span>
                        </Button>
                    </div>
                </div>
            )}
            <Card title={t('Create token')} className="mb-4">
                <form onSubmit={create} className="grid items-end gap-4 sm:grid-cols-[1fr_12rem_auto]">
                    <Field label={t('Name')} required error={e.name}>
                        {(id) => <input id={id} className={control} maxLength={100} placeholder={t('e.g. Online shop, Accounting export')} value={form.data.name} onChange={(ev) => form.setData('name', ev.target.value)} />}
                    </Field>
                    <Field label={t('Expires')} error={e.expires}>
                        {(id) => <Select id={id} value={form.data.expires} options={expiries} onChange={(v) => form.setData('expires', v)} />}
                    </Field>
                    <Button tone="primary" type="submit" disabled={form.processing}>
                        <span className="inline-flex items-center gap-1.5">
                            <KeyIcon className="size-4" aria-hidden="true" />
                            {t('Create token')}
                        </span>
                    </Button>
                </form>
            </Card>
            <Table head={[t('Name'), t('Created'), t('Last used'), t('Expires'), '']} empty={tokens.length === 0 && t('No tokens yet.')}>
                {tokens.map((tk) => (
                    <Row key={tk.id}>
                        <Cell className="font-medium">{tk.name}</Cell>
                        <Cell className="tabular-nums">{tk.created}</Cell>
                        <Cell>{tk.lastUsed ?? t('Never')}</Cell>
                        <Cell className="tabular-nums">{tk.expires ?? t('Never')}</Cell>
                        <Cell className="text-end">
                            <button type="button" className="text-xs text-zanix-red hover:underline" onClick={() => setRevoking(tk)}>
                                {t('Revoke')}
                            </button>
                        </Cell>
                    </Row>
                ))}
            </Table>
            {revoking && <DeleteDialog title={t('Revoke :name?', { name: revoking.name })} detail={t('Programs using this token stop working at once.')} url={revoking.revokeUrl} onClose={() => setRevoking(null)} />}
        </Shell>
    );
}
