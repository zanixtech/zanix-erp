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

type Member = {
    id: number;
    name: string;
    email: string;
    role: string | null;
    active: boolean;
    editUrl: string;
};
type Props = SharedProps & {
    staff: Member[];
    search: string;
    createUrl: string;
};

/** The owner portal's own users and their roles (spec §8.7); a row opens the staff member. */
export default function Staff() {
    const t = useT();
    const { staff, search, createUrl } = usePage<Props>().props;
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
        <Shell title={t("Staff")}>
            <Head title={t("Staff")} />
            <Toolbar>
                <SearchBox
                    value={q}
                    onChange={setQ}
                    label={t("Search by name or email")}
                />
                <span className="flex-1" />
                <NewButton href={createUrl} label={t("New staff member")} />
            </Toolbar>
            <Table
                head={[t("Name"), t("Email"), t("Role"), t("Can sign in")]}
                empty={
                    staff.length === 0 &&
                    (search
                        ? t("No staff member matches.")
                        : t("No staff yet."))
                }
            >
                {staff.map((m) => (
                    <Row key={m.id} url={m.editUrl}>
                        <Cell className="font-medium">{m.name}</Cell>
                        <Cell>
                            <span dir="ltr">{m.email}</span>
                        </Cell>
                        <Cell>{m.role && <Badge>{m.role}</Badge>}</Cell>
                        <Cell>
                            <YesNo on={m.active} />
                        </Cell>
                    </Row>
                ))}
            </Table>
        </Shell>
    );
}
