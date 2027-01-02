import { Head, Link, router, usePage } from '@inertiajs/react';
import { ChevronDownIcon, ChevronUpIcon } from '@heroicons/react/24/outline';
import { useEffect, useRef, useState, type ReactNode } from 'react';
import FormField from '../../components/FormField';
import { Pager, SearchBox, stringOf } from '../../components/ListParts';
import Shell from '../../components/Shell';
import { ActionLink, Button, Dialog } from '../../components/ui';
import { useT } from '../../lib/i18n';
import type { Field, FieldValue, SharedProps } from '../../lib/types';

type Tab = 'all' | 'collect' | 'late' | 'drafts' | 'review' | 'paid' | 'cancelled';
type Status = 'draft' | 'review' | 'late' | 'part' | 'unpaid' | 'paid' | 'cancelled';
type Row = {
    id: number;
    url: string;
    name: string;
    date: string;
    customer: string | null;
    due: string | null;
    lateDays: number;
    total: string;
    left: string | null;
    status: Status;
    action: { name: 'continue' | 'review' | 'receive' | 'print'; url: string } | null;
    cells: (string | boolean | null)[];
};
type Props = SharedProps & {
    docType: { name: string; label: string };
    tab: Tab;
    list: {
        tabs: Record<Tab, number>;
        left: { code: string; amount: string }[];
        own: string[];
        columns: { key: string; label: string; number: boolean }[];
        rows: Row[];
        total: number;
        page: number;
        perPage: number;
        lastPage: number;
    };
    filters: Field[];
    search: string | null;
    sort: { key: string | null; dir: 'asc' | 'desc' };
    pageSizes: number[];
    choices: { key: string; label: string; on: boolean }[];
    createUrl: string | null;
    customizeUrl: string | null;
};

const PILL: Record<Status, string> = {
    draft: 'bg-[#e8eefa] text-[#1d4c91]',
    paid: 'bg-[#e3f1e8] text-[#1f5c38]',
    late: 'bg-[#fff0d9] text-zanix-late',
    review: 'bg-[#fff0d9] text-zanix-late',
    part: 'bg-[#f0edec] text-[#5b5354]',
    unpaid: 'bg-[#f0edec] text-[#5b5354]',
    cancelled: 'bg-[#f0edec] text-[#5b5354]',
};
const PLAIN = 'inline-flex min-h-11 items-center justify-center rounded-[10px] border border-[#cfc8c7] bg-white px-4 text-[15px] font-medium hover:border-zanix-red';
const HEAD = 'border-y border-t-zanix-line border-b-[#dcd5d4] bg-[#faf9f8] px-2.5 py-2.5 text-[13px] font-medium text-zanix-graphite whitespace-nowrap';
const CELL = 'border-b border-[#eeeae9] px-2.5 py-[9px] align-middle';
const BASE = '/next/d/sales_invoice';

