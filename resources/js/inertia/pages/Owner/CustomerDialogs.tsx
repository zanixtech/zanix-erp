import { useForm, usePage } from "@inertiajs/react";
import type { ReactNode } from "react";
import { Dialog } from "../../components/ui";
import { Field, Select, control } from "../../components/settings";
import { useT } from "../../lib/i18n";
import type { Option, SharedProps } from "../../lib/types";

/** The dialogs of the owner portal's customer list (spec §8.1–8.3): one per step on a customer, and New customer. */

export type Step =
    | "plan"
    | "extendTrial"
    | "payment"
    | "update"
    | "suspend"
    | "resume"
    | "cancel"
    | "undoCancel"
    | "delete";

export type Customer = {
    id: string;
    name: string;
    phone: string | null;
    address: string | null;
    status: {
        label: string;
        tone: "green" | "blue" | "amber" | "red";
        line: string | null;
    };
    plan: string | null;
    pendingPlan: string | null;
    billed: string;
    since: string | null;
    version: string | null;
    versionLine: string;
    behind: boolean;
    updateTo: string | null;
    can: Record<Step, boolean>;
    defaults: {
        plan_id: string;
        billing_cycle: "monthly" | "yearly";
        payment: {
            amount: string;
            months: number;
            gateway: string;
            received_on: string;
        };
    };
};

export type CustomersProps = SharedProps & {
    plans: Option[];
    gateways: Option[];
    charts: (Option & { help: string })[];
    defaultChart: string;
    domain: string;
    url: string;
};

const invalidLook = (invalid: boolean) =>
    `${control} ${invalid ? "border-zanix-red" : ""}`;

/** An error not about one field (e.g. the customer's status changed meanwhile). */
function Problem({ text }: { text?: string }) {
    return text ? (
        <p
            className="mb-3 rounded-lg bg-zanix-blush/30 px-3 py-2 text-sm text-zanix-red"
            role="alert"
        >
            {text}
        </p>
    ) : null;
}

function Cycle({
    value,
    onChange,
    error,
}: {
    value: string;
    onChange: (v: "monthly" | "yearly") => void;
    error?: string;
}) {
    const t = useT();
    return (
        <fieldset>
            <legend className="mb-1 block text-sm font-medium text-zanix-ink">
                {t("Billed")}
            </legend>
            <div className="flex gap-4 text-sm">
                {(["monthly", "yearly"] as const).map((c) => (
                    <label key={c} className="inline-flex items-center gap-1.5">
                        <input
                            type="radio"
                            className="accent-zanix-red"
                            checked={value === c}
                            onChange={() => onChange(c)}
                        />
                        {c === "monthly" ? t("Monthly") : t("Yearly")}
                    </label>
                ))}
            </div>
            {error && <p className="mt-1 text-xs text-zanix-red">{error}</p>}
        </fieldset>
    );
}

function Scroll({ children }: { children: ReactNode }) {
    return (
        <div className="max-h-[60vh] space-y-3 overflow-y-auto pe-1">
            {children}
        </div>
    );
}

/** Opens the dialog of one step on one customer. */
export function StepDialog({
    step,
    customer,
    onClose,
}: {
    step: Step;
    customer: Customer;
    onClose: () => void;
}) {
    const { url } = usePage<CustomersProps>().props;
    const base = `${url}/${encodeURIComponent(customer.id)}`;
    switch (step) {
        case "plan":
            return (
                <PlanDialog
                    customer={customer}
                    url={`${base}/plan`}
                    onClose={onClose}
                />
            );
        case "extendTrial":
            return (
                <TrialDialog
                    customer={customer}
                    url={`${base}/extend-trial`}
                    onClose={onClose}
                />
            );
        case "payment":
            return (
                <PaymentDialog
                    customer={customer}
                    url={`${base}/payment`}
                    onClose={onClose}
                />
            );
        case "suspend":
            return (
                <SuspendDialog
                    customer={customer}
                    url={`${base}/suspend`}
                    onClose={onClose}
                />
            );
        case "delete":
            return (
                <DeleteCustomerDialog
                    customer={customer}
                    url={base}
                    onClose={onClose}
                />
            );
        default:
            return (
                <ConfirmDialog
                    step={step}
                    customer={customer}
                    base={base}
                    onClose={onClose}
                />
            );
    }
}

