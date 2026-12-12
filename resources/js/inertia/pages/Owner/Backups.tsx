import { Head, router, usePage } from "@inertiajs/react";
import { ArrowDownTrayIcon } from "@heroicons/react/24/outline";
import { useEffect, useRef, useState } from "react";
import Shell from "../../components/Shell";
import {
    Cell,
    Pager,
    Row,
    SearchBox,
    Table,
    Toolbar,
    type PagedList,
} from "../../components/settings";
import { useT } from "../../lib/i18n";
import type { SharedProps } from "../../lib/types";

type Backup = {
    id: number;
    customer: string;
    subdomain: string | null;
    why: string;
    made: string | null;
    by: string | null;
    size: string;
    removedOn: string | null;
    downloadUrl: string;
};
type Props = SharedProps & { search: string; backups: PagedList<Backup> };

/** Customers' full backups (spec §8.2–8.3), newest first; each one downloads as a file. */
export default function Backups() {
    const t = useT();
    const { search, backups } = usePage<Props>().props;
    const [q, setQ] = useState(search);
    const first = useRef(true);

    useEffect(() => {
        if (first.current) {
            first.current = false;
            return;
        }
        const query = q.trim() ? { search: q.trim() } : {};
        const timer = setTimeout(
            () =>
                router.get(window.location.pathname, query, {
                    preserveState: true,
                    replace: true,
                }),
            350,
        );
        return () => clearTimeout(timer);
    }, [q]);

    return (
        <Shell title={t("Backups")}>
            <Head title={t("Backups")} />
            <Toolbar>
                <SearchBox
                    value={q}
                    onChange={setQ}
                    label={t("Search by customer")}
                />
            </Toolbar>
            <Table
                head={[
                    t("Customer"),
                    t("Why"),
                    t("Made"),
                    t("By"),
                    t("Size"),
                    t("Removed on"),
                    "",
                ]}
                empty={
                    backups.rows.length === 0 &&
                    (search ? t("No backup matches.") : t("No backups yet."))
                }
            >
                {backups.rows.map((b) => (
                    <Row key={b.id}>
                        <Cell>
                            <span className="font-medium">{b.customer}</span>
                            {b.subdomain && (
                                <span
                                    className="block text-xs text-zanix-graphite"
                                    dir="ltr"
                                >
                                    {b.subdomain}
                                </span>
                            )}
                        </Cell>
                        <Cell>{b.why}</Cell>
                        <Cell className="whitespace-nowrap">
                            <span dir="ltr">{b.made ?? "—"}</span>
                        </Cell>
                        <Cell>{b.by ?? "—"}</Cell>
                        <Cell className="whitespace-nowrap tabular-nums">
                            <span dir="ltr">{b.size}</span>
                        </Cell>
                        <Cell className="whitespace-nowrap">
                            <span dir="ltr">{b.removedOn ?? "—"}</span>
                        </Cell>
                        <Cell className="text-end">
                            {/* A file, not a screen: a plain link, so the browser downloads it. */}
                            <a
                                href={b.downloadUrl}
                                className="inline-flex items-center gap-1 rounded-lg border border-zanix-orbit bg-white px-2 py-1 text-xs font-medium hover:border-zanix-red"
                            >
                                <ArrowDownTrayIcon
                                    className="size-3.5"
                                    aria-hidden="true"
                                />
                                {t("Download")}
                            </a>
                        </Cell>
                    </Row>
                ))}
            </Table>
            <Pager list={backups} />
        </Shell>
    );
}
