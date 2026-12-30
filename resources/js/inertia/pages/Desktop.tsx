import { Head, Link, router, usePage } from '@inertiajs/react';
import { AdjustmentsHorizontalIcon, ArrowDownIcon, ArrowUpIcon, PlusIcon, XMarkIcon } from '@heroicons/react/24/outline';
import { useState } from 'react';
import Icon from '../components/Icon';
import Shell from '../components/Shell';
import { Button, Dialog } from '../components/ui';
import { useT } from '../lib/i18n';
import type { SharedProps } from '../lib/types';

type DeskLink = { key: string; label: string; url: string; module: string; icon: string | null };
type Module = { module: string; label: string; icon: string | null; links: { key: string; label: string; url: string }[] };
type Choice = { value: string; label: string; group: string };

type Props = SharedProps & {
    actions: DeskLink[];
    shortcuts: DeskLink[];
    modules: Module[];
    choices: { actions: Choice[]; shortcuts: Choice[] };
    maxActions: number;
};

/** The Desktop (spec §4.13): the user's quick actions and shortcuts, then every module as a tile. */
export default function Desktop() {
    const t = useT();
    const { actions, shortcuts, modules } = usePage<Props>().props;
    const [open, setOpen] = useState<string | null>(null);
    const [customizing, setCustomizing] = useState(false);
    const opened = modules.find((m) => m.module === open);

    return (
        <Shell title={t('Desktop')}>
            <Head title={t('Desktop')} />
            <div className="mb-4 flex flex-wrap items-center gap-2">
                {actions.map((action) => (
                    <Link
                        key={action.key}
                        href={action.url}
                        className="inline-flex items-center gap-1.5 rounded-lg bg-zanix-red px-3 py-2 text-sm font-medium text-white hover:bg-zanix-deep-red"
                    >
                        <PlusIcon className="size-4" aria-hidden="true" />
                        {action.label}
                    </Link>
                ))}
                <span className="flex-1" />
                <button
                    type="button"
                    onClick={() => setCustomizing(true)}
                    className="inline-flex items-center gap-1.5 rounded-lg border border-zanix-orbit bg-white px-3 py-2 text-sm hover:border-zanix-red"
                >
                    <AdjustmentsHorizontalIcon className="size-4" aria-hidden="true" />
                    {t('Customize')}
                </button>
            </div>

            {shortcuts.length > 0 && (
                <section className="mb-6">
                    <h2 className="mb-3 text-sm font-semibold text-zanix-graphite">{t('Shortcuts')}</h2>
                    <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4">
                        {shortcuts.map((s) => (
                            <Link key={s.key} href={s.url} className="flex items-center gap-3 rounded-xl border border-zanix-orbit/60 bg-white p-4 hover:border-zanix-red">
                                <Icon name={s.icon} className="size-7 text-zanix-red" />
                                <span className="min-w-0">
                                    <span className="block truncate font-medium">{s.label}</span>
                                    <span className="text-xs text-zanix-graphite">{s.module}</span>
                                </span>
                            </Link>
                        ))}
                    </div>
                </section>
            )}

            <section>
                <h2 className="mb-3 text-sm font-semibold text-zanix-graphite">{t('Modules')}</h2>
                <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4">
                    {modules.map((m) => (
                        <button
                            key={m.module}
                            type="button"
                            aria-expanded={open === m.module}
                            onClick={() => setOpen(open === m.module ? null : m.module)}
                            className={`flex items-center gap-3 rounded-xl border bg-white p-4 text-start hover:border-zanix-red ${open === m.module ? 'border-zanix-red' : 'border-zanix-orbit/60'}`}
                        >
                            <Icon name={m.icon} className="size-7 text-zanix-red" />
                            <span>
                                <span className="block font-medium">{m.label}</span>
                                <span className="text-xs text-zanix-graphite">{t(':count screens', { count: m.links.length })}</span>
                            </span>
                        </button>
                    ))}
                </div>
                {opened && (
                    <div className="mt-3 rounded-2xl border border-zanix-orbit/60 bg-white p-4">
                        <div className="mb-2 flex items-center gap-2 font-medium">
                            <Icon name={opened.icon} className="size-5 text-zanix-red" />
                            {opened.label}
                        </div>
                        <ul className="grid gap-1 text-sm sm:grid-cols-2 lg:grid-cols-3">
                            {opened.links.map((link) => (
                                <li key={link.key}>
                                    <Link href={link.url} className="block rounded px-2 py-1 hover:bg-zanix-paper hover:text-zanix-red">
                                        {link.label}
                                    </Link>
                                </li>
                            ))}
                        </ul>
                    </div>
                )}
            </section>

            {customizing && <CustomizeDialog onClose={() => setCustomizing(false)} />}
        </Shell>
    );
}

