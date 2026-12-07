import { Head, router, usePage } from '@inertiajs/react';
import { CheckCircleIcon, EnvelopeIcon, NoSymbolIcon } from '@heroicons/react/24/outline';
import { useEffect, useRef, useState } from 'react';
import Shell from '../components/Shell';
import { Dialog } from '../components/ui';
import { Cell, Pager, Row, SearchBox, Table, Toolbar, YesNo, type PagedList } from '../components/settings';
import { useT } from '../lib/i18n';
import type { SharedProps } from '../lib/types';

type Person = { id: number; name: string; email: string; customer: string | null; active: boolean; password: string; lastSignIn: string | null; resendUrl: string; toggleUrl: string };
type Props = SharedProps & { search: string; intro: string; users: PagedList<Person> };

/** Who from which customer can use the customer portal (spec §6.3). */
export default function PortalUsers() {
    const t = useT();
    const { search, intro, users } = usePage<Props>().props;
    const [q, setQ] = useState(search);
    const [busy, setBusy] = useState(false);
    const [toggling, setToggling] = useState<Person | null>(null);
    const first = useRef(true);

    useEffect(() => {
        if (first.current) {
            first.current = false;
            return;
        }
        const timer = setTimeout(() => router.get(window.location.pathname, q.trim() ? { search: q.trim() } : {}, { preserveState: true, replace: true }), 350);
        return () => clearTimeout(timer);
    }, [q]);

    const post = (url: string, after?: () => void) =>
        router.post(url, {}, {
            preserveScroll: true,
            onStart: () => setBusy(true),
            onFinish: () => {
                setBusy(false);
                after?.();
            },
        });

    return (
        <Shell title={t('Customer portal users')}>
            <Head title={t('Customer portal users')} />
            <p className="mb-4 text-sm text-zanix-graphite">{intro}</p>
            <Toolbar>
                <SearchBox value={q} onChange={setQ} label={t('Search by name or email')} />
            </Toolbar>
            <Table head={[t('Name'), t('Email'), t('Customer'), t('Active'), t('Password'), t('Last signed in'), '']} empty={users.rows.length === 0 && t('Nobody uses the portal yet.')}>
                {users.rows.map((u) => (
                    <Row key={u.id}>
                        <Cell className="font-medium">{u.name}</Cell>
                        <Cell>{u.email}</Cell>
                        <Cell>{u.customer ?? '—'}</Cell>
                        <Cell>
                            <YesNo on={u.active} />
                        </Cell>
                        <Cell>{u.password}</Cell>
                        <Cell className="text-zanix-graphite">{u.lastSignIn ?? t('Never')}</Cell>
                        <Cell className="whitespace-nowrap text-end">
                            <button type="button" disabled={busy} className="me-3 inline-flex items-center gap-1 text-xs text-zanix-red hover:underline" onClick={() => post(u.resendUrl)}>
                                <EnvelopeIcon className="size-3.5" aria-hidden="true" />
                                {t('New link')}
                            </button>
                            <button
                                type="button"
                                disabled={busy}
                                className={`inline-flex items-center gap-1 text-xs hover:underline ${u.active ? 'text-zanix-red' : 'text-zanix-graphite'}`}
                                onClick={() => setToggling(u)}
                            >
                                {u.active ? <NoSymbolIcon className="size-3.5" aria-hidden="true" /> : <CheckCircleIcon className="size-3.5" aria-hidden="true" />}
                                {u.active ? t('Disable') : t('Enable')}
                            </button>
                        </Cell>
                    </Row>
                ))}
            </Table>
            <Pager list={users} />
            {toggling && (
                <Dialog
                    title={toggling.active ? t('Stop :name signing in to the portal?', { name: toggling.name }) : t('Let :name sign in to the portal again?', { name: toggling.name })}
                    yes={toggling.active ? t('Disable') : t('Enable')}
                    danger={toggling.active}
                    busy={busy}
                    onNo={() => setToggling(null)}
                    onYes={() => post(toggling.toggleUrl, () => setToggling(null))}
                />
            )}
        </Shell>
    );
}
