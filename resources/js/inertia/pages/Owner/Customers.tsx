import { Head, router, usePage } from "@inertiajs/react";
import { ChevronDownIcon, PlusIcon } from "@heroicons/react/24/outline";
import { useEffect, useRef, useState } from "react";
import Shell from "../../components/Shell";
import { Button } from "../../components/ui";
import {
    Cell,
    Check,
    Pager,
    Row,
    SearchBox,
    Table,
    Toolbar,
    type PagedList,
} from "../../components/settings";
import { useT } from "../../lib/i18n";
import {
    NewCustomerDialog,
    StepDialog,
    type Customer,
    type CustomersProps,
    type Step,
} from "./CustomerDialogs";

type Props = CustomersProps & {
    search: string;
    behind: boolean;
    customers: PagedList<Customer>;
    canCreate: boolean;
};

const tones = {
    green: "bg-green-50 text-green-800",
    blue: "bg-sky-50 text-sky-800",
    amber: "bg-amber-50 text-amber-800",
    red: "bg-zanix-blush/40 text-zanix-red",
};

/** Zanix customers (spec §8.1–8.3): their status, plan and version, and what the team does with them. */
export default function Customers() {
    const t = useT();
    const { search, behind, customers, canCreate } = usePage<Props>().props;
    const [q, setQ] = useState(search);
    const [open, setOpen] = useState<{ step: Step; customer: Customer } | null>(
        null,
    );
    const [creating, setCreating] = useState(false);
    const first = useRef(true);

    const reload = (query: string, notUpToDate: boolean) =>
        router.get(
            window.location.pathname,
            {
                ...(query.trim() ? { search: query.trim() } : {}),
                ...(notUpToDate ? { behind: 1 } : {}),
            },
            { preserveState: true, replace: true },
        );

    useEffect(() => {
        if (first.current) {
            first.current = false;
            return;
        }
        const timer = setTimeout(() => reload(q, behind), 350);
        return () => clearTimeout(timer);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [q]);

    return (
        <Shell title={t("Customers")}>
            <Head title={t("Customers")} />
            <Toolbar>
                <SearchBox
                    value={q}
                    onChange={setQ}
                    label={t("Search by name")}
                />
                <Check
                    label={t("Not up to date")}
                    checked={behind}
                    onChange={(on) => reload(q, on)}
                />
                {canCreate && (
                    <span className="ms-auto">
                        <Button
                            tone="primary"
                            onClick={() => setCreating(true)}
                        >
                            <span className="inline-flex items-center gap-1.5">
                                <PlusIcon
                                    className="size-4"
                                    aria-hidden="true"
                                />
                                {t("New customer")}
                            </span>
                        </Button>
                    </span>
                )}
            </Toolbar>
            <Table
                head={[
                    t("Customer"),
                    t("Address"),
                    t("Status"),
                    t("Plan"),
                    t("Billed"),
                    t("Since"),
                    t("Version"),
                    "",
                ]}
                empty={
                    customers.rows.length === 0 &&
                    (search || behind
                        ? t("No customer matches.")
                        : t("No customers yet."))
                }
            >
                {customers.rows.map((c) => (
                    <Row key={c.id}>
                        <Cell>
                            <span className="font-medium">{c.name}</span>
                            {c.phone && (
                                <span
                                    className="block text-xs text-zanix-graphite"
                                    dir="ltr"
                                >
                                    {c.phone}
                                </span>
                            )}
                        </Cell>
                        <Cell>
                            <span dir="ltr">{c.address ?? "—"}</span>
                        </Cell>
                        <Cell>
                            <span
                                className={`inline-block rounded-full px-2 py-0.5 text-xs ${tones[c.status.tone]}`}
                            >
                                {c.status.label}
                            </span>
                            {c.status.line && (
                                <span className="mt-0.5 block text-xs text-zanix-graphite">
                                    {c.status.line}
                                </span>
                            )}
                        </Cell>
                        <Cell>
                            {c.plan ?? (
                                <span className="text-zanix-graphite">
                                    {t("No plan (no limits)")}
                                </span>
                            )}
                            {c.pendingPlan && (
                                <span className="mt-0.5 block text-xs text-amber-800">
                                    {c.pendingPlan}
                                </span>
                            )}
                        </Cell>
                        <Cell>{c.billed}</Cell>
                        <Cell className="whitespace-nowrap">
                            <span dir="ltr">{c.since ?? "—"}</span>
                        </Cell>
                        <Cell>
                            <span dir="ltr">{c.version ?? "—"}</span>
                            <span
                                className={`mt-0.5 block text-xs ${c.behind ? "text-amber-800" : "text-zanix-graphite"}`}
                            >
                                {c.versionLine}
                            </span>
                        </Cell>
                        <Cell className="text-end">
                            <RowMenu
                                customer={c}
                                onPick={(step) =>
                                    setOpen({ step, customer: c })
                                }
                            />
                        </Cell>
                    </Row>
                ))}
            </Table>
            <Pager list={customers} />
            {open && (
                <StepDialog
                    step={open.step}
                    customer={open.customer}
                    onClose={() => setOpen(null)}
                />
            )}
            {creating && (
                <NewCustomerDialog onClose={() => setCreating(false)} />
            )}
        </Shell>
    );
}

/** The steps this staff member may take on the customer, in a small menu. */
function RowMenu({
    customer,
    onPick,
}: {
    customer: Customer;
    onPick: (step: Step) => void;
}) {
    const t = useT();
    const { locale } = usePage<Props>().props;
    const [at, setAt] = useState<{ top: number; left: number } | null>(null);
    const button = useRef<HTMLButtonElement>(null);
    const menu = useRef<HTMLDivElement>(null);
    const labels: Record<Step, string> = {
        plan: t("Change plan"),
        extendTrial: t("Extend trial"),
        payment: t("Record payment"),
        update: t("Update now"),
        suspend: t("Suspend"),
        resume: t("Resume"),
        cancel: t("Cancel subscription"),
        undoCancel: t("Undo cancel"),
        delete: t("Delete now"),
    };
    const steps = (Object.keys(labels) as Step[]).filter(
        (s) => customer.can[s],
    );

    useEffect(() => {
        if (!at) return;
        const away = (e: MouseEvent) =>
            !menu.current?.contains(e.target as Node) &&
            !button.current?.contains(e.target as Node) &&
            setAt(null);
        const close = () => setAt(null);
        document.addEventListener("mousedown", away);
        window.addEventListener("scroll", close, true);
        window.addEventListener("resize", close);
        return () => {
            document.removeEventListener("mousedown", away);
            window.removeEventListener("scroll", close, true);
            window.removeEventListener("resize", close);
        };
    }, [at]);

    if (steps.length === 0) return null;

    const toggle = () => {
        if (at || !button.current) return setAt(null);
        const r = button.current.getBoundingClientRect();
        const width = 208; // w-52
        // The table scrolls sideways, so the menu is placed on the page, under the button.
        setAt({
            top: r.bottom + 4,
            left: locale.dir === "rtl" ? r.left : Math.max(8, r.right - width),
        });
    };

    return (
        <>
            <button
                ref={button}
                type="button"
                aria-haspopup="menu"
                aria-expanded={!!at}
                onClick={toggle}
                className="inline-flex items-center gap-1 rounded-lg border border-zanix-orbit bg-white px-2 py-1 text-xs font-medium hover:border-zanix-red"
            >
                {t("Actions")}
                <ChevronDownIcon className="size-3.5" aria-hidden="true" />
            </button>
            {at && (
                <div
                    ref={menu}
                    role="menu"
                    style={{ top: at.top, left: at.left }}
                    className="fixed z-30 w-52 rounded-lg border border-zanix-orbit bg-white py-1 text-start text-sm shadow-lg"
                    onKeyDown={(e) => e.key === "Escape" && setAt(null)}
                >
                    {steps.map((s) => (
                        <button
                            key={s}
                            type="button"
                            role="menuitem"
                            className={`block w-full px-3 py-1.5 text-start hover:bg-zanix-paper ${["cancel", "delete", "suspend"].includes(s) ? "text-zanix-red" : ""}`}
                            onClick={() => {
                                setAt(null);
                                onPick(s);
                            }}
                        >
                            {labels[s]}
                        </button>
                    ))}
                </div>
            )}
        </>
    );
}