function PlanDialog({
    customer,
    url,
    onClose,
}: {
    customer: Customer;
    url: string;
    onClose: () => void;
}) {
    const t = useT();
    const { plans } = usePage<CustomersProps>().props;
    const form = useForm({
        plan_id: customer.defaults.plan_id,
        billing_cycle: customer.defaults.billing_cycle,
    });
    const e = form.errors as Record<string, string | undefined>;
    return (
        <Dialog
            title={t("Change the plan of :customer", {
                customer: customer.name,
            })}
            yes={t("Change plan")}
            busy={form.processing}
            onNo={onClose}
            onYes={() =>
                form.post(url, { preserveScroll: true, onSuccess: onClose })
            }
        >
            <Problem text={e.status} />
            <div className="space-y-3">
                <Field label={t("Plan")} required error={e.plan_id}>
                    {(id, invalid) => (
                        <Select
                            id={id}
                            value={form.data.plan_id}
                            options={plans}
                            empty=""
                            invalid={invalid}
                            onChange={(v) => form.setData("plan_id", v)}
                        />
                    )}
                </Field>
                <Cycle
                    value={form.data.billing_cycle}
                    onChange={(v) => form.setData("billing_cycle", v)}
                    error={e.billing_cycle}
                />
            </div>
        </Dialog>
    );
}

function TrialDialog({
    customer,
    url,
    onClose,
}: {
    customer: Customer;
    url: string;
    onClose: () => void;
}) {
    const t = useT();
    const form = useForm({ days: "7" });
    const e = form.errors as Record<string, string | undefined>;
    return (
        <Dialog
            title={t("Extend the trial of :customer", {
                customer: customer.name,
            })}
            yes={t("Extend trial")}
            busy={form.processing}
            onNo={onClose}
            onYes={() =>
                form.post(url, { preserveScroll: true, onSuccess: onClose })
            }
        >
            <Problem text={e.status} />
            <Field
                label={t("Days")}
                required
                error={e.days}
                help={t(
                    "1 to 90 days, added to the end of the trial (or to today, if it has ended).",
                )}
            >
                {(id, invalid) => (
                    <input
                        id={id}
                        type="number"
                        min={1}
                        max={90}
                        step={1}
                        dir="ltr"
                        className={invalidLook(invalid)}
                        value={form.data.days}
                        onChange={(x) => form.setData("days", x.target.value)}
                        autoFocus
                    />
                )}
            </Field>
        </Dialog>
    );
}

function PaymentDialog({
    customer,
    url,
    onClose,
}: {
    customer: Customer;
    url: string;
    onClose: () => void;
}) {
    const t = useT();
    const { gateways } = usePage<CustomersProps>().props;
    const d = customer.defaults.payment;
    const form = useForm({
        amount: d.amount,
        months: String(d.months),
        gateway: d.gateway,
        received_on: d.received_on,
        reference: "",
        note: "",
    });
    const e = form.errors as Record<string, string | undefined>;
    return (
        <Dialog
            title={t("Record a payment from :customer", {
                customer: customer.name,
            })}
            yes={t("Record payment")}
            busy={form.processing}
            onNo={onClose}
            onYes={() =>
                form.post(url, { preserveScroll: true, onSuccess: onClose })
            }
        >
            <Problem text={e.status} />
            <Scroll>
                <div className="grid grid-cols-2 gap-3">
                    <Field label={t("Amount (USD)")} required error={e.amount}>
                        {(id, invalid) => (
                            <input
                                id={id}
                                type="number"
                                min={0.01}
                                step="0.01"
                                dir="ltr"
                                className={invalidLook(invalid)}
                                value={form.data.amount}
                                onChange={(x) =>
                                    form.setData("amount", x.target.value)
                                }
                                autoFocus
                            />
                        )}
                    </Field>
                    <Field
                        label={t("Months it pays for")}
                        required
                        error={e.months}
                    >
                        {(id, invalid) => (
                            <input
                                id={id}
                                type="number"
                                min={1}
                                max={36}
                                step={1}
                                dir="ltr"
                                className={invalidLook(invalid)}
                                value={form.data.months}
                                onChange={(x) =>
                                    form.setData("months", x.target.value)
                                }
                            />
                        )}
                    </Field>
                    <Field label={t("Paid by")} required error={e.gateway}>
                        {(id, invalid) => (
                            <Select
                                id={id}
                                value={form.data.gateway}
                                options={gateways}
                                invalid={invalid}
                                onChange={(v) => form.setData("gateway", v)}
                            />
                        )}
                    </Field>
                    <Field
                        label={t("Received on")}
                        required
                        error={e.received_on}
                    >
                        {(id, invalid) => (
                            <input
                                id={id}
                                type="date"
                                dir="ltr"
                                className={invalidLook(invalid)}
                                value={form.data.received_on}
                                onChange={(x) =>
                                    form.setData("received_on", x.target.value)
                                }
                            />
                        )}
                    </Field>
                </div>
                <Field label={t("Receipt number")} error={e.reference}>
                    {(id, invalid) => (
                        <input
                            id={id}
                            maxLength={140}
                            className={invalidLook(invalid)}
                            value={form.data.reference}
                            onChange={(x) =>
                                form.setData("reference", x.target.value)
                            }
                        />
                    )}
                </Field>
                <Field label={t("Note")} error={e.note}>
                    {(id, invalid) => (
                        <textarea
                            id={id}
                            rows={2}
                            maxLength={500}
                            className={invalidLook(invalid)}
                            value={form.data.note}
                            onChange={(x) =>
                                form.setData("note", x.target.value)
                            }
                        />
                    )}
                </Field>
            </Scroll>
        </Dialog>
    );
}

