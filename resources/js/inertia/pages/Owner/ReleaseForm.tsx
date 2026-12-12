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
import type { SharedProps } from "../../lib/types";

type Values = { notes: string; is_mandatory: boolean; deadline_at: string };
type Props = SharedProps & {
    release: Values & { id: number; version: string; published: string | null };
    notesHtml: string;
    saveUrl: string;
    listUrl: string;
};

/** A release's notes for customers, and whether it is mandatory (spec §4.8, §8.5). */
export default function ReleaseForm() {
    const t = useT();
    const { release, notesHtml, saveUrl, listUrl } = usePage<Props>().props;
    const form = useForm<Values>({
        notes: release.notes,
        is_mandatory: release.is_mandatory,
        deadline_at: release.deadline_at,
    });
    const e = form.errors as Record<string, string | undefined>;
    const title = t("Zanix :version", { version: release.version });

    const save = (ev: FormEvent) => {
        ev.preventDefault();
        form.put(saveUrl, { preserveScroll: true });
    };

    return (
        <Shell title={title}>
            <Head title={title} />
            <form onSubmit={save} className="space-y-4">
                <Card
                    description={
                        release.published
                            ? t("Published :date.", { date: release.published })
                            : t("Not published yet: customers don't see it.")
                    }
                >
                    <div className="space-y-4">
                        <Field
                            label={t("Release notes (customers see these)")}
                            help={t(
                                "Say what changed in plain words for the people using Zanix. Lists and headings work.",
                            )}
                            error={e.notes}
                        >
                            {(id, invalid) => (
                                <textarea
                                    id={id}
                                    rows={12}
                                    className={`${control} font-mono ${invalid ? "border-zanix-red" : ""}`}
                                    value={form.data.notes}
                                    onChange={(ev) =>
                                        form.setData("notes", ev.target.value)
                                    }
                                />
                            )}
                        </Field>
                        <Check
                            label={t("Mandatory")}
                            help={t(
                                "Mandatory updates are applied automatically at the deadline; until then customers choose when.",
                            )}
                            checked={form.data.is_mandatory}
                            error={e.is_mandatory}
                            onChange={(on) => form.setData("is_mandatory", on)}
                        />
                        {form.data.is_mandatory && (
                            <div className="max-w-xs">
                                <Field
                                    label={t("Deadline")}
                                    required
                                    help={t(
                                        "Customers who haven't updated by then are updated automatically, one at a time.",
                                    )}
                                    error={e.deadline_at}
                                >
                                    {(id, invalid) => (
                                        <input
                                            id={id}
                                            type="datetime-local"
                                            dir="ltr"
                                            className={`${control} tabular-nums ${invalid ? "border-zanix-red" : ""}`}
                                            value={form.data.deadline_at}
                                            onChange={(ev) =>
                                                form.setData(
                                                    "deadline_at",
                                                    ev.target.value,
                                                )
                                            }
                                        />
                                    )}
                                </Field>
                            </div>
                        )}
                    </div>
                </Card>
                <Card
                    title={t("What customers see")}
                    description={t(
                        "The notes as last saved. Save to see your changes here.",
                    )}
                >
                    {notesHtml ? (
                        // Our own release notes: Markdown with HTML escaped on the server.
                        <div
                            className="zx-prose"
                            dangerouslySetInnerHTML={{ __html: notesHtml }}
                        />
                    ) : (
                        <p className="text-sm text-zanix-graphite">
                            {t("Improvements and fixes.")}
                        </p>
                    )}
                </Card>
                <FormBar busy={form.processing} listUrl={listUrl} />
            </form>
        </Shell>
    );
}
