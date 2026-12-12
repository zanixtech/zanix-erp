import { Head, usePage } from '@inertiajs/react';
import Shell from '../../../components/Shell';
import { Cell, NewButton, Row, Table, Toolbar, YesNo } from '../../../components/settings';
import { useT } from '../../../lib/i18n';
import type { SharedProps } from '../../../lib/types';

type Format = { id: number; docType: string; name: string; paper: string; isDefault: boolean; url: string };
type Props = SharedProps & { formats: Format[]; createUrl: string };

/** A company's own print templates (spec §4.6). */
export default function PrintFormatsIndex() {
    const t = useT();
    const { formats, createUrl } = usePage<Props>().props;

    return (
        <Shell title={t('Print formats')}>
            <Head title={t('Print formats')} />
            <Toolbar>
                <span className="flex-1" />
                <NewButton href={createUrl} label={t('New print format')} />
            </Toolbar>
            <Table head={[t('Document type'), t('Name'), t('Paper'), t('Default')]} empty={formats.length === 0 && t('No print formats yet. Documents print with the standard layout.')}>
                {formats.map((f) => (
                    <Row key={f.id} url={f.url}>
                        <Cell>{f.docType}</Cell>
                        <Cell className="font-medium">{f.name}</Cell>
                        <Cell>{f.paper}</Cell>
                        <Cell>
                            <YesNo on={f.isDefault} />
                        </Cell>
                    </Row>
                ))}
            </Table>
        </Shell>
    );
}
