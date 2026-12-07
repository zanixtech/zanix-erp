import { Head, usePage } from '@inertiajs/react';
import { TrashIcon } from '@heroicons/react/24/outline';
import { useState } from 'react';
import Shell from '../../../components/Shell';
import { Cell, DeleteDialog, NewButton, Row, Table, Toolbar } from '../../../components/settings';
import { useT } from '../../../lib/i18n';
import type { SharedProps } from '../../../lib/types';

type Role = { id: number; name: string; description: string | null; users: number; url: string; deleteUrl: string; deleteDetail: string };
type Props = SharedProps & { roles: Role[]; createUrl: string };

/** Roles and what they may do (spec §4.11). */
export default function RolesIndex() {
    const t = useT();
    const { roles, createUrl } = usePage<Props>().props;
    const [deleting, setDeleting] = useState<Role | null>(null);

    return (
        <Shell title={t('Roles')}>
            <Head title={t('Roles')} />
            <Toolbar>
                <span className="flex-1" />
                <NewButton href={createUrl} label={t('New role')} />
            </Toolbar>
            <Table head={[t('Role name'), t('Description'), t('Users'), '']} empty={roles.length === 0 && t('No roles yet.')}>
                {roles.map((r) => (
                    <Row key={r.id} url={r.url}>
                        <Cell className="font-medium">{r.name}</Cell>
                        <Cell className="max-w-md truncate text-zanix-graphite">{r.description}</Cell>
                        <Cell className="tabular-nums">{r.users}</Cell>
                        <Cell className="text-end">
                            <button
                                type="button"
                                className="inline-flex items-center gap-1 text-xs text-zanix-red hover:underline"
                                onClick={(e) => {
                                    e.stopPropagation();
                                    setDeleting(r);
                                }}
                            >
                                <TrashIcon className="size-3.5" aria-hidden="true" />
                                {t('Delete')}
                            </button>
                        </Cell>
                    </Row>
                ))}
            </Table>
            {deleting && <DeleteDialog title={t('Delete :name?', { name: deleting.name })} detail={deleting.deleteDetail} url={deleting.deleteUrl} onClose={() => setDeleting(null)} />}
        </Shell>
    );
}
