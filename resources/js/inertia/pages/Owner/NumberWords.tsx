import { Head, router, useForm, usePage } from "@inertiajs/react";
import { PlusIcon, TrashIcon } from "@heroicons/react/24/outline";
import { useEffect, useRef, useState, type FormEvent } from "react";
import Shell from "../../components/Shell";
import { Button } from "../../components/ui";
import { Card, Check, Field, Select, control } from "../../components/settings";
import { useT } from "../../lib/i18n";
import type { Option, SharedProps } from "../../lib/types";

type Forms = { one: string; two: string; few: string; many: string };
type Scale = "thousand" | "million" | "billion";
type CurrencyNames = { code: string; major: Forms; minor: Forms };
type Values = {
    ones: string[];
    tens: string[];
    hundreds: string[];
    tens_first: boolean;
    tens_joiner: string;
    hundreds_joiner: string;
    scale_joiner: string;
    scales: Record<Scale, Forms>;
    amount_template: string;
    minor_template: string;
    currencies: CurrencyNames[];
};
type Sample = { number: string; words: string | null };
type Props = SharedProps & {
    locale: string;
    dir: "ltr" | "rtl";
    languages: Option[];
    values: Values;
    preview: Sample[];
    currencies: string[];
    pageUrl: string;
    previewUrl: string;
    saveUrl: string;
};

const emptyForms = (): Forms => ({ one: "", two: "", few: "", many: "" });

/**
 * How a language says amounts in words, for "total in words" on prints
 * (spec §4.6). People write the words; Zanix builds the sentences.
 */
