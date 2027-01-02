import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { ArrowDownIcon, BanknotesIcon, TagIcon, ArrowPathIcon, ChevronRightIcon, ArrowUpIcon, EyeSlashIcon, LanguageIcon, PaperAirplaneIcon, InformationCircleIcon, PencilSquareIcon, PlusIcon, PrinterIcon, TrashIcon } from '@heroicons/react/24/outline';
import { Fragment, useCallback, useEffect, useRef, useState, type ReactNode } from 'react';
import Shell from '../../components/Shell';
import DocInput, { type DocValue } from '../../components/DocInput';
import FormField from '../../components/FormField';
import { Button, Dialog } from '../../components/ui';
import { CustomerOverview, type OverviewInfo } from '../../components/CustomerOverview';
import { CustomerNotes, type NotesInfo } from '../../components/CustomerNotes';
import { ActivityLog, Attachments, ImageHeader, Summary, type ActivityInfo, type AttachmentInfo, type ImageInfo, type SummaryInfo } from '../../components/DocumentPanels';
import { EmailDialog, MyFormDialog, PrintDialog, TranslateDialog, WhatsAppDialog, type LanguageInfo, type MyFormInfo, type PrintInfo, type SendInfo } from '../../components/DocumentTools';
import DeliveryNote, { type DeliveryInfo, type DeliveryScreen } from '../../components/DeliveryNote';
import SalesOrder, { type OrderInfo, type OrderScreen } from '../../components/SalesOrder';
import Quotation, { type QuotationInfo, type QuotationScreen } from '../../components/Quotation';
import SalesInvoice, { opened, type InvoiceInfo, type InvoiceScreen } from '../../components/SalesInvoice';
import { withoutFreeLines } from '../../components/SellingParts';
import SalesReturn, { type ReturnInfo, type ReturnScreen } from '../../components/SalesReturn';
import { Choices, optionsOf, type ChoiceSearch } from '../../lib/choices';
import { useT } from '../../lib/i18n';
import { amount, blank } from '../../lib/numbers';
import type { DocFieldDef, Field, FieldValue, FormChoice, FormSection, FormTab, Found, SharedProps } from '../../lib/types';

export type Row = Record<string, DocValue> & { id?: number | null; _key?: string };

/** Each line gets a key of its own, so removing or moving a line never mixes up the others (the server ignores it). */
let lines = 0;
const keyed = (values: Values): Values =>
    Object.fromEntries(Object.entries(values).map(([k, v]) => [k, Array.isArray(v) ? v.map((row) => ({ ...row, _key: `line-${++lines}` })) : v]));
type Translations = Record<string, Record<string, string | null>>;
export type Values = Record<string, DocValue | Row[] | Translations>;
type Extras = {
    image: ImageInfo | null;
    myForm: MyFormInfo;
    languages: LanguageInfo[];
    attachments?: AttachmentInfo;
    activity?: ActivityInfo;
    summary?: SummaryInfo | null;
    overview?: OverviewInfo | null;
    /** A customer's Notes tab. */
    notes?: NotesInfo | null;
    print?: PrintInfo;
    send?: SendInfo;
    repeatUrl?: string | null;
    /** The total's field, currency and words: a viewed document shows its totals as on the printed invoice. */
    totals?: { field: string; currency: string | null; inWords: string | null } | null;
};
type Tool = 'print' | 'email' | 'whatsapp' | 'myForm' | { translate: DocFieldDef };
type Step = { label: string; confirm?: string; detail?: string; yes?: string; /** Runs this button instead (a used item: Disable). */ action?: string; /** It can't be done; the detail says why. */ blocked?: boolean };
type Action = { name: string; label: string; icon: string; primary: boolean; navigate?: boolean; hidden?: boolean; fields: Field[] };

/** The icons a doc type's button may name (DocumentAction::$icon); others show the label alone. */
const actionIcons: Record<string, typeof BanknotesIcon> = { 'heroicon-o-banknotes': BanknotesIcon, 'heroicon-o-tag': TagIcon };

type Props = SharedProps & {
    docType: { name: string; label: string; submittable: boolean; module: string; totalField: string | null };
    document: { id: number; title: string; subtitle: string | null; status: { label: string; color: 'gray' | 'success' | 'danger' } | null; amendedFrom: string | null } | null;
    layout: FormTab[];
    values: Values;
    labels: Record<string, Record<string, string>>;
    editable: boolean;
    steps: Partial<Record<'submit' | 'cancel' | 'amend' | 'delete', Step>>;
    actions: Action[];
    extras: Extras;
    /** The doc type's own design (DocumentController::screen), for the sales invoice, the sales return, the quotation and the sales order; else the generic form. */
    screen: (InvoiceScreen & { name: 'sales_invoice' }) | (ReturnScreen & { name: 'sales_return' }) | (QuotationScreen & { name: 'quotation' }) | (OrderScreen & { name: 'sales_order' }) | (DeliveryScreen & { name: 'delivery_note' }) | null;
    /** Tables a field empties when it changes (DocumentController::clearsOnChange): field => tables. */
    clears: Record<string, string[]>;
    urls: { list: string };
};

const badge = {
    gray: 'bg-zanix-paper text-zanix-graphite ring-zanix-orbit',
    success: 'bg-green-50 text-green-800 ring-green-200',
    danger: 'bg-zanix-blush/40 text-zanix-deep-red ring-zanix-blush',
};

/** The Notes tab stands after the form's own tabs, which count from 0. */
const NOTES_TAB = -2;

/** The tab a document was saved on: the page is made anew after saving, and opens on it again. */
let savedOn: { page: string; tab: number } | null = null;

