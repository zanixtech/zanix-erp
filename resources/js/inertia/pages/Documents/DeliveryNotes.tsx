import { usePage } from '@inertiajs/react';
import DesignedList, { PILL, type DesignedListProps, type ListRow } from '../../components/DesignedList';
import { ActionLink } from '../../components/ui';
import { useT } from '../../lib/i18n';

type Row = ListRow & { order: string | null; total: string; van: string | null };

/** The delivery note list in its own design (App\Selling\DeliveryNoteList): what is on the way, and what waits for its invoice. */
export default function DeliveryNotes() {
    const t = useT();
    const { list, createUrl } = usePage<DesignedListProps<Row> & { list: { any: boolean; sum: { code: string; amount: string }[] } }>().props;

    return (
        <DesignedList<Row>
            base="/next/d/delivery_note"
            words={{
                title: t('Delivery notes'),
                create: t('New delivery'),
                find: t('Delivery, order or customer'),
                document: t('Delivery'),
                noMatch: t('No delivery matches this.'),
                none: t('No deliveries yet'),
                showAll: t('Show all'),
                count: list.total === 1 ? t('1 delivery') : t(':count deliveries', { count: list.total.toLocaleString('en-US') }),
            }}
            tabs={[
                ['all', t('All')],
                ['drafts', t('Drafts')],
                ['on_way', t('On the way')],
                ['to_invoice', t('To invoice'), true],
                ['invoiced', t('Invoiced')],
                ['cancelled', t('Cancelled')],
            ]}
            status={{
                draft: [t('Draft'), PILL.blue],
                on_way: [t('On the way'), PILL.blue],
                to_collect: [t('To collect'), PILL.blue],
                to_invoice: [t('To invoice'), PILL.amber],
                invoiced: [t('Invoiced'), PILL.green],
                cancelled: [t('Cancelled'), PILL.grey],
            }}
            steps={{ continue: t('Continue'), confirm: t('Confirm'), invoice: t('Invoice'), print: t('Print') }}
            columns={[
                { key: 'sales_order_id', label: t('For order'), look: (row) => `whitespace-nowrap ${row.order ? '' : 'text-zanix-graphite'}`, cell: (row) => row.order ?? t('No order') },
                { key: 'grand_total', label: t('Total'), end: true, sorts: true, look: () => 'whitespace-nowrap font-semibold', cell: (row) => row.total },
                { key: 'delivery_van_id', label: t('Who delivers'), look: () => 'ps-[18px]', cell: (row) => row.van ?? t('Customer collects') },
            ]}
            sum={[t('Delivered, not invoiced'), list.sum]}
            empty={
                list.any ? undefined : (
                    <section className="flex flex-col items-center gap-3 rounded-[14px] border border-zanix-line bg-white px-6 py-14 text-center">
                        <h2 className="text-xl font-semibold">{t('No deliveries yet')}</h2>
                        <p className="max-w-[460px] text-zanix-graphite">{t('When goods leave for a customer, start from their order. Zanix fills in what is left to deliver.')}</p>
                        {createUrl && (
                            <ActionLink href={createUrl} main>
                                {t('Make the first delivery')}
                            </ActionLink>
                        )}
                    </section>
                )
            }
        />
    );
}
