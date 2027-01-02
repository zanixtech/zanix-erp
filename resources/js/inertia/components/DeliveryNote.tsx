import { Link } from '@inertiajs/react';
import { CheckIcon, MagnifyingGlassIcon, XMarkIcon } from '@heroicons/react/24/outline';
import { useEffect, useRef, useState, type KeyboardEvent, type ReactNode } from 'react';
import { BOX, CARD, CELL, LINK, PLAIN, TALL, BarButton, Card, Choices, EntriesTable, Figure, Finder, Fold, Head, IconButton, Labelled, Line, Minus, NumberBox, Said, UnitSelect, Wrong, newKey, yes, type Entries, type FormDesignProps, type Hit, type ItemFacts } from './DesignParts';
import { CurrencyFields, DesignHead, Owes, useSelling, useUnsaved, type SellingInfo, type SellingScreen } from './SellingParts';
import DocInput, { type DocValue } from './DocInput';
import type { Row } from '../pages/Documents/Form';
import { useT } from '../lib/i18n';
import { amount, blank, figure, rounded } from '../lib/numbers';
import { freeShare } from '../lib/returns';
import type { DocFieldDef } from '../lib/types';

/**
 * The delivery note's own form design (Aga, 2027-01-02): which order, what goes out now, who delivers it and from
 * where; after it is submitted, who received it, what came back and the invoice. The fields and every rule are the doc
 * type's (App\Selling\Controllers\DeliveryNoteController, App\Selling\DeliveryReceipt); the order and what is left of
 * it come worked out from App\Selling\DeliveryNoteScreen.
 *
 * A row of the note stands for one line of the order (so_detail_id), free goods on rows of their own, as on the order.
 */

type OrderLine = { id: number; item: number; name: string; uom: number; unit: string; goods: boolean; ordered: string; left: string; factor: string; price: string; warehouse: number | null; batch: boolean; serial: boolean; stock: string | null; stockUnit: string };
type OrderRow = OrderLine & { /** Only free goods: from a promotion. */ gift: boolean; free: OrderLine | null };
type Order = { id: number; name: string; url: string | null; customer: string; date: string; by: string | null; closed: boolean; lines: OrderRow[] };
type FoundOrder = { id: number; name: string; customer: string; by: string | null };
type SentRow = { id: number; item: number; name: string; unit: string; qty: string; free: boolean; back: string; rate: string; amount: string; batch: string | null; serial: boolean; serials: string[]; backSerials: string[] };
type Sent = {
    van: string | null;
    receivedBy: string | null;
    receivedOn: string | null;
    back: string;
    backFree: string;
    invoiced: boolean;
    total: string;
    invoices: { name: string; draft: boolean; url: string | null }[];
    rows: SentRow[];
};

export type DeliveryScreen = SellingScreen & { vans: { id: number; name: string; rep: string | null; company: number }[]; warehouses: { id: number; name: string; company: number }[]; findsOrders: boolean };
export type DeliveryInfo = SellingInfo & {
    company?: number;
    state?: 'draft' | 'to_collect' | 'on_way' | 'to_invoice' | 'invoiced' | 'cancelled';
    order?: Order | null;
    /** The warehouses its lines leave from. */
    places?: { id: number; name: string }[];
    sent?: Sent | null;
    entries?: Entries | null;
};
type Props = FormDesignProps<DeliveryScreen, DeliveryInfo>;

/** The fields this design places itself; any other (a custom field) shows under More options. */
const PLACED = new Set(
    (
        'name customer_id sales_order_id posting_date company_id territory_id currency_id conversion_rate price_list_id set_warehouse_id delivery_van_id items total additional_discount_percentage discount_amount ' +
        'net_total total_taxes grand_total status per_billed base_grand_total total_qty remarks cost_center_id received_by received_on'
    ).split(' '),
);

const BLUE = 'bg-[#e8eefa] text-[#1d4c91]';
const MAIN = 'inline-flex min-h-11 items-center rounded-[10px] bg-zanix-red px-4 text-[15px] font-semibold text-white hover:bg-zanix-deep-red disabled:opacity-50';
const cell = 'py-2.5 pe-2';
const parse = (serials: unknown) => String(serials ?? '').split(/[\r\n,]+/).map((s) => s.trim()).filter(Boolean);
const lineOf = (row: Row) => figure(row.so_detail_id);

