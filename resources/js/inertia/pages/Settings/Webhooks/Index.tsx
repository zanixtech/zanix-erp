import { Head, usePage } from '@inertiajs/react';
import Shell from '../../../components/Shell';
import { Badge, Cell, NewButton, Row, Table, Toolbar, YesNo } from '../../../components/settings';
import { useT } from '../../../lib/i18n';
import type { SharedProps } from '../../../lib/types';

type Hook = { id: number; name: string; url: string; docType: string | null; events: string[]; active: boolean; editUrl: string };
type Props = SharedProps & { webhooks: Hook[]; createUrl: string };

/** Where to tell other systems that documents changed (spec §4.13). */
export default function WebhooksIndex() {
    const t = useT();
    const { webhooks, createUrl } = usePage<Props>().props;

    return (
        <Shell title={t('Webhooks')}>
            <Head title={t('Webhooks')} />
            <Toolbar>
                <span className="flex-1" />
                <NewButton href={createUrl} label={t('New webhook')} />
            </Toolbar>
            <Table head={[t('Name'), t('Address'), t('Document type'), t('Events'), t('Active')]} empty={webhooks.length === 0 && t('No webhooks yet.')}>
                {webhooks.map((w) => (
                    <Row key={w.id} url={w.editUrl}>
                        <Cell className="font-medium">{w.name}</Cell>
                        <Cell className="max-w-xs truncate text-zanix-graphite">
                            <span dir="ltr">{w.url}</span>
                        </Cell>
                        <Cell>{w.docType ?? t('All')}</Cell>
                        <Cell>
                            <span className="flex flex-wrap gap-1">
                                {w.events.map((e) => (
                                    <Badge key={e}>{e}</Badge>
                                ))}
                            </span>
                        </Cell>
                        <Cell>
                            <YesNo on={w.active} />
                        </Cell>
                    </Row>
                ))}
            </Table>
        </Shell>
    );
}
