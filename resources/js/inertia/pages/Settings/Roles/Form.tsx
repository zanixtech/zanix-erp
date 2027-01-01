import { Head, useForm, usePage } from '@inertiajs/react';
import { ChevronDownIcon } from '@heroicons/react/24/outline';
import { useState, type FormEvent } from 'react';
import Shell from '../../../components/Shell';
import { Card, Check, Field, FormBar, control } from '../../../components/settings';
import { useT } from '../../../lib/i18n';
import type { Option, SharedProps } from '../../../lib/types';

type Matrix = Record<string, string[]>;
type DocTypeRow = { id: number; label: string; permissions: Option[] };
type Module = { label: string; docTypes: DocTypeRow[] };
type Props = SharedProps & {
    role: { id: number; name: string; description: string; max_discount: string; can_approve: boolean; can_see_private: boolean; permissions: Matrix } | null;
    modules: Module[];
    saveUrl: string;
    listUrl: string;
};

/** A role: its name, selling controls and, per document type, what it may do (spec §4.11). */
export default function RoleForm() {
    const t = useT();
    const { role, modules, saveUrl, listUrl } = usePage<Props>().props;
    const form = useForm({
        name: role?.name ?? '',
        description: role?.description ?? '',
        max_discount: role?.max_discount ?? '',
        can_approve: role?.can_approve ?? false,
        can_see_private: role?.can_see_private ?? false,
        permissions: (role?.permissions ?? {}) as Matrix,
    });
    const [open, setOpen] = useState<Set<string>>(() => new Set(modules.filter((m) => m.docTypes.some((d) => (role?.permissions[d.id] ?? []).length)).map((m) => m.label)));
    const e = form.errors as Record<string, string | undefined>;
    const title = role ? role.name : t('New role');

    const save = (ev: FormEvent) => {
        ev.preventDefault();
        if (role) form.put(saveUrl, { preserveScroll: true });
        else form.post(saveUrl);
    };
    const has = (doc: number, p: string) => (form.data.permissions[doc] ?? []).includes(p);
    const set = (doc: number, values: string[]) => form.setData('permissions', { ...form.data.permissions, [doc]: values });
    const toggle = (doc: number, p: string, on: boolean) => set(doc, on ? [...(form.data.permissions[doc] ?? []), p] : (form.data.permissions[doc] ?? []).filter((x) => x !== p));
    const count = (m: Module) => m.docTypes.filter((d) => (form.data.permissions[d.id] ?? []).length).length;

    return (
        <Shell title={title}>
            <Head title={title} />
            <form onSubmit={save} className="space-y-4">
                <Card>
                    <div className="grid gap-4 sm:grid-cols-2">
                        <Field label={t('Role name')} required error={e.name}>
                            {(id) => (
                                <input
                                    id={id}
                                    className={control}
                                    value={form.data.name}
                                    maxLength={100}
                                    placeholder={t('For example: Cashier, Accountant, Storekeeper')}
                                    onChange={(ev) => form.setData('name', ev.target.value)}
                                />
                            )}
                        </Field>
                        <Field label={t('Description')} error={e.description}>
                            {(id) => <textarea id={id} rows={2} className={control} value={form.data.description} onChange={(ev) => form.setData('description', ev.target.value)} />}
                        </Field>
                    </div>
                </Card>
                <Card title={t('Selling controls')}>
                    <div className="grid gap-4 sm:grid-cols-2">
                        <Field label={t('Maximum discount (%)')} error={e.max_discount} help={t("Bigger discounts need a manager's approval PIN. Empty: no limit.")}>
                            {(id) => <input id={id} type="number" min={0} max={100} step="any" className={control} value={form.data.max_discount} onChange={(ev) => form.setData('max_discount', ev.target.value)} />}
                        </Field>
                        <div className="space-y-4 pt-6">
                            <Check
                                label={t('Approves discounts, credit limits and refunds')}
                                help={t('Users with this role approve with their approval PIN (set under "Approval PIN").')}
                                checked={form.data.can_approve}
                                onChange={(v) => form.setData('can_approve', v)}
                            />
                            <Check
                                label={t("Sees customers' private details")}
                                help={t("Passwords, API keys and files on a customer's Notes tab: see, add, change and delete them. Every view goes to the security log.")}
                                checked={form.data.can_see_private}
                                onChange={(v) => form.setData('can_see_private', v)}
                            />
                        </div>
                    </div>
                </Card>
                {modules.map((m) => {
                    const isOpen = open.has(m.label);
                    return (
                        <section key={m.label} className="rounded-2xl border border-zanix-orbit/60 bg-white">
                            <button
                                type="button"
                                aria-expanded={isOpen}
                                onClick={() =>
                                    setOpen((s) => {
                                        const next = new Set(s);
                                        if (next.has(m.label)) next.delete(m.label);
                                        else next.add(m.label);
                                        return next;
                                    })
                                }
                                className="flex w-full items-center gap-2 px-5 py-4 text-start"
                            >
                                <span className="flex-1">
                                    <span className="block text-base font-semibold text-zanix-ink">{m.label}</span>
                                    <span className="block text-sm text-zanix-graphite">{t('Ticking anything also lets the role see those records.')}</span>
                                </span>
                                {count(m) > 0 && <span className="rounded-full bg-zanix-paper px-2 py-0.5 text-xs text-zanix-graphite">{t(':count of :total', { count: count(m), total: m.docTypes.length })}</span>}
                                <ChevronDownIcon className={`size-4 text-zanix-graphite transition-transform ${isOpen ? 'rotate-180' : ''}`} aria-hidden="true" />
                            </button>
                            {isOpen && (
                                <div className="divide-y divide-zanix-orbit/40 border-t border-zanix-orbit/40">
                                    {m.docTypes.map((d) => {
                                        const all = d.permissions.every((p) => has(d.id, p.value));
                                        return (
                                            <fieldset key={d.id} className="grid gap-2 px-5 py-3 lg:grid-cols-[14rem_1fr]">
                                                <legend className="sr-only">{d.label}</legend>
                                                <div className="flex items-center gap-3 text-sm font-medium">
                                                    {d.label}
                                                    <button type="button" className="text-xs font-normal text-zanix-red hover:underline" onClick={() => set(d.id, all ? [] : d.permissions.map((p) => p.value))}>
                                                        {all ? t('None') : t('All')}
                                                    </button>
                                                </div>
                                                <div className="flex flex-wrap gap-x-5 gap-y-2">
                                                    {d.permissions.map((p) => (
                                                        <label key={p.value} className="inline-flex items-center gap-1.5 text-sm">
                                                            <input type="checkbox" className="size-4 accent-zanix-red" checked={has(d.id, p.value)} onChange={(ev) => toggle(d.id, p.value, ev.target.checked)} />
                                                            {p.label}
                                                        </label>
                                                    ))}
                                                </div>
                                            </fieldset>
                                        );
                                    })}
                                </div>
                            )}
                        </section>
                    );
                })}
                <FormBar busy={form.processing} listUrl={listUrl} />
            </form>
        </Shell>
    );
}