function CustomizeDialog({ onClose }: { onClose: () => void }) {
    const t = useT();
    const { actions, shortcuts, choices, maxActions } = usePage<Props>().props;
    const [picked, setPicked] = useState({ actions: actions.map((a) => a.key), shortcuts: shortcuts.map((s) => s.key) });
    const options = { preserveScroll: true, onSuccess: onClose };

    return (
        <Dialog
            title={t('Customize your Desktop')}
            detail={t('Choose your quick actions and shortcuts, and put them in order. Only your own Desktop changes.')}
            yes={t('Save')}
            onNo={onClose}
            onYes={() => router.post('/next/desktop', picked, options)}
            extra={<Button onClick={() => router.delete('/next/desktop', options)}>{t('Back to the standard Desktop')}</Button>}
        >
            <div className="max-h-[60vh] space-y-5 overflow-y-auto pe-1">
                <PickList
                    title={t('Quick actions')}
                    help={t('Buttons at the top, for what you make most, e.g. a new sales invoice.')}
                    add={t('Add a quick action')}
                    keys={picked.actions}
                    choices={choices.actions}
                    max={maxActions}
                    onChange={(keys) => setPicked({ ...picked, actions: keys })}
                />
                <PickList
                    title={t('Shortcuts')}
                    help={t('Tiles for the lists, reports and screens you open most.')}
                    add={t('Add a shortcut')}
                    keys={picked.shortcuts}
                    choices={choices.shortcuts}
                    onChange={(keys) => setPicked({ ...picked, shortcuts: keys })}
                />
            </div>
        </Dialog>
    );
}

function PickList({
    title,
    help,
    add,
    keys,
    choices,
    max,
    onChange,
}: {
    title: string;
    help: string;
    add: string;
    keys: string[];
    choices: Choice[];
    max?: number;
    onChange: (keys: string[]) => void;
}) {
    const t = useT();
    const label = (key: string) => choices.find((c) => c.value === key)?.label ?? key;
    const left = choices.filter((c) => !keys.includes(c.value));
    const groups = [...new Set(left.map((c) => c.group))];
    const move = (i: number, by: number) => {
        const next = [...keys];
        [next[i], next[i + by]] = [next[i + by], next[i]];
        onChange(next);
    };

    return (
        <section>
            <h3 className="text-sm font-semibold">{title}</h3>
            <p className="mb-2 text-xs text-zanix-graphite">{help}</p>
            {keys.length > 0 && (
                <ul className="mb-2 divide-y divide-zanix-orbit/40 rounded-xl border border-zanix-orbit/60">
                    {keys.map((key, i) => (
                        <li key={key} className="flex items-center gap-1 px-3 py-1.5 text-sm">
                            <span className="flex-1">{label(key)}</span>
                            <button type="button" className="rounded p-1 text-zanix-graphite hover:text-zanix-red disabled:opacity-30" disabled={i === 0} onClick={() => move(i, -1)} aria-label={t('Move up')}>
                                <ArrowUpIcon className="size-4" />
                            </button>
                            <button
                                type="button"
                                className="rounded p-1 text-zanix-graphite hover:text-zanix-red disabled:opacity-30"
                                disabled={i === keys.length - 1}
                                onClick={() => move(i, 1)}
                                aria-label={t('Move down')}
                            >
                                <ArrowDownIcon className="size-4" />
                            </button>
                            <button type="button" className="rounded p-1 text-zanix-graphite hover:text-zanix-red" onClick={() => onChange(keys.filter((k) => k !== key))} aria-label={t('Remove')}>
                                <XMarkIcon className="size-4" />
                            </button>
                        </li>
                    ))}
                </ul>
            )}
            {(max === undefined || keys.length < max) && left.length > 0 && (
                <select
                    aria-label={add}
                    value=""
                    onChange={(e) => e.target.value && onChange([...keys, e.target.value])}
                    className="w-full rounded-lg border border-zanix-orbit bg-white px-3 py-2 text-sm"
                >
                    <option value="">{add}</option>
                    {groups.map((group) => (
                        <optgroup key={group} label={group}>
                            {left
                                .filter((c) => c.group === group)
                                .map((c) => (
                                    <option key={c.value} value={c.value}>
                                        {c.label}
                                    </option>
                                ))}
                        </optgroup>
                    ))}
                </select>
            )}
        </section>
    );
}
