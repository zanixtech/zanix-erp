import { usePage } from '@inertiajs/react';
import DesignedList, { PILL, type DesignedListProps, type ListRow } from '../../components/DesignedList';
import { ActionLink } from '../../components/ui';
import { useT } from '../../lib/i18n';

type Row = ListRow & { until: string | null; daysLeft: number | null; total: string; delivered: number; invoiced: number };

/** The sales order list in its own design (App\Selling\SalesOrderList): what still has to leave, what is late, and how far each order is. */
export default function SalesOrders() {
    const t = useT();
    const { list, createUrl } = usePage<DesignedListProps<Row> & { list: { any: boolean; sum: { code: string; amount: string }[] } }>().props;
    const when = (row: Row) => {
        const days = row.daysLeft;
        if (days === null) return row.until;
        if (days < 0) return t(days === -1 ? '1 day late' : ':count days late', { count: -days });
        return days === 0 ? t('Today') : days === 1 ? t('Tomorrow') : t('In :count days', { count: days });
    };

    return (
        <DesignedList<Row>
            base="/next/d/sales_order"
            words={{
                title: t('Sales orders'),
                create: t('New order'),
                find: t('Order number or customer'),
                document: t('Order'),
                noMatch: t('No order matches this.'),
                none: t('No orders yet'),
                showAll: t('Show all orders'),
                count: list.total === 1 ? t('1 order') : t(':count orders', { count: list.total.toLocaleString('en-US') }),
            }}
            tabs={[
                ['all', t('All')],
                ['drafts', t('Drafts')],
                ['to_deliver', t('To deliver')],
                ['late', t('Late'), true],
                ['to_invoice', t('To invoice')],
                ['done', t('Done')],
                ['closed', t('Closed')],
            ]}
            status={{
                draft: [t('Draft'), PILL.blue],
                to_deliver: [t('To deliver'), PILL.grey],
                part: [t('Part delivered'), PILL.blue],
                to_invoice: [t('To invoice'), PILL.grey],
                done: [t('Done'), PILL.green],
                closed: [t('Closed'), PILL.grey],
                cancelled: [t('Cancelled'), PILL.grey],
            }}
            steps={{ continue: t('Continue'), deliver: t('Deliver'), invoice: t('Invoice') }}
            columns={[
                {
                    key: 'delivery_date',
                    label: t('Deliver by'),
                    sorts: true,
                    look: (row) => `whitespace-nowrap ${row.daysLeft !== null && row.daysLeft < 0 ? 'text-zanix-late' : ''}`,
                    title: (row) => (row.daysLeft !== null ? (row.until ?? undefined) : undefined),
                    cell: when,
                },
                { key: 'grand_total', label: t('Total'), end: true, look: () => 'whitespace-nowrap font-semibold', cell: (row) => row.total },
                {
                    key: 'progress',
                    label: t('Progress'),
                    look: () => 'whitespace-nowrap ps-[18px]',
                    cell: (row) =>
                        row.status === 'draft' || row.status === 'cancelled' ? (
                            '—'
                        ) : (
                            <>
                                <span className="block">{t(':percent% delivered', { percent: row.delivered })}</span>
                                <span className="block text-[13px] text-zanix-graphite">{t(':percent% invoiced', { percent: row.invoiced })}</span>
                            </>
                        ),
                },
            ]}
            sum={[t('Still to deliver'), list.sum]}
            empty={
                list.any ? undefined : (
                    <section className="flex flex-col items-center gap-3 rounded-[14px] border border-zanix-line bg-white px-6 py-14 text-center">
                        <h2 className="text-xl font-semibold">{t('No orders yet')}</h2>
                        <p className="max-w-[460px] text-zanix-graphite">{t('Write down what a customer wants before it leaves your stock. Then deliver it and invoice it from here.')}</p>
                        {createUrl && (
                            <ActionLink href={createUrl} main>
                                {t('Make the first order')}
                            </ActionLink>
                        )}
                    </section>
                )
            }
        />
    );
}
