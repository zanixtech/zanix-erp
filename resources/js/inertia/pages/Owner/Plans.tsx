import { Head, router, usePage } from "@inertiajs/react";
import { useEffect, useRef, useState } from "react";
import Shell from "../../components/Shell";
import {
    Badge,
    Cell,
    NewButton,
    Row,
    SearchBox,
    Table,
    Toolbar,
    YesNo,
} from "../../components/settings";
import { useT } from "../../lib/i18n";
import type { SharedProps } from "../../lib/types";

type Plan = {
    id: number;
    name: string;
    monthly: string;
    yearly: string;
    users: number | null;
    companies: number | null;
    storage: string;
    modules: string[];
    customers: number;
    active: boolean;
    editUrl: string;
};
type Props = SharedProps & { plans: Plan[]; search: string; createUrl: string };

/** Plans with their prices and limits (spec §8.1); a row opens the plan. */
export default function Plans() {
    const t = useT();
    const { plans, search, createUrl } = usePage<Props>().props;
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
        <Shell title={t("Plans")}>
            <Head title={t("Plans")} />
            <Toolbar>
                <SearchBox
                    value={q}
                    onChange={setQ}
                    label={t("Search by name")}
                />
                <span className="flex-1" />
                <NewButton href={createUrl} label={t("New plan")} />
            </Toolbar>
            <Table
                head={[
                    t("Plan"),
                    t("Per month"),
                    t("Per year"),
                    t("Users"),
                    t("Companies"),
                    t("Storage"),
                    t("Modules"),
                    t("Customers"),
                    t("Active"),
                ]}
                empty={
                    plans.length === 0 &&
                    (search ? t("No plans match.") : t("No plans yet."))
                }
            >
                {plans.map((p) => (
                    <Row key={p.id} url={p.editUrl}>
                        <Cell className="font-medium">{p.name}</Cell>
                        <Cell className="whitespace-nowrap tabular-nums">
                            <span dir="ltr">{p.monthly}</span>
                        </Cell>
                        <Cell className="whitespace-nowrap tabular-nums">
                            <span dir="ltr">{p.yearly}</span>
                        </Cell>
                        <Cell className="tabular-nums">
                            {p.users ?? t("Unlimited")}
                        </Cell>
                        <Cell className="tabular-nums">
                            {p.companies ?? t("Unlimited")}
                        </Cell>
                        <Cell className="whitespace-nowrap tabular-nums">
                            <span dir="ltr">{p.storage}</span>
                        </Cell>
                        <Cell>
                            <span className="flex flex-wrap gap-1">
                                {p.modules.map((m) => (
                                    <Badge key={m}>{m}</Badge>
                                ))}
                            </span>
                        </Cell>
                        <Cell className="tabular-nums">{p.customers}</Cell>
                        <Cell>
                            <YesNo on={p.active} />
                        </Cell>
                    </Row>
                ))}
            </Table>
        </Shell>
    );
}
