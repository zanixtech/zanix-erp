import { Head, Link, router, usePage } from '@inertiajs/react';
import { ArrowDownIcon, ArrowUpIcon, ChevronDownIcon, XMarkIcon } from '@heroicons/react/24/outline';
import { useState } from 'react';
import { IconTile } from '../components/Icon';
import Shell from '../components/Shell';
import { ActionLink, Button, Dialog } from '../components/ui';
import { useT } from '../lib/i18n';
import type { SharedProps } from '../lib/types';

type DeskLink = { key: string; label: string; url: string; module: string; /** The module's key, for its colour. */ app: string; icon: string | null };
type ModuleLink = { key: string; label: string; url: string; group: string | null; front: boolean };
type Module = { module: string; label: string; icon: string | null; links: ModuleLink[] };
type Choice = { value: string; label: string; group: string };

type Props = SharedProps & {
    actions: DeskLink[];
    shortcuts: DeskLink[];
    modules: Module[];
    choices: { actions: Choice[]; shortcuts: Choice[] };
    maxActions: number;
};

/** All apps (the Desktop, spec §4.13): the user's quick actions and shortcuts, then every module with its screens. */
export default function Desktop() {
    const t = useT();
    const { actions, shortcuts, modules } = usePage<Props>().props;
    const [open, setOpen] = useState<string | null>(null);
    const [customizing, setCustomizing] = useState(false);
    // The first quick action is the main one: red, at the end of the row.
    const [main, ...others] = actions;

    return (
        <Shell title={t('All apps')} ownHeading>
            <Head title={t('All apps')} />
            <div className="flex flex-col gap-6">
                <div className="flex flex-wrap items-center justify-between gap-4">
                    <h1 className="text-[28px] leading-tight font-semibold tracking-tight">{t('All apps')}</h1>
                    <div className="flex flex-wrap gap-2">
                        {[...others].reverse().map((action) => (
                            <ActionLink key={action.key} href={action.url}>
                                {action.label}
                            </ActionLink>
                        ))}
                        {main && (
                            <ActionLink href={main.url} main>
                                {main.label}
                            </ActionLink>
                        )}
                    </div>
                </div>

                <section className="flex flex-col gap-2">
                    <div className="flex items-center justify-between gap-4">
                        <h2 className="text-lg font-semibold tracking-tight">{t('Your shortcuts')}</h2>
                        <button type="button" onClick={() => setCustomizing(true)} className="-me-3 min-h-11 rounded-[10px] px-3 text-[15px] font-medium text-zanix-graphite hover:text-zanix-red">
                            {t('Edit shortcuts')}
                        </button>
                    </div>
                    {shortcuts.length > 0 ? (
                        <div className="grid grid-cols-2 gap-4 sm:grid-cols-[repeat(auto-fill,minmax(150px,1fr))]">
                            {shortcuts.map((s) => (
                                <Link key={s.key} href={s.url} className="flex min-h-[108px] flex-col justify-between gap-3 rounded-[14px] border border-zanix-line bg-white p-4 text-[15px] font-medium hover:border-zanix-red">
                                    <IconTile name={SHORTCUT_ICONS[s.key] ?? s.icon} module={s.app} size="large" />
                                    <span>{s.label}</span>
                                </Link>
                            ))}
                        </div>
                    ) : (
                        <p className="text-sm text-zanix-graphite">{t('Tiles for the lists, reports and screens you open most.')}</p>
                    )}
                </section>

                <section className="flex flex-col gap-4">
                    <h2 className="text-lg font-semibold tracking-tight">{t('Every app')}</h2>
                    <div className="grid grid-flow-row-dense grid-cols-1 gap-4 sm:grid-cols-[repeat(auto-fit,minmax(300px,1fr))]">
                        {modules.map((m) => (
                            <ModuleCard key={m.module} module={m} open={open === m.module} onToggle={() => setOpen(open === m.module ? null : m.module)} />
                        ))}
                    </div>
                </section>
            </div>

            {customizing && <CustomizeDialog onClose={() => setCustomizing(false)} />}
        </Shell>
    );
}

/** Shortcuts people pin most have an icon of their own; the others wear their module's. */
const SHORTCUT_ICONS: Record<string, string> = { '/d/sales_invoice': 'document-text', '/d/customer': 'user', '/reports/accounts-receivable': 'clock' };

/** What a module's card shows before it is opened. */
const FEW = 4;

function ModuleCard({ module: m, open, onToggle }: { module: Module; open: boolean; onToggle: () => void }) {
    const t = useT();
    const long = m.links.length > FEW;
    const front = m.links.filter((link) => link.front);
    const few = [...front, ...m.links.filter((link) => !link.front)].slice(0, FEW);
    const groups = [...new Set(m.links.map((link) => link.group))];
    const list = (links: ModuleLink[]) =>
        links.map((link) => (
            <Link key={link.key} href={link.url} className="flex min-h-11 items-center hover:text-zanix-red">
                {link.label}
            </Link>
        ));

    return (
        <section className={`flex min-w-0 flex-col rounded-[14px] border border-zanix-line bg-white px-5 pt-5 pb-2.5 text-[15px] ${open ? 'col-span-full' : ''}`}>
            <div className="flex items-center gap-3 pb-2.5">
                <IconTile name={m.icon} module={m.module} size="large" />
                <h3 className="text-[17px] font-semibold tracking-tight">{m.label}</h3>
            </div>
            {open && groups.length > 1 ? (
                <div className="grid grid-cols-[repeat(auto-fit,minmax(200px,1fr))] gap-x-5 gap-y-3 pb-3">
                    {groups.map((group) => (
                        <div key={group ?? ''}>
                            <h4 className="pt-2 pb-1 text-[13px] font-medium text-zanix-graphite">{group}</h4>
                            {list(m.links.filter((link) => link.group === group))}
                        </div>
                    ))}
                </div>
            ) : (
                <div className="grid grid-cols-[repeat(auto-fill,minmax(200px,1fr))] gap-x-5">{list(open || !long ? m.links : few)}</div>
            )}
            {long && (
                <button
                    type="button"
                    onClick={onToggle}
                    aria-expanded={open}
                    aria-label={`${m.label}: ${open ? t('Show fewer') : t('All :count screens', { count: m.links.length })}`}
                    className="mt-auto flex min-h-11 w-full items-center justify-between border-t border-zanix-line text-start font-medium text-zanix-graphite hover:text-zanix-red"
                >
                    {open ? t('Show fewer') : t('All :count screens', { count: m.links.length })}
                    <ChevronDownIcon className={`size-4 ${open ? 'rotate-180' : ''}`} aria-hidden="true" />
                </button>
            )}
        </section>
    );
}

function CustomizeDialog({ onClose }: { onClose: () => void }) {
    const t = useT();
    const { actions, shortcuts, choices, maxActions } = usePage<Props>().props;
    const [picked, setPicked] = useState({ actions: actions.map((a) => a.key), shortcuts: shortcuts.map((s) => s.key) });
    const options = { preserveScroll: true, onSuccess: onClose };

    return (
        <Dialog
            title={t('Customize All apps')}
            detail={t('Choose your quick actions and shortcuts, and put them in order. Only you see this arrangement.')}
            yes={t('Save')}
            onNo={onClose}
            onYes={() => router.post('/next/desktop', picked, options)}
            extra={<Button onClick={() => router.delete('/next/desktop', options)}>{t('Back to the standard layout')}</Button>}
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