function SuspendDialog({
    customer,
    url,
    onClose,
}: {
    customer: Customer;
    url: string;
    onClose: () => void;
}) {
    const t = useT();
    const form = useForm({ reason: "" });
    const e = form.errors as Record<string, string | undefined>;
    return (
        <Dialog
            title={t("Suspend :customer?", { customer: customer.name })}
            detail={t(
                "Nobody from the customer can sign in until it is resumed.",
            )}
            yes={t("Suspend")}
            danger
            busy={form.processing}
            onNo={onClose}
            onYes={() =>
                form.post(url, { preserveScroll: true, onSuccess: onClose })
            }
        >
            <Problem text={e.status} />
            <Field
                label={t("Why (shown to the customer)")}
                required
                error={e.reason}
            >
                {(id, invalid) => (
                    <textarea
                        id={id}
                        rows={3}
                        maxLength={255}
                        className={invalidLook(invalid)}
                        value={form.data.reason}
                        onChange={(x) => form.setData("reason", x.target.value)}
                        autoFocus
                    />
                )}
            </Field>
        </Dialog>
    );
}

/** Update now, resume, cancel and undo cancel: a question, then the step. */
function ConfirmDialog({
    step,
    customer,
    base,
    onClose,
}: {
    step: Step;
    customer: Customer;
    base: string;
    onClose: () => void;
}) {
    const t = useT();
    const form = useForm({});
    const e = form.errors as Record<string, string | undefined>;
    const ask = {
        update: {
            title: t("Update :customer now?", { customer: customer.name }),
            detail: t(
                ":customer moves to :version now: a backup first, a minute or two paused, and back as it was if anything fails.",
                { customer: customer.name, version: customer.updateTo ?? "" },
            ),
            yes: t("Update now"),
            path: "update",
            danger: false,
        },
        resume: {
            title: t("Resume :customer?", { customer: customer.name }),
            detail: t("Its people can sign in again."),
            yes: t("Resume"),
            path: "resume",
            danger: false,
        },
        cancel: {
            title: t("Cancel the subscription of :customer?", {
                customer: customer.name,
            }),
            detail: t(
                "The customer can still sign in, see and export everything for 30 days; then the data is deleted (a final backup is kept 90 days).",
            ),
            yes: t("Cancel subscription"),
            path: "cancel",
            danger: true,
        },
        undoCancel: {
            title: t("Undo the cancellation of :customer?", {
                customer: customer.name,
            }),
            detail: t("Its data is kept and it goes on as before."),
            yes: t("Undo cancel"),
            path: "undo-cancel",
            danger: false,
        },
    }[step as "update" | "resume" | "cancel" | "undoCancel"];

    return (
        <Dialog
            title={ask.title}
            detail={ask.detail}
            yes={ask.yes}
            danger={ask.danger}
            busy={form.processing}
            onNo={onClose}
            onYes={() =>
                form.post(`${base}/${ask.path}`, {
                    preserveScroll: true,
                    onSuccess: onClose,
                })
            }
        >
            {e.status && <Problem text={e.status} />}
        </Dialog>
    );
}

function DeleteCustomerDialog({
    customer,
    url,
    onClose,
}: {
    customer: Customer;
    url: string;
    onClose: () => void;
}) {
    const t = useT();
    const form = useForm({ confirm: "" });
    const e = form.errors as Record<string, string | undefined>;
    return (
        <Dialog
            title={t("Delete :customer now?", { customer: customer.name })}
            detail={t(
                "Everything of :customer is deleted now. A final backup is kept 90 days. Type the customer's name to confirm.",
                { customer: customer.name },
            )}
            yes={t("Delete now")}
            danger
            busy={form.processing}
            onNo={onClose}
            onYes={() =>
                form.delete(url, { preserveScroll: true, onSuccess: onClose })
            }
        >
            <Field label={t("Customer name")} required error={e.confirm}>
                {(id, invalid) => (
                    <input
                        id={id}
                        autoComplete="off"
                        className={invalidLook(invalid)}
                        value={form.data.confirm}
                        onChange={(x) =>
                            form.setData("confirm", x.target.value)
                        }
                        autoFocus
                    />
                )}
            </Field>
        </Dialog>
    );
}