/** New, edit or read-only form of any doc type (App\Http\Controllers\Next\DocumentFormController). */
export default function DocumentFormPage() {
    const t = useT();
    const { docType, document, layout: fullLayout, values, labels, editable, steps, actions, extras, screen, clears, urls, errors: pageErrors } = usePage<Props>().props;
    // On the designs that sell goods, free lines are made again from what is typed, so a draft's old ones aren't kept beside them.
    const form = useForm<{ values: Values; image: File | null }>(() => ({
        values: keyed(!editable ? values : screen?.name === 'sales_invoice' ? opened(values) : screen?.name === 'quotation' || screen?.name === 'sales_order' || screen?.name === 'delivery_note' ? withoutFreeLines(values) : values),
        image: null,
    }));
    // What the design shows beside the values (stock, what the customer owes …), and whether something was changed since saving.
    const [info, setInfo] = useState<InvoiceInfo | ReturnInfo | QuotationInfo | OrderInfo | DeliveryInfo>((screen?.info ?? {}) as InvoiceInfo | ReturnInfo | QuotationInfo | OrderInfo | DeliveryInfo);
    const [changed, setChanged] = useState(false);
    const [leaving, setLeaving] = useState(false);
    const [tool, setTool] = useState<Tool | null>(() => (new URLSearchParams(window.location.search).get('send') === 'whatsapp' ? 'whatsapp' : null)); // "Remind" on Home opens it ready
    // Questions standing for a few fields (an item's variants): the answer picked, else the one the values say.
    const [picked, setPicked] = useState<Record<string, string>>({});
    const questions = fullLayout.flatMap((tb) => tb.sections.flatMap((s) => s.columns.flat())).filter((f) => f.type === 'choice');
    const answerOf = (field: DocFieldDef) => {
        const options = field.choices ?? [];
        const says = (o: FormChoice) => Object.keys(o.when).length > 0 && Object.entries(o.when).every(([name, filled]) => filled === (!blank(form.data.values[name] as DocValue) && form.data.values[name] !== false));
        return options.find((o) => o.value === picked[field.name]) ?? options.find(says) ?? options.find((o) => Object.keys(o.when).length === 0);
    };
    const hiddenNow = new Set(questions.flatMap((q) => (q.choices ?? []).flatMap((o) => o.shows).filter((name) => !answerOf(q)?.shows.includes(name))));
    // The form as it shows now: without the fields other answers show, and without parts left empty.
    const layout = hiddenNow.size === 0 ? fullLayout : fullLayout.map((tb) => ({
        ...tb,
        sections: tb.sections.map((s) => ({ ...s, columns: s.columns.map((c) => c.filter((f) => !hiddenNow.has(f.name))).filter((c) => c.length > 0) })).filter((s) => s.columns.length > 0),
    }));
    const [sendMenu, setSendMenu] = useState(false);
    // A customer's page opens on "Connections", which stands before the form's own tabs.
    const page = document ? `${docType.name}/${document.id}` : null;
    const [tab, setTab] = useState(savedOn && savedOn.page === page ? savedOn.tab : extras.overview ? -1 : 0);
    useEffect(() => {
        savedOn = null;
    }, []);
    const tabs = [...(extras.overview ? [{ at: -1, label: t('Connections') }] : []), ...layout.map((tb, at) => ({ at, label: tb.label || t('Details') })), ...(extras.notes ? [{ at: NOTES_TAB, label: t('Notes') }] : [])];
    const [asking, setAsking] = useState<{ step: keyof Props['steps'] } | { action: Action } | null>(null);
    // "?do=addPayment" (Receive, in the invoice list): the questions of that button, asked at once. Only this time, so it leaves the address.
    useEffect(() => {
        const address = new URL(window.location.href);
        const wanted = address.searchParams.get('do');
        if (!wanted) return;
        const action = actions.find((a) => a.name === wanted && !a.hidden && a.fields.length > 0);
        if (action) setAsking({ action });
        address.searchParams.delete('do');
        router.replace({ url: address.pathname + address.search, preserveState: true, preserveScroll: true });
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);
    const [stepping, setStepping] = useState(false);
    const base = `/next/d/${docType.name}`;
    const title = document ? document.title : t('New :doctype', { doctype: docType.label });
    const options = { preserveScroll: true, preserveState: 'errors' as const };

    const [fetchedLabels, setFetchedLabels] = useState<Record<string, Record<string, string>>>({});
    // Row links' names: from the page, then the ones the form filled in since.
    // And the ones offered in a row's list, so the opened row names what was just picked in the table.
    const offered = useRef<Record<string, Record<string, string>>>({});
    const rowLabels = Object.fromEntries(
        [...new Set([...Object.keys(labels), ...Object.keys(fetchedLabels), ...Object.keys(offered.current)])].map((k) => [k, { ...offered.current[k], ...labels[k], ...fetchedLabels[k] }]),
    );
    const linkLabel = (name: string, value: unknown) => fetchedLabels[name]?.[String(value ?? '')] ?? labels[name]?.[String(value ?? '')];
    const fetching = new Set(
        layout
            .flatMap((tb) => tb.sections.flatMap((s) => s.columns.flat()))
            .map((f) => f.fetchFrom?.split('.')[0])
            .filter((name): name is string => !!name),
    );

    // Fields the form filled in by itself (a territory's warehouse ...): they follow a new choice; ones the user typed are kept.
    const autoFilled = useRef<Set<string>>(new Set());
    // Only the answer to a field's latest choice is used: an earlier, slower answer would bring the old record's values back.
    const asked = useRef<Record<string, number>>({});

    const set = (name: string, value: DocValue | Row[] | Translations) => {
        setChanged(true);
        form.setData((data) => ({ ...data, values: { ...data.values, [name]: value } }));
        autoFilled.current.delete(name);
        filledByCalc.current.delete(name);
        if (!fetching.has(name)) return;
        const ticket = (asked.current[name] = (asked.current[name] ?? 0) + 1);
        // Fields filled from the chosen record (ERPNext's "fetch from"), e.g. the customer's territory,
        // and the defaults it brings (e.g. its territory's warehouse and discount account).
        const params = new URLSearchParams({ value: value === null || value === undefined ? '' : String(value) });
        const company = form.data.values.company_id;
        if (typeof company === 'string' || typeof company === 'number') params.set('context[company_id]', String(company));
        fetch(`${base}/fetch/${name}?${params}`, { headers: { Accept: 'application/json' } })
            .then((response) => (response.ok ? response.json() : []))
            .then((fetched: { name: string; value: DocValue; label: string | null; default?: boolean }[]) => {
                if (fetched.length === 0 || asked.current[name] !== ticket) return;
                form.setData((data) => {
                    // A default only fills a field that is empty or was filled by the form itself.
                    const typed = (f: { name: string }) => {
                        const current = data.values[f.name];
                        return current !== null && current !== undefined && current !== '' && !autoFilled.current.has(f.name);
                    };
                    const apply = fetched.filter((f) => !f.default || !typed(f));
                    for (const f of apply) if (f.default) autoFilled.current.add(f.name);
                    return { ...data, values: { ...data.values, ...Object.fromEntries(apply.map((f) => [f.name, f.value])) } };
                });
                setFetchedLabels((known) => {
                    const more = { ...known };
                    for (const f of fetched) if (f.label && f.value !== null) more[f.name] = { ...more[f.name], [String(f.value)]: f.label };
                    return more;
                });
            })
            .catch(() => undefined);
    };
    // Worked-out fields (line amounts, totals …) follow what is typed: the server works them out as saving would.
    const worked = new Set(layout.flatMap((tb) => tb.sections.flatMap((s) => s.columns.flat())).filter((f) => f.readOnly && f.type !== 'table').map((f) => f.name));
    const workedInRows = Object.fromEntries(
        layout.flatMap((tb) => tb.sections.flatMap((s) => s.columns.flat())).filter((f) => f.type === 'table').map((f) => [f.name, new Set((f.rowFields ?? f.columns ?? []).filter((c) => c.readOnly).map((c) => c.name))]),
    );
    const calculates = editable && (worked.size > 0 || Object.values(workedInRows).some((names) => names.size > 0));
    // Row fields the form filled from what saving would do (a line's unit, warehouses …), by table, line and field.
    // They follow later changes (a new item, the header's warehouse) until the user types over them.
    const rowFilled = useRef<Record<string, DocValue>>({});
    const rowSlot = (table: string, row: Row, k: string) => `${table}|${row._key ?? row.id ?? ''}|${k}`;
    const autoInRow = (table: string, row: Row, k: string) => {
        const slot = rowSlot(table, row, k);
        return slot in rowFilled.current && rowFilled.current[slot] === row[k];
    };
    // What was typed, without the worked-out (or filled-in) fields, so filling them in doesn't ask again.
    const typedValues = JSON.stringify(
        Object.entries(form.data.values)
            .filter(([name]) => !worked.has(name) && name !== '_translations')
            .map(([name, v]) => [
                name,
                Array.isArray(v) ? v.map((row) => Object.fromEntries(Object.entries(row).filter(([k]) => !workedInRows[name]?.has(k) && k !== '_key' && !autoInRow(name, row, k)))) : v,
            ]),
    );
    const calculating = useRef(0);
    // Under a row's field, why it is empty (a line without a price), by table, line and field.
    const [hints, setHints] = useState<Record<string, string>>({});
    // What the form filled in a row goes back empty, so it is worked out again from what changed.
    const withoutFilled = (values: Values): Values =>
        Object.fromEntries(
            Object.entries(values).map(([name, v]) => [name, Array.isArray(v) ? (v as Row[]).map((row) => Object.fromEntries(Object.entries(row).map(([k, x]) => [k, autoInRow(name, row, k) ? null : x]))) : v]),
        ) as Values;
    // Fields the form filled from what saving would do (Paid With for an amount paid now): they follow until the user picks one.
    const filledByCalc = useRef<Set<string>>(new Set());
    useEffect(() => {
        if (!calculates) return;
        const ticket = ++calculating.current;
        const timer = setTimeout(() => {
            fetch(`${base}/calculate`, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': window.document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? '' },
                body: JSON.stringify({
                    values: withoutFilled({ ...form.data.values, ...Object.fromEntries([...filledByCalc.current].map((name) => [name, null])) } as Values),
                }),
            })
                .then((response) => (response.ok ? response.json() : null))
                .then((answer: { values: Record<string, DocValue | Record<string, DocValue>[]>; fills: Record<string, DocValue>; rowFills?: Record<string, string[]>; labels: Record<string, Record<string, string>>; hints?: Record<string, Record<number, Record<string, string>>>; info?: InvoiceInfo | ReturnInfo | QuotationInfo | OrderInfo | DeliveryInfo } | null) => {
                    if (!answer || ticket !== calculating.current) return;
                    if (answer.info) setInfo(answer.info);
                    // The rows sent and the rows answered are paired as below: paid lines in order (free ones have a price).
                    const said: Record<string, string> = {};
                    for (const [name, byRow] of Object.entries(answer.hints ?? {})) {
                        const sent = ((form.data.values[name] ?? []) as Row[]).filter((r) => !isFree(r));
                        const paid = ((answer.values[name] ?? []) as Row[]).map((r, i) => ({ r, i })).filter(({ r }) => !isFree(r));
                        paid.forEach(({ i }, at) => {
                            for (const [k, text] of Object.entries(byRow[i] ?? {})) if (sent[at]) said[rowSlot(name, sent[at], k)] = text;
                        });
                    }
                    setHints(said);
                    form.setData((data) => {
                        const next: Values = { ...data.values };
                        for (const [name, value] of Object.entries(answer.fills ?? {})) {
                            if (!blank(data.values[name]) && !filledByCalc.current.has(name)) continue;
                            next[name] = value;
                            if (blank(value)) filledByCalc.current.delete(name);
                            else filledByCalc.current.add(name);
                        }
                        for (const [name, value] of Object.entries(answer.values)) {
                            if (!Array.isArray(value)) {
                                if (worked.has(name)) next[name] = value;
                                continue;
                            }
                            const rows = data.values[name];
                            if (!Array.isArray(rows)) continue;
                            // Free lines (added by pricing rules) are paired apart from paid ones.
                            const answered = { paid: value.filter((r) => !isFree(r)), free: value.filter(isFree) };
                            const taken = { paid: 0, free: 0 };
                            next[name] = (rows as Row[]).map((row) => {
                                const kind = isFree(row) ? 'free' : 'paid';
                                const got = answered[kind][taken[kind]++];
                                if (!got) return row;
                                const filled: Row = Object.fromEntries(Object.entries(got).filter(([k]) => workedInRows[name]?.has(k)));
                                for (const k of answer.rowFills?.[name] ?? []) {
                                    if (!(k in got) || (!blank(row[k]) && !autoInRow(name, row, k))) continue;
                                    const value = plain(got[k]);
                                    filled[k] = value;
                                    if (blank(value)) delete rowFilled.current[rowSlot(name, row, k)];
                                    else rowFilled.current[rowSlot(name, row, k)] = value;
                                }
                                return { ...row, ...filled };
                            });
                        }
                        return { ...data, values: next };
                    });
                    if (Object.keys(answer.labels).length > 0)
                        setFetchedLabels((known) => ({ ...known, ...Object.fromEntries(Object.entries(answer.labels).map(([k, v]) => [k, { ...known[k], ...v }])) }));
                })
                .catch(() => undefined);
        }, 400);
        return () => clearTimeout(timer);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [typedValues, calculates]);

    const translations = (form.data.values._translations ?? {}) as Translations;
    // Saving fills the form's errors; submitting (and other steps) fills the page's.
    const errors: Record<string, string> = { ...(pageErrors ?? {}), ...(form.errors as Record<string, string>) };
    const errorKeys = Object.keys(errors).map((key) => key.replace(/^values\./, ''));
    const error = (path: string) => errors[`values.${path}`];
    const fieldNames = new Set(layout.flatMap((tb) => tb.sections.flatMap((s) => s.columns.flat().map((f) => f.name))));
    // Messages about no field on the form (e.g. "Cancel the returns first") are shown in the banner, or nobody would see them.
    const unplaced = [...new Set(Object.entries(errors).filter(([key]) => !fieldNames.has(key.replace(/^values\./, '').split('.')[0])).map(([, message]) => message))];

    // Saving with mistakes opens the tab of the first field marked, so it isn't hidden on another tab.
    useEffect(() => {
        const marked = errorKeys.map((key) => key.split('.')[0]);
        if (marked.length === 0) return;
        const at = layout.findIndex((tb) => tb.sections.some((s) => s.columns.flat().some((f) => marked.includes(f.name))));
        if (at >= 0 && !layout[tab]?.sections.some((s) => s.columns.flat().some((f) => marked.includes(f.name)))) setTab(at);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [errorKeys.join('|')]);

    // The lists this form has loaded: there at once on the next click.
    const choices = useRef(new Choices());
    /** A list is the same while what it depends on is: the values its link filters name, from the row or the form. */
    const choiceKey = useCallback(
        (field: DocFieldDef, table?: string, row?: Row) =>
            JSON.stringify([table ?? '', field.name, ...(field.needs ?? []).map((name) => String(row?.[name] ?? (typeof form.data.values[name] === 'object' ? '' : form.data.values[name]) ?? ''))]),
        [form.data.values],
    );
    const offer = (path: string, found: Found) => {
        for (const o of optionsOf(found)) (offered.current[path] ??= {})[o.value] = o.display ?? o.label;
    };

    /** The form's own values for link filters ("$company_id"): only plain values travel; in a table, also what the other rows chose. */
    const search = useCallback(
        (field: DocFieldDef, table?: string, row?: Row): ChoiceSearch => {
            // Choices the doc type lists itself may depend on anything typed, so they are never remembered.
            const key = field.listed ? null : choiceKey(field, table, row);
            const ask = async (q: string): Promise<Found> => {
                const params = new URLSearchParams({ q });
                if (table) params.set('table', table);
                for (const [k, v] of Object.entries(form.data.values)) if (v !== null && v !== undefined && typeof v !== 'object') params.set(`values[${k}]`, String(v));
                for (const [k, v] of Object.entries(row ?? {})) if (v !== null && v !== undefined) params.set(`row[${k}]`, String(v));
                const others = table && Array.isArray(form.data.values[table]) ? (form.data.values[table] as Row[]).filter((r) => r !== row) : [];
                for (const other of others) if (!blank(other[field.name])) params.append('taken[]', String(other[field.name]));
                const response = await fetch(`${base}/links/${field.name}?${params}`, { headers: { Accept: 'application/json' } });
                if (!response.ok) return [];
                const answer: Found = await response.json();
                if (table) offer(`${table}.${field.name}`, answer);
                if (key) choices.current.remember(key, q, answer);
                return answer;
            };
            return key ? Object.assign(ask, { known: (q: string) => choices.current.known(key, q) }) : ask;
        },
        [base, form.data.values, choiceKey],
    );

    // The lists are loaded just after the form opens, in one request, before anyone clicks; and again
    // when something they depend on changes (another company). Lists that depend on a row wait for the click.
    const ahead = !editable ? [] : layout.flatMap((tb) => tb.sections.flatMap((s) => s.columns.flat())).flatMap((f) => {
        if (f.type === 'table') {
            const inRow = new Set((f.rowFields ?? f.columns ?? []).map((c) => c.name));
            return (f.columns ?? []).filter((c) => c.type === 'link' && !c.listed && !c.readOnly && !c.needs?.some((name) => inRow.has(name))).map((c) => ({ path: `${f.name}.${c.name}`, key: choiceKey(c, f.name), table: true }));
        }
        return f.type === 'link' && !f.listed && !f.readOnly ? [{ path: f.name, key: choiceKey(f), table: false }] : [];
    });
    const aheadKeys = ahead.map((a) => a.key).join('\n');
    useEffect(() => {
        const missing = ahead.filter((a) => !choices.current.has(a.key));
        if (missing.length === 0) return;
        const gone = new AbortController();
        const timer = setTimeout(() => {
            const params = new URLSearchParams();
            for (const { path } of missing) params.append('fields[]', path);
            for (const [k, v] of Object.entries(form.data.values)) if (v !== null && v !== undefined && typeof v !== 'object') params.set(`values[${k}]`, String(v));
            fetch(`${base}/links?${params}`, { headers: { Accept: 'application/json' }, signal: gone.signal })
                .then((response) => (response.ok ? response.json() : {}))
                .then((lists: Record<string, { options: Found; whole: boolean }>) => {
                    for (const { path, key, table } of missing) {
                        if (!lists[path]) continue;
                        choices.current.remember(key, '', lists[path].options, lists[path].whole);
                        if (table) offer(path, lists[path].options);
                    }
                })
                .catch(() => undefined); // a click asks for its own list, as before
        }, 50);
        return () => {
            clearTimeout(timer);
            gone.abort();
        };
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [aheadKeys]);

    // A field whose change empties tables (a payment's customer and its invoices): ask first, when they have rows.
    const [clearing, setClearing] = useState<{ name: string; value: DocValue; tables: string[] } | null>(null);
    const change = (name: string, value: DocValue) => {
        const current = form.data.values[name];
        const tables = (clears?.[name] ?? []).filter((table) => Array.isArray(form.data.values[table]) && (form.data.values[table] as Row[]).length > 0);
        if (tables.length > 0 && String(current ?? '') !== String(value ?? '')) setClearing({ name, value, tables });
        else {
            set(name, value);
            // "Choose the main item" is answered.
            if (questions.some((q) => answerOf(q)?.needs === name)) form.clearErrors(`values.${name}` as never);
            // Tables that follow this field (a variant's attributes follow its main item).
            for (const table of fullLayout.flatMap((tb) => tb.sections.flatMap((s) => s.columns.flat())).filter((f) => f.filledBy?.field === name)) runTableAction(table.name, table.filledBy!.action, { [name]: value });
        }
    };
    // Opening a record whose table follows another field: rows added since are there to fill in (an attribute the main item got later).
    useEffect(() => {
        if (!editable) return;
        for (const table of fullLayout.flatMap((tb) => tb.sections.flatMap((s) => s.columns.flat()))) if (table.filledBy && !blank(values[table.filledBy.field] as DocValue)) runTableAction(table.name, table.filledBy.action);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [document?.id]);
    /** Another answer to a question: sets what it says, or brings back what is saved when it is the saved answer. */
    const answer = (field: DocFieldDef, choice: FormChoice) => {
        if (answerOf(field)?.value === choice.value) return;
        const saved = (o: FormChoice) => !!document && Object.keys(o.when).length > 0 && Object.entries(o.when).every(([name, filled]) => filled === (!blank(values[name] as DocValue) && values[name] !== false));
        const names = [...new Set((field.choices ?? []).flatMap((o) => [...Object.keys(o.sets), ...o.shows]))];
        const next = saved(choice) ? keyed(Object.fromEntries(names.map((name) => [name, values[name]]))) : (choice.sets as Values);
        // An answer still on its way belongs to the old choice.
        for (const name of names) tableRuns.current[name] = (tableRuns.current[name] ?? 0) + 1;
        setPicked((p) => ({ ...p, [field.name]: choice.value }));
        form.setData((data) => ({ ...data, values: { ...data.values, ...next } }));
        form.clearErrors();
    };

    // A button over a table (Auto allocate): the server works on what is typed and answers the rows; nothing is saved.
    const [tableNotes, setTableNotes] = useState<Record<string, { message: string; error: boolean } | undefined>>({});
    const [tableBusy, setTableBusy] = useState<string | null>(null);
    // Only the latest run's answer counts, or a slower earlier one would bring the old choice's rows back.
    const tableRuns = useRef<Record<string, number>>({});
    const runTableAction = (table: string, name: string, changed: Values = {}) => {
        const ticket = (tableRuns.current[table] = (tableRuns.current[table] ?? 0) + 1);
        setTableBusy(table);
        setTableNotes((n) => ({ ...n, [table]: undefined }));
        fetch(`${base}/tables/${table}/${name}`, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': window.document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? '' },
            body: JSON.stringify({ values: { ...form.data.values, ...changed } }),
        })
            .then(async (response) => {
                const answer: { values?: Values; labels?: Record<string, Record<string, string>>; message?: string | null } = await response.json().catch(() => ({}));
                if (tableRuns.current[table] !== ticket) return;
                if (!response.ok) {
                    setTableNotes((n) => ({ ...n, [table]: { message: answer.message ?? t('Unexpected error'), error: true } }));
                    return;
                }
                if (answer.values) form.setData((data) => ({ ...data, values: { ...data.values, ...keyed(answer.values!) } }));
                if (answer.labels && Object.keys(answer.labels).length > 0)
                    setFetchedLabels((known) => ({ ...known, ...Object.fromEntries(Object.entries(answer.labels!).map(([k, v]) => [k, { ...known[k], ...v }])) }));
                if (answer.message) setTableNotes((n) => ({ ...n, [table]: { message: answer.message!, error: false } }));
            })
            .catch(() => setTableNotes((n) => ({ ...n, [table]: { message: t('Unexpected error'), error: true } })))
            .finally(() => setTableBusy(null));
    };

    const save = (extra: Values = {}) => {
        // "A variant of another item" without saying which.
        const missing = questions.map((q) => answerOf(q)).filter((o): o is FormChoice => !!o?.needs && blank(form.data.values[o.needs] as DocValue));
        if (missing.length > 0) {
            for (const o of missing) form.setError(`values.${o.needs}` as never, (o.missing ?? '') as never);
            return;
        }
        if (page) savedOn = { page, tab };
        const refused = () => {
            savedOn = null;
        };
        // Prices the form filled in are worked out again on saving, so one that was still on its way isn't saved for another item.
        form.transform((data) => ({ ...data, values: { ...withoutFilled(data.values), ...extra } }));
        if (document) form.put(`${base}/${document.id}`, { ...options, onError: refused });
        else form.post(base, options);
    };

    const run = (step: keyof Props['steps']) => {
        if (!document) return;
        // The question stays, its button busy, until the answer is there.
        const started = { ...options, onStart: () => setStepping(true), onFinish: () => (setStepping(false), setAsking(null)) };
        const instead = steps[step]?.action;
        if (instead) return router.post(`${base}/${document.id}/actions/${instead}`, {}, started);
        if (step === 'delete') return router.delete(`${base}/${document.id}`, started);
        // Submitting saves the draft first, as on the current form.
        router.post(`${base}/${document.id}/${step}`, step === 'submit' && editable ? { values: withoutFilled(form.data.values) } : {}, started);
    };

    const viewing = !editable;
    const totalField = docType.totalField;
    const hasTable = (section: FormSection) => section.columns.flat().some((f) => f.type === 'table' && !f.inline);
    // Viewing, a table without rows isn't shown; a part with nothing else would leave an empty card.
    const emptyTable = (f: DocFieldDef) => f.type === 'table' && !(form.data.values[f.name] as Row[] | undefined)?.length;
    // While filling in, a total that is typed (an asset's cost, an adjustment's amount) is a field like the others, not a worked-out one.
    const isTotals = (section: FormSection) => !!totalField && section.columns.flat().some((f) => f.name === totalField && (viewing || f.readOnly));
    // Parts shown together: one with no heading carries on the one before; the totals go with the items above them.
    const grouped = (sections: FormSection[]) =>
        sections.reduce<FormSection[][]>((groups, section) => {
            const last = groups[groups.length - 1];
            if (last && (!section.label || (isTotals(section) && last.some(hasTable)))) last.push(section);
            else groups.push([section]);
            return groups;
        }, []);
    const valueOf = (name: string) => form.data.values[name] as DocValue;
    // A tab that is only a table (an item's barcodes) says how many rows it has.
    const rowsOn = (at: number) => {
        const fields = layout[at]?.sections.flatMap((section) => section.columns.flat()) ?? [];
        return fields.length === 1 && fields[0].type === 'table' ? ((form.data.values[fields[0].name] as Row[] | undefined)?.length ?? 0) : 0;
    };
    const nothingOn = (tb: { sections: FormSection[] }) => tb.sections.every((section) => section.columns.flat().every((f) => f.name === 'name' || emptyTable(f)));

    const choiceField = (field: DocFieldDef) => (
        <Choice key={field.name} field={field} value={answerOf(field)?.value} onChange={(o) => answer(field, o)} error={error(field.name)} />
    );

    const input = (field: DocFieldDef, compact = false) => (
        <DocInput
            id={`f-${field.name}`}
            field={field}
            value={valueOf(field.name)}
            onChange={(v) => change(field.name, v)}
            disabled={!editable || field.readOnly}
            invalid={!!error(field.name)}
            search={field.type === 'link' || field.listed ? search(field) : undefined}
            linkLabel={linkLabel(field.name, form.data.values[field.name])}
            compact={compact}
        />
    );

    const table = (field: DocFieldDef, title?: string, flush = false) => (
        <ChildTable
            key={field.name}
            field={field}
            title={title}
            flush={flush}
            rows={(form.data.values[field.name] as Row[] | undefined) ?? []}
            onChange={(rows) => set(field.name, rows)}
            disabled={!editable || field.readOnly}
            error={error}
            hint={(row, k) => hints[rowSlot(field.name, row, k)]}
            errorKeys={errorKeys}
            labels={rowLabels}
            search={(f, row) => search(f, field.name, row)}
            onAction={(name) => runTableAction(field.name, name)}
            busy={tableBusy === field.name}
            note={tableNotes[field.name]}
        />
    );

    /** One field: as text when viewing; else a figure (worked-out amounts) or its label above its box. "bare": the section's heading already names it. */
    const fieldBlock = (field: DocFieldDef, dense: boolean, beside: boolean, bare = false) => {
        if (field.type === 'table') return viewing && emptyTable(field) ? null : table(field);
        if (field.type === 'choice') return viewing ? <InfoField key={field.name} field={{ ...field, type: 'data' }} value={answerOf(field)?.label} bare={bare} /> : choiceField(field);
        if (viewing) return <InfoField key={field.name} field={field} value={valueOf(field.name)} label={linkLabel(field.name, form.data.values[field.name])} bare={bare} />;
        if (field.type === 'currency' && field.readOnly) return <Figure key={field.name} field={field} value={valueOf(field.name)} label={linkLabel(field.name, form.data.values[field.name])} />;
        if (bare) {
            return (
                <div key={field.name}>
                    <label htmlFor={`f-${field.name}`} className="sr-only">
                        {field.label}
                    </label>
                    {input(field)}
                    {error(field.name) && <p className="mt-1 text-xs text-zanix-red">{error(field.name)}</p>}
                </div>
            );
        }
        return (
            <Labelled
                key={field.name}
                field={field}
                dense={dense}
                beside={beside}
                error={error(field.name)}
                translate={field.translatable && extras.languages.length > 0 ? () => setTool({ translate: field }) : undefined}
            >
                {input(field)}
            </Labelled>
        );
    };

    /** The totals box under the items while filling in (NLD): worked-out amounts, the discount to type, a line, the total in bold. */
    const totalsBox = (fields: DocFieldDef[]) => (
        <div className="w-full space-y-2 rounded-xl border border-zanix-orbit/60 bg-white p-4 sm:w-80">
            {fields.map((f) => {
                const value = valueOf(f.name);
                if (f.name === totalField) {
                    return (
                        <div key={f.name} className="flex items-center justify-between gap-3 border-t border-zanix-orbit pt-2 text-sm font-semibold text-zanix-ink">
                            <span>{f.label}</span>
                            <span id={`f-${f.name}`} className="tabular-nums">
                                <Shown field={f} value={value} />
                            </span>
                        </div>
                    );
                }
                if (f.readOnly) {
                    const zero = blank(value) || Number(value) === 0;
                    return (
                        <div key={f.name} className={`flex items-center justify-between gap-3 text-sm ${zero ? 'text-zanix-graphite/70' : 'text-zanix-ink'}`}>
                            <span>{f.label}</span>
                            <span id={`f-${f.name}`} className="tabular-nums">
                                <Shown field={f} value={value} label={linkLabel(f.name, form.data.values[f.name])} />
                            </span>
                        </div>
                    );
                }
                return (
                    <div key={f.name}>
                        <div className="flex items-center justify-between gap-3">
                            <label htmlFor={`f-${f.name}`} className="text-xs text-zanix-graphite">
                                {f.label}
                            </label>
                            <div className={f.type === 'link' ? 'w-44' : 'w-28'}>{input(f, true)}</div>
                        </div>
                        {error(f.name) && <p className="mt-1 text-xs text-zanix-red">{error(f.name)}</p>}
                    </div>
                );
            })}
        </div>
    );

    const sectionBody = (section: FormSection, flushTable: boolean) => {
        // Tables take the section's whole width, each on its own row; the other fields go in columns under them.
        const tables = section.columns.flat().filter((f) => f.type === 'table' && !f.inline);
        const fieldColumns = section.columns.map((column) => column.filter((f) => f.type !== 'table' || f.inline)).filter((column) => column.length > 0);
        // Columns of ticks only (Update Stock …) become one row of switches, as on NLD.
        const switches = editable && fieldColumns.length > 1 ? fieldColumns.filter((column) => column.every((f) => f.type === 'check')).flat() : [];
        const columns = switches.length > 0 ? fieldColumns.filter((column) => !column.every((f) => f.type === 'check')) : fieldColumns;
        // One table named like its section ("Items" › Items): the name once, as the heading.
        const titledTable = tables.length === 1 && tables[0].label === section.label ? tables[0] : null;
        // One field named like its section ("Remarks" › Remarks): the name once, too.
        const titledField = !titledTable && columns.flat().length === 1 && columns[0][0].label === section.label ? columns[0][0] : null;
        // Three columns or more: help behind an icon, so the fields of each row line up.
        const dense = columns.length >= 3;
        const totals = isTotals(section);
        const fields = columns.flat();

        const rest = totals ? (
            viewing && extras.totals ? (
                <div className="grid gap-6 lg:grid-cols-[minmax(0,1fr)_18rem]">
                    <div className="grid gap-4 sm:grid-cols-2">{fields.filter((f) => f.type !== 'currency').map((f) => fieldBlock(f, false, false))}</div>
                    <TotalsBlock fields={fields.filter((f) => f.type === 'currency')} values={form.data.values} total={extras.totals.field} currency={extras.totals.currency} inWords={extras.totals.inWords} />
                </div>
            ) : (
                <div className="flex flex-wrap items-start justify-end gap-6">
                    {fields.some((f) => f.type === 'text') && <div className="min-w-0 flex-1 space-y-4">{fields.filter((f) => f.type === 'text').map((f) => fieldBlock(f, false, false))}</div>}
                    {totalsBox(fields.filter((f) => f.type !== 'text'))}
                </div>
            )
        ) : (
            columns.length > 0 && (
                <div className={`grid gap-4 ${gridColumns(columns.length)}`}>
                    {columns.map((column, c) => (
                        <div key={c} className="space-y-4">
                            {column.map((field) => fieldBlock(field, dense, columns.length > 1, field === titledField))}
                        </div>
                    ))}
                </div>
            )
        );

        return (
            <>
                {section.label && !titledTable && !totals && <SectionHeading>{section.label}</SectionHeading>}
                {tables.map((field) => table(field, field === titledTable ? section.label ?? undefined : undefined, flushTable))}
                {switches.length > 0 && (
                    <div className="flex flex-wrap items-center gap-x-8 gap-y-3">
                        {switches.map((field) => (
                            <Labelled key={field.name} field={field} dense error={error(field.name)}>
                                <DocInput id={`f-${field.name}`} field={field} value={valueOf(field.name)} onChange={(v) => change(field.name, v)} disabled={!editable || field.readOnly} />
                            </Labelled>
                        ))}
                    </div>
                )}
                {rest && tables.length > 0 && flushTable ? <div className="p-6">{rest}</div> : rest}
            </>
        );
    };

    /** What can be done with the document besides saving and submitting it. */
    const toolbar = (
        <>
            {extras.repeatUrl && (
                <Link href={extras.repeatUrl} title={t('Repeat')} className="inline-flex items-center gap-1.5 rounded-lg border border-zanix-orbit bg-white px-3 py-2 text-sm hover:border-zanix-red">
                    <ArrowPathIcon className="size-4" aria-hidden="true" />
                    {t('Repeat')}
                </Link>
            )}
            {extras.send && (
                <div className="relative">
                    <ToolButton label={t('Send')} onClick={() => setSendMenu(!sendMenu)} expanded={sendMenu}>
                        <PaperAirplaneIcon className="size-4" />
                    </ToolButton>
                    {sendMenu && (
                        <div className="absolute end-0 z-20 mt-1 w-40 rounded-xl border border-zanix-orbit bg-white py-1 text-sm shadow-lg">
                            {(['email', 'whatsapp'] as const).map((how) => (
                                <button key={how} type="button" className="block w-full px-3 py-2 text-start hover:bg-zanix-paper" onClick={() => {
                                    setSendMenu(false);
                                    setTool(how);
                                }}>
                                    {how === 'email' ? t('Email') : t('WhatsApp')}
                                </button>
                            ))}
                        </div>
                    )}
                </div>
            )}
            {extras.print && (
                <ToolButton label={t('Print')} onClick={() => setTool('print')}>
                    <PrinterIcon className="size-4" />
                </ToolButton>
            )}
            {actions.filter((action) => !action.hidden).map((action) => (
                <Button
                    key={action.name}
                    tone={action.primary ? 'primary' : 'plain'}
                    // A button that only opens a page (an item's variants) goes there; others ask first.
                    onClick={() => (action.navigate && action.fields.length === 0 && document ? router.post(`${base}/${document.id}/actions/${action.name}`) : setAsking({ action }))}
                    disabled={form.processing}
                >
                    <span className="inline-flex items-center gap-1.5">
                        {(() => {
                            const Icon = actionIcons[action.icon];
                            return Icon ? <Icon className="size-4" aria-hidden="true" /> : null;
                        })()}
                        {action.label}
                    </span>
                </Button>
            ))}
            {steps.delete && (
                <Button tone="danger" onClick={() => setAsking({ step: 'delete' })} disabled={form.processing}>
                    {steps.delete.label}
                </Button>
            )}
            {steps.cancel && (
                <Button tone="danger" onClick={() => setAsking({ step: 'cancel' })} disabled={form.processing}>
                    {steps.cancel.label}
                </Button>
            )}
            {steps.amend && (
                <Button onClick={() => run('amend')} disabled={form.processing}>
                    {steps.amend.label}
                </Button>
            )}
        </>
    );
    const allFields = fullLayout.flatMap((tb) => tb.sections.flatMap((s) => s.columns.flat()));
    const given = screen && {
        docLabel: docType.label,
        module: docType.module,
        listUrl: urls.list,
        document,
        fields: allFields,
        values: form.data.values,
        approvedBy: (values.approved_by as string | null) ?? null,
        editable,
        changed,
        busy: form.processing || stepping,
        set,
        change,
        save,
        submit: steps.submit ? () => run('submit') : null,
        print: extras.print && document ? () => setTool('print') : null,
        can: actions.map((a) => a.name),
        act: (name: string, answers: Record<string, string | null> = {}) => document && router.post(`${base}/${document.id}/actions/${name}`, { data: answers }, { ...options, onStart: () => setStepping(true), onFinish: () => setStepping(false) }),
        openMyForm: () => (changed ? setLeaving(true) : router.visit(screen.formUrl)),
        errors,
        hint: (row: Row, k: string) => hints[rowSlot('items', row, k)],
        filled: (row: Row, k: string) => autoInRow('items', row, k),
        search,
        linkLabel,
        rowLabels,
        block: (f: DocFieldDef) => fieldBlock(f, false, false),
        toolbar,
        summary: viewing && extras.summary ? <Summary summary={extras.summary} together /> : null,
        inWords: extras.totals?.inWords ?? null,
    };
    const design = screen?.name === 'sales_invoice' ? <SalesInvoice {...given!} screen={screen} info={info as InvoiceInfo} /> : screen?.name === 'sales_return' ? <SalesReturn {...given!} screen={screen} info={info as ReturnInfo} /> : screen?.name === 'quotation' ? <Quotation {...given!} screen={screen} info={info as QuotationInfo} /> : screen?.name === 'sales_order' ? <SalesOrder {...given!} screen={screen} info={info as OrderInfo} /> : screen?.name === 'delivery_note' ? <DeliveryNote {...given!} screen={screen} info={info as DeliveryInfo} /> : null;

    return (
        <Shell title={title} ownHeading={!!screen} wide={!!screen}>
            <Head title={title} />
            <form
                onSubmit={(e) => {
                    e.preventDefault();
                    if (editable) save();
                }}
                onKeyDown={(e) => {
                    // Enter in a field moves on with the work, it doesn't save the form half-filled.
                    const target = e.target as HTMLElement;
                    if (e.key === 'Enter' && !e.metaKey && !e.ctrlKey && target instanceof HTMLInputElement && !['submit', 'button'].includes(target.type)) e.preventDefault();
                    if ((e.metaKey || e.ctrlKey) && e.key === 's') {
                        e.preventDefault();
                        if (editable) save();
                    }
                    if ((e.metaKey || e.ctrlKey) && e.key === 'p' && extras.print) {
                        e.preventDefault();
                        setTool('print');
                    }
                }}
            >
                {design ?? (
                <>
                {/* As on NLD: where it sits, its name, who it is for and when, and the buttons on the right. */}
                <div className="mb-6 flex flex-wrap items-start justify-between gap-4">
                    <div className="min-w-0">
                        <div className="flex flex-wrap items-center gap-1.5 text-sm text-zanix-graphite">
                            {docType.module && (
                                <>
                                    <span>{docType.module}</span>
                                    <ChevronRightIcon className="size-3.5 rtl:rotate-180" aria-hidden="true" />
                                </>
                            )}
                            <Link href={urls.list} className="hover:text-zanix-red">
                                {docType.label}
                            </Link>
                            <ChevronRightIcon className="size-3.5 rtl:rotate-180" aria-hidden="true" />
                            <span className="text-zanix-ink">{document ? document.title : title}</span>
                        </div>
                        <h2 className="mt-1 text-2xl font-semibold text-zanix-ink">{title}</h2>
                        <div className="mt-1 flex flex-wrap items-center gap-2 text-sm text-zanix-graphite">
                            {document?.subtitle && <span>{document.subtitle}</span>}
                            {document?.status && !(viewing && extras.summary) && <span className={`rounded-full px-2 py-0.5 text-xs font-medium ring-1 ring-inset ${badge[document.status.color]}`}>{document.status.label}</span>}
                            {document?.amendedFrom && <span className="text-xs">{t('Amended from :name', { name: document.amendedFrom })}</span>}
                        </div>
                    </div>
                    <div className="flex flex-wrap items-center gap-2">
                    <ToolButton label={t('My form')} onClick={() => setTool('myForm')}>
                        <EyeSlashIcon className="size-4" />
                    </ToolButton>
                    {toolbar}
                    {editable && (
                        <Button type="submit" tone={steps.submit ? 'plain' : 'primary'} disabled={form.processing}>
                            {document ? t('Save changes') : t('Save')}
                        </Button>
                    )}
                    {steps.submit && (
                        <Button tone="primary" onClick={() => setAsking({ step: 'submit' })} disabled={form.processing}>
                            {steps.submit.label}
                        </Button>
                    )}
                    </div>
                </div>

                {Object.keys(errors).length > 0 && (
                    <div role="alert" className="mb-4 rounded-xl border border-zanix-red/40 bg-zanix-blush/40 p-3 text-sm text-zanix-deep-red">
                        {unplaced.length < Object.keys(errors).length && <p>{t('Some values need fixing. The fields are marked below.')}</p>}
                        {unplaced.map((message) => (
                            <p key={message}>{message}</p>
                        ))}
                    </div>
                )}

                <div className={viewing && extras.summary ? 'grid gap-6 lg:grid-cols-[minmax(0,1fr)_280px]' : undefined}>
                <div className="min-w-0">
                {tabs.length > 1 && (
                    <div role="tablist" className="mb-4 flex gap-1 overflow-x-auto border-b border-zanix-orbit/60">
                        {tabs.map(({ at: i, label }) => (
                            <button
                                key={i}
                                type="button"
                                role="tab"
                                aria-selected={tab === i}
                                onClick={() => setTab(i)}
                                className={`-mb-px whitespace-nowrap border-b-2 px-3 py-2 text-sm ${tab === i ? 'border-zanix-red font-medium text-zanix-ink' : 'border-transparent text-zanix-graphite hover:text-zanix-ink'}`}
                            >
                                {label}
                                {i === NOTES_TAB && extras.notes!.items.length + (extras.notes!.private?.items.length ?? 0) > 0 && (
                                    <span className="ms-1.5 rounded-full bg-zanix-paper px-1.5 py-0.5 text-xs tabular-nums text-zanix-graphite">{extras.notes!.items.length + (extras.notes!.private?.items.length ?? 0)}</span>
                                )}
                                {rowsOn(i) > 0 && <span className="ms-1.5 rounded-full bg-zanix-paper px-1.5 py-0.5 text-xs tabular-nums text-zanix-graphite">{rowsOn(i)}</span>}
                            </button>
                        ))}
                    </div>
                )}

                {extras.image && (
                    <div hidden={tab !== tabs[0].at}>
                        <ImageHeader
                            image={extras.image}
                            uploadUrl={document ? `${base}/${document.id}/image` : undefined}
                            onPick={document ? undefined : (file) => form.setData('image', file)}
                            picked={form.data.image}
                        />
                    </div>
                )}

                {extras.overview && (
                    <div role="tabpanel" hidden={tab !== -1}>
                        <CustomerOverview overview={extras.overview} />
                    </div>
                )}

                {layout.map((tb, i) => (
                    <div key={i} role={tabs.length > 1 ? 'tabpanel' : undefined} hidden={i !== tab}>
                        {viewing ? (
                            // Viewing: a card per part, as on NLD's invoice page; the totals sit in the items' card.
                            <div className="space-y-6">
                                {tabs.length > 1 && nothingOn(tb) && <p className="rounded-2xl border border-zanix-orbit/60 bg-white p-6 text-sm text-zanix-graphite">{t('Nothing here yet.')}</p>}
                                {grouped(tb.sections.filter((section) => !section.columns.flat().every((f) => f.name === 'name' || emptyTable(f)))).map((group, g) =>
                                    group.some(hasTable) ? (
                                        <section key={g} className="overflow-hidden rounded-2xl border border-zanix-orbit/60 bg-white">
                                            {group.map((section, s) => (
                                                <div key={s} className={s > 0 ? 'border-t border-zanix-orbit/60 p-6' : undefined}>
                                                    {sectionBody(section, s === 0)}
                                                </div>
                                            ))}
                                        </section>
                                    ) : (
                                        <section key={g} className="space-y-6 rounded-2xl border border-zanix-orbit/60 bg-white p-6">
                                            {group.map((section, s) => (
                                                <Fragment key={s}>{sectionBody(section, false)}</Fragment>
                                            ))}
                                        </section>
                                    ),
                                )}
                            </div>
                        ) : (
                            // Filling in: one card, its parts under small headings with a line between them, as on NLD's form.
                            <div className="space-y-8 rounded-2xl border border-zanix-orbit/60 bg-white p-5 sm:p-8">
                                {grouped(tb.sections.filter((section) => !section.columns.flat().every((f) => f.readOnly && !f.actions?.length && emptyTable(f)))).map((group, g) => (
                                    <Fragment key={g}>
                                        {g > 0 && <div className="border-t border-zanix-orbit/60" />}
                                        <div className="space-y-6">
                                            {group.map((section, s) => (
                                                <Fragment key={s}>{sectionBody(section, false)}</Fragment>
                                            ))}
                                        </div>
                                    </Fragment>
                                ))}
                                <div className="flex items-center gap-3 border-t border-zanix-orbit/60 pt-6">
                                    <Button type="submit" tone="primary" disabled={form.processing}>
                                        {document ? t('Save changes') : t('Save')}
                                    </Button>
                                    <Link href={urls.list} className="rounded-lg border border-zanix-orbit px-4 py-2 text-sm hover:border-zanix-red">
                                        {t('Cancel')}
                                    </Link>
                                </div>
                            </div>
                        )}
                    </div>
                ))}
                </div>
                {viewing && extras.summary && (
                    <aside className="space-y-4">
                        <Summary summary={extras.summary} />
                    </aside>
                )}
                </div>
                </>
                )}
            </form>

            {/* Outside the form: its fields aren't the customer's, and Enter in them must not save the customer. */}
            {document && extras.notes && (
                <div role="tabpanel" hidden={tab !== NOTES_TAB}>
                    <CustomerNotes info={extras.notes} url={`${base}/${document.id}`} />
                </div>
            )}

            {document && (
                <div className="mt-4 space-y-4">
                    {/* Not on the Notes tab, where files go on a note or on private details: here everyone would see them. */}
                    {extras.attachments && tab !== NOTES_TAB && <Attachments info={extras.attachments} url={`${base}/${document.id}/attachments`} />}
                    {extras.activity && <ActivityLog info={extras.activity} />}
                </div>
            )}

            {asking && 'step' in asking && steps[asking.step] && (
                <Dialog
                    title={steps[asking.step]!.confirm ?? steps[asking.step]!.label}
                    detail={steps[asking.step]!.detail}
                    yes={steps[asking.step]!.yes ?? steps[asking.step]!.label}
                    danger={asking.step !== 'submit' && !steps[asking.step]!.action}
                    blocked={steps[asking.step]!.blocked && !steps[asking.step]!.action}
                    busy={stepping}
                    onYes={() => run(asking.step)}
                    onNo={() => setAsking(null)}
                />
            )}
            {leaving && screen && (
                <Dialog title={t('Leave without saving?')} detail={t('What you typed here is lost. Save it first to keep it.')} yes={t('Leave')} danger onYes={() => router.visit(screen.formUrl)} onNo={() => setLeaving(false)} />
            )}
            {clearing && (
                <Dialog
                    title={t('Change :field?', { field: layout.flatMap((tb) => tb.sections.flatMap((s) => s.columns.flat())).find((f) => f.name === clearing.name)?.label ?? clearing.name })}
                    detail={t('The rows in :tables belong to the old choice, so they are removed.', {
                        tables: clearing.tables.map((name) => layout.flatMap((tb) => tb.sections.flatMap((s) => s.columns.flat())).find((f) => f.name === name)?.label ?? name).join(', '),
                    })}
                    yes={t('Change and remove the rows')}
                    danger
                    onYes={() => {
                        const { name, value, tables } = clearing;
                        setClearing(null);
                        set(name, value);
                        for (const table of tables) set(table, []);
                        setTableNotes((n) => ({ ...n, ...Object.fromEntries(tables.map((table) => [table, undefined])) }));
                    }}
                    onNo={() => setClearing(null)}
                />
            )}
            {asking && 'action' in asking && document && <ActionDialog action={asking.action} url={`${base}/${document.id}/actions/${asking.action.name}`} onClose={() => setAsking(null)} />}
            {tool === 'print' && document && extras.print && <PrintDialog info={extras.print} title={document.title} base={`${base}/${document.id}`} onClose={() => setTool(null)} />}
            {tool === 'email' && document && extras.send && <EmailDialog info={extras.send.email} title={document.title} base={`${base}/${document.id}`} onClose={() => setTool(null)} />}
            {tool === 'whatsapp' && document && extras.send && <WhatsAppDialog info={extras.send.whatsapp} title={document.title} base={`${base}/${document.id}`} onClose={() => setTool(null)} />}
            {tool === 'myForm' && <MyFormDialog info={extras.myForm} docLabel={docType.label} url={`${base}/my-form`} search={(f) => search(f)} onClose={() => setTool(null)} />}
            {tool && typeof tool === 'object' && (
                <TranslateDialog
                    label={tool.translate.label}
                    languages={extras.languages}
                    values={translations[tool.translate.name] ?? {}}
                    onDone={(byLanguage) => set('_translations', { ...translations, [tool.translate.name]: byLanguage })}
                    onClose={() => setTool(null)}
                />
            )}
        </Shell>
    );
}

function Labelled({
    field,
    error,
    translate,
    dense = false,
    beside = false,
    inline = false,
    children,
}: {
    field: DocFieldDef;
    error?: string;
    translate?: () => void;
    /** Help behind an icon (sections of three columns or more). */
    dense?: boolean;
    /** Next to other columns: a checkbox sits level with their inputs, not their labels. */
    beside?: boolean;
    /** The label beside its box, not above it. */
    inline?: boolean;
    children: ReactNode;
}) {
    const t = useT();
    const [showHelp, setShowHelp] = useState(false);
    const helpId = `f-${field.name}-help`;
    const helpIcon = dense && field.help && <HelpIcon open={showHelp} onToggle={() => setShowHelp(!showHelp)} controls={helpId} />;
    const help = field.help && (!dense || showHelp) && (
        <p id={helpId} className="mt-1 text-xs text-zanix-graphite">
            {field.help}
        </p>
    );
    if (field.type === 'check') {
        return (
            <div className={beside && !inline ? 'md:pt-6' : undefined}>
                <div className={`flex items-center gap-1 ${beside ? 'md:min-h-[38px]' : ''}`}>
                    <label htmlFor={`f-${field.name}`} className="flex items-center gap-3 text-sm font-medium">
                        {children}
                        {field.label}
                    </label>
                    {helpIcon}
                </div>
                {help}
                {error && <p className="mt-1 text-xs text-zanix-red">{error}</p>}
            </div>
        );
    }
    if (inline) {
        return (
            <div>
                <div className="flex items-center justify-between gap-3">
                    <span className="flex shrink-0 items-center gap-1">
                        <label htmlFor={`f-${field.name}`} className="text-sm text-zanix-graphite">
                            {field.label}
                            {field.required && <span className="ms-0.5 text-zanix-red">*</span>}
                        </label>
                        {helpIcon}
                        {translate && (
                            <button type="button" onClick={translate} title={t('In other languages')} aria-label={t('In other languages')} className="rounded text-zanix-graphite hover:text-zanix-red focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-zanix-red/50">
                                <LanguageIcon className="size-4" />
                            </button>
                        )}
                    </span>
                    <div className="min-w-0 flex-1">{children}</div>
                </div>
                {help}
                {error && <p className="mt-1 text-xs text-zanix-red">{error}</p>}
            </div>
        );
    }
    return (
        <div>
            <div className="mb-1 flex items-center gap-1">
                <label htmlFor={`f-${field.name}`} className="text-sm font-medium">
                    {field.label}
                    {field.required && <span className="ms-0.5 text-zanix-red">*</span>}
                </label>
                {helpIcon}
                <span className="flex-1" />
                {translate && (
                    <button type="button" onClick={translate} title={t('In other languages')} aria-label={t('In other languages')} className="rounded text-zanix-graphite hover:text-zanix-red focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-zanix-red/50">
                        <LanguageIcon className="size-4" />
                    </button>
                )}
            </div>
            {children}
            {help}
            {error && <p className="mt-1 text-xs text-zanix-red">{error}</p>}
        </div>
    );
}

/** A field's help behind a small icon: hover shows it, a tap or a key opens it under the field. */
function HelpIcon({ open, onToggle, controls }: { open: boolean; onToggle: () => void; controls: string }) {
    const t = useT();
    return (
        <button
            type="button"
            onClick={onToggle}
            aria-expanded={open}
            aria-controls={controls}
            aria-label={t('Help')}
            className={`inline-flex rounded align-middle hover:text-zanix-ink focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-zanix-red/50 ${open ? 'text-zanix-ink' : 'text-zanix-graphite'}`}
        >
            <InformationCircleIcon aria-hidden className="size-4" />
        </button>
    );
}

/** A worked-out value (total, outstanding, status…): on its label's line, not a greyed-out box. */
function Figure({ field, value, label }: { field: DocFieldDef; value: DocValue; label?: string }) {
    return (
        <div className="flex items-baseline justify-between gap-3 border-b border-zanix-orbit/40 pb-1.5" title={field.help ?? undefined}>
            <span className="shrink-0 text-sm text-zanix-graphite">{field.label}</span>
            <span id={`f-${field.name}`} className="min-w-0 whitespace-pre-line break-words text-end text-sm font-medium tabular-nums text-zanix-ink">
                <Shown field={field} value={value} label={label} />
            </span>
        </div>
    );
}

/** A part's heading, small and grey in capitals, as on NLD. */
function SectionHeading({ children, className = 'mb-4' }: { children: ReactNode; className?: string }) {
    return <h3 className={`${className} text-xs font-semibold uppercase tracking-widest text-zanix-graphite`}>{children}</h3>;
}

/** A field of a viewed document: its label above its value, as text. "bare": the heading already names it. */
function InfoField({ field, value, label, bare = false }: { field: DocFieldDef; value: DocValue; label?: string; bare?: boolean }) {
    return (
        <div>
            {!bare && <div className="text-xs text-zanix-graphite">{field.label}</div>}
            <div id={`f-${field.name}`} className="mt-0.5 whitespace-pre-line break-words text-sm text-zanix-ink">
                <Shown field={field} value={value} label={label} />
            </div>
        </div>
    );
}

/** A viewed document's totals, as on NLD's invoice: amounts with their currency, a rule, the total in bold, then in words. */
function TotalsBlock({ fields, values, total, currency, inWords }: { fields: DocFieldDef[]; values: Values; total: string; currency: string | null; inWords: string | null }) {
    const at = fields.findIndex((f) => f.name === total);
    const line = (f: DocFieldDef, strong = false) => {
        const value = values[f.name] as DocValue;
        const zero = blank(value) || Number(value) === 0;
        return (
            <div key={f.name} className={`flex items-baseline justify-between gap-4 ${strong ? 'text-base' : `text-sm ${zero ? 'text-zanix-graphite/70' : 'text-zanix-ink'}`}`}>
                <span>{f.label}</span>
                <bdi dir="ltr" id={`f-${f.name}`} className={`tabular-nums ${strong ? 'font-semibold' : ''}`}>
                    {money(value, currency)}
                </bdi>
            </div>
        );
    };
    return (
        <div className="space-y-2 lg:col-start-2">
            {fields.slice(0, Math.max(at, 0)).map((f) => line(f))}
            {at >= 0 && <div className="border-t border-zanix-orbit pt-3">{line(fields[at], true)}</div>}
            {inWords && <p className="text-sm italic text-zanix-graphite">{inWords}</p>}
            {at >= 0 && fields.length > at + 1 && <div className="space-y-2 border-t border-zanix-orbit/40 pt-3">{fields.slice(at + 1).map((f) => line(f))}</div>}
        </div>
    );
}

/** "IQD 1,234.50": the currency, thousands grouped, two decimals at least. */
function money(value: DocValue, currency: string | null): string {
    const [whole, fraction = ''] = String(blank(value) ? '0' : value).split('.');
    const shown = `${whole.replace(/\B(?=(\d{3})+(?!\d))/g, ',')}.${fraction.replace(/0+$/, '').padEnd(2, '0')}`;
    return currency ? `${currency} ${shown}` : shown;
}

/** A value as text: amounts grouped, a link by its name, a choice by its label, a tick as Yes or No. */
function Shown({ field, value, label }: { field: DocFieldDef; value: DocValue; label?: string }) {
    const t = useT();
    if (field.type === 'check') return <>{value === true || value === 1 || value === '1' ? t('Yes') : t('No')}</>;
    if (blank(value)) return <>—</>;
    if (['currency', 'float', 'int'].includes(field.type)) return <bdi dir="ltr">{amount(String(value))}</bdi>;
    if (field.type === 'link') return <>{label ?? String(value)}</>;
    if (field.type === 'select') return <>{field.options?.find((o) => String(o.value) === String(value))?.label ?? String(value)}</>;
    return <>{String(value)}</>;
}

/** One column on phones, two on tablets, all of them on wide screens. */
function gridColumns(count: number): string {
    const wide: Record<number, string> = { 2: 'md:grid-cols-2', 3: 'md:grid-cols-2 xl:grid-cols-3', 4: 'md:grid-cols-2 xl:grid-cols-4', 5: 'md:grid-cols-2 xl:grid-cols-5', 6: 'md:grid-cols-3 xl:grid-cols-6' };
    return `grid-cols-1 ${wide[Math.min(count, 6)] ?? ''}`;
}

/** Columns that need little room, leaving it to the item and the amounts. */
const NARROW: Record<string, string> = {
    qty: 'w-20 min-w-20',
    uom_id: 'w-24 min-w-24',
    discount_percentage: 'w-24 min-w-24',
    discount_amount: 'w-28 min-w-28',
    batch_id: 'w-32 min-w-32',
};

/** 1200.000 as 1200: the zeros are only how the database keeps it. */
const plain = (value: DocValue) => (typeof value === 'string' && /^-?\d+\.\d+$/.test(value) ? value.replace(/\.?0+$/, '') : value);

/** A line a pricing rule adds for free; paired apart from paid ones, as it may move. */
const isFree = (row: Record<string, DocValue>) => row.is_free_item === true || row.is_free_item === 1 || row.is_free_item === '1';

/** Lines of a document (e.g. invoice items): add, remove and reorder rows; a read-only table shows its rows only. */
function ChildTable({
    field,
    rows,
    onChange,
    disabled,
    error,
    hint,
    errorKeys,
    labels,
    search,
    onAction,
    busy = false,
    note,
    title,
    flush = false,
}: {
    /** The section's name, shown as the table's heading (the section shows none). */
    title?: string;
    /** In a viewed document's card: the heading on a bar, the table edge to edge. */
    flush?: boolean;
    field: DocFieldDef;
    rows: Row[];
    onChange: (rows: Row[]) => void;
    disabled: boolean;
    error: (path: string) => string | undefined;
    /** Why a row's field is empty (a line without a price). */
    hint: (row: Row, field: string) => string | undefined;
    /** Every field marked wrong ("items.2.rate"), to open the row whose mistake the table doesn't show. */
    errorKeys: string[];
    labels: Record<string, Record<string, string>>;
    search: (field: DocFieldDef, row: Row) => ChoiceSearch;
    /** Runs one of the table's buttons (field.actions) on the unsaved form. */
    onAction?: (name: string) => void;
    busy?: boolean;
    /** What the last button said. */
    note?: { message: string; error: boolean };
}) {
    const t = useT();
    const columns = field.columns ?? [];
    // Like ERPNext's grid: the table shows some fields; a row opens to show all of them.
    const rowFields = field.rowFields ?? columns;
    const more = rowFields.length > columns.length;
    // The opened row follows its line when rows are moved or removed.
    const [opened, setOpened] = useState<string | null>(null);
    const keyOf = (row: Row, i: number) => row._key ?? String(row.id ?? i);
    const focusNew = useRef<string | null>(null);
    const body = useRef<HTMLTableSectionElement>(null);

    useEffect(() => {
        const hidden = errorKeys
            .map((key) => key.match(new RegExp(`^${field.name}\\.(\\d+)\\.(.+)$`)))
            .find((m) => m && !columns.some((c) => c.name === m[2]) && rows[Number(m[1])]);
        if (hidden) setOpened(keyOf(rows[Number(hidden[1])], Number(hidden[1])));
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [errorKeys.join('|')]);

    // A new line's first field takes the cursor, so typing can go on.
    useEffect(() => {
        if (!focusNew.current) return;
        body.current?.querySelector<HTMLElement>(`[data-row="${focusNew.current}"] input:not([disabled]), [data-row="${focusNew.current}"] select:not([disabled])`)?.focus();
        focusNew.current = null;
    }, [rows.length]);

    if (field.readOnly && rows.length === 0) return null;
    // Rows that only follow another field have nothing to add, move or remove.
    if (field.filledBy && rows.length === 0 && !note && !error(field.name)) return null;
    const movable = !disabled && !field.filledBy;
    // In a column: only what is needed, so it fits beside the other fields.
    const inline = !!field.inline;

    const input = (c: DocFieldDef, i: number, compact: boolean) => {
        const path = `${field.name}.${i}.${c.name}`;
        const linkLabel = labels[`${field.name}.${c.name}`]?.[String(rows[i][c.name] ?? '')];
        // Nothing to change (a worked-out amount, or a submitted invoice): the value as text.
        if (disabled || c.readOnly || c.fixed) {
            return (
                <span id={`f-${path}${compact ? '' : '-open'}`} className={`block px-2 py-1.5 text-sm ${['int', 'float', 'currency'].includes(c.type) ? 'text-end tabular-nums' : ''}`}>
                    <Shown field={c} value={rows[i][c.name]} label={linkLabel} />
                </span>
            );
        }
        return (
            <>
                <DocInput
                    id={`f-${path}${compact ? '' : '-open'}`}
                    field={c}
                    value={rows[i][c.name]}
                    onChange={(v) => change(i, c.name, v)}
                    disabled={disabled || c.readOnly}
                    invalid={!!error(path)}
                    search={c.type === 'link' || c.listed ? search(c, rows[i]) : undefined}
                    linkLabel={linkLabel}
                    compact={compact}
                />
                {error(path) && <p className="mt-1 text-xs text-zanix-red">{error(path)}</p>}
                {!error(path) && blank(rows[i][c.name]) && hint(rows[i], c.name) && <p className={`mt-1 text-xs text-zanix-graphite ${compact ? 'min-w-44' : ''}`}>{hint(rows[i], c.name)}</p>}
            </>
        );
    };

    // Typing one field may empty others it takes the place of (a discount as a % or an amount).
    const change = (i: number, name: string, value: DocValue) =>
        onChange(
            rows.map((row, r) => {
                if (r !== i) return row;
                const emptied = Object.entries(field.clears?.[name] ?? {}).filter(([, needs]) => needs === null || !blank(row[needs]));
                return { ...row, ...Object.fromEntries(emptied.map(([k]) => [k, null])), [name]: value };
            }),
        );
    const move = (i: number, by: number) => {
        const next = [...rows];
        [next[i], next[i + by]] = [next[i + by], next[i]];
        onChange(next);
    };

    return (
        <div className="col-span-full">
            {/* As on NLD: the heading on the left, Add row on the right. */}
            <div className={`flex items-center justify-between gap-3 ${flush ? 'border-b border-zanix-orbit/60 px-6 py-4' : 'mb-3'}`}>
                {title ? (
                    <SectionHeading className="">
                        {title}
                        {field.required && <span className="ms-0.5 text-zanix-red">*</span>}
                    </SectionHeading>
                ) : (
                    <div className="text-sm font-medium">
                        {field.label}
                        {field.required && <span className="ms-0.5 text-zanix-red">*</span>}
                    </div>
                )}
                {!disabled && !field.filledBy && (
                    <div className="flex flex-wrap items-center gap-2">
                        {(field.actions ?? []).map((action) => (
                            <button
                                key={action.name}
                                type="button"
                                disabled={busy}
                                className="inline-flex h-8 items-center gap-1 rounded-xl border border-zanix-orbit px-3 text-xs text-zanix-graphite hover:border-zanix-red hover:text-zanix-red disabled:opacity-50"
                                onClick={() => onAction?.(action.name)}
                            >
                                <ArrowPathIcon className={`size-4 ${busy ? 'animate-spin' : ''}`} aria-hidden="true" />
                                {action.label}
                            </button>
                        ))}
                        <button
                            type="button"
                            className="inline-flex h-8 items-center gap-1 rounded-xl border border-zanix-orbit px-3 text-xs text-zanix-graphite hover:border-zanix-red hover:text-zanix-red"
                            onClick={() => {
                                const key = `line-${++lines}`;
                                focusNew.current = key;
                                onChange([...rows, { ...Object.fromEntries(rowFields.map((c) => [c.name, c.type === 'check' ? false : null])), _key: key }]);
                            }}
                        >
                            <PlusIcon className="size-4" aria-hidden="true" />
                            {t('Add row')}
                        </button>
                    </div>
                )}
            </div>
            {note && (
                <p role="status" className={`mb-2 text-xs ${note.error ? 'text-zanix-red' : 'text-zanix-graphite'} ${flush ? 'px-6 pt-3' : ''}`}>
                    {note.message}
                </p>
            )}
            {field.help && <p className={`mb-2 text-xs text-zanix-graphite ${flush ? 'px-6 pt-3' : ''}`}>{field.help}</p>}
            {error(field.name) && <p className={`mb-2 text-xs text-zanix-red ${flush ? 'px-6 pt-3' : ''}`}>{error(field.name)}</p>}
            {(!inline || rows.length > 0) && <div className={`overflow-x-auto ${flush ? '' : 'rounded-xl border border-zanix-orbit/60'}`}>
                <table aria-label={field.label} className="w-full text-sm">
                    <thead className={`text-xs text-zanix-graphite ${flush ? 'bg-zanix-paper' : 'bg-white'}`}>
                        <tr className="border-b border-zanix-orbit/60">
                            {!inline && <th className="w-10 px-3 py-2.5 text-start font-semibold">#</th>}
                            {columns.map((c) => (
                                <th key={c.name} scope="col" className={`${inline || c.name in NARROW ? 'align-bottom' : 'whitespace-nowrap align-bottom'} px-3 py-2.5 font-semibold uppercase tracking-wider ${['int', 'float', 'currency'].includes(c.type) ? 'text-end' : 'text-start'}`}>
                                    {c.label}
                                    {c.required && <span className="ms-0.5 text-zanix-red">*</span>}
                                </th>
                            ))}
                            {(movable || more) && <th className={inline ? 'w-10' : 'w-24'} />}
                        </tr>
                    </thead>
                    <tbody ref={body}>
                        {rows.map((row, i) => (
                            <Fragment key={keyOf(row, i)}>
                            <tr data-row={keyOf(row, i)} className="border-t border-zanix-orbit/40 align-top">
                                {!inline && <td className="px-2 py-2 text-zanix-graphite">{i + 1}</td>}
                                {columns.map((c) => (
                                    <td key={c.name} className={`px-1 py-1 ${!inline && c.name in NARROW ? NARROW[c.name] : c.type === 'link' || c.listed ? (inline ? 'min-w-32' : 'min-w-56') : ['int', 'float', 'currency'].includes(c.type) ? (inline ? 'min-w-24' : 'min-w-28') : 'min-w-36'}`}>
                                        {input(c, i, true)}
                                    </td>
                                ))}
                                {(movable || more) && (
                                    <td className="whitespace-nowrap px-1 py-1 text-end">
                                        {more && (
                                            <IconButton label={t('Edit row')} onClick={() => setOpened(opened === keyOf(row, i) ? null : keyOf(row, i))} expanded={opened === keyOf(row, i)}>
                                                <PencilSquareIcon className="size-4" />
                                            </IconButton>
                                        )}
                                        {movable && (
                                        <>
                                        {!inline && (
                                            <>
                                                <IconButton label={t('Move up')} onClick={() => move(i, -1)} disabled={i === 0}>
                                                    <ArrowUpIcon className="size-4" />
                                                </IconButton>
                                                <IconButton label={t('Move down')} onClick={() => move(i, 1)} disabled={i === rows.length - 1}>
                                                    <ArrowDownIcon className="size-4" />
                                                </IconButton>
                                            </>
                                        )}
                                        <IconButton label={t('Remove row')} onClick={() => onChange(rows.filter((_, r) => r !== i))}>
                                            <TrashIcon className="size-4" />
                                        </IconButton>
                                        </>
                                        )}
                                    </td>
                                )}
                            </tr>
                            {opened === keyOf(row, i) && (
                                <tr className="bg-zanix-paper/60">
                                    <td colSpan={columns.length + 2} className="px-4 py-4">
                                        <div className="mb-3 flex items-center justify-between">
                                            <span className="text-sm font-medium">{t('Row :n', { n: i + 1 })}</span>
                                            <button type="button" className="text-sm text-zanix-graphite hover:text-zanix-red" onClick={() => setOpened(null)}>
                                                {t('Close')}
                                            </button>
                                        </div>
                                        <div className="grid gap-x-4 gap-y-3 sm:grid-cols-2 lg:grid-cols-3">
                                            {rowFields.map((c) => (
                                                <div key={c.name} className={c.type === 'text' ? 'sm:col-span-full' : ''}>
                                                    <label htmlFor={`f-${field.name}.${i}.${c.name}-open`} className="mb-1 block text-xs font-medium text-zanix-graphite">
                                                        {c.label}
                                                        {c.required && <span className="ms-0.5 text-zanix-red">*</span>}
                                                    </label>
                                                    {input(c, i, false)}
                                                    {c.help && <p className="mt-1 text-xs text-zanix-graphite">{c.help}</p>}
                                                </div>
                                            ))}
                                        </div>
                                    </td>
                                </tr>
                            )}
                            </Fragment>
                        ))}
                    </tbody>
                </table>
            </div>}
        </div>
    );
}

/** A doc type's own button: asks its questions (App\Forms\Input), then runs on the server. */
function ActionDialog({ action, url, onClose }: { action: Action; url: string; onClose: () => void }) {
    const t = useT();
    const [data, setData] = useState<Record<string, FieldValue>>(Object.fromEntries(action.fields.map((f) => [f.name, f.value ?? null])));
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [busy, setBusy] = useState(false);

    const go = () =>
        router.post(
            url,
            { data },
            {
                preserveScroll: true,
                forceFormData: Object.values(data).some((v) => v instanceof File),
                onStart: () => setBusy(true),
                onFinish: () => setBusy(false),
                onError: (e) => setErrors(e),
                onSuccess: () => onClose(),
            },
        );

    if (action.fields.length === 0) {
        return <Dialog title={action.label} yes={action.label} onYes={go} onNo={onClose} busy={busy} />;
    }

    return (
        <Dialog title={action.label} yes={action.label} onYes={go} onNo={onClose} busy={busy}>
            <div className="space-y-3">
                {action.fields.map((f) => (
                    <div key={f.name}>
                        <FormField field={{ ...f, value: data[f.name] }} onChange={(v) => setData((answers) => ({ ...answers, [f.name]: v }))} searchUrl={`${url}/options/${f.name}`} />
                        {errors[`data.${f.name}`] && <p className="mt-1 text-xs text-zanix-red">{errors[`data.${f.name}`]}</p>}
                    </div>
                ))}
            </div>
        </Dialog>
    );
}

/** One question with a few answers in words, instead of ticks that exclude each other (an item's variants). */
function Choice({ field, value, onChange, error }: { field: DocFieldDef; value?: string; onChange: (choice: FormChoice) => void; error?: string }) {
    return (
        <fieldset>
            <legend className="sr-only">{field.label}</legend>
            <div className="space-y-2">
                {(field.choices ?? []).map((o) => (
                    <label key={o.value} className={`flex cursor-pointer items-start gap-3 rounded-xl border px-3 py-2.5 ${o.value === value ? 'border-zanix-red bg-zanix-blush/20' : 'border-zanix-orbit hover:border-zanix-graphite'}`}>
                        <input type="radio" name={`f-${field.name}`} className="mt-0.5 size-4 accent-zanix-red" checked={o.value === value} onChange={() => onChange(o)} />
                        <span className="text-sm">
                            <span className="font-medium text-zanix-ink">{o.label}</span>
                            {o.help && <span className="mt-0.5 block text-xs text-zanix-graphite">{o.help}</span>}
                        </span>
                    </label>
                ))}
            </div>
            {error && <p className="mt-1 text-xs text-zanix-red">{error}</p>}
        </fieldset>
    );
}

function ToolButton({ label, onClick, expanded, children }: { label: string; onClick: () => void; expanded?: boolean; children: ReactNode }) {
    return (
        <button
            type="button"
            onClick={onClick}
            aria-expanded={expanded}
            className="inline-flex items-center gap-1.5 rounded-lg border border-zanix-orbit bg-white px-3 py-2 text-sm hover:border-zanix-red"
        >
            {children}
            {label}
        </button>
    );
}

function IconButton({ label, onClick, disabled, expanded, children }: { label: string; onClick: () => void; disabled?: boolean; expanded?: boolean; children: ReactNode }) {
    return (
        <button
            type="button"
            aria-label={label}
            title={label}
            aria-expanded={expanded}
            onClick={onClick}
            disabled={disabled}
            className={`rounded p-1.5 hover:text-zanix-red focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-zanix-red/50 disabled:opacity-30 ${expanded ? 'text-zanix-red' : 'text-zanix-graphite'}`}
        >
            {children}
        </button>
    );
}
