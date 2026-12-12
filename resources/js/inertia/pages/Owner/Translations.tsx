import { Head, router, usePage } from "@inertiajs/react";
import { CheckIcon } from "@heroicons/react/24/outline";
import { useEffect, useId, useRef, useState, type ReactNode } from "react";
import Shell from "../../components/Shell";
import { Button } from "../../components/ui";
import {
    Cell,
    Row,
    SearchBox,
    Select,
    Table,
    Toolbar,
    control,
    type PagedList,
} from "../../components/settings";
import { useT } from "../../lib/i18n";
import type { Option, SharedProps } from "../../lib/types";

type Status = "missing" | "outdated" | "file" | "done";
type Str = {
    id: number;
    source: string;
    description: string | null;
    value: string;
    status: Status;
};
type Filters = {
    status: string;
    part: string;
    search: string;
    perPage: number;
};
type Props = SharedProps & {
    locale: string;
    languages: Option[];
    languageName: string;
    dir: "ltr" | "rtl";
    coverage: string;
    filters: Filters;
    pageSizes: number[];
    statusOptions: Option[];
    partOptions: Option[];
    statusLabels: Record<Status, string>;
    strings: PagedList<Str>;
    url: string;
};

/**
 * The translation editor (spec §4.3): people write each language of the product,
 * shared by all customers; never machine-translated (spec §2). A translation is
 * saved as you leave its box; the list stays as it is until you change a filter
 * or the page, so a string just translated doesn't vanish under the cursor.
 */
