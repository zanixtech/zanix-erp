import { usePage } from '@inertiajs/react';
import DesignedList, { PILL, type DesignedListProps, type ListRow } from '../../components/DesignedList';
import { ActionLink } from '../../components/ui';
import { useT } from '../../lib/i18n';

type Row = ListRow & { until: string | null; daysLeft: number | null; total: string; about: string | null };

/** The quotation list in its own design (App\Selling\QuotationList): who still has to answer, what ran out, and what each offer became. */
export default function Quotations() {
    const t = useT();
    const { list, createUrl } = usePage<DesignedListProps<Row> & { list: { any: boolean; sum: { code: string; amount: string }[] } }>().props;

    return (
        <DesignedList<Row>
            base="/next/d/quotation"
            words={{
                title: t('Quotations'),
                create: t('New quotation'),
                find: t('Quotation number or customer'),
                document: t('Quotation'),
                noMatch: t('No quotation matches this.'),
                none: t('No quotations yet'),
                showAll: t('Show all quotations'),
                count: list.total === 1 ? t('1 quotation') : t(':count quotations', { count: list.total.toLocaleString('en-US') }),
            }}
            tabs={[
                ['all', t('All')],
                ['drafts', t('Drafts')],
                ['waiting', t('Waiting')],
                ['yes', t('Said yes'), true],
                ['expired', t('Expired'), true],
                ['no', t('Said no')],
                ['done', t('Done')],
            ]}
            status={{
                draft: [t('Draft'), PILL.blue],
                waiting: [t('Waiting'), PILL.grey],
                yes: [t('Said yes'), PILL.green],
                expired: [t('Expired'), PILL.amber],
                no: [t('Said no'), PILL.grey],
                invoiced: [t('Invoiced'), PILL.grey],
                ordered: [t('Ordered'), PILL.grey],
                cancelled: [t('Cancelled'), PILL.grey],
            }}
            steps={{ continue: t('Continue'), answer: t('Answer'), invoice: t('Invoice'), renew: t('Renew') }}
            columns={[
                {
                    key: 'valid_till',
                    label: t('Good until'),
                    sorts: true,
                    look: (row) => `whitespace-nowrap ${row.daysLeft !== null ? 'text-zanix-late' : ''}`,
                    title: (row) => (row.daysLeft !== null ? (row.until ?? undefined) : undefined),
                    cell: (row) => (row.daysLeft === null ? row.until : row.daysLeft === 0 ? t('Today is the last day') : t(row.daysLeft === 1 ? '1 day left' : ':count days left', { count: row.daysLeft })),
                },
                { key: 'grand_total', label: t('Total'), end: true, look: () => 'whitespace-nowrap font-semibold', cell: (row) => row.total },
            ]}
            about={(row) => row.about}
            sum={[t('Waiting for an answer'), list.sum]}
            empty={
                list.any ? undefined : (
                    <section className="flex flex-col items-center gap-3 rounded-[14px] border border-zanix-line bg-white px-6 py-14 text-center">
                        <h2 className="text-xl font-semibold">{t('No quotations yet')}</h2>
                        <p className="max-w-[460px] text-zanix-graphite">{t('Give a customer a price before they buy. When they say yes, turn it into an invoice with one button.')}</p>
                        {createUrl && (
                            <ActionLink href={createUrl} main>
                                {t('Make the first quotation')}
                            </ActionLink>
                        )}
                    </section>
                )
            }
        />
    );
}
