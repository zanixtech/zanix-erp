import { Head, useForm, usePage } from "@inertiajs/react";
import type { FormEvent } from "react";
import Shell from "../../components/Shell";
import {
    Card,
    Check,
    Field,
    FormBar,
    control,
} from "../../components/settings";
import { useT } from "../../lib/i18n";
import type { Option, SharedProps } from "../../lib/types";

type Values = {
    name: string;
    sort: string;
    description: string;
    monthly_price: string;
    yearly_price: string;
    max_users: string;
    max_companies: string;
    storage_mb: string;
    modules: string[];
    is_public: boolean;
    is_active: boolean;
};
type Props = SharedProps & {
    plan: (Values & { id: number }) | null;
    modules: Option[];
    saveUrl: string;
    listUrl: string;
};

/** A plan: its name, prices in USD and limits (spec §8.1). */
export default function PlanForm() {
    const t = useT();
    const { plan, modules, saveUrl, listUrl } = usePage<Props>().props;
    const form = useForm<Values>({
        name: plan?.name ?? "",
        sort: plan?.sort ?? "0",
        description: plan?.description ?? "",
        monthly_price: plan?.monthly_price ?? "",
        yearly_price: plan?.yearly_price ?? "",
        max_users: plan?.max_users ?? "",
        max_companies: plan?.max_companies ?? "",
        storage_mb: plan?.storage_mb ?? "1024",
        modules: plan?.modules ?? modules.map((m) => m.value),
        is_public: plan?.is_public ?? true,
        is_active: plan?.is_active ?? true,
    });
    const e = form.errors as Record<string, string | undefined>;
    const title = plan ? plan.name : t("New plan");
    const modulesError =
        e.modules ??
        Object.entries(e).find(([k]) => k.startsWith("modules."))?.[1];

    const save = (ev: FormEvent) => {
        ev.preventDefault();
        if (plan) form.put(saveUrl, { preserveScroll: true });
        else form.post(saveUrl);
    };
    const toggleModule = (value: string, on: boolean) =>
        form.setData(
            "modules",
            on
                ? [...form.data.modules, value]
                : form.data.modules.filter((m) => m !== value),
        );
    const text =
        (
            name: keyof Values,
            props: {
                mode?: "decimal" | "numeric";
                maxLength?: number;
                placeholder?: string;
                prefix?: string;
            } = {},
        ) =>
        (id: string, invalid: boolean) => {
            const input = (
                <input
                    id={id}
                    inputMode={props.mode}
                    dir={props.mode ? "ltr" : undefined}
                    className={`${control} ${invalid ? "border-zanix-red" : ""} ${props.mode ? "tabular-nums" : ""} ${props.prefix ? "ps-7" : ""}`}
                    maxLength={props.maxLength}
                    placeholder={props.placeholder}
                    value={form.data[name] as string}
                    onChange={(ev) => form.setData(name, ev.target.value)}
                />
            );
            return props.prefix ? (
                <div className="relative" dir="ltr">
                    <span className="pointer-events-none absolute start-3 top-2 text-sm text-zanix-graphite">
                        {props.prefix}
                    </span>
                    {input}
                </div>
            ) : (
                input
            );
        };

    return (
        <Shell title={title}>
            <Head title={title} />
            <form onSubmit={save} className="space-y-4">
                <Card>
                    <div className="grid gap-4 sm:grid-cols-2">
                        <Field label={t("Plan name")} required error={e.name}>
                            {text("name", {
                                maxLength: 100,
                                placeholder: t(
                                    "For example Starter, Business, Enterprise",
                                ),
                            })}
                        </Field>
                        <Field label={t("Order on the website")} error={e.sort}>
                            {text("sort", { mode: "numeric" })}
                        </Field>
                        <div className="sm:col-span-2">
                            <Field
                                label={t("Description")}
                                error={e.description}
                            >
                                {(id, invalid) => (
                                    <textarea
                                        id={id}
                                        rows={2}
                                        maxLength={500}
                                        className={`${control} ${invalid ? "border-zanix-red" : ""}`}
                                        value={form.data.description}
                                        onChange={(ev) =>
                                            form.setData(
                                                "description",
                                                ev.target.value,
                                            )
                                        }
                                    />
                                )}
                            </Field>
                        </div>
                    </div>
                </Card>
                <Card title={t("Price (USD)")}>
                    <div className="grid gap-4 sm:grid-cols-2">
                        <Field
                            label={t("Per month")}
                            required
                            error={e.monthly_price}
                        >
                            {text("monthly_price", {
                                mode: "decimal",
                                prefix: "$",
                            })}
                        </Field>
                        <Field
                            label={t("Per year")}
                            required
                            error={e.yearly_price}
                        >
                            {text("yearly_price", {
                                mode: "decimal",
                                prefix: "$",
                            })}
                        </Field>
                    </div>
                </Card>
                <Card title={t("Limits")}>
                    <div className="grid gap-4 sm:grid-cols-3">
                        <Field
                            label={t("Active users")}
                            help={t("Empty: unlimited.")}
                            error={e.max_users}
                        >
                            {text("max_users", { mode: "numeric" })}
                        </Field>
                        <Field
                            label={t("Companies")}
                            help={t("Empty: unlimited.")}
                            error={e.max_companies}
                        >
                            {text("max_companies", { mode: "numeric" })}
                        </Field>
                        <Field
                            label={t("Storage (MB)")}
                            required
                            help={t("For attachments. 1024 MB = 1 GB.")}
                            error={e.storage_mb}
                        >
                            {text("storage_mb", { mode: "numeric" })}
                        </Field>
                    </div>
                    <fieldset className="mt-4">
                        <legend className="mb-2 text-sm font-medium text-zanix-ink">
                            {t("Modules")}
                        </legend>
                        <div className="flex flex-wrap gap-x-5 gap-y-2">
                            {modules.map((m) => (
                                <Check
                                    key={m.value}
                                    label={m.label}
                                    checked={form.data.modules.includes(
                                        m.value,
                                    )}
                                    onChange={(on) => toggleModule(m.value, on)}
                                />
                            ))}
                        </div>
                        {modulesError ? (
                            <p
                                className="mt-1 text-xs text-zanix-red"
                                role="alert"
                            >
                                {modulesError}
                            </p>
                        ) : (
                            <p className="mt-1 text-xs text-zanix-graphite">
                                {t("Setup and Accounting are always included.")}
                            </p>
                        )}
                    </fieldset>
                </Card>
                <Card>
                    <div className="grid gap-4 sm:grid-cols-2">
                        <Check
                            label={t("Shown on the website")}
                            checked={form.data.is_public}
                            error={e.is_public}
                            onChange={(v) => form.setData("is_public", v)}
                        />
                        <Check
                            label={t("Can be chosen")}
                            help={t(
                                "Off: customers already on it keep it; no one new can choose it.",
                            )}
                            checked={form.data.is_active}
                            error={e.is_active}
                            onChange={(v) => form.setData("is_active", v)}
                        />
                    </div>
                </Card>
                <FormBar busy={form.processing} listUrl={listUrl} />
            </form>
        </Shell>
    );
}