/** The sales invoice list in its own design (App\Selling\SalesInvoiceList): what to collect, what is late, and the next step on each row. */
export default function SalesInvoices() {
    const t = useT();
    const { tab, list, filters, search, sort, pageSizes, choices, createUrl, customizeUrl } = usePage<Props>().props;
    const [busy, setBusy] = useState(false);
    const [choosing, setChoosing] = useState(false);
    const used = filters.filter((f) => stringOf(f.value) !== null).length;
    const [showFilters, setShowFilters] = useState(used > 0);

    const now: Record<string, string | number | null> = {
        tab: tab === 'all' ? null : tab,
        q: search,
        sort: sort.key,
        dir: sort.key ? sort.dir : null,
        per_page: list.perPage === pageSizes[0] ? null : list.perPage,
        ...Object.fromEntries(filters.map((f) => [f.name, stringOf(f.value)])),
    };
    const given = (values: Record<string, string | number | null>) => Object.fromEntries(Object.entries(values).filter(([, v]) => v !== null && v !== '')) as Record<string, string>;
    /** The list with some values changed; any change but the page goes back to page 1. */
    const go = (changes: Record<string, string | number | null>) =>
        router.get(BASE, given({ ...now, ...changes }), {
            preserveState: true,
            preserveScroll: !('page' in changes),
            replace: true,
            only: ['tab', 'list', 'filters', 'search', 'sort'],
            onStart: () => setBusy(true),
            onFinish: () => setBusy(false),
        });
    const noFilters = Object.fromEntries(filters.map((f) => [f.name, null]));

    const tabs: [Tab, string][] = [
        ['all', t('All')],
        ['collect', t('To collect')],
        ['late', t('Late')],
        ['drafts', t('Drafts')],
        ['review', t('Needs review')],
        ['paid', t('Paid')],
        ['cancelled', t('Cancelled')],
    ];
    const status: Record<Status, string> = {
        draft: t('Draft'),
        review: t('Needs review'),
        late: t('Late'),
        part: t('Part paid'),
        unpaid: t('Not paid'),
        paid: t('Paid'),
        cancelled: t('Cancelled'),
    };
    const step = { continue: t('Continue'), review: t('Review'), receive: t('Receive'), print: t('Print') };
    const has = (key: string) => list.own.includes(key);
    const head = (key: string, label: string, className: string) => (
        <th scope="col" aria-sort={sort.key === key ? (sort.dir === 'asc' ? 'ascending' : 'descending') : undefined} className={`${HEAD} ${className}`}>
            <button type="button" onClick={() => go({ sort: key, dir: sort.key === key && sort.dir === 'asc' ? 'desc' : 'asc' })} className="inline-flex items-center gap-1 hover:text-zanix-ink">
                {label}
                {sort.key === key && (sort.dir === 'asc' ? <ChevronUpIcon className="size-3.5" aria-hidden="true" /> : <ChevronDownIcon className="size-3.5" aria-hidden="true" />)}
            </button>
        </th>
    );

    return (
        <Shell title={t('Sales invoices')} ownHeading wide>
            <Head title={t('Sales invoices')} />
            <div className="flex flex-col gap-6 text-[15px] tabular-nums">
                <div className="flex flex-wrap items-center justify-between gap-x-5 gap-y-3">
                    <h1 className="text-[28px] leading-tight font-semibold tracking-tight">{t('Sales invoices')}</h1>
                    <div className="flex gap-2.5">
                        <MoreMenu>
                            <a role="menuitem" href={`${BASE}/export?${new URLSearchParams(given(now))}`} className={ENTRY}>
                                {t('Export to Excel')}
                            </a>
                            <button role="menuitem" type="button" onClick={() => setChoosing(true)} className={ENTRY}>
                                {t('Choose columns')}
                            </button>
                            <Link role="menuitem" href={`${BASE}/my-form`} className={ENTRY}>
                                {t('Change my form')}
                            </Link>
                            {customizeUrl && (
                                <>
                                    <div role="presentation" className="mx-3 my-1.5 border-t border-zanix-line" />
                                    <div role="presentation" className="px-3 py-0.5 text-[13px] text-zanix-graphite">
                                        {t('Admins only')}
                                    </div>
                                    <Link role="menuitem" href={customizeUrl} className={ENTRY}>
                                        {t('Customize for everyone')}
                                    </Link>
                                </>
                            )}
                        </MoreMenu>
                        {createUrl && (
                            <ActionLink href={createUrl} main>
                                {t('New invoice')}
                            </ActionLink>
                        )}
                    </div>
                </div>

                <section className="min-w-0 rounded-[14px] border border-zanix-line bg-white" aria-busy={busy}>
                    <div className="flex flex-wrap gap-1 border-b border-zanix-line px-3 py-2.5">
                        {tabs.map(([key, label]) => {
                            const [on, count] = [key === tab, list.tabs[key]];
                            return (
                                <button key={key} type="button" aria-pressed={on} onClick={() => go({ tab: key === 'all' ? null : key })} className={`min-h-11 rounded-lg px-3 font-medium ${on ? 'bg-[#fdecef] text-zanix-deep-red' : 'hover:bg-[#f3f0ef]'}`}>
                                    {label}{' '}
                                    <span className={`font-normal ${count > 0 && (key === 'late' || key === 'review') ? 'text-zanix-late' : on ? '' : 'text-zanix-graphite'}`}>{count.toLocaleString('en-US')}</span>
                                </button>
                            );
                        })}
                    </div>
                    <div className="flex flex-wrap gap-2.5 px-4 py-3.5">
                        <SearchBox large value={search ?? ''} label={t('Invoice number or customer')} onSearch={(q) => go({ q })} />
                        <button type="button" onClick={() => setShowFilters(!showFilters)} aria-expanded={showFilters} className={PLAIN}>
                            {used > 0 ? t('Filters, :count on', { count: used }) : t('Filters')}
                        </button>
                    </div>
                    {showFilters && (
                        <div className="grid items-end gap-3 px-4 pb-4 sm:grid-cols-2 lg:grid-cols-4">
                            {filters.map((field) => (
                                <FormField key={field.name} field={field} onChange={(value: FieldValue) => go({ [field.name]: stringOf(value) })} searchUrl={`${BASE}/options/${field.name}`} />
                            ))}
                            <div>
                                <button type="button" className={PLAIN} onClick={() => go(noFilters)}>
                                    {t('Clear')}
                                </button>
                            </div>
                        </div>
                    )}

                    {list.rows.length > 0 && (
                        <div className={`relative overflow-x-auto transition-opacity ${busy ? 'opacity-50' : ''}`}>
                            <table className="w-full min-w-[800px] border-separate border-spacing-0">
                                <thead>
                                    <tr>
                                        {head('name', t('Invoice'), 'ps-4 text-start')}
                                        <th scope="col" className={`${HEAD} text-start`}>
                                            {t('Customer')}
                                        </th>
                                        {has('due_date') && head('due_date', t('Due'), 'text-start')}
                                        {has('grand_total') && (
                                            <th scope="col" className={`${HEAD} text-end`}>
                                                {t('Total')}
                                            </th>
                                        )}
                                        {has('outstanding_amount') && (
                                            <th scope="col" className={`${HEAD} text-end`}>
                                                {t('Left to pay')}
                                            </th>
                                        )}
                                        {list.columns.map((c) => (
                                            <th key={c.key} scope="col" className={`${HEAD} ${c.number ? 'text-end' : 'text-start'}`}>
                                                {c.label}
                                            </th>
                                        ))}
                                        {has('status') && (
                                            <th scope="col" className={`${HEAD} ps-[18px] text-start`}>
                                                {t('Status')}
                                            </th>
                                        )}
                                        <th scope="col" className={HEAD} aria-label={t('Actions')} />
                                    </tr>
                                </thead>
                                <tbody>
                                    {list.rows.map((row) => (
                                        <tr key={row.id} className="cursor-pointer hover:bg-[#faf9f8]" onClick={() => router.visit(row.url)}>
                                            <th scope="row" className={`${CELL} ps-4 text-start font-normal`}>
                                                <Link href={row.url} onClick={(e) => e.stopPropagation()} className="flex min-h-11 flex-col justify-center whitespace-nowrap hover:text-zanix-red">
                                                    <span className="font-semibold">{row.name}</span>
                                                    <span className="text-[13px] text-zanix-graphite">{row.date}</span>
                                                </Link>
                                            </th>
                                            <td className={CELL}>{row.customer}</td>
                                            {has('due_date') && (
                                                <td className={`${CELL} whitespace-nowrap ${row.lateDays > 0 ? 'text-zanix-late' : ''}`} title={row.lateDays > 0 ? (row.due ?? undefined) : undefined}>
                                                    {row.lateDays > 0 ? t(row.lateDays === 1 ? '1 day late' : ':count days late', { count: row.lateDays }) : row.due}
                                                </td>
                                            )}
                                            {has('grand_total') && <td className={`${CELL} whitespace-nowrap text-end`}>{row.total}</td>}
                                            {has('outstanding_amount') && <td className={`${CELL} whitespace-nowrap text-end font-semibold`}>{row.left}</td>}
                                            {list.columns.map((c, i) => (
                                                <td key={c.key} className={`${CELL} ${c.number ? 'whitespace-nowrap text-end' : ''}`}>
                                                    {typeof row.cells[i] === 'boolean' ? (row.cells[i] ? t('Yes') : t('No')) : row.cells[i]}
                                                </td>
                                            ))}
                                            {has('status') && (
                                                <td className={`${CELL} ps-[18px]`}>
                                                    <span className={`inline-block rounded-full px-2.5 py-[3px] text-[13px] font-medium whitespace-nowrap ${PILL[row.status]}`}>{status[row.status]}</span>
                                                </td>
                                            )}
                                            <td className={`${CELL} pe-4 text-end`} onClick={(e) => e.stopPropagation()}>
                                                {row.action &&
                                                    (row.action.name === 'print' ? (
                                                        <a href={row.action.url} target="_blank" rel="noreferrer" aria-label={`${step.print} ${row.name}`} className={`${PLAIN} min-w-[84px] !px-3`}>
                                                            {step.print}
                                                        </a>
                                                    ) : (
                                                        <Link href={row.action.url} aria-label={`${step[row.action.name]} ${row.name}`} className={`${PLAIN} min-w-[84px] !px-3`}>
                                                            {step[row.action.name]}
                                                        </Link>
                                                    ))}
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    )}
                    {list.rows.length === 0 && (
                        <div className="flex flex-wrap items-center gap-3 border-t border-zanix-line px-4 py-7">
                            <span className="flex-[1_1_240px] text-zanix-graphite">{search || used || tab !== 'all' ? t('No invoice matches this.') : t('No invoices yet.')}</span>
                            {(search || used > 0 || tab !== 'all') && (
                                <button type="button" className={PLAIN} onClick={() => go({ ...noFilters, q: null, tab: null })}>
                                    {t('Show all invoices')}
                                </button>
                            )}
                        </div>
                    )}
                    <div className="flex flex-wrap justify-between gap-x-6 gap-y-1.5 p-4">
                        <span className="text-zanix-graphite">{list.total === 1 ? t('1 invoice') : t(':count invoices', { count: list.total.toLocaleString('en-US') })}</span>
                        <span>
                            {t('Left to pay')}{' '}
                            <strong className="font-semibold">
                                {list.left.length === 0
                                    ? '0'
                                    : list.left.map((l, i) => (
                                          <span key={l.code}>
                                              {i > 0 && ' · '}
                                              <bdi className="whitespace-nowrap">
                                                  {l.code} {l.amount}
                                              </bdi>
                                          </span>
                                      ))}
                            </strong>
                        </span>
                    </div>
                    {list.total > pageSizes[0] && <Pager list={list} pageSizes={pageSizes} onPage={(page) => go({ page })} onSize={(per_page) => go({ per_page })} />}
                </section>
            </div>
            {choosing && <ChooseColumns choices={choices} onClose={() => setChoosing(false)} />}
        </Shell>
    );
}

const ENTRY = 'flex min-h-11 w-full items-center rounded-lg px-3 text-start text-[15px] hover:bg-[#f3f0ef]';

function MoreMenu({ children }: { children: ReactNode }) {
    const t = useT();
    const [open, setOpen] = useState(false);
    const box = useRef<HTMLDivElement>(null);
    useEffect(() => {
        if (!open) return;
        const away = (e: PointerEvent) => !box.current?.contains(e.target as Node) && setOpen(false);
        document.addEventListener('pointerdown', away);
        return () => document.removeEventListener('pointerdown', away);
    }, [open]);

    return (
        <div ref={box} className="relative" onKeyDown={(e) => e.key === 'Escape' && setOpen(false)}>
            <button type="button" onClick={() => setOpen(!open)} aria-expanded={open} aria-haspopup="menu" className={`${PLAIN} gap-2`}>
                {t('More')}
                <ChevronDownIcon className="size-4 text-zanix-graphite" aria-hidden="true" />
            </button>
            {open && (
                <div role="menu" onClick={() => setOpen(false)} className="absolute top-[50px] z-20 w-[250px] rounded-xl border border-zanix-line bg-white p-1.5 shadow-[0_8px_24px_rgba(31,26,27,.12)] max-sm:start-0 sm:end-0">
                    {children}
                </div>
            )}
        </div>
    );
}

function ChooseColumns({ choices, onClose }: { choices: Props['choices']; onClose: () => void }) {
    const t = useT();
    const [on, setOn] = useState(choices.filter((c) => c.on).map((c) => c.key));
    const [busy, setBusy] = useState(false);
    const save = (columns: string[] | null) =>
        router.post(`${BASE}/columns`, { columns }, { preserveScroll: true, preserveState: true, onStart: () => setBusy(true), onFinish: () => setBusy(false), onSuccess: onClose });

    return (
        <Dialog title={t('Choose columns')} detail={t('Choose what the list shows. This changes it for you only.')} yes={t('Save')} busy={busy} onNo={onClose} onYes={() => save(on)}
            extra={<Button onClick={() => save(null)}>{t('Back to the standard columns')}</Button>}>
            <div className="max-h-[50vh] overflow-y-auto">
                {choices.map((c) => (
                    <label key={c.key} className="flex min-h-11 items-center gap-3 border-t border-[#eeeae9] text-[15px] first:border-0">
                        <input type="checkbox" className="size-5 accent-zanix-red" checked={on.includes(c.key)} onChange={(e) => setOn(e.target.checked ? [...on, c.key] : on.filter((k) => k !== c.key))} />
                        {c.label}
                    </label>
                ))}
            </div>
        </Dialog>
    );
}
