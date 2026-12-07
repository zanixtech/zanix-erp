import { Head, router, usePage } from '@inertiajs/react';
import { useState } from 'react';
import Shell from '../../components/Shell';
import { Cell, Pager, Row, Table, Toolbar, type PagedList } from '../../components/settings';
import { useT } from '../../lib/i18n';
import type { Option, SharedProps } from '../../lib/types';

type Entry = { id: number; when: string; what: string; by: string | null; affected: string | null; details: string; ip: string | null };
type Props = SharedProps & { event: string | null; events: Option[]; log: PagedList<Entry> };

/** Sign-ins and permission changes, newest first (spec §4.9). Read-only. */
export default function SecurityLog() {
    const t = useT();
    const { event, events, log } = usePage<Props>().props;
    const [showIp, setShowIp] = useState(false);

    return (
        <Shell title={t('Security log')}>
            <Head title={t('Security log')} />
            <Toolbar>
                <select
                    aria-label={t('What')}
                    value={event ?? ''}
                    onChange={(e) => router.get(window.location.pathname, e.target.value ? { event: e.target.value } : {})}
                    className="rounded-lg border border-zanix-orbit bg-white px-3 py-2 text-sm"
                >
                    <option value="">{t('Everything')}</option>
                    {events.map((e) => (
                        <option key={e.value} value={e.value}>
                            {e.label}
                        </option>
                    ))}
                </select>
                <label className="inline-flex items-center gap-2 text-sm">
                    <input type="checkbox" className="size-4 accent-zanix-red" checked={showIp} onChange={(e) => setShowIp(e.target.checked)} />
                    {t('Show IP addresses')}
                </label>
            </Toolbar>
            <Table head={[t('When'), t('What'), t('By'), t('User affected'), t('Details'), ...(showIp ? [t('IP address')] : [])]} empty={log.rows.length === 0 && t('Nothing logged yet.')}>
                {log.rows.map((r) => (
                    <Row key={r.id}>
                        <Cell className="whitespace-nowrap tabular-nums">{r.when}</Cell>
                        <Cell className="font-medium">{r.what}</Cell>
                        <Cell>{r.by ?? t('System')}</Cell>
                        <Cell>{r.affected ?? '—'}</Cell>
                        <Cell className="text-zanix-graphite">{r.details}</Cell>
                        {showIp && (
                            <Cell className="tabular-nums">
                                <span dir="ltr">{r.ip ?? '—'}</span>
                            </Cell>
                        )}
                    </Row>
                ))}
            </Table>
            <Pager list={log} />
        </Shell>
    );
}