export default function NumberWords() {
    const t = useT();
    const {
        locale,
        dir,
        languages,
        values,
        preview: firstPreview,
        currencies,
        pageUrl,
        previewUrl,
        saveUrl,
    } = usePage<Props>().props;
    const form = useForm<Values>(values);
    const e = form.errors as Record<string, string | undefined>;
    const title = t("Amounts in words");
    const preview = usePreview(previewUrl, form.data, firstPreview);

    const save = (ev: FormEvent) => {
        ev.preventDefault();
        form.put(saveUrl, { preserveScroll: true });
    };
    const update = (change: (d: Values) => void) =>
        form.setData((d) => {
            const next = structuredClone(d);
            change(next);
            return next;
        });

    const input = (
        id: string,
        value: string,
        onChange: (v: string) => void,
        invalid = false,
    ) => (
        <input
            id={id}
            dir={dir}
            className={`${control} ${invalid ? "border-zanix-red" : ""}`}
            value={value}
            onChange={(ev) => onChange(ev.target.value)}
        />
    );
    const word = (
        group: "ones" | "tens" | "hundreds",
        i: number,
        label: string,
        help?: string,
    ) => (
        <Field
            key={`${group}.${i}`}
            label={label}
            required
            help={help}
            error={e[`${group}.${i}`]}
        >
            {(id, invalid) =>
                input(
                    id,
                    form.data[group][i] ?? "",
                    (v) => update((d) => void (d[group][i] = v)),
                    invalid,
                )
            }
        </Field>
    );
    const text = (
        name:
            | "tens_joiner"
            | "hundreds_joiner"
            | "scale_joiner"
            | "amount_template"
            | "minor_template",
        label: string,
        props: { required?: boolean; help?: string } = {},
    ) => (
        <Field label={label} error={e[name]} {...props}>
            {(id, invalid) =>
                input(
                    id,
                    form.data[name],
                    (v) => form.setData(name, v),
                    invalid,
                )
            }
        </Field>
    );
    const forms = (
        path: string,
        value: Forms,
        onChange: (key: keyof Forms, v: string) => void,
    ) => (
        <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
            {(
                [
                    ["one", t("Exactly 1")],
                    ["two", t("Exactly 2 (optional)")],
                    ["few", t("3 to 10 (optional)")],
                    ["many", t("Other counts")],
                ] as const
            ).map(([key, label]) => (
                <Field key={key} label={label} error={e[`${path}.${key}`]}>
                    {(id, invalid) =>
                        input(id, value[key], (v) => onChange(key, v), invalid)
                    }
                </Field>
            ))}
        </div>
    );
    const codes: Option[] = currencies.map((c) => ({ value: c, label: c }));

    return (
        <Shell title={title}>
            <Head title={title} />
            <p className="-mt-2 mb-4 text-sm text-zanix-graphite">
                {t(
                    'How each language says amounts, for "total in words" on invoices, payments and cheques. Fill in the words; Zanix builds the sentences.',
                )}
            </p>
            <div className="mb-4 max-w-xs">
                <Field label={t("Language")}>
                    {(id) => (
                        <Select
                            id={id}
                            value={locale}
                            options={languages}
                            onChange={(code) =>
                                router.get(pageUrl, { locale: code })
                            }
                        />
                    )}
                </Field>
            </div>
            <form onSubmit={save} className="space-y-4">
                <Card title={t("Preview")}>
                    <ul
                        className="flex flex-wrap gap-x-4 gap-y-1 text-sm"
                        aria-live="polite"
                    >
                        {preview.map((s) => (
                            <li key={s.number}>
                                <span dir="ltr" className="tabular-nums">
                                    {s.number}
                                </span>
                                {" → "}
                                <span dir={dir}>{s.words ?? "…"}</span>
                            </li>
                        ))}
                    </ul>
                </Card>
                <details
                    open
                    className="rounded-2xl border border-zanix-orbit/60 bg-white p-5"
                >
                    <summary className="cursor-pointer text-base font-semibold text-zanix-ink">
                        {t("Numbers")}
                    </summary>
                    <div className="mt-4 space-y-6">
                        <div className="grid gap-4 sm:grid-cols-3 lg:grid-cols-5">
                            {Array.from({ length: 20 }, (_, n) =>
                                word("ones", n, String(n)),
                            )}
                        </div>
                        <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                            {Array.from({ length: 8 }, (_, i) =>
                                word("tens", i, String((i + 2) * 10)),
                            )}
                        </div>
                        <div className="grid gap-4 sm:grid-cols-3">
                            {Array.from({ length: 9 }, (_, i) =>
                                word(
                                    "hundreds",
                                    i,
                                    String((i + 1) * 100),
                                    i === 0
                                        ? t(
                                              'Write the whole word as said alone, e.g. "one hundred" or «مائة».',
                                          )
                                        : undefined,
                                ),
                            )}
                        </div>
                    </div>
                </details>
                <Card
                    title={t("Joining words")}
                    description={t(
                        'Include spaces where they belong, for example " و " or " and ".',
                    )}
                >
                    <div className="grid gap-4 sm:grid-cols-2">
                        <Check
                            label={t(
                                "Tens before ones (twenty-one); off for ones before tens (واحد وعشرون)",
                            )}
                            checked={form.data.tens_first}
                            error={e.tens_first}
                            onChange={(on) => form.setData("tens_first", on)}
                        />
                        {text("tens_joiner", t("Between tens and ones"))}
                        {text("hundreds_joiner", t("After hundreds"))}
                        {text(
                            "scale_joiner",
                            t("Between thousands, millions …"),
                        )}
                    </div>
                </Card>
                <Card
                    title={t("Thousand, million, billion")}
                    description={t(
                        'Optional forms are for languages like Arabic (ألف، ألفان، آلاف). Leave them empty to use "<number> <other counts>".',
                    )}
                >
                    <div className="space-y-4">
                        {(
                            [
                                ["thousand", t("Thousand")],
                                ["million", t("Million")],
                                ["billion", t("Billion")],
                            ] as const
                        ).map(([scale, label]) => (
                            <div key={scale}>
                                <h3 className="mb-2 text-sm font-semibold text-zanix-ink">
                                    {label}
                                </h3>
                                {forms(
                                    `scales.${scale}`,
                                    form.data.scales[scale],
                                    (key, v) =>
                                        update(
                                            (d) =>
                                                void (d.scales[scale][key] = v),
                                        ),
                                )}
                            </div>
                        ))}
                    </div>
                </Card>
                <Card title={t("Amounts")}>
                    <div className="grid gap-4 sm:grid-cols-2">
                        {text("amount_template", t("Whole sentence"), {
                            required: true,
                            help: t(
                                ':amount is the amount with its currency, e.g. ":amount only" or «فقط :amount لا غير».',
                            ),
                        })}
                        {text("minor_template", t("With fils or cents"), {
                            required: true,
                            help: t(
                                ':major and :minor, e.g. ":major and :minor".',
                            ),
                        })}
                    </div>
                    <h3 className="mt-6 mb-2 text-sm font-semibold text-zanix-ink">
                        {t("Currency names")}
                    </h3>
                    <div className="space-y-4">
                        {form.data.currencies.map((c, i) => (
                            <div
                                key={i}
                                className="space-y-4 rounded-xl border border-zanix-orbit/60 p-4"
                            >
                                <div className="flex items-end gap-2">
                                    <div className="w-40">
                                        <Field
                                            label={t("Currency")}
                                            required
                                            error={e[`currencies.${i}.code`]}
                                        >
                                            {(id, invalid) => (
                                                <Select
                                                    id={id}
                                                    value={c.code}
                                                    options={codes}
                                                    empty=""
                                                    invalid={invalid}
                                                    onChange={(v) =>
                                                        update(
                                                            (d) =>
                                                                void (d.currencies[
                                                                    i
                                                                ].code = v),
                                                        )
                                                    }
                                                />
                                            )}
                                        </Field>
                                    </div>
                                    <button
                                        type="button"
                                        className="ms-auto rounded-lg p-2 text-zanix-graphite hover:text-zanix-red"
                                        aria-label={t("Remove :name", {
                                            name: c.code || t("Currency"),
                                        })}
                                        onClick={() =>
                                            update(
                                                (d) =>
                                                    void d.currencies.splice(
                                                        i,
                                                        1,
                                                    ),
                                            )
                                        }
                                    >
                                        <TrashIcon
                                            className="size-5"
                                            aria-hidden="true"
                                        />
                                    </button>
                                </div>
                                <div>
                                    <h4 className="mb-2 text-sm font-medium text-zanix-ink">
                                        {t("Main unit (dinar, dollar)")}
                                    </h4>
                                    {forms(
                                        `currencies.${i}.major`,
                                        c.major,
                                        (key, v) =>
                                            update(
                                                (d) =>
                                                    void (d.currencies[i].major[
                                                        key
                                                    ] = v),
                                            ),
                                    )}
                                </div>
                                <div>
                                    <h4 className="mb-2 text-sm font-medium text-zanix-ink">
                                        {t("Small unit (fils, cent)")}
                                    </h4>
                                    {forms(
                                        `currencies.${i}.minor`,
                                        c.minor,
                                        (key, v) =>
                                            update(
                                                (d) =>
                                                    void (d.currencies[i].minor[
                                                        key
                                                    ] = v),
                                            ),
                                    )}
                                </div>
                            </div>
                        ))}
                        <Button
                            onClick={() =>
                                update(
                                    (d) =>
                                        void d.currencies.push({
                                            code: "",
                                            major: emptyForms(),
                                            minor: emptyForms(),
                                        }),
                                )
                            }
                        >
                            <span className="inline-flex items-center gap-1.5">
                                <PlusIcon
                                    className="size-4"
                                    aria-hidden="true"
                                />
                                {t("Add currency")}
                            </span>
                        </Button>
                    </div>
                </Card>
                <div className="sticky bottom-0 mt-6 flex flex-wrap items-center gap-2 border-t border-zanix-orbit/60 bg-zanix-paper/90 py-3 backdrop-blur">
                    <Button
                        tone="primary"
                        type="submit"
                        disabled={form.processing}
                    >
                        {t("Save")}
                    </Button>
                </div>
            </form>
        </Shell>
    );
}

