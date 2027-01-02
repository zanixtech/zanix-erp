import { usePage } from '@inertiajs/react';
import DesignedList, { PILL, type DesignedListProps, type ListRow } from '../../components/DesignedList';
import { useT } from '../../lib/i18n';

type Row = ListRow & { due: string | null; lateDays: number; total: string; left: string | null };

/** The sales invoice list in its own design (App\Selling\SalesInvoiceList): what to collect, what is late, and the next step on each row. */
export default function SalesInvoices() {
    const t = useT();
    const { list } = usePage<DesignedListProps<Row> & { list: { left: { code: string; amount: string }[] } }>().props;

    return (
        <DesignedList<Row>
            base="/next/d/sales_invoice"
            words={{
                title: t('Sales invoices'),
                create: t('New invoice'),
                find: t('Invoice number or customer'),
                document: t('Invoice'),
                noMatch: t('No invoice matches this.'),
                none: t('No invoices yet.'),
                showAll: t('Show all invoices'),
                count: list.total === 1 ? t('1 invoice') : t(':count invoices', { count: list.total.toLocaleString('en-US') }),
            }}
            tabs={[
                ['all', t('All')],
                ['collect', t('To collect')],
                ['late', t('Late'), true],
                ['drafts', t('Drafts')],
                ['review', t('Needs review'), true],
                ['paid', t('Paid')],
                ['cancelled', t('Cancelled')],
            ]}
            status={{
                draft: [t('Draft'), PILL.blue],
                review: [t('Needs review'), PILL.amber],
                late: [t('Late'), PILL.amber],
                part: [t('Part paid'), PILL.grey],
                unpaid: [t('Not paid'), PILL.grey],
                paid: [t('Paid'), PILL.green],
                cancelled: [t('Cancelled'), PILL.grey],
            }}
            steps={{ continue: t('Continue'), review: t('Review'), receive: t('Receive'), print: t('Print') }}
            columns={[
                {
                    key: 'due_date',
                    label: t('Due'),
                    sorts: true,
                    look: (row) => `whitespace-nowrap ${row.lateDays > 0 ? 'text-zanix-late' : ''}`,
                    title: (row) => (row.lateDays > 0 ? (row.due ?? undefined) : undefined),
                    cell: (row) => (row.lateDays > 0 ? t(row.lateDays === 1 ? '1 day late' : ':count days late', { count: row.lateDays }) : row.due),
                },
                { key: 'grand_total', label: t('Total'), end: true, look: () => 'whitespace-nowrap', cell: (row) => row.total },
                { key: 'outstanding_amount', label: t('Left to pay'), end: true, look: () => 'whitespace-nowrap font-semibold', cell: (row) => row.left },
            ]}
            sum={[t('Left to pay'), list.left]}
        />
    );
}
