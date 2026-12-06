import { Head, router, usePage } from '@inertiajs/react';
import { ArrowDownTrayIcon, TableCellsIcon } from '@heroicons/react/24/outline';
import { useState } from 'react';
import Shell from '../../components/Shell';
import FormField from '../../components/FormField';
import { useT } from '../../lib/i18n';
import type { Field, FieldValue, SharedProps } from '../../lib/types';

type Table = {
    columns: { label: string; numeric: boolean }[];
    rows: { cells: string[]; indent: number; bold: boolean; link: { column: number; url: string } | null }[];
    totals: string[] | null;
    notes: string[];
    subtitle: string | null;
    currency: string | null;
};

type Props = SharedProps & {
    report: { key: string; label: string; description: string };
    fields: Field[];
    values: Record<string, FieldValue>;
    result: Table | null;
    error: string | null;
    classicUrl: string;
};

/** Address values: empty filters stay in the address as empty, so they are not filled with defaults again. */
function query(values: Record<string, FieldValue>): Record<string, string> {
    return Object.fromEntries(Object.entries(values).map(([k, v]) => [k, v === true ? '1' : v === false ? '0' : String(v ?? '')]));
}

/** A fixed report: filters, the table, CSV and PDF (App\Http\Controllers\Next\ReportScreenController). */
export default function ReportShow() {
    const t = useT();
    const { report, fields, values, result, error, classicUrl, locale } = usePage<Props>().props;
    const [busy, setBusy] = useState(false);
    const base = `/next/reports/${report.key}`;

    const change = (field: Field, value: FieldValue) => {
        router.get(base, { ...query({ ...values, [field.name]: value }), ...(field.live ? { changed: field.name } : {}) }, {
            preserveState: true,
            preserveScroll: true,
            replace: true,
            only: ['fields', 'values', 'result', 'error'],
            onStart: () => setBusy(true),
            onFinish: () => setBusy(false),
        });
    };

    const exportUrl = (format: 'csv' | 'pdf', language?: string) =>
        `${base}/export/${format}?${new URLSearchParams({ ...query(values), ...(language ? { locale: language } : {}) })}`;

    return (
        <Shell title={report.label}>
            <Head title={report.label} />
            <div className="mb-4 flex flex-wrap items-start gap-3">
                <p className="flex-1 text-sm text-zanix-graphite">{report.description}</p>
                <a href={exportUrl('csv')} className="inline-flex items-center gap-1.5 rounded-lg border border-zanix-orbit bg-white px-3 py-2 text-sm hover:border-zanix-red">
                    <TableCellsIcon className="size-4" aria-hidden="true" />
                    {t('Export CSV')}
                </a>
                <PdfButton languages={locale.languages} current={locale.code} url={(language) => exportUrl('pdf', language)} />
                <a href={classicUrl} className="px-1 py-2 text-sm text-zanix-graphite underline hover:text-zanix-red">
                    {t('Open in the current interface')}
                </a>
            </div>

            <section aria-label={t('Filters')} className="mb-4 grid gap-4 rounded-2xl border border-zanix-orbit/60 bg-white p-4 sm:grid-cols-2 lg:grid-cols-4">
                {fields
                    .filter((field) => field.visible)
                    .map((field) => (
                        <FormField key={field.name} field={field} onChange={(value) => change(field, value)} searchUrl={`${base}/options/${field.name}`} />
                    ))}
            </section>

            {error ? (
                <div role="alert" className="rounded-xl border border-zanix-red/40 bg-zanix-blush/40 p-4 text-sm text-zanix-deep-red">
                    {error}
                </div>
            ) : (
                result && <ReportTable result={result} busy={busy} />
            )}
        </Shell>
    );
}

