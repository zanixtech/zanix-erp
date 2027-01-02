import { Link, usePage } from '@inertiajs/react';
import DesignedList, { PILL, type DesignedListProps, type ListRow } from '../../components/DesignedList';
import { ActionLink } from '../../components/ui';
import { useT } from '../../lib/i18n';

type Row = ListRow & { invoice: { name: string; url: string | null } | null; total: string; money: 'given' | 'debt' };

/** The sales return list in its own design (App\Selling\SalesReturnList): which sale each is for, and whether money was given back. */
export default function SalesReturns() {
    const t = useT();
    const { list, createUrl } = usePage<DesignedListProps<Row> & { list: { any: boolean; sum: { code: string; amount: string }[] } }>().props;

    return (
        <DesignedList<Row>
            base="/next/d/sales_return"
            words={{
                title: t('Sales returns'),
                create: t('New return'),
                find: t('Return, invoice or customer'),
                document: t('Return'),
                noMatch: t('No return matches this.'),
                none: t('No returns yet'),
                showAll: t('Show all returns'),
                count: list.total === 1 ? t('1 return') : t(':count returns', { count: list.total.toLocaleString('en-US') }),
            }}
            tabs={[
                ['all', t('All')],
                ['drafts', t('Drafts')],
                ['debt', t('Off their debt')],
                ['given', t('Given back')],
                ['cancelled', t('Cancelled')],
            ]}
            status={{ draft: [t('Draft'), PILL.blue], submitted: [t('Submitted'), PILL.green], cancelled: [t('Cancelled'), PILL.grey] }}
            steps={{ continue: t('Continue'), print: t('Print') }}
            columns={[
                {
                    key: 'return_against_id',
                    label: t('For invoice'),
                    look: () => 'whitespace-nowrap',
                    cell: (row) =>
                        !row.invoice ? (
                            <span className="text-zanix-graphite">{t('No receipt')}</span>
                        ) : row.invoice.url ? (
                            <Link href={row.invoice.url} onClick={(e) => e.stopPropagation()} className="hover:text-zanix-red hover:underline">
                                {row.invoice.name}
                            </Link>
                        ) : (
                            row.invoice.name
                        ),
                },
                { key: 'grand_total', label: t('Total'), end: true, look: () => 'whitespace-nowrap font-semibold', cell: (row) => row.total },
                { key: 'refund_mode', label: t('The money'), cell: (row) => (row.money === 'given' ? t('Given back') : t('Off their debt')) },
            ]}
            sum={[t('Returned'), list.sum]}
            empty={
                list.any ? undefined : (
                    <section className="flex flex-col items-center gap-3 rounded-[14px] border border-zanix-line bg-white px-6 py-14 text-center">
                        <h2 className="text-xl font-semibold">{t('No returns yet')}</h2>
                        <p className="max-w-[460px] text-zanix-graphite">{t('When a customer brings goods back, start from their invoice. Zanix fills in the items and prices.')}</p>
                        {createUrl && (
                            <ActionLink href={createUrl} main>
                                {t('Make the first return')}
                            </ActionLink>
                        )}
                    </section>
                )
            }
        />
    );
}
