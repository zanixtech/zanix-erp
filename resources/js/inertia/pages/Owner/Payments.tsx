import { Head, router, useForm, usePage } from "@inertiajs/react";
import { useEffect, useId, useRef, useState } from "react";
import Shell from "../../components/Shell";
import { Button, Dialog } from "../../components/ui";
import {
    Cell,
    Field,
    Pager,
    Row,
    SearchBox,
    Select,
    Table,
    Toolbar,
    control,
    type PagedList,
} from "../../components/settings";
import { useT } from "../../lib/i18n";
import type { SharedProps } from "../../lib/types";

type Payment = {
    id: number;
    received: string | null;
    customer: string;
    amount: string;
    paidBy: string;
    paysFor: string;
    receipt: string | null;
    recordedBy: string | null;
    voidedOn: string | null;
    voidReason: string | null;
};
type Voided = "" | "yes" | "no";
type Props = SharedProps & {
    search: string;
    voided: Voided;
    payments: PagedList<Payment>;
    url: string;
};

/** Customers' payments to Zanix (spec §8.4). Recorded on the customer; a mistake is voided here. */
export default function Payments() {
    const t = useT();
    const { search, voided, payments } = usePage<Props>().props;
    const [q, setQ] = useState(search);
    const [voiding, setVoiding] = useState<Payment | null>(null);
    const filterId = useId();
    const first = useRef(true);

    const reload = (query: string, which: Voided) =>
        router.get(
            window.location.pathname,
            {
                ...(query.trim() ? { search: query.trim() } : {}),
                ...(which ? { voided: which } : {}),
            },
            { preserveState: true, replace: true },
        );

    useEffect(() => {
        if (first.current) {
            first.current = false;
            return;
        }
        const timer = setTimeout(() => reload(q, voided), 350);
        return () => clearTimeout(timer);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [q]);

    return (
        <Shell title={t("Payments")}>
            <Head title={t("Payments")} />
            <Toolbar>
                <SearchBox
                    value={q}
                    onChange={setQ}
                    label={t("Search by customer")}
                />
                <label htmlFor={filterId} className="sr-only">
                    {t("Voided")}
                </label>
                <span className="w-44">
                    <Select
                        id={filterId}
                        value={voided}
                        onChange={(v) => reload(q, v as Voided)}
                        options={[
                            { value: "", label: t("All payments") },
                            { value: "no", label: t("Not voided") },
                            { value: "yes", label: t("Voided") },
                        ]}
                    />
                </span>
            </Toolbar>
            <Table
                head={[
                    t("Received"),
                    t("Customer"),
                    t("Amount"),
                    t("Paid by"),
                    t("Pays for"),
                    t("Receipt"),
                    t("Recorded by"),
                    t("Voided"),
                    "",
                ]}
                empty={
                    payments.rows.length === 0 &&
                    (search || voided
                        ? t("No payment matches.")
                        : t("No payments yet."))
                }
            >
                {payments.rows.map((p) => (
                    <Row key={p.id}>
                        <Cell className="whitespace-nowrap">
                            <span dir="ltr">{p.received ?? "—"}</span>
                        </Cell>
                        <Cell className="font-medium">{p.customer}</Cell>
                        <Cell className="whitespace-nowrap tabular-nums">
                            <span
                                dir="ltr"
                                className={p.voidedOn ? "line-through" : ""}
                            >
                                {p.amount}
                            </span>
                        </Cell>
                        <Cell>{p.paidBy}</Cell>
                        <Cell className="whitespace-nowrap">
                            <span dir="ltr">{p.paysFor}</span>
                        </Cell>
                        <Cell>
                            <span dir="ltr">{p.receipt ?? "—"}</span>
                        </Cell>
                        <Cell>{p.recordedBy ?? "—"}</Cell>
                        <Cell>
                            {p.voidedOn ? (
                                <>
                                    <span
                                        dir="ltr"
                                        className="whitespace-nowrap text-zanix-red"
                                    >
                                        {p.voidedOn}
                                    </span>
                                    {p.voidReason && (
                                        <span className="mt-0.5 block text-xs text-zanix-graphite">
                                            {p.voidReason}
                                        </span>
                                    )}
                                </>
                            ) : (
                                <span className="text-zanix-orbit">—</span>
                            )}
                        </Cell>
                        <Cell className="text-end">
                            {!p.voidedOn && (
                                <Button
                                    tone="danger"
                                    onClick={() => setVoiding(p)}
                                >
                                    {t("Void")}
                                </Button>
                            )}
                        </Cell>
                    </Row>
                ))}
            </Table>
            <Pager list={payments} />
            {voiding && (
                <VoidDialog
                    payment={voiding}
                    onClose={() => setVoiding(null)}
                />
            )}
        </Shell>
    );
}

/** Why the payment is voided; it stays listed, and its months come off the paid period. */
function VoidDialog({
    payment,
    onClose,
}: {
    payment: Payment;
    onClose: () => void;
}) {
    const t = useT();
    const { url } = usePage<Props>().props;
    const form = useForm({ reason: "" });
    return (
        <Dialog
            title={t("Void the payment of :amount from :customer?", {
                amount: payment.amount,
                customer: payment.customer,
            })}
            detail={t(
                "The payment stays listed as voided; its months come off the customer's paid period.",
            )}
            yes={t("Void")}
            danger
            busy={form.processing}
            onNo={onClose}
            onYes={() =>
                form.post(`${url}/${payment.id}/void`, {
                    preserveScroll: true,
                    onSuccess: onClose,
                })
            }
        >
            <Field label={t("Why")} required error={form.errors.reason}>
                {(id, invalid) => (
                    <textarea
                        id={id}
                        rows={3}
                        maxLength={255}
                        className={`${control} ${invalid ? "border-zanix-red" : ""}`}
                        value={form.data.reason}
                        onChange={(x) => form.setData("reason", x.target.value)}
                        autoFocus
                    />
                )}
            </Field>
        </Dialog>
    );
}