export default function Translations() {
    const t = useT();
    const props = usePage<Props>().props;
    const { locale, languages, filters, strings, statusOptions, partOptions } =
        props;
    const [coverage, setCoverage] = useState(props.coverage);
    const [q, setQ] = useState(filters.search);
    const first = useRef(true);
    const languageId = useId();
    const statusId = useId();
    const partId = useId();

    useEffect(() => setCoverage(props.coverage), [props.coverage]);

    const reload = (change: Partial<Filters & { locale: string }>) => {
        const next = { locale, ...filters, search: q.trim(), ...change };
        router.get(
            props.url,
            {
                locale: next.locale,
                status: next.status,
                ...(next.part !== "all" ? { part: next.part } : {}),
                ...(next.search ? { search: next.search } : {}),
                ...(next.perPage !== props.pageSizes[0]
                    ? { per_page: next.perPage }
                    : {}),
            },
            { preserveState: true, replace: true },
        );
    };

    useEffect(() => {
        if (first.current) {
            first.current = false;
            return;
        }
        const timer = setTimeout(() => reload({ search: q.trim() }), 350);
        return () => clearTimeout(timer);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [q]);

    return (
        <Shell title={t("Translations")}>
            <Head title={t("Translations")} />
            <p className="mb-4 text-sm text-zanix-graphite">{coverage}</p>
            <div className="mb-4 flex flex-wrap items-end gap-3">
                <Labelled id={languageId} label={t("Language")} width="w-48">
                    <Select
                        id={languageId}
                        value={locale}
                        options={languages}
                        onChange={(v) => reload({ locale: v })}
                    />
                </Labelled>
                <Labelled id={statusId} label={t("Status")} width="w-40">
                    <Select
                        id={statusId}
                        value={filters.status}
                        options={statusOptions}
                        onChange={(v) => reload({ status: v })}
                    />
                </Labelled>
                <Labelled
                    id={partId}
                    label={t("Part of the product")}
                    width="w-64"
                >
                    <Select
                        id={partId}
                        value={filters.part}
                        options={partOptions}
                        onChange={(v) => reload({ part: v })}
                    />
                </Labelled>
            </div>
            <Toolbar>
                <SearchBox
                    value={q}
                    onChange={setQ}
                    label={t("Search by English text")}
                />
            </Toolbar>
            <Table
                head={[t("English"), props.languageName, t("Status")]}
                empty={
                    strings.rows.length === 0 &&
                    t("Nothing matches this search or these filters.")
                }
            >
                {strings.rows.map((s) => (
                    <TranslationRow
                        key={`${locale}:${s.id}:${s.status}:${s.value}`}
                        str={s}
                        onCoverage={setCoverage}
                    />
                ))}
            </Table>
            <Pager
                list={strings}
                perPage={filters.perPage}
                pageSizes={props.pageSizes}
                onSize={(size) => reload({ perPage: size })}
            />
        </Shell>
    );
}

function Labelled({
    id,
    label,
    width,
    children,
}: {
    id: string;
    label: string;
    width: string;
    children: ReactNode;
}) {
    return (
        <div className={width}>
            <label
                htmlFor={id}
                className="mb-1 block text-sm font-medium text-zanix-ink"
            >
                {label}
            </label>
            {children}
        </div>
    );
}

const tones: Record<Status, string> = {
    missing: "bg-zanix-blush/40 text-zanix-red",
    outdated: "bg-amber-50 text-amber-800",
    file: "bg-zanix-paper text-zanix-graphite",
    done: "bg-green-50 text-green-800",
};

/** One string: saved as you leave the box (or press Enter); an error says why and keeps what you typed. */
function TranslationRow({
    str,
    onCoverage,
}: {
    str: Str;
    onCoverage: (coverage: string) => void;
}) {
    const t = useT();
    const { locale, dir, languageName, statusLabels, url } =
        usePage<Props>().props;
    const [value, setValue] = useState(str.value);
    const [saved, setSaved] = useState(str.value);
    const [status, setStatus] = useState<Status>(str.status);
    const [state, setState] = useState<"idle" | "saving" | "saved">("idle");
    const [error, setError] = useState<string | null>(null);

    const save = async () => {
        if (value.trim() === saved || state === "saving") return;
        setState("saving");
        setError(null);
        const csrf =
            document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')
                ?.content ?? "";
        try {
            const res = await fetch(`${url}/${str.id}`, {
                method: "PUT",
                headers: {
                    "Content-Type": "application/json",
                    Accept: "application/json",
                    "X-CSRF-TOKEN": csrf,
                },
                body: JSON.stringify({ locale, value }),
            });
            const body = await res.json().catch(() => ({}));
            if (!res.ok) {
                setState("idle");
                setError(
                    body.errors?.value?.[0] ??
                        body.errors?.locale?.[0] ??
                        body.message ??
                        t("Not saved. Check your connection and try again."),
                );
                return;
            }
            setValue(body.value);
            setSaved(body.value);
            setStatus(body.status);
            onCoverage(body.coverage);
            setState("saved");
        } catch {
            setState("idle");
            setError(t("Not saved. Check your connection and try again."));
        }
    };

    return (
        <Row>
            <Cell className="w-2/5">
                <span className="font-medium text-zanix-ink">{str.source}</span>
                {str.description && (
                    <span
                        dir="ltr"
                        className="mt-0.5 block text-xs text-zanix-graphite"
                    >
                        {str.description}
                    </span>
                )}
            </Cell>
            <Cell className="min-w-64">
                <div className="relative">
                    <input
                        aria-label={t(":label in :language", {
                            label: str.source,
                            language: languageName,
                        })}
                        aria-invalid={!!error}
                        dir={dir}
                        value={value}
                        onChange={(e) => {
                            setValue(e.target.value);
                            setState("idle");
                        }}
                        onBlur={save}
                        onKeyDown={(e) =>
                            e.key === "Enter" &&
                            (e.target as HTMLInputElement).blur()
                        }
                        className={`${control} pe-8 ${error ? "border-zanix-red" : ""}`}
                    />
                    {state === "saved" && (
                        <CheckIcon
                            className="absolute end-2 top-2.5 size-4 text-green-700"
                            aria-label={t("Saved")}
                        />
                    )}
                </div>
                {error && (
                    <p className="mt-1 text-xs text-zanix-red" role="alert">
                        {error}
                    </p>
                )}
            </Cell>
            <Cell className="whitespace-nowrap">
                <span
                    className={`inline-block rounded-full px-2 py-0.5 text-xs ${tones[status]}`}
                >
                    {statusLabels[status]}
                </span>
            </Cell>
        </Row>
    );
}

/** Previous / next, and how many strings a page shows; the rest of the query stays. */
function Pager({
    list,
    perPage,
    pageSizes,
    onSize,
}: {
    list: PagedList<unknown>;
    perPage: number;
    pageSizes: number[];
    onSize: (size: number) => void;
}) {
    const t = useT();
    if (list.total === 0) return null;
    const go = (page: number) => {
        const url = new URL(window.location.href);
        url.searchParams.set("page", String(page));
        router.get(url.pathname + url.search, {}, { preserveScroll: false });
    };
    return (
        <nav
            aria-label={t("Pages")}
            className="mt-3 flex flex-wrap items-center gap-3 text-sm text-zanix-graphite"
        >
            <span className="flex-1">
                {t("Showing :first to :last of :total", {
                    first: list.from,
                    last: list.to,
                    total: list.total,
                })}
            </span>
            <label className="inline-flex items-center gap-2">
                {t("Per page")}
                <select
                    className="rounded-lg border border-zanix-orbit bg-white px-2 py-1"
                    value={perPage}
                    onChange={(e) => onSize(Number(e.target.value))}
                >
                    {pageSizes.map((size) => (
                        <option key={size} value={size}>
                            {size}
                        </option>
                    ))}
                </select>
            </label>
            <Button disabled={list.page <= 1} onClick={() => go(list.page - 1)}>
                {t("Previous")}
            </Button>
            <Button
                disabled={list.page >= list.lastPage}
                onClick={() => go(list.page + 1)}
            >
                {t("Next")}
            </Button>
        </nav>
    );
}
