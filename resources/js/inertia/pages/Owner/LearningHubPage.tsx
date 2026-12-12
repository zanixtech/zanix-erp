import { Head, useForm, usePage } from "@inertiajs/react";
import type { FormEvent } from "react";
import Shell from "../../components/Shell";
import {
    Badge,
    Card,
    Field,
    FormBar,
    control,
} from "../../components/settings";
import { useT } from "../../lib/i18n";
import type { SharedProps } from "../../lib/types";

type Values = { title: string; body: string; video: string };
type Props = SharedProps & {
    page: {
        slug: string;
        locale: string;
        language: string;
        dir: "ltr" | "rtl";
        englishTitle: string;
        englishBody: string;
        status: "done" | "outdated" | "missing" | null;
    };
    values: Values;
    saveUrl: string;
    listUrl: string;
};

/** One Learning Hub page in one language (spec §9.2): its translation beside the English, and its video. */
export default function LearningHubPage() {
    const t = useT();
    const { page, values, saveUrl, listUrl } = usePage<Props>().props;
    const form = useForm<Values>(values);
    const e = form.errors as Record<string, string | undefined>;
    const english = page.locale === "en";
    const title = t(":page · :language", {
        page: page.englishTitle,
        language: page.language,
    });

    const save = (ev: FormEvent) => {
        ev.preventDefault();
        form.put(saveUrl, { preserveScroll: true });
    };

    return (
        <Shell title={title}>
            <Head title={title} />
            <form onSubmit={save} className="space-y-4">
                {!english && (
                    <div className="grid gap-4 lg:grid-cols-2">
                        <Card title={t("English")}>
                            <div
                                dir="ltr"
                                className="max-h-[38rem] overflow-auto rounded-lg bg-zanix-paper p-3 text-sm whitespace-pre-wrap"
                            >
                                <p className="font-semibold">
                                    {page.englishTitle}
                                </p>
                                <p className="mt-3">{page.englishBody}</p>
                            </div>
                        </Card>
                        <Card title={page.language}>
                            {page.status === "outdated" && (
                                <p className="mb-3">
                                    <Badge tone="red">
                                        {t(
                                            "The English page changed after this translation was made; some parts may be missing.",
                                        )}
                                    </Badge>
                                </p>
                            )}
                            <div className="space-y-4" dir={page.dir}>
                                <Field label={t("Title")} error={e.title}>
                                    {(id, invalid) => (
                                        <input
                                            id={id}
                                            type="text"
                                            maxLength={200}
                                            className={`${control} ${invalid ? "border-zanix-red" : ""}`}
                                            value={form.data.title}
                                            onChange={(ev) =>
                                                form.setData(
                                                    "title",
                                                    ev.target.value,
                                                )
                                            }
                                        />
                                    )}
                                </Field>
                                <Field
                                    label={t(
                                        "Page (Markdown: ## for headings, - for lists, **bold**)",
                                    )}
                                    error={e.body}
                                >
                                    {(id, invalid) => (
                                        <textarea
                                            id={id}
                                            rows={24}
                                            className={`${control} ${invalid ? "border-zanix-red" : ""}`}
                                            value={form.data.body}
                                            onChange={(ev) =>
                                                form.setData(
                                                    "body",
                                                    ev.target.value,
                                                )
                                            }
                                        />
                                    )}
                                </Field>
                            </div>
                        </Card>
                    </div>
                )}
                <Card>
                    <Field
                        label={t("Video (YouTube or Vimeo link)")}
                        error={e.video}
                    >
                        {(id, invalid) => (
                            <input
                                id={id}
                                type="url"
                                dir="ltr"
                                maxLength={500}
                                placeholder="https://www.youtube.com/watch?v=…"
                                className={`${control} ${invalid ? "border-zanix-red" : ""}`}
                                value={form.data.video}
                                onChange={(ev) =>
                                    form.setData("video", ev.target.value)
                                }
                            />
                        )}
                    </Field>
                </Card>
                <FormBar busy={form.processing} listUrl={listUrl} />
            </form>
        </Shell>
    );
}