/**
 * The sample numbers in words from the unsaved form: asked of the server a
 * moment after the number words change, so it says them exactly as prints will.
 */
function usePreview(url: string, data: Values, first: Sample[]): Sample[] {
    const [samples, setSamples] = useState(first);
    const words = JSON.stringify({
        ones: data.ones,
        tens: data.tens,
        hundreds: data.hundreds,
        tens_first: data.tens_first,
        tens_joiner: data.tens_joiner,
        hundreds_joiner: data.hundreds_joiner,
        scale_joiner: data.scale_joiner,
        scales: data.scales,
    });
    const shown = useRef(words);

    useEffect(() => setSamples(first), [first]);
    useEffect(() => {
        if (words === shown.current) return;
        const ctrl = new AbortController();
        const timer = setTimeout(() => {
            const csrf =
                document.querySelector<HTMLMetaElement>(
                    'meta[name="csrf-token"]',
                )?.content ?? "";
            fetch(url, {
                method: "POST",
                headers: {
                    "Content-Type": "application/json",
                    Accept: "application/json",
                    "X-CSRF-TOKEN": csrf,
                },
                body: words,
                signal: ctrl.signal,
            })
                .then((r) => (r.ok ? r.json() : null))
                .then((body: { preview: Sample[] } | null) => {
                    if (!body) return;
                    shown.current = words;
                    setSamples(body.preview);
                })
                .catch(() => undefined);
        }, 400);
        return () => {
            clearTimeout(timer);
            ctrl.abort();
        };
    }, [url, words]);

    return samples;
}
