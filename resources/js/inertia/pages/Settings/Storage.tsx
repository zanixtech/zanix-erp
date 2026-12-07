import { Head, Link, router, usePage } from '@inertiajs/react';
import { TrashIcon } from '@heroicons/react/24/outline';
import { useEffect, useRef, useState } from 'react';
import Shell from '../../components/Shell';
import { Cell, DeleteDialog, Pager, Row, SearchBox, Table, Toolbar, type PagedList } from '../../components/settings';
import { useT } from '../../lib/i18n';
import type { SharedProps } from '../../lib/types';

type File = { id: number; name: string; url: string; size: string; record: string; recordUrl: string; uploader: string | null; when: string | null; removeUrl: string };
type Props = SharedProps & { usage: string; search: string; files: PagedList<File> };

/** How much of the company's storage is used, and by which files, largest first (spec §4.13). */
export default function Storage() {
    const t = useT();
    const { usage, search, files } = usePage<Props>().props;
    const [q, setQ] = useState(search);
    const [removing, setRemoving] = useState<File | null>(null);
    const first = useRef(true);

    useEffect(() => {
        if (first.current) {
            first.current = false;
            return;
        }
        const timer = setTimeout(() => router.get(window.location.pathname, q.trim() ? { search: q.trim() } : {}, { preserveState: true, replace: true }), 350);
        return () => clearTimeout(timer);
    }, [q]);

    return (
        <Shell title={t('Storage')}>
            <Head title={t('Storage')} />
            <p className="mb-4 text-sm text-zanix-graphite">{usage}</p>
            <Toolbar>
                <SearchBox value={q} onChange={setQ} label={t('Search by file name')} />
            </Toolbar>
            <Table head={[t('File'), t('Size'), t('Attached to'), t('Uploaded by'), t('When'), '']} empty={files.rows.length === 0 && t('No files yet.')}>
                {files.rows.map((f) => (
                    <Row key={f.id}>
                        <Cell className="max-w-xs break-words">
                            <a href={f.url} target="_blank" rel="noopener" className="font-medium text-zanix-ink hover:text-zanix-red">
                                {f.name}
                            </a>
                        </Cell>
                        <Cell className="whitespace-nowrap tabular-nums">{f.size}</Cell>
                        <Cell>
                            <Link href={f.recordUrl} className="hover:text-zanix-red">
                                {f.record}
                            </Link>
                        </Cell>
                        <Cell>{f.uploader ?? t('Zanix')}</Cell>
                        <Cell className="whitespace-nowrap tabular-nums">{f.when}</Cell>
                        <Cell className="text-end">
                            <button type="button" className="inline-flex items-center gap-1 text-xs text-zanix-red hover:underline" onClick={() => setRemoving(f)}>
                                <TrashIcon className="size-3.5" aria-hidden="true" />
                                {t('Remove')}
                            </button>
                        </Cell>
                    </Row>
                ))}
            </Table>
            <Pager list={files} />
            {removing && <DeleteDialog title={t('Remove :name?', { name: removing.name })} detail={t('The file is deleted for good.')} url={removing.removeUrl} onClose={() => setRemoving(null)} />}
        </Shell>
    );
}
