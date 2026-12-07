import { Head, usePage } from '@inertiajs/react';
import { useState } from 'react';
import Shell from '../../../components/Shell';
import { Badge, Cell, NewButton, Row, SearchBox, Table, Toolbar, YesNo } from '../../../components/settings';
import { useT } from '../../../lib/i18n';
import type { SharedProps } from '../../../lib/types';

type User = { id: number; name: string; email: string; roles: string[]; admin: boolean; active: boolean; url: string };
type Props = SharedProps & { users: User[]; createUrl: string };

/** Users of this company system, their roles and who can sign in (spec §4.11). */
export default function UsersIndex() {
    const t = useT();
    const { users, createUrl } = usePage<Props>().props;
    const [q, setQ] = useState('');
    const [show, setShow] = useState<'all' | 'active' | 'inactive' | 'admin'>('all');
    const needle = q.trim().toLowerCase();
    const rows = users.filter(
        (u) =>
            (!needle || u.name.toLowerCase().includes(needle) || u.email.toLowerCase().includes(needle)) &&
            (show === 'all' || (show === 'active' && u.active) || (show === 'inactive' && !u.active) || (show === 'admin' && u.admin)),
    );

    return (
        <Shell title={t('Users')}>
            <Head title={t('Users')} />
            <Toolbar>
                <SearchBox value={q} onChange={setQ} label={t('Search by name or email')} />
                <select aria-label={t('Show')} value={show} onChange={(e) => setShow(e.target.value as typeof show)} className="rounded-lg border border-zanix-orbit bg-white px-3 py-2 text-sm">
                    <option value="all">{t('Everyone')}</option>
                    <option value="active">{t('Can sign in')}</option>
                    <option value="inactive">{t('Cannot sign in')}</option>
                    <option value="admin">{t('Administrators')}</option>
                </select>
                <span className="flex-1" />
                <NewButton href={createUrl} label={t('New user')} />
            </Toolbar>
            <Table head={[t('Full name'), t('Email'), t('Roles'), t('Administrator'), t('Can sign in')]} empty={rows.length === 0 && t('No users match.')}>
                {rows.map((u) => (
                    <Row key={u.id} url={u.url}>
                        <Cell className="font-medium">{u.name}</Cell>
                        <Cell>{u.email}</Cell>
                        <Cell>
                            <span className="flex flex-wrap gap-1">
                                {u.roles.map((r) => (
                                    <Badge key={r}>{r}</Badge>
                                ))}
                            </span>
                        </Cell>
                        <Cell>
                            <YesNo on={u.admin} />
                        </Cell>
                        <Cell>
                            <YesNo on={u.active} />
                        </Cell>
                    </Row>
                ))}
            </Table>
        </Shell>
    );
}