function ReportTable({ result, busy }: { result: Table; busy: boolean }) {
    const t = useT();
    const num = (i: number) => result.columns[i]?.numeric;

    return (
        <>
            {result.notes.map((note) => (
                <div key={note} className="mb-3 rounded-xl border border-zanix-orbit/60 bg-white p-3 text-sm text-zanix-graphite">
                    {note}
                </div>
            ))}
            <div className={`rounded-2xl border border-zanix-orbit/60 bg-white transition-opacity ${busy ? 'opacity-50' : ''}`} aria-busy={busy}>
                {(result.subtitle || result.currency) && (
                    <div className="border-b border-zanix-orbit/60 px-4 py-2 text-xs text-zanix-graphite">
                        {[result.subtitle, result.currency && t('Amounts in :currency', { currency: result.currency })].filter(Boolean).join(' · ')}
                    </div>
                )}
                <div className="overflow-x-auto">
                    <table className="w-full text-sm">
                        <thead className="bg-zanix-paper text-xs text-zanix-graphite">
                            <tr>
                                {result.columns.map((c, i) => (
                                    <th key={i} scope="col" className={`whitespace-nowrap px-3 py-2 font-medium ${c.numeric ? 'text-end' : 'text-start'}`}>
                                        {c.label}
                                    </th>
                                ))}
                            </tr>
                        </thead>
                        <tbody>
                            {result.rows.length === 0 && (
                                <tr>
                                    <td colSpan={result.columns.length} className="px-3 py-8 text-center text-zanix-graphite">
                                        {t('Nothing to show for these filters.')}
                                    </td>
                                </tr>
                            )}
                            {result.rows.map((row, r) => (
                                <tr key={r} className={`border-t border-zanix-orbit/40 ${row.bold ? 'font-semibold' : ''}`}>
                                    {row.cells.map((text, i) => (
                                        <td
                                            key={i}
                                            className={`px-3 py-1.5 ${num(i) ? 'whitespace-nowrap text-end tabular-nums' : ''} ${num(i) && text.startsWith('-') ? 'text-zanix-red' : ''}`}
                                            style={i === 0 && row.indent ? { paddingInlineStart: `${0.75 + row.indent * 1.1}rem` } : undefined}
                                        >
                                            {row.link?.column === i ? (
                                                <a href={row.link.url} className="text-zanix-red underline-offset-2 hover:underline">
                                                    {text}
                                                </a>
                                            ) : (
                                                text
                                            )}
                                        </td>
                                    ))}
                                </tr>
                            ))}
                        </tbody>
                        {result.totals && (
                            <tfoot className="border-t-2 border-zanix-orbit font-semibold">
                                <tr>
                                    {result.totals.map((text, i) => (
                                        <td key={i} className={`px-3 py-2 ${num(i) ? 'whitespace-nowrap text-end tabular-nums' : ''}`}>
                                            {text}
                                        </td>
                                    ))}
                                </tr>
                            </tfoot>
                        )}
                    </table>
                </div>
            </div>
        </>
    );
}

/** Any report prints in any of the company's languages (spec §4.6). */
function PdfButton({ languages, current, url }: { languages: { code: string; name: string }[]; current: string; url: (language: string) => string }) {
    const t = useT();
    const [language, setLanguage] = useState(current);

    return (
        <details className="relative">
            <summary className="inline-flex cursor-pointer list-none items-center gap-1.5 rounded-lg border border-zanix-orbit bg-white px-3 py-2 text-sm hover:border-zanix-red">
                <ArrowDownTrayIcon className="size-4" aria-hidden="true" />
                {t('Download PDF')}
            </summary>
            <div className="absolute end-0 z-20 mt-1 w-64 rounded-xl border border-zanix-orbit bg-white p-3 shadow-lg">
                <label htmlFor="pdf-language" className="mb-1 block text-sm font-medium">
                    {t('Print language')}
                </label>
                <select id="pdf-language" className="mb-2 block w-full rounded-lg border border-zanix-orbit px-2 py-1.5 text-sm" value={language} onChange={(e) => setLanguage(e.target.value)}>
                    {languages.map((l) => (
                        <option key={l.code} value={l.code}>
                            {l.name}
                        </option>
                    ))}
                </select>
                <p className="mb-3 text-xs text-zanix-graphite">{t('Headings print in this language; account names print as they are in the chart.')}</p>
                <a href={url(language)} className="block rounded-lg bg-zanix-red px-3 py-2 text-center text-sm font-medium text-white hover:bg-zanix-deep-red">
                    {t('Download')}
                </a>
            </div>
        </details>
    );
}
