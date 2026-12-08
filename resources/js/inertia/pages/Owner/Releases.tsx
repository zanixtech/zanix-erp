import { Head, Link, router, usePage } from "@inertiajs/react";
import { ArrowTopRightOnSquareIcon } from "@heroicons/react/24/outline";
import { useEffect, useRef, useState } from "react";
import Shell from "../../components/Shell";
import { Dialog } from "../../components/ui";
import {
    Badge,
    Cell,
    Pager,
    Row,
    SearchBox,
    Table,
    Toolbar,
    YesNo,
    type PagedList,
} from "../../components/settings";
import { useT } from "../../lib/i18n";
import type { SharedProps } from "../../lib/types";

type Release = {
    id: number;
    version: string;
    githubUrl: string | null;
    deployed: string | null;
    published: string | null;
    publishedBy: string | null;
    mandatory: boolean;
    deadline: string | null;
    customers: number;
    onServer: boolean;
    publishQuestion: string;
    editUrl: string;
    publishUrl: string;
    unpublishUrl: string;
};
type Props = SharedProps & { releases: PagedList<Release>; search: string };
type Asking = { release: Release; step: "publish" | "unpublish" };

/** Releases (spec §4.8, §8.5): each deploy waits here until the owner publishes it to customers. */
export default function Releases() {
    const t = useT();
    const { releases, search } = usePage<Props>().props;
    const [q, setQ] = useState(search);
    const [asking, setAsking] = useState<Asking | null>(null);
    const [busy, setBusy] = useState(false);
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

    const go = () => {
        if (!asking) return;
        const url =
            asking.step === "publish"
                ? asking.release.publishUrl
                : asking.release.unpublishUrl;
        router.post(
            url,
            {},
            {
                preserveScroll: true,
                onStart: () => setBusy(true),
                onFinish: () => {
                    setBusy(false);
                    setAsking(null);
                },
            },
        );
    };

    return (
        <Shell title={t("Releases")}>
            <Head title={t("Releases")} />
            <Toolbar>
                <SearchBox
                    value={q}
                    onChange={setQ}
                    label={t("Search by version")}
                />
            </Toolbar>
            <Table
                head={[
                    t("Version"),
                    t("Deployed"),
                    t("Published"),
                    t("Mandatory"),
                    t("Deadline"),
                    t("Customers on it"),
                    t("On the server"),
                    "",
                ]}
                empty={
                    releases.rows.length === 0 &&
                    (search ? t("No release matches.") : t("No releases yet."))
                }
            >
                {releases.rows.map((r) => (
                    <Row key={r.id}>
                        <Cell className="font-semibold whitespace-nowrap">
                            {r.githubUrl ? (
                                <a
                                    href={r.githubUrl}
                                    target="_blank"
                                    rel="noopener noreferrer"
                                    className="inline-flex items-center gap-1 hover:text-zanix-red"
                                    dir="ltr"
                                >
                                    {r.version}
                                    <ArrowTopRightOnSquareIcon
                                        className="size-3.5"
                                        aria-label={t("Opens in a new tab")}
                                    />
                                </a>
                            ) : (
                                <span dir="ltr">{r.version}</span>
                            )}
                        </Cell>
                        <Cell className="whitespace-nowrap tabular-nums">
                            <span dir="ltr">{r.deployed ?? "—"}</span>
                        </Cell>
                        <Cell className="whitespace-nowrap">
                            {r.published ? (
                                <>
                                    <span dir="ltr" className="tabular-nums">
                                        {r.published}
                                    </span>
                                    {r.publishedBy && (
                                        <span className="block text-xs text-zanix-graphite">
                                            {r.publishedBy}
                                        </span>
                                    )}
                                </>
                            ) : (
                                <span className="text-zanix-graphite">
                                    {t("Not yet")}
                                </span>
                            )}
                        </Cell>
                        <Cell>
                            <YesNo on={r.mandatory} />
                        </Cell>
                        <Cell className="whitespace-nowrap tabular-nums">
                            <span dir="ltr">{r.deadline ?? "—"}</span>
                        </Cell>
                        <Cell className="tabular-nums">{r.customers}</Cell>
                        <Cell>
                            {r.onServer ? (
                                <Badge tone="green">{t("Yes")}</Badge>
                            ) : (
                                <Badge tone="red">{t("Removed")}</Badge>
                            )}
                        </Cell>
                        <Cell className="text-end whitespace-nowrap">
                            <span className="inline-flex gap-2">
                                <Link
                                    href={r.editUrl}
                                    className="rounded-lg border border-zanix-orbit bg-white px-2 py-1 text-xs font-medium hover:border-zanix-red"
                                >
                                    {t("Edit")}
                                </Link>
                                {r.published ? (
                                    <button
                                        type="button"
                                        className="rounded-lg border border-zanix-orbit bg-white px-2 py-1 text-xs font-medium hover:border-zanix-red"
                                        onClick={() =>
                                            setAsking({
                                                release: r,
                                                step: "unpublish",
                                            })
                                        }
                                    >
                                        {t("Unpublish")}
                                    </button>
                                ) : (
                                    <button
                                        type="button"
                                        className="rounded-lg bg-zanix-red px-2 py-1 text-xs font-medium text-white hover:bg-zanix-deep-red"
                                        onClick={() =>
                                            setAsking({
                                                release: r,
                                                step: "publish",
                                            })
                                        }
                                    >
                                        {t("Publish")}
                                    </button>
                                )}
                            </span>
                        </Cell>
                    </Row>
                ))}
            </Table>
            <Pager list={releases} />
            {asking && (
                <Dialog
                    title={
                        asking.step === "publish"
                            ? t("Publish :version?", {
                                  version: asking.release.version,
                              })
                            : t("Unpublish :version?", {
                                  version: asking.release.version,
                              })
                    }
                    detail={
                        asking.step === "publish"
                            ? asking.release.publishQuestion
                            : t(
                                  "Customers who haven't updated stop being offered it. Those who already did stay on it.",
                              )
                    }
                    yes={
                        asking.step === "publish"
                            ? t("Publish")
                            : t("Unpublish")
                    }
                    busy={busy}
                    onYes={go}
                    onNo={() => setAsking(null)}
                />
            )}
        </Shell>
    );
}