/** A new customer made by the Zanix team: their ERP is ready at once, on a trial. */
export function NewCustomerDialog({ onClose }: { onClose: () => void }) {
    const t = useT();
    const { plans, charts, defaultChart, domain, url } =
        usePage<CustomersProps>().props;
    const form = useForm({
        company: "",
        subdomain: "",
        admin_name: "",
        admin_email: "",
        admin_password: "",
        currency: "IQD",
        chart: defaultChart,
        locale: "ckb",
        plan_id: "",
        billing_cycle: "monthly" as "monthly" | "yearly",
    });
    const e = form.errors as Record<string, string | undefined>;
    const set = form.setData as (key: string, value: string) => void;
    const text = (
        name: keyof typeof form.data,
        label: string,
        opts: {
            type?: string;
            help?: string;
            max?: number;
            ltr?: boolean;
        } = {},
    ) => (
        <Field label={label} required error={e[name]} help={opts.help}>
            {(id, invalid) => (
                <input
                    id={id}
                    type={opts.type ?? "text"}
                    dir={opts.ltr ? "ltr" : undefined}
                    maxLength={opts.max}
                    autoComplete={
                        opts.type === "password" ? "new-password" : "off"
                    }
                    className={invalidLook(invalid)}
                    value={form.data[name]}
                    onChange={(x) => set(name, x.target.value)}
                />
            )}
        </Field>
    );

    return (
        <Dialog
            title={t("New customer")}
            detail={t("Their ERP is ready at once, on a free trial.")}
            yes={t("Create customer")}
            busy={form.processing}
            onNo={onClose}
            onYes={() =>
                form.post(url, { preserveScroll: true, onSuccess: onClose })
            }
        >
            <Scroll>
                {text("company", t("Company name"), { max: 140 })}
                <Field
                    label={t("Address")}
                    required
                    error={e.subdomain}
                    help={t("Lowercase letters, digits and dashes.")}
                >
                    {(id, invalid) => (
                        <div className="flex items-center gap-1" dir="ltr">
                            <input
                                id={id}
                                maxLength={63}
                                autoComplete="off"
                                className={invalidLook(invalid)}
                                value={form.data.subdomain}
                                onChange={(x) =>
                                    set("subdomain", x.target.value)
                                }
                            />
                            <span className="shrink-0 text-sm text-zanix-graphite">
                                {domain}
                            </span>
                        </div>
                    )}
                </Field>
                <div className="grid grid-cols-2 gap-3">
                    {text("admin_name", t("Administrator's name"), {
                        max: 140,
                    })}
                    {text("admin_email", t("Administrator's email"), {
                        type: "email",
                        ltr: true,
                    })}
                </div>
                {text("admin_password", t("First password"), {
                    type: "password",
                    ltr: true,
                    help: t(
                        "Give it to the administrator; they change it after signing in.",
                    ),
                })}
                <div className="grid grid-cols-2 gap-3">
                    <Field
                        label={t("Main currency")}
                        required
                        error={e.currency}
                    >
                        {(id, invalid) => (
                            <Select
                                id={id}
                                value={form.data.currency}
                                options={[
                                    { value: "IQD", label: "IQD" },
                                    { value: "USD", label: "USD" },
                                ]}
                                invalid={invalid}
                                onChange={(v) => set("currency", v)}
                            />
                        )}
                    </Field>
                    <Field label={t("Language")} required error={e.locale}>
                        {(id, invalid) => (
                            <Select
                                id={id}
                                value={form.data.locale}
                                options={[
                                    { value: "ckb", label: "کوردی" },
                                    { value: "ar", label: "العربية" },
                                    { value: "en", label: "English" },
                                ]}
                                invalid={invalid}
                                onChange={(v) => set("locale", v)}
                            />
                        )}
                    </Field>
                </div>
                <Field
                    label={t("Chart of accounts")}
                    required
                    error={e.chart}
                    help={charts.find((c) => c.value === form.data.chart)?.help}
                >
                    {(id, invalid) => (
                        <Select
                            id={id}
                            value={form.data.chart}
                            options={charts}
                            invalid={invalid}
                            onChange={(v) => set("chart", v)}
                        />
                    )}
                </Field>
                <Field
                    label={t("Plan")}
                    error={e.plan_id}
                    help={t("Empty: no limits.")}
                >
                    {(id, invalid) => (
                        <Select
                            id={id}
                            value={form.data.plan_id}
                            options={plans}
                            empty=""
                            invalid={invalid}
                            onChange={(v) => set("plan_id", v)}
                        />
                    )}
                </Field>
                <Cycle
                    value={form.data.billing_cycle}
                    onChange={(v) => set("billing_cycle", v)}
                    error={e.billing_cycle}
                />
            </Scroll>
        </Dialog>
    );
}