export default function DeliveryNote(props: Props) {
    const { screen, info, document, fields, values, editable, errors, busy, can, act } = props;
    const t = useT();
    const s = useSelling(props);
    const { patch, set, has, value, text, error, rows, field, cur, base, changing, money, total, totals, setStopped, isSaved, problem } = s;
    const sent = info.sent ?? null;
    const state = info.state ?? 'draft';
    const pill = useUnsaved(props) ?? {
        draft: [t('Draft'), BLUE],
        to_collect: [t('To collect'), BLUE],
        on_way: [t('On the way'), BLUE],
        to_invoice: [t('To invoice'), 'bg-[#fff0d9] text-zanix-late'],
        invoiced: [t('Invoiced'), 'bg-[#e3f1e8] text-[#1f5c38]'],
        cancelled: [t('Cancelled'), 'bg-zanix-blush/50 text-zanix-deep-red'],
    }[state];

    // ---- What is delivered: an order, or goods without one
    const orderId = figure(value('sales_order_id'));
    const [direct, setDirect] = useState(!screen.findsOrders || (!!document && !orderId));
    // Kept while the server works out the next answer.
    const known = useRef<Order | null>(null);
    if (info.order) known.current = info.order;
    const order = !direct && known.current?.id === orderId ? known.current : null;
    const ready = direct || orderId > 0;
    const company = info.company ?? figure(value('company_id'));
    const posting = text('posting_date') || new Date().toISOString().slice(0, 10);

    /** Everything that belonged to the order before. */
    const fromTheStart = { items: [] as Row[], taxes: [] as Row[], sales_order_id: null, customer_id: null, currency_id: null, conversion_rate: null, price_list_id: null, tax_template_id: null, cost_center_id: null, additional_discount_percentage: null, discount_amount: null };
    const choose = (without: boolean) => {
        if (without === direct) return;
        setDirect(without);
        setTyped({});
        patch(fromTheStart);
    };
    const pickOrder = (start: { values: Record<string, DocValue | Row[]>; order: Order }) => {
        known.current = start.order;
        setTyped({});
        const empty = Object.fromEntries((has.items?.rowFields ?? []).map((f) => [f.name, f.type === 'check' ? false : null]));
        patch({ ...start.values, items: (start.values.items as Row[]).map((row) => ({ ...empty, ...row, _key: newKey() })) });
    };

    // ---- What goes out of the order now
    const lines = order?.lines.filter((l) => figure(l.left) > 0 || figure(l.free?.left) > 0 || rows.some((r) => [l.id, l.free?.id].includes(lineOf(r)))) ?? [];
    const place = new Map(lines.flatMap((l, i) => [[l.id, i * 2], ...(l.free ? [[l.free.id, i * 2 + 1]] : [])] as [number, number][]));
    // What is typed on a line that has no row: "0" is an answer, empty isn't yet.
    const [typed, setTyped] = useState<Record<number, string>>(() =>
        document ? Object.fromEntries((info.order?.lines ?? []).filter((l) => l.free && !rows.some((r) => lineOf(r) === l.free!.id)).map((l) => [l.free!.id, '0'])) : {});
    const rowOf = (id: number) => rows.find((r) => lineOf(r) === id);
    const typedOf = (id: number) => (rowOf(id) ? String(rowOf(id)!.qty ?? '') : (typed[id] ?? ''));
    /** How many free ones go with a quantity: all that are left with all that is left, else their share when it is whole. */
    const freeWith = (l: OrderRow, qty: number) => (!l.free || qty <= 0 ? '' : qty === figure(l.left) ? l.free.left : (freeShare(qty, figure(l.ordered), figure(l.free.ordered), figure(l.free.left)) ?? ''));
    const put = (next: Record<number, { qty: string; serials?: string }>) => {
        const without = { ...typed };
        let all = [...rows];
        for (const [key, { qty, serials }] of Object.entries(next)) {
            const id = Number(key);
            const line = lines.flatMap((l) => [l as OrderLine, ...(l.free ? [l.free] : [])]).find((l) => l.id === id);
            const at = all.findIndex((r) => lineOf(r) === id);
            if (figure(qty) > 0) delete without[id];
            else without[id] = qty;
            if (figure(qty) <= 0) all = all.filter((_, i) => i !== at);
            else if (at >= 0) all[at] = { ...all[at], qty, ...(serials === undefined ? {} : { serial_nos: serials || null }) };
            else if (line) {
                const empty = Object.fromEntries((has.items?.rowFields ?? []).map((f) => [f.name, f.type === 'check' ? false : null]));
                const free = !lines.some((l) => l.id === id && !l.gift);
                all.push({ ...empty, so_detail_id: id, item_id: line.item, item_name: line.name, uom_id: line.uom, qty, serial_nos: serials || null, is_free_item: free, warehouse_id: figure(value('set_warehouse_id')) ? null : line.warehouse, _key: newKey() });
            }
        }
        all.sort((a, b) => (place.get(lineOf(a)) ?? 0) - (place.get(lineOf(b)) ?? 0));
        setTyped(without);
        set('items', all);
    };
    /** Goods typed: the free ones that go with them follow, until staff typed their own number. */
    const typeLine = (l: OrderRow, qty: string, serials?: string) => {
        const follows = l.free && figure(l.free.left) > 0 && !l.free.serial && (typedOf(l.free.id) === freeWith(l, figure(typedOf(l.id))) || figure(typedOf(l.id)) === 0 || figure(qty) === 0);
        put({ [l.id]: { qty, serials }, ...(follows ? { [l.free!.id]: { qty: freeWith(l, figure(qty)) } } : {}) });
    };
    const changeRow = (row: Row, next: Record<string, DocValue>) => set('items', rows.map((r) => (r === row ? { ...r, ...next } : r)));

    /** What the server said of a row, while it still is that row. */
    const told = (row?: Row) => {
        const found = row ? info.rows?.[rows.indexOf(row)] : undefined;
        return found?.item?.id === figure(row?.item_id) ? found : undefined;
    };
    const wrongs = (...own: (Row | undefined)[]) =>
        [...new Set(own.filter((r): r is Row => !!r).flatMap((r) => Object.keys(errors).filter((k) => k.startsWith(`values.items.${rows.indexOf(r)}.`)).map((k) => errors[k])))].map((m) => <Wrong key={m}>{m}</Wrong>);

    // ---- Goods without an order: items found by name or barcode
    const items = useRef<Record<number, ItemFacts>>({});
    for (const r of info.rows ?? []) if (r.item) items.current[r.item.id] = r.item;
    const latest = useRef(rows);
    latest.current = rows;
    const putRows = (next: Row[]) => {
        latest.current = next;
        set('items', next);
    };
    const addItem = (hit: Hit) => {
        items.current[hit.id] = hit;
        const there = latest.current.find((r) => figure(r.item_id) === hit.id && figure(r.uom_id) === hit.uom && !yes(r.is_free_item));
        if (there) return putRows(latest.current.map((r) => (r === there ? { ...r, qty: rounded(figure(r.qty) + 1, 6) } : r)));
        const empty = Object.fromEntries((has.items?.rowFields ?? []).map((f) => [f.name, f.type === 'check' ? false : null]));
        putRows([...latest.current, { ...empty, item_id: hit.id, item_name: hit.name, uom_id: hit.uom, qty: '1', _key: newKey() }]);
    };
    /** Typing one field empties those it takes the place of (a price of its own, a discount). */
    const typeRow = (row: Row, name: string, v: DocValue) => {
        const emptied = Object.entries(has.items?.clears?.[name] ?? {}).filter(([, needs]) => needs === null || !blank(row[needs]));
        putRows(latest.current.map((r) => (r === row ? { ...r, ...Object.fromEntries(emptied.map(([k]) => [k, null])), [name]: v } : r)));
    };

    // ---- Prices, shown when asked for, or when one is missing
    const [flipped, setFlipped] = useState(false);
    const unpriced = editable && direct && rows.some((r) => !!told(r) && blank(r.rate) && !yes(r.is_free_item));
    const prices = flipped || unpriced;

    // ---- Who takes it, from where
    const vans = screen.vans.filter((v) => v.company === company);
    const van = figure(value('delivery_van_id'));
    const warehouses = screen.warehouses.filter((w) => w.company === company);
    const own = [...new Set(rows.map((r) => figure(r.warehouse_id)).filter(Boolean))];
    const usual = figure(value('set_warehouse_id')) || (own.length === 0 && info.places?.length === 1 ? info.places[0].id : 0);
    const from = own.length === 0 ? usual : own.length === 1 && (rows.every((r) => !blank(r.warehouse_id)) || own[0] === usual) ? own[0] : 0;
    const several = from === 0 && (own.length > 0 || (info.places?.length ?? 0) > 1);
    const fromName = warehouses.find((w) => w.id === from)?.name ?? info.places?.find((w) => w.id === from)?.name ?? info.warehouse ?? null;
    const pickPlace = (id: number | null) => patch({ set_warehouse_id: id, items: rows.map((r) => ({ ...r, warehouse_id: null })) });
    useEffect(() => {
        if (editable && ready && !from && !several && warehouses.length === 1) props.set('set_warehouse_id', warehouses[0].id);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [ready, from, several, warehouses.length]);

    // ---- Adding it up
    const goods = lines.filter((l) => l.goods);
    const went = editable
        ? direct
            ? [rows.filter((r) => !yes(r.is_free_item)).reduce((n, r) => n + figure(r.qty), 0), rows.filter((r) => yes(r.is_free_item)).reduce((n, r) => n + figure(r.qty), 0) + (info.free ?? []).reduce((n, f) => n + figure(f.qty), 0)]
            : [goods.reduce((n, l) => n + (l.gift ? 0 : figure(typedOf(l.id))), 0), goods.reduce((n, l) => n + (l.gift ? figure(typedOf(l.id)) : figure(l.free && typedOf(l.free.id))), 0)]
        : [(sent?.rows ?? []).filter((r) => !r.free).reduce((n, r) => n + figure(r.qty), 0), (sent?.rows ?? []).filter((r) => r.free).reduce((n, r) => n + figure(r.qty), 0)];
    const out = rounded(went[0] + went[1], 6);
    const after = rounded(goods.reduce((n, l) => n + Math.max(figure(l.left) - figure(typedOf(l.id)), 0) + (l.free ? Math.max(figure(l.free.left) - figure(typedOf(l.free.id)), 0) : 0), 0), 6);

    const over = (() => {
        for (const l of lines) {
            if (figure(typedOf(l.id)) > figure(l.left)) return t('Only :count of :item are left to deliver.', { count: amount(l.left), item: l.name });
            if (l.free && figure(typedOf(l.free.id)) > figure(l.free.left)) return t('Only :count free ones are left of :item.', { count: amount(l.free.left), item: l.name });
        }
        return null;
    })();
    const lacking = rows.map((r) => ({ r, says: told(r) })).find(({ says }) => says?.short);
    const short = lacking ? t('Not enough :item in :warehouse.', { item: lacking.says!.item!.name, warehouse: lacking.says!.warehouse ?? fromName ?? '' }) : null;
    const unsaid = lines.find((l) => l.free && figure(l.free.left) > 0 && figure(typedOf(l.id)) > 0 && typedOf(l.free.id) === '');
    const ask = unsaid
        ? t('The free share of :count is :share. Type how many free ones go.', { count: amount(rounded(figure(typedOf(unsaid.id)), 6)), share: amount(rounded((figure(typedOf(unsaid.id)) * figure(unsaid.free!.ordered)) / figure(unsaid.ordered), 2)) })
        : null;
    const warning = over ?? ask ?? short;
    const pieces = (n: string) => (n === '1' ? t('1 piece goes out.') : t(':count pieces go out.', { count: amount(n) }));
    const result = warning ?? (figure(out) <= 0 ? '' : direct || !order ? pieces(out) : figure(after) > 0 ? t(':order will still have :count to deliver.', { order: order.name, count: amount(after) }) : t(':order will be fully delivered.', { order: order.name }));

    // ---- Saving, then submitting
    const stocked = direct ? rows.some((r) => items.current[figure(r.item_id)]?.stocked) : rows.length > 0 && goods.length > 0;
    const missing = (): string | null => {
        if (!ready) return t('Choose the order first.');
        if (direct && blank(value('customer_id'))) return t('Choose the customer first.');
        if (changing) return t('Type the exchange rate first.');
        if (direct && rows.length === 0) return t('Add at least one item first.');
        if (over) return over;
        if (!rows.some((r) => figure(r.qty) > 0)) return t('Type how many go out first.');
        if (ask) return ask;
        if (stocked && !from && !several && warehouses.length > 0) return t('Choose the warehouse the goods leave from.');
        return null;
    };
    const save = () => {
        const why = missing();
        setStopped(why);
        if (!why) props.save();
    };
    const submit = () => {
        const why = missing() ?? (isSaved ? null : t('Save it first, then submit.'));
        setStopped(why);
        if (!why) props.submit?.();
    };

    // ---- More options
    const marked = Object.keys(errors).map((k) => k.replace(/^values\./, '').split('.')[0]).join('|');
    const shownExtra = (f: DocFieldDef) => {
        if (['tax_template_id', 'taxes'].includes(f.name)) return direct && (screen.uses.taxes || !blank(values[f.name]));
        if (!editable && blank(values[f.name])) return false;
        return f.type !== 'table' || editable || ((values[f.name] as Row[] | undefined) ?? []).length > 0;
    };
    const extra = fields.filter((f) => !PLACED.has(f.name) && shownExtra(f));
    const [more, setMore] = useState(false);
    const [books, setBooks] = useState(false);
    useEffect(() => {
        const wrong = marked.split('|');
        if (wrong.some((n) => ['remarks', 'price_list_id', 'territory_id', 'company_id', 'additional_discount_percentage', 'discount_amount', ...extra.map((f) => f.name)].includes(n))) setMore(true);
        if (wrong.includes('cost_center_id')) setBooks(true);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [marked]);
    const half = 'min-w-0 flex-[1_1_200px]';
    const hasMore = editable || !blank(value('remarks')) || extra.length > 0 || !blank(value('territory_id'));

    const driver = sent?.van ?? null;
    const message = {
        draft: isSaved ? (fromName ? t('Submitting takes the goods out of :warehouse.', { warehouse: fromName }) : t('Submitting takes the goods out of stock.')) : t('Nothing leaves your stock until you submit.'),
        cancelled: t('This delivery is cancelled. Its goods are back in stock.'),
    }[state as string] ?? (fromName ? t('The goods are out of :warehouse.', { warehouse: fromName }) : t('The goods are out of stock.'));

    return (
        <div className="flex flex-col gap-5">
            <DesignHead props={props} title={document ? t('Delivery :name', { name: document.title }) : t('New delivery')} pill={pill} />

            {sent && state !== 'cancelled' && <Received sent={sent} driver={driver} from={fromName} order={order} can={can} act={act} busy={busy} errors={errors} />}

            <div className={props.summary ? 'grid gap-5 xl:grid-cols-[minmax(0,1fr)_280px]' : undefined}>
                <div className="flex min-w-0 flex-col gap-5">
                    <section className={`${CARD} flex flex-col gap-4`}>
                        <div className="flex flex-wrap items-center justify-between gap-3">
                            <h2 className="text-lg font-semibold">{editable ? t('What are you delivering?') : t('What was delivered')}</h2>
                            {editable && screen.findsOrders ? (
                                <div role="group" aria-label={t('What are you delivering?')} className="flex flex-wrap gap-1 rounded-[11px] bg-[#ebe7e6] p-[3px]">
                                    {[false, true].map((without) => (
                                        <button key={String(without)} type="button" aria-pressed={direct === without} onClick={() => choose(without)} className={`min-h-11 rounded-lg px-4 text-[15px] font-medium ${direct === without ? 'bg-white shadow-sm' : 'hover:bg-white/50'}`}>
                                            {without ? t('No order') : t('A sales order')}
                                        </button>
                                    ))}
                                </div>
                            ) : (
                                !editable && !orderId && <span className="text-zanix-graphite">{t('No order')}</span>
                            )}
                        </div>
                        {!direct && !orderId && editable && <OrderFinder onPick={pickOrder} />}
                        {!direct && orderId > 0 && (
                            <div className="flex flex-wrap items-center gap-x-8 gap-y-2 rounded-[10px] bg-[#f6f5f4] px-4 py-3.5">
                                <div className="flex-[1_1_200px]">
                                    <div className="font-semibold">
                                        {order?.url ? (
                                            <Link href={order.url} className="hover:text-zanix-red hover:underline">
                                                {order.name}
                                            </Link>
                                        ) : (
                                            (order?.name ?? props.linkLabel('sales_order_id', orderId) ?? t('Loading'))
                                        )}
                                        , {order?.customer ?? info.customer?.name ?? props.linkLabel('customer_id', value('customer_id'))}
                                    </div>
                                    {order && <div className="text-[13px] text-zanix-graphite">{t('Ordered on :date', { date: order.date })}</div>}
                                </div>
                                {order?.by && (
                                    <div>
                                        <div className="text-[13px] text-zanix-graphite">{t('Deliver by')}</div>
                                        <div className={`font-medium ${editable && order.by < posting ? 'text-zanix-late' : ''}`}>{editable && order.by < posting ? t(':date, late', { date: order.by }) : order.by}</div>
                                    </div>
                                )}
                                {editable && (
                                    <button type="button" className={LINK} onClick={() => (setTyped({}), patch(fromTheStart))}>
                                        {t('Change')}
                                    </button>
                                )}
                            </div>
                        )}
                        {!direct && error('sales_order_id') && <Wrong>{error('sales_order_id')}</Wrong>}
                        {direct && (
                            <>
                                <div className="flex flex-wrap items-start gap-4">
                                    <Labelled label={has.customer_id?.label ?? t('Customer')} htmlFor="f-customer_id" error={error('customer_id')} className="min-w-0 max-w-[520px] flex-[1_1_240px]">
                                        {editable && has.customer_id ? (
                                            <DocInput id="f-customer_id" field={has.customer_id} value={value('customer_id')} linkLabel={props.linkLabel('customer_id', value('customer_id'))} disabled={false} invalid={!!error('customer_id')}
                                                placeholder={t('Name or phone')} look={TALL} search={props.search(has.customer_id)} onChange={(v) => s.change('customer_id', v)} />
                                        ) : (
                                            <span id="f-customer_id" className="flex min-h-11 items-center text-[15px]">
                                                {props.linkLabel('customer_id', value('customer_id')) ?? info.customer?.name ?? '—'}
                                            </span>
                                        )}
                                    </Labelled>
                                    {(screen.currencies.length > 1 || !!error('conversion_rate')) && <CurrencyFields props={props} s={s} />}
                                </div>
                                {editable && <Owes props={props} s={s} />}
                            </>
                        )}
                        {error('customer_id') && !direct && <Wrong>{error('customer_id')}</Wrong>}
                    </section>

                    {ready && (
                        <section className={`${CARD} flex flex-col gap-3.5`}>
                            <div className="flex flex-wrap items-center justify-between gap-x-4 gap-y-1">
                                <h2 className="text-lg font-semibold">{editable ? t('What goes out now?') : t('What went out')}</h2>
                                {!unpriced && (
                                    <button type="button" aria-pressed={prices} className={LINK} onClick={() => setFlipped(!flipped)}>
                                        {prices ? t('Hide prices') : t('Show prices')}
                                    </button>
                                )}
                            </div>
                            {error('items') && <Wrong>{error('items')}</Wrong>}
                            {editable && direct && <Finder doctype="delivery_note" values={values} onPick={addItem} code={cur.code} />}
                            {editable && direct && rows.length === 0 && <p className="py-3 text-[15px] text-zanix-graphite">{t('No items yet. Scan or type one above.')}</p>}

                            {editable && !direct && lines.length > 0 && (
                                <Table label={t('What goes out now?')} width={prices ? 860 : 640}>
                                    <thead>
                                        <tr className="border-b border-zanix-bar">
                                            <Head>{t('Item')}</Head>
                                            {lines.some((l) => l.batch) && <Head width="w-[16%]">{t('Batch')}</Head>}
                                            <Head end width="w-[84px]">{t('Ordered')}</Head>
                                            <Head end width="w-[84px]">{t('Left')}</Head>
                                            <Head end width="w-[104px]">{t('Goes now')}</Head>
                                            {lines.some((l) => l.free || l.gift) && <Head end width="w-[88px]">{t('Free')}</Head>}
                                            {prices && <Head end width="w-[112px]">{t('Price, :currency', { currency: cur.code })}</Head>}
                                            {prices && <Head end width="w-[120px]">{t('Total, :currency', { currency: cur.code })}</Head>}
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {lines.map((l) => {
                                            const [row, freeRow] = [rowOf(l.id), l.free ? rowOf(l.free.id) : undefined];
                                            const many = figure(typedOf(l.id)) > figure(l.left);
                                            const says = [row, freeRow].map(told).find((x) => x?.short);
                                            const stock = told(row)?.stock ?? l.stock;
                                            const sub = many ? t('Only :count left', { count: amount(l.left) })
                                                : says ? t('Only :count in :warehouse', { count: amount(says.stock ?? '0'), warehouse: says.warehouse ?? fromName ?? '' })
                                                : [stock !== null ? t(':count :unit in stock', { count: amount(stock), unit: l.stockUnit }) : l.unit, l.gift ? t('Given free') : figure(l.free?.left) > 0 && t(':count free left', { count: amount(l.free!.left) })].filter(Boolean).join(', ');
                                            return (
                                                <tr key={l.id} className="border-b border-[#eeeae9] align-top">
                                                    <th scope="row" className={`${cell} text-start font-medium`}>
                                                        <span className="block pt-0.5">{l.name}</span>
                                                        <span className={`block text-[13px] font-normal ${many || says ? 'text-zanix-late' : 'text-zanix-graphite'}`}>{sub}</span>
                                                        {figure(l.factor) !== 1 && <span className="block text-[13px] font-normal text-zanix-graphite">{t('Counted in :unit', { unit: l.unit })}</span>}
                                                        {l.serial && row && <Serials label={t('Serial numbers of :item', { item: l.name })} value={row.serial_nos} onChange={(v) => changeRow(row, { serial_nos: v || null })} />}
                                                        {l.free?.serial && freeRow && <Serials label={t('Serial numbers of the free :item', { item: l.name })} value={freeRow.serial_nos} onChange={(v) => changeRow(freeRow, { serial_nos: v || null })} />}
                                                        {wrongs(row, freeRow)}
                                                    </th>
                                                    {lines.some((x) => x.batch) && (
                                                        <td className={cell}>
                                                            {l.batch && (row ?? freeRow) ? (
                                                                <Batch props={props} row={(row ?? freeRow)!} at={rows.indexOf((row ?? freeRow)!)} name={l.name} of={has.items} expiry={told(row ?? freeRow)?.expiry}
                                                                    onChange={(v) => set('items', rows.map((r) => (r === row || r === freeRow ? { ...r, batch_id: v } : r)))} />
                                                            ) : (
                                                                <Said start muted>
                                                                    {l.batch ? '' : t('None')}
                                                                </Said>
                                                            )}
                                                        </td>
                                                    )}
                                                    <td className={cell}>
                                                        <Said>{amount(l.ordered)}</Said>
                                                    </td>
                                                    <td className={cell}>
                                                        <Said>{amount(l.left)}</Said>
                                                    </td>
                                                    <td className={cell}>
                                                        {!l.gift && <NumberBox id={`f-goes-${l.id}`} label={t('How many go out of :item', { item: l.name })} look={CELL} placeholder="0" value={typedOf(l.id)} onChange={(v) => typeLine(l, v)} invalid={many} disabled={figure(l.left) <= 0 && !row} />}
                                                    </td>
                                                    {lines.some((x) => x.free || x.gift) && (
                                                        <td className={cell}>
                                                            {l.gift ? (
                                                                <NumberBox id={`f-goes-${l.id}`} label={t('Free ones of :item', { item: l.name })} look={CELL} placeholder="0" value={typedOf(l.id)} onChange={(v) => put({ [l.id]: { qty: v } })} invalid={many} />
                                                            ) : (
                                                                l.free && (figure(l.free.left) > 0 || freeRow) && (
                                                                    <NumberBox id={`f-free-${l.id}`} label={t('Free ones of :item', { item: l.name })} look={CELL} placeholder="0" value={typedOf(l.free.id)} onChange={(v) => put({ [l.free!.id]: { qty: v } })} invalid={figure(typedOf(l.free.id)) > figure(l.free.left) || unsaid === l} />
                                                                )
                                                            )}
                                                        </td>
                                                    )}
                                                    {prices && (
                                                        <td className={cell}>
                                                            <Said>{amount(l.price)}</Said>
                                                        </td>
                                                    )}
                                                    {prices && (
                                                        <td className={cell}>
                                                            <Said strong>{amount(blank(row?.amount) ? '0' : String(row!.amount))}</Said>
                                                        </td>
                                                    )}
                                                </tr>
                                            );
                                        })}
                                    </tbody>
                                </Table>
                            )}

                            {editable && direct && rows.length > 0 && (
                                <Table label={t('What goes out now?')} width={prices ? 760 : 560}>
                                    <thead>
                                        <tr className="border-b border-zanix-bar">
                                            <Head>{t('Item')}</Head>
                                            {rows.some((r) => items.current[figure(r.item_id)]?.batch) && <Head width="w-[18%]">{t('Batch')}</Head>}
                                            <Head end width="w-[104px]">{t('Quantity')}</Head>
                                            <Head width="w-[120px]">{t('Unit')}</Head>
                                            {prices && <Head end width="w-[120px]">{t('Price, :currency', { currency: cur.code })}</Head>}
                                            {prices && <Head end width="w-[120px]">{t('Total, :currency', { currency: cur.code })}</Head>}
                                            <th className="w-[52px]">
                                                <span className="sr-only">{t('Change')}</span>
                                            </th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {rows.map((row, i) => {
                                            const item = items.current[figure(row.item_id)];
                                            const name = item?.name ?? props.rowLabels['items.item_id']?.[String(row.item_id ?? '')] ?? String(row.item_name ?? '');
                                            const says = told(row);
                                            return (
                                                <tr key={row._key ?? row.id ?? i} className="border-b border-[#eeeae9] align-top">
                                                    <th scope="row" className={`${cell} text-start font-medium`}>
                                                        <span className="block pt-0.5">{name}</span>
                                                        {says?.stock != null && (
                                                            <span className={`block text-[13px] font-normal ${says.short ? 'text-zanix-late' : 'text-zanix-graphite'}`}>
                                                                {says.short ? t('Only :count in :warehouse', { count: amount(says.stock), warehouse: says.warehouse ?? fromName ?? '' }) : t(':count :unit in stock', { count: amount(says.stock), unit: item?.unit ?? '' })}
                                                            </span>
                                                        )}
                                                        {item?.serial && <Serials label={t('Serial numbers of :item', { item: name })} value={row.serial_nos} onChange={(v) => putRows(rows.map((r) => (r === row ? { ...r, serial_nos: v || null, qty: parse(v).length > 0 ? String(parse(v).length) : r.qty } : r)))} />}
                                                        {wrongs(row)}
                                                    </th>
                                                    {rows.some((r) => items.current[figure(r.item_id)]?.batch) && (
                                                        <td className={cell}>
                                                            {item?.batch ? <Batch props={props} row={row} at={i} name={name} of={has.items} expiry={says?.expiry} onChange={(v) => typeRow(row, 'batch_id', v)} /> : <Said start muted>{t('None')}</Said>}
                                                        </td>
                                                    )}
                                                    <td className={cell}>
                                                        <NumberBox id={`f-items.${i}.qty`} label={t('How many go out of :item', { item: name })} look={CELL} placeholder="0" value={String(row.qty ?? '')} onChange={(v) => typeRow(row, 'qty', v || null)} invalid={!!error(`items.${i}.qty`)} />
                                                    </td>
                                                    <td className={cell}>
                                                        {item && item.units.length > 1 && !lineOf(row) ? <UnitSelect label={t('Unit of :item', { item: name })} units={item.units} value={row.uom_id} onChange={(id) => typeRow(row, 'uom_id', id)} /> : <Said start>{item?.units.find((u) => u.id === figure(row.uom_id))?.name ?? item?.unit}</Said>}
                                                    </td>
                                                    {prices && (
                                                        <td className={cell}>
                                                            {lineOf(row) || yes(row.is_free_item) ? <Said>{amount(String(row.rate ?? '0'))}</Said> : <NumberBox id={`f-items.${i}.rate`} label={t('Price of :item', { item: name })} look={CELL} value={blank(row.rate) ? '' : String(row.rate)} onChange={(v) => typeRow(row, 'rate', v || null)} invalid={!!error(`items.${i}.rate`)} />}
                                                            {blank(row.rate) && props.hint(row, 'rate') && <span className="block pt-0.5 text-[13px] text-zanix-late">{props.hint(row, 'rate')}</span>}
                                                        </td>
                                                    )}
                                                    {prices && (
                                                        <td className={cell}>
                                                            <Said strong>{amount(blank(row.amount) ? '0' : String(row.amount))}</Said>
                                                        </td>
                                                    )}
                                                    <td className="py-2.5 text-end">
                                                        <IconButton label={t('Remove :item', { item: name })} onClick={() => putRows(latest.current.filter((r) => r !== row))}>
                                                            <XMarkIcon className="size-5" />
                                                        </IconButton>
                                                    </td>
                                                </tr>
                                            );
                                        })}
                                    </tbody>
                                </Table>
                            )}

                            {!editable && sent && <WentOut sent={sent} prices={prices} code={cur.code} />}

                            <div className="flex flex-wrap items-start justify-between gap-x-8 gap-y-2">
                                <div className={`text-[15px] ${editable && warning ? 'text-zanix-late' : 'text-zanix-graphite'}`}>
                                    {editable && result}
                                    {editable && (info.free ?? []).map((f, i) => (
                                        <div key={i} className="mt-1 font-medium text-[#1f5c38]">
                                            {t(':count :unit of :item free, from a promotion', { count: money(f.qty), unit: f.unit ?? '', item: f.name })}
                                        </div>
                                    ))}
                                </div>
                                {prices && (
                                    <div className="flex w-full flex-col gap-2 sm:w-[340px]">
                                        {figure(totals?.discounts) > 0 && <Line label={t('Discounts')} value={<Minus value={totals?.discounts} />} />}
                                        {figure(value('total_taxes')) !== 0 && <Line label={t('Taxes')} value={money(value('total_taxes'))} />}
                                        {sent && figure(sent.total) !== figure(total) && <Line label={t('Came back')} value={<Minus value={rounded(figure(total) - figure(sent.total), 3)} />} />}
                                        <div className="flex items-baseline justify-between gap-4">
                                            <span>{t('Total, :currency', { currency: cur.code })}</span>
                                            <bdi dir="ltr" id="f-grand_total" className="text-xl font-semibold tabular-nums">
                                                {money(sent?.total ?? total)}
                                            </bdi>
                                        </div>
                                    </div>
                                )}
                            </div>
                        </section>
                    )}

                    {ready && (
                        <section className={`${CARD} flex flex-col gap-4`}>
                            <h2 className="text-lg font-semibold">{vans.length > 0 || van > 0 ? (editable ? t('Who delivers it?') : t('Who delivers')) : t('From where, and when?')}</h2>
                            {editable && has.delivery_van_id && vans.length > 0 && (
                                <div role="group" aria-label={t('Who delivers it?')} className="flex flex-wrap gap-3">
                                    <Card on={!van} onClick={() => set('delivery_van_id', null)} title={t('Customer collects')} />
                                    {vans.map((v) => (
                                        <Card key={v.id} on={van === v.id} onClick={() => set('delivery_van_id', v.id)} title={v.name} detail={v.rep} />
                                    ))}
                                </div>
                            )}
                            {!editable && (vans.length > 0 || van > 0) && <p className="text-[15px]">{driver ?? t('Customer collects')}</p>}
                            {error('delivery_van_id') && <Wrong>{error('delivery_van_id')}</Wrong>}
                            <div className="flex flex-wrap items-start gap-4">
                                <Labelled label={t('Goods leave from')} htmlFor="f-set_warehouse_id" error={error('set_warehouse_id')} className="min-w-0 max-w-[340px] flex-[1_1_200px]">
                                    {editable ? (
                                        <select id="f-set_warehouse_id" className={TALL} value={from || ''} onChange={(e) => pickPlace(e.target.value ? Number(e.target.value) : null)}>
                                            {!from && <option value="">{several ? t('More than one warehouse') : t('Choose a warehouse')}</option>}
                                            {from > 0 && !warehouses.some((w) => w.id === from) && <option value={from}>{fromName}</option>}
                                            {warehouses.map((w) => (
                                                <option key={w.id} value={w.id}>
                                                    {w.name}
                                                </option>
                                            ))}
                                        </select>
                                    ) : (
                                        <span id="f-set_warehouse_id" className="flex min-h-11 items-center text-[15px]">
                                            {several ? t('More than one warehouse') : (fromName ?? '—')}
                                        </span>
                                    )}
                                </Labelled>
                                {field('posting_date', { label: t('Date'), className: 'flex-[0_1_200px]' })}
                            </div>
                        </section>
                    )}

                    {hasMore && (
                        <Fold title={t('More options')} detail={t('Note for the driver or the customer')} open={more} onToggle={() => setMore(!more)}>
                            <div className="flex flex-wrap items-start gap-3">
                                {field('remarks', { label: t('Note printed on the delivery note'), placeholder: t('For example: call before you arrive'), className: 'min-w-0 basis-full' })}
                                {direct && field('price_list_id', { className: half, placeholder: info.priceList ?? undefined })}
                                {direct && field('additional_discount_percentage', { label: t('Discount percent on the whole delivery'), className: half, placeholder: '0' })}
                                {direct && field('discount_amount', { label: t('Discount amount on the whole delivery'), className: half, placeholder: '0' })}
                                {screen.uses.territories && field('territory_id', { label: t('Territory, from the customer'), className: half })}
                                {direct && (screen.uses.companies || !!error('company_id')) && field('company_id', { className: half })}
                            </div>
                            {extra.length > 0 && (
                                <div className="grid gap-4 border-t border-zanix-line pt-4 sm:grid-cols-2">
                                    {extra.map((f) => (
                                        <div key={f.name} className={f.type === 'table' || f.type === 'text' ? 'sm:col-span-full' : undefined}>
                                            {props.block(f)}
                                        </div>
                                    ))}
                                </div>
                            )}
                        </Fold>
                    )}
                    {ready && (info.entries || has.cost_center_id) && (
                        <Fold title={t('Accounting details')} detail={t('Filled in by Zanix. Open to check or change.')} open={books} onToggle={() => setBooks(!books)}>
                            {field('cost_center_id', { className: 'max-w-[340px]', placeholder: info.costCenter ?? undefined })}
                            {info.entries && <EntriesTable entries={info.entries} code={base.code} />}
                        </Fold>
                    )}
                </div>
                {props.summary}
            </div>

            <aside aria-label={t('Total and next step')} className="sticky bottom-2 z-10 flex flex-wrap items-center gap-x-[18px] gap-y-3 rounded-[14px] bg-zanix-wine px-4 py-3 text-white sm:bottom-4 sm:px-5 sm:py-3.5">
                <Figure label={editable ? t('Goes out now') : t('Went out')} large>
                    {amount(out)}
                </Figure>
                {went[1] > 0 && <Figure label={t('Of them free')}>{amount(rounded(went[1], 6))}</Figure>}
                {editable && order && <Figure label={t('Left after this')}>{amount(after)}</Figure>}
                {sent && figure(sent.back) + figure(sent.backFree) > 0 && <Figure label={t('Came back')}>{amount(rounded(figure(sent.back) + figure(sent.backFree), 6))}</Figure>}
                <div role="status" className="flex-[1_1_130px] text-sm text-[#f7e3e6]">
                    {problem ?? message}
                </div>
                <div className="ms-auto flex flex-wrap gap-2.5">
                    {editable && !isSaved && (
                        <>
                            <BarButton main onClick={save} disabled={busy}>
                                {t('1. Save')}
                            </BarButton>
                            {(!document || props.submit) && <BarButton onClick={submit}>{t('2. Submit')}</BarButton>}
                        </>
                    )}
                    {editable && isSaved && (
                        <>
                            <span className="flex items-center gap-2 px-3 text-[#f0d3d8]">
                                <CheckIcon className="size-5" aria-hidden="true" />
                                {t('Saved')}
                            </span>
                            {props.submit && (
                                <BarButton main onClick={submit} disabled={busy}>
                                    {t('2. Submit')}
                                </BarButton>
                            )}
                        </>
                    )}
                    {!editable && (
                        <>
                            <Link href={props.listUrl} className="inline-flex min-h-12 items-center rounded-[10px] border border-[#a65465] px-4 font-medium text-[#f0d3d8] hover:bg-white/10">
                                {t('All deliveries')}
                            </Link>
                            {props.print && (
                                <BarButton main onClick={props.print}>
                                    {t('Print')}
                                </BarButton>
                            )}
                        </>
                    )}
                </div>
            </aside>
        </div>
    );
}

function Table({ label, width, children }: { label: string; width: number; children: ReactNode }) {
    return (
        <div className="relative overflow-x-auto pb-1">
            <table aria-label={label} className="w-full table-fixed text-[15px]" style={{ minWidth: width }}>
                {children}
            </table>
        </div>
    );
}

function Serials({ label, value, onChange }: { label: string; value: DocValue; onChange: (value: string) => void }) {
    const t = useT();
    return <textarea rows={2} aria-label={label} placeholder={t('Serial numbers, one on each line')} className={`${BOX} mt-1.5 px-3 py-2 font-normal`} value={String(value ?? '')} onChange={(e) => onChange(e.target.value)} />;
}

function Batch({ props, row, at, name, of, expiry, onChange }: { props: Props; row: Row; at: number; name: string; of?: DocFieldDef; expiry?: string | null; onChange: (value: DocValue) => void }) {
    const t = useT();
    const f = of?.rowFields?.find((x) => x.name === 'batch_id');
    if (!f) return null;
    return (
        <>
            <DocInput id={`f-items.${at}.batch_id`} field={{ ...f, label: t('Batch of :item', { item: name }) }} value={row.batch_id} onChange={onChange} disabled={false} invalid={!!props.errors[`values.items.${at}.batch_id`]}
                search={props.search(f, 'items', row)} linkLabel={props.rowLabels['items.batch_id']?.[String(row.batch_id ?? '')]} compact look={CELL} placeholder=" " />
            {expiry && <span className="block pt-0.5 text-[13px] text-zanix-graphite">{t('Expires :date', { date: expiry })}</span>}
        </>
    );
}

/** Only read: what went out, and what came back of it. */
function WentOut({ sent, prices, code }: { sent: Sent; prices: boolean; code: string }) {
    const t = useT();
    const back = sent.rows.some((r) => figure(r.back) > 0);
    return (
        <Table label={t('What went out')} width={360 + (back ? 120 : 0) + (prices ? 240 : 0)}>
            <thead>
                <tr className="border-b border-zanix-bar">
                    <Head>{t('Item')}</Head>
                    <Head end width="w-[130px]">{t('Went out')}</Head>
                    {back && <Head end width="w-[110px]">{t('Came back')}</Head>}
                    {prices && <Head end width="w-[120px]">{t('Price, :currency', { currency: code })}</Head>}
                    {prices && <Head end width="w-[120px]">{t('Total, :currency', { currency: code })}</Head>}
                </tr>
            </thead>
            <tbody>
                {sent.rows.map((r) => {
                    const notes = [r.free && t('Free, not charged'), r.batch && t('Batch :batch', { batch: r.batch }), r.serials.join(', '), r.backSerials.length > 0 && t('Came back: :serials', { serials: r.backSerials.join(', ') })].filter(Boolean);
                    return (
                        <tr key={r.id} className="border-b border-[#eeeae9] align-top">
                            <th scope="row" className={`${cell} text-start font-medium`}>
                                <span className="block pt-0.5">{r.name}</span>
                                {notes.length > 0 && <span className="block text-[13px] font-normal text-zanix-graphite">{notes.join(' · ')}</span>}
                            </th>
                            <td className={cell}>
                                <Said>
                                    {amount(r.qty)} {r.unit}
                                </Said>
                            </td>
                            {back && (
                                <td className={cell}>
                                    <Said>{figure(r.back) > 0 ? amount(r.back) : '—'}</Said>
                                </td>
                            )}
                            {prices && (
                                <td className={cell}>
                                    <Said>{amount(r.rate)}</Said>
                                </td>
                            )}
                            {prices && (
                                <td className={cell}>
                                    <Said strong>{amount(r.amount)}</Said>
                                </td>
                            )}
                        </tr>
                    );
                })}
            </tbody>
        </Table>
    );
}

/** Where the goods are, who received them, what came back, and the invoice. */
function Received({ sent, driver, from, order, can, act, busy, errors }: { sent: Sent; driver: string | null; from: string | null; order: Order | null; busy: boolean; errors: Record<string, string> } & Pick<Props, 'can' | 'act'>) {
    const t = useT();
    const waits = can.includes('received');
    const [name, setName] = useState('');
    const [part, setPart] = useState(false);
    const [back, setBack] = useState<Record<number, { qty: string; serials: string[] }>>({});
    const [stopped, setStopped] = useState<string | null>(null);
    // Free goods stand with the same item that was paid for.
    const taken = new Set<number>();
    const lines = sent.rows.filter((r) => !r.free).map((r) => {
        const free = sent.rows.find((f) => f.free && f.item === r.item && !taken.has(f.id));
        if (free) taken.add(free.id);
        return { main: r, free };
    });
    const all = [...lines, ...sent.rows.filter((r) => r.free && !taken.has(r.id)).map((r) => ({ main: r, free: undefined as SentRow | undefined }))];
    const type = (r: SentRow, qty: string, serials: string[] = []) => (setStopped(null), setBack({ ...back, [r.id]: { qty, serials } }));
    const confirm = () => {
        const over = all.find((l) => figure(back[l.main.id]?.qty) > figure(l.main.qty) || figure(l.free && back[l.free.id]?.qty) > figure(l.free?.qty));
        const why = name.trim() === '' ? t('Type who received it first.')
            : part && over ? (over.free ? t('Only :count and :free free of :item went out.', { count: amount(over.main.qty), free: amount(over.free.qty), item: over.main.name }) : t('Only :count of :item went out.', { count: amount(over.main.qty), item: over.main.name }))
            : part && !Object.values(back).some((b) => figure(b.qty) > 0) ? t('Type how many came back.')
            : null;
        setStopped(why);
        if (!why) act('received', { name: name.trim(), took: part ? 'part' : 'all', back: part ? JSON.stringify(Object.fromEntries(Object.entries(back).map(([id, b]) => [id, { qty: b.qty, serials: b.serials.join('\n') }]))) : null });
    };
    const wrong = stopped ?? errors['data.name'] ?? errors['data.back'] ?? errors['data.took'];
    const draft = sent.invoices.find((i) => i.draft && i.url);
    const done = sent.invoices.filter((i) => !i.draft);
    const came = figure(sent.back) + figure(sent.backFree) > 0;
    const quantity = figure(sent.back) > 0 ? (figure(sent.backFree) > 0 ? t(':count and :free free', { count: amount(sent.back), free: amount(sent.backFree) }) : amount(sent.back)) : t(':quantity free', { quantity: amount(sent.backFree) });
    const makes = can.includes('makeInvoice') && !draft;
    if (!waits && !sent.receivedBy && !draft && !makes && done.length === 0) return null;
    const backBox = (r: SentRow, label: string, title: string) =>
        r.serial ? (
            <span role="group" aria-label={label} className="flex basis-full flex-wrap items-center gap-1.5">
                <span className="pe-1.5 text-[15px] text-zanix-graphite">{title}</span>
                {r.serials.map((no) => {
                    const on = back[r.id]?.serials.includes(no) ?? false;
                    const next = on ? back[r.id].serials.filter((x) => x !== no) : [...(back[r.id]?.serials ?? []), no];
                    return (
                        <button key={no} type="button" aria-pressed={on} onClick={() => type(r, next.length > 0 ? rounded((next.length * figure(r.qty)) / r.serials.length, 6) : '', next)} className={`min-h-9 rounded-lg border px-2.5 text-[13px] ${on ? 'border-zanix-red bg-[#fff6f7] font-medium' : 'border-[#cfc8c7] bg-white hover:border-zanix-graphite'}`}>
                            <bdi dir="ltr">{no}</bdi>
                        </button>
                    );
                })}
            </span>
        ) : (
            <label className="flex items-center gap-2.5 text-[15px] text-zanix-graphite">
                {title}
                <span className="w-[92px]">
                    <NumberBox id={`f-back-${r.id}`} label={label} look={CELL} placeholder="0" value={back[r.id]?.qty ?? ''} onChange={(v) => type(r, v)} invalid={figure(back[r.id]?.qty) > figure(r.qty)} />
                </span>
            </label>
        );

    return (
        <section aria-label={t('What is next?')} className={`${CARD} flex flex-col gap-4`}>
            <h2 className="text-lg font-semibold">{!waits ? t('What is next?') : driver ? t('Did the customer receive it?') : t('Did they collect it?')}</h2>
            {waits && (
                <div className="flex flex-col gap-4">
                    <div className="flex flex-wrap items-end gap-x-5 gap-y-3">
                        <div className="flex-[1_1_260px] self-center">
                            <div className="font-semibold">{driver ? t('On the way with :van', { van: driver }) : t('Waiting for the customer')}</div>
                            <div className="text-sm text-zanix-graphite">{t('Type the name of the person who takes the goods.')}</div>
                        </div>
                        <Labelled label={t('Who received it?')} htmlFor="f-received" className="w-full max-w-[260px]">
                            <input id="f-received" type="text" autoComplete="off" maxLength={140} placeholder={t('Name')} className={TALL} value={name} onChange={(e) => (setStopped(null), setName(e.target.value))} aria-invalid={!!wrong && name.trim() === ''} />
                        </Labelled>
                        <button type="button" className={`${MAIN} min-h-[46px]`} disabled={busy} onClick={confirm}>
                            {t('They received it')}
                        </button>
                    </div>
                    {/* After the invoice, goods come back on a sales return. */}
                    {!sent.invoiced && (
                        <Choices label={t('Did they take everything?')}>
                            <Card on={!part} onClick={() => (setStopped(null), setPart(false))} title={t('Yes')} />
                            <Card on={part} onClick={() => setPart(true)} title={t('Not all of it')} />
                        </Choices>
                    )}
                    {part && (
                        <div className="flex flex-col rounded-xl bg-[#f6f5f4] px-4">
                            {all.map(({ main, free }) => (
                                <div key={main.id} className="flex flex-wrap items-center gap-x-5 gap-y-2 border-t border-zanix-line py-3 first:border-0">
                                    <span className="flex-[1_1_200px]">
                                        <span className="block font-medium">{main.name}</span>
                                        <span className="block text-[13px] text-zanix-graphite">
                                            {free ? t(':count and :free free went out', { count: amount(main.qty), free: amount(free.qty) }) : main.free ? t(':count free went out', { count: amount(main.qty) }) : t(':count went out', { count: amount(main.qty) })}
                                        </span>
                                    </span>
                                    {backBox(main, t('How many came back of :item', { item: main.name }), t('Came back'))}
                                    {free && backBox(free, t('Free ones that came back of :item', { item: main.name }), t('Free back'))}
                                </div>
                            ))}
                        </div>
                    )}
                    {wrong && (
                        <p role="alert" className="text-[15px] text-zanix-late">
                            {wrong}
                        </p>
                    )}
                </div>
            )}
            {sent.receivedBy && (
                <p className="text-[15px]">
                    {t('Received by :name, :date.', { name: sent.receivedBy, date: sent.receivedOn ?? '' })}{' '}
                    {came && (order ? t(':quantity came back to :warehouse and stay on :order.', { quantity, warehouse: from ?? t('stock'), order: order.name }) : t(':quantity came back to :warehouse.', { quantity, warehouse: from ?? t('stock') }))}
                </p>
            )}
            {(draft || makes || done.length > 0) && (
                <div className={`flex flex-wrap items-center gap-x-5 gap-y-3 ${waits || sent.receivedBy ? 'border-t border-zanix-line pt-4' : ''}`}>
                    <span className="flex-[1_1_240px] text-[15px] text-zanix-graphite">
                        {done.length > 0 ? (
                            <>
                                {t('Invoiced on')}{' '}
                                {done.map((i, n) => (
                                    <span key={i.name}>
                                        {n > 0 && ', '}
                                        {i.url ? (
                                            <Link href={i.url} className="font-medium text-zanix-red hover:underline">
                                                {i.name}
                                            </Link>
                                        ) : (
                                            i.name
                                        )}
                                    </span>
                                ))}
                            </>
                        ) : (
                            t('The invoice is only for what they took.')
                        )}
                    </span>
                    {draft && (
                        <Link href={draft.url!} className={waits ? `${PLAIN} inline-flex items-center` : MAIN}>
                            {t('Open invoice :name', { name: draft.name })}
                        </Link>
                    )}
                    {makes && (
                        <button type="button" className={waits ? PLAIN : MAIN} disabled={busy} onClick={() => act('makeInvoice')}>
                            {t('Make the invoice')}
                        </button>
                    )}
                </div>
            )}
        </section>
    );
}

/** An order's number, or its customer: what is still to be delivered. */
function OrderFinder({ onPick }: { onPick: (start: { values: Record<string, DocValue | Row[]>; order: Order }) => void }) {
    const t = useT();
    const [typed, setTyped] = useState('');
    const [hits, setHits] = useState<FoundOrder[] | null>(null);
    const [active, setActive] = useState(0);
    const [failed, setFailed] = useState<string | null>(null);
    const get = async (path: string) => {
        const response = await fetch(`/next/d/delivery_note/orders${path}`, { headers: { Accept: 'application/json' } });
        if (!response.ok) throw new Error(String(response.status));
        return response.json();
    };
    const ask = (q: string): Promise<FoundOrder[]> => get(`?${new URLSearchParams({ q })}`);
    const offline = () => setFailed(t('The orders could not be loaded. Check the connection and try again.'));
    useEffect(() => {
        const q = typed.trim();
        setFailed(null);
        setHits(null);
        if (q === '') return;
        let live = true;
        const timer = window.setTimeout(() => {
            ask(q)
                .then((found) => live && (setHits(found), setActive(0)))
                .catch(() => live && offline());
        }, 180);
        return () => {
            live = false;
            window.clearTimeout(timer);
        };
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [typed]);
    const pick = (hit?: FoundOrder) => hit && get(`/${hit.id}`).then(onPick).catch(offline);
    const onKeyDown = (e: KeyboardEvent<HTMLInputElement>) => {
        if ((e.key === 'ArrowDown' || e.key === 'ArrowUp') && hits?.length) {
            e.preventDefault();
            setActive((i) => (i + (e.key === 'ArrowDown' ? 1 : -1) + hits.length) % hits.length);
        } else if (e.key === 'Escape') {
            setTyped('');
        } else if (e.key === 'Enter') {
            e.preventDefault();
            const q = typed.trim();
            if (q === '') return;
            if (hits) return void pick(hits[active]);
            // A scanner presses Enter before the list comes: the order with exactly that number.
            ask(q)
                .then((found) => {
                    const exact = found.find((h) => h.name.toLowerCase() === q.toLowerCase()) ?? (found.length === 1 ? found[0] : undefined);
                    if (exact) void pick(exact);
                    else setHits(found);
                })
                .catch(offline);
        }
    };

    return (
        <div>
            <Labelled label={t('Find the order')} htmlFor="f-sales_order_id">
                <div className="relative">
                    <MagnifyingGlassIcon className="pointer-events-none absolute start-3.5 top-1/2 size-5 -translate-y-1/2 text-zanix-graphite" aria-hidden="true" />
                    <input id="f-sales_order_id" type="text" role="combobox" autoComplete="off" aria-expanded={!!hits?.length} aria-controls="orders-found" aria-activedescendant={hits?.length ? `order-${active}` : undefined}
                        placeholder={t('Order number or customer')} className={`${TALL} ps-11`} value={typed} onChange={(e) => setTyped(e.target.value)} onKeyDown={onKeyDown} />
                </div>
            </Labelled>
            {hits && typed.trim() !== '' && (
                <div id="orders-found" role="listbox" aria-label={t('Sales orders')} className="mt-1.5 rounded-xl border border-zanix-line bg-white p-1.5">
                    {hits.length === 0 && <p className="px-3 py-2.5 text-[15px] text-zanix-graphite">{t('No order with something left to deliver matches ":text".', { text: typed.trim() })}</p>}
                    {hits.map((h, i) => (
                        <button key={h.id} id={`order-${i}`} type="button" role="option" aria-selected={i === active} onMouseEnter={() => setActive(i)} onClick={() => pick(h)} className={`flex min-h-12 w-full flex-col justify-center rounded-lg px-3 py-1.5 text-start text-[15px] ${i === active ? 'bg-[#f6f5f4]' : ''}`}>
                            <span className="font-medium">
                                {h.name}, {h.customer}
                            </span>
                            {h.by && <span className="text-[13px] text-zanix-graphite">{t('Deliver by :date', { date: h.by })}</span>}
                        </button>
                    ))}
                </div>
            )}
            {failed && (
                <p role="alert" className="mt-1.5 text-sm text-zanix-late">
                    {failed}
                </p>
            )}
        </div>
    );
}
