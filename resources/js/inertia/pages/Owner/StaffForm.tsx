import { Head, useForm, usePage } from "@inertiajs/react";
import { EyeIcon, EyeSlashIcon } from "@heroicons/react/24/outline";
import { useState, type FormEvent } from "react";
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
    email: string;
    password: string;
    role: string;
    is_active: boolean;
};
type Props = SharedProps & {
    member: (Omit<Values, "password"> & { id: number }) | null;
    roles: Option[];
    saveUrl: string;
    listUrl: string;
};

/** A staff member of the owner portal: who they are, their role, and whether they can sign in (spec §8.7). */
export default function StaffForm() {
    const t = useT();
    const { member, roles, saveUrl, listUrl } = usePage<Props>().props;
    const form = useForm<Values>({
        name: member?.name ?? "",
        email: member?.email ?? "",
        password: "",
        role: member?.role ?? "support",
        is_active: member?.is_active ?? true,
    });
    const [shown, setShown] = useState(false);
    const e = form.errors as Record<string, string | undefined>;
    const title = member ? member.name : t("New staff member");

    const save = (ev: FormEvent) => {
        ev.preventDefault();
        const options = {
            preserveScroll: true,
            onSuccess: () => form.reset("password"),
        };
        if (member) form.put(saveUrl, options);
        else form.post(saveUrl, options);
    };

    return (
        <Shell title={title}>
            <Head title={title} />
            <form onSubmit={save} className="space-y-4">
                <Card>
                    <div className="grid gap-4 sm:grid-cols-2">
                        <Field label={t("Name")} required error={e.name}>
                            {(id, invalid) => (
                                <input
                                    id={id}
                                    maxLength={140}
                                    autoComplete="off"
                                    className={`${control} ${invalid ? "border-zanix-red" : ""}`}
                                    value={form.data.name}
                                    onChange={(ev) =>
                                        form.setData("name", ev.target.value)
                                    }
                                />
                            )}
                        </Field>
                        <Field label={t("Email")} required error={e.email}>
                            {(id, invalid) => (
                                <input
                                    id={id}
                                    type="email"
                                    dir="ltr"
                                    autoComplete="off"
                                    className={`${control} ${invalid ? "border-zanix-red" : ""}`}
                                    value={form.data.email}
                                    onChange={(ev) =>
                                        form.setData("email", ev.target.value)
                                    }
                                />
                            )}
                        </Field>
                        <Field
                            label={t("Password")}
                            required={!member}
                            help={
                                member
                                    ? t(
                                          "Leave empty to keep the current password. At least 12 characters.",
                                      )
                                    : t(
                                          "At least 12 characters. They set up two-factor sign-in the first time.",
                                      )
                            }
                            error={e.password}
                        >
                            {(id, invalid) => (
                                <div className="relative" dir="ltr">
                                    <input
                                        id={id}
                                        type={shown ? "text" : "password"}
                                        autoComplete="new-password"
                                        className={`${control} pe-9 ${invalid ? "border-zanix-red" : ""}`}
                                        value={form.data.password}
                                        onChange={(ev) =>
                                            form.setData(
                                                "password",
                                                ev.target.value,
                                            )
                                        }
                                    />
                                    <button
                                        type="button"
                                        className="absolute end-2 top-2 text-zanix-graphite hover:text-zanix-ink"
                                        aria-label={
                                            shown
                                                ? t("Hide password")
                                                : t("Show password")
                                        }
                                        onClick={() => setShown(!shown)}
                                    >
                                        {shown ? (
                                            <EyeSlashIcon
                                                className="size-4"
                                                aria-hidden="true"
                                            />
                                        ) : (
                                            <EyeIcon
                                                className="size-4"
                                                aria-hidden="true"
                                            />
                                        )}
                                    </button>
                                </div>
                            )}
                        </Field>
                        <fieldset>
                            <legend className="mb-1 block text-sm font-medium text-zanix-ink">
                                {t("Role")}
                                <span className="ms-0.5 text-zanix-red">*</span>
                            </legend>
                            <div className="space-y-1.5 text-sm">
                                {roles.map((r) => (
                                    <label
                                        key={r.value}
                                        className="flex items-start gap-2"
                                    >
                                        <input
                                            type="radio"
                                            name="role"
                                            className="mt-0.5 accent-zanix-red"
                                            checked={form.data.role === r.value}
                                            onChange={() =>
                                                form.setData("role", r.value)
                                            }
                                        />
                                        {r.label}
                                    </label>
                                ))}
                            </div>
                            {e.role && (
                                <p
                                    className="mt-1 text-xs text-zanix-red"
                                    role="alert"
                                >
                                    {e.role}
                                </p>
                            )}
                        </fieldset>
                        <Check
                            label={t("Can sign in")}
                            checked={form.data.is_active}
                            error={e.is_active}
                            onChange={(on) => form.setData("is_active", on)}
                        />
                    </div>
                </Card>
                <FormBar busy={form.processing} listUrl={listUrl} />
            </form>
        </Shell>
    );
}
