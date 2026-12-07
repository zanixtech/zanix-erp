import { Head, router, usePage } from '@inertiajs/react';
import { ArrowDownTrayIcon } from '@heroicons/react/24/outline';
import { useEffect, useRef, useState } from 'react';
import PortalShell from '../../components/PortalShell';
import { Badge, Cell, Pager, Row, SearchBox, Table, Toolbar, control, type PagedList } from '../../components/settings';
import { useT } from '../../lib/i18n';
import type { SharedProps } from '../../lib/types';

type Invoice = { id: number; name: string; date: string | null; due: string | null; company: string | null; total: string; owed: string; status: string | null; tone: 'gray' | 'green' | 'red'; pdfUrl: string };
type Props = SharedProps & { customer: string | null; summary: string; search: string; owed: '' | 'yes' | 'no'; invoices: PagedList<Invoice> };

/** A customer's invoices (spec §6.3): what they bought, what they owe, and each invoice's PDF. */
export default function PortalInvoices() {
    const t = useT();
    const { customer, summary, search, owed, invoices } = usePage<Props>().props;
    const [q, setQ] = useState(search);
    const first = useRef(true);

    const load = (query: { search?: string; owed?: string }) => {
        const params = Object.fromEntries(Object.entries({ search: q.trim(), owed, ...query }).filter(([, v]) => v));
        router.get(window.location.pathname, params, { preserveState: true, replace: true });
    };

    useEffect(() => {
        if (first.current) {
            first.current = false;
            return;
        }
        const timer = setTimeout(() => load({ search: q.trim() }), 350);
        return () => clearTimeout(timer);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [q]);

    const title = t('Invoices of :customer', { customer: customer ?? '' });

    return (
        <PortalShell title={title}>
            <Head title={title} />
            <p className="mb-4 rounded-xl border border-zanix-orbit/60 bg-white px-4 py-3 text-sm">{summary}</p>
            <Toolbar>
                <SearchBox value={q} onChange={setQ} label={t('Search by invoice number')} />
                <label className="flex items-center gap-2 text-sm text-zanix-graphite">
                    {t('Owed')}
                    <select className={control.replace('w-full', 'w-auto')} value={owed} onChange={(e) => load({ owed: e.target.value })}>
                        <option value="">{t('All')}</option>
                        <option value="yes">{t('Yes')}</option>
                        <option value="no">{t('No')}</option>
                    </select>
                </label>
            </Toolbar>
            <Table head={[t('Invoice'), t('Date'), t('Due'), t('From'), t('Total'), t('Owed'), t('Status'), '']} empty={invoices.rows.length === 0 && t('No invoices found.')}>
                {invoices.rows.map((i) => (
                    <Row key={i.id}>
                        <Cell className="whitespace-nowrap font-medium">{i.name}</Cell>
                        <Cell className="whitespace-nowrap">{i.date}</Cell>
                        <Cell className="whitespace-nowrap">{i.due ?? '—'}</Cell>
                        <Cell>{i.company}</Cell>
                        <Cell className="whitespace-nowrap text-end tabular-nums">{i.total}</Cell>
                        <Cell className="whitespace-nowrap text-end tabular-nums">{i.owed}</Cell>
                        <Cell>{i.status && <Badge tone={i.tone}>{i.status}</Badge>}</Cell>
                        <Cell className="whitespace-nowrap text-end">
                            <a href={i.pdfUrl} target="_blank" rel="noopener" className="inline-flex items-center gap-1 text-xs text-zanix-red hover:underline">
                                <ArrowDownTrayIcon className="size-3.5" aria-hidden="true" />
                                {t('PDF')}
                            </a>
                        </Cell>
                    </Row>
                ))}
            </Table>
            <Pager list={invoices} />
        </PortalShell>
    );
}
