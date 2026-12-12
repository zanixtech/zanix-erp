import { Head, Link, usePage } from "@inertiajs/react";
import Shell from "../../components/Shell";
import { Cell, Row, Table } from "../../components/settings";
import { useT } from "../../lib/i18n";
import type { SharedProps } from "../../lib/types";

type Status = "done" | "outdated" | "missing";
type Page = {
    slug: string;
    title: string;
    statuses: Record<string, Status>;
    urls: Record<string, string>;
};
type Props = SharedProps & {
    languages: { code: string; name: string }[];
    pages: Page[];
};

const look: Record<Status | "english", string> = {
    english: "bg-zanix-paper text-zanix-graphite",
    done: "bg-green-50 text-green-800",
    outdated: "bg-amber-50 text-amber-800",
    missing: "bg-zanix-blush/40 text-zanix-red",
};

/** The team's Learning Hub desk (spec §9.2): every page with which languages are done, out of date or missing. */
export default function LearningHub() {
    const t = useT();
    const { languages, pages } = usePage<Props>().props;
    const label: Record<Status, string> = {
        done: t("Translated"),
        outdated: t("Out of date"),
        missing: t("Missing"),
    };

    return (
        <Shell title={t("Learning Hub")}>
            <Head title={t("Learning Hub")} />
            <Table head={[t("Page"), ...languages.map((l) => l.name)]}>
                {pages.map((p) => (
                    <Row key={p.slug}>
                        <Cell>
                            <span className="font-semibold">{p.title}</span>{" "}
                            <span
                                className="text-xs text-zanix-graphite"
                                dir="ltr"
                            >
                                {p.slug}
                            </span>
                        </Cell>
                        {languages.map((l) => {
                            const status =
                                l.code === "en"
                                    ? "english"
                                    : (p.statuses[l.code] ?? "missing");
                            return (
                                <Cell
                                    key={l.code}
                                    className="whitespace-nowrap"
                                >
                                    <Link
                                        href={p.urls[l.code]}
                                        className={`inline-block rounded-full px-2.5 py-0.5 text-xs font-medium hover:ring-1 hover:ring-zanix-red ${look[status]}`}
                                    >
                                        {status === "english"
                                            ? t("Video")
                                            : label[status]}
                                    </Link>
                                </Cell>
                            );
                        })}
                    </Row>
                ))}
            </Table>
        </Shell>
    );
}
