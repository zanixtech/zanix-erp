import { Link } from '@inertiajs/react';
import { CheckIcon, MagnifyingGlassIcon, XMarkIcon } from '@heroicons/react/24/outline';
import { Fragment, useEffect, useRef, useState, type KeyboardEvent, type ReactNode } from 'react';
import { BarButton, BOX, CARD, Card, CELL, Choices, EntriesTable, Fact, Figure, Finder, Fold, Head, IconButton, LABEL, Labelled, Line, LINK, ManagerApproval, newKey, NumberBox, Said, TALL, UnitSelect, Wrong, yes, type Currency, type Entries, type FormDesignProps, type Hit, type ItemFacts, type Method } from './DesignParts';
import DocInput, { type DocValue } from './DocInput';
import type { Row } from '../pages/Documents/Form';
import { useT } from '../lib/i18n';
import { amount, blank, figure, rounded } from '../lib/numbers';
import { freeShare, spreadDamaged } from '../lib/returns';
import type { DocFieldDef } from '../lib/types';

/**
 * The sales return's own form design (Aga, 2027-01-02): which sale, what came back, what happens to the money and
 * where the goods go. The fields and every rule are the doc type's (App\Selling\Controllers\SalesReturnController);
 * the invoice, its lines and the amounts come worked out from App\Selling\SalesReturnScreen.
 *
 * A row of the return stands for one line of the invoice: goods that came back, free ones that came back, or free
 * ones they keep and pay for (is_kept). Lines nothing came back of have no row.
 */

type FreeLine = { id: number; item: number; name: string; uom: number; unit: string; sold: string; left: string; price: string; list: string | null; batch: string | null; warehouse: number | null; serial: boolean; serials: string[]; charge?: string | null };
type SaleLine = FreeLine & { free: FreeLine | null; /** Only free goods: another item given with the sale. */ gift: boolean };
type Sale = { id: number; name: string; customer: string; date: string; total: string; returned: string; paid: string; left: string; lines: SaleLine[] };
type Split = { applied: string; refunded: string };
type Found = { id: number; name: string; customerId: number; customer: string; company: number; date: string; total: string; currency: number; open: boolean; stock: boolean };

export type ReturnScreen = { info: unknown; newUrl: string | null; formUrl: string; methods: Method[]; warehouses: { id: number; name: string; company: number }[] };
export type ReturnInfo = {
    company?: number;
    currency?: Currency;
    baseCurrency?: Currency;
    customer?: { id: number; name: string } | null;
    walkIn?: string | null;
    invoice?: Sale | null;
    rows?: { line: number | null; kept: boolean; item: ItemFacts | null; rate: string | null; amount: string; warehouse: { id: number; name: string } | null }[];
    totals?: Record<'goods' | 'kept' | 'taxes' | 'total', string>;
    money?: Split & { credit: string; owed: string; after: string; orders: { cash: Split; debt: Split } | null };
    method?: number | null;
    approval?: { reasons: string[]; key: string } | null;
    entries?: Entries | null;
};

type Kind = 'paid' | 'free' | 'kept';
const GREY = 'rounded-xl bg-[#f6f5f4] px-4 py-3.5';
const NONE: Row[] = [];
/** Fields this design places itself, or that only follow the invoice; any other (a custom field) shows under More options. */
const PLACED = new Set(
    (
        'name customer_id return_against_id without_receipt posting_date company_id territory_id refund_mode payment_method_id cash_first update_stock goods_condition set_warehouse_id return_reason items taxes ' +
        'net_total total_taxes grand_total status applied_to_invoice refunded_amount credit_used base_grand_total currency_id conversion_rate price_list_id tax_template_id receivable_account_id discount_account_id ' +
        'cost_center_id approval_pin approved_by approved_by_id approved_for remarks total total_qty pos_shift_id'
    ).split(' '),
);
const parse = (serials: unknown) => String(serials ?? '').split(/[\r\n,]+/).map((s) => s.trim()).filter(Boolean);

export default function SalesReturn(props: FormDesignProps<ReturnScreen, ReturnInfo>) {
    const { screen, info, document, fields, values, editable, changed, errors } = props;
    const t = useT();
    const [stopped, setStopped] = useState<string | null>(null);
    const [fresh, setFresh] = useState(false);
    const said = JSON.stringify(errors);
    useEffect(() => setFresh(said !== '{}'), [said]);
    const edited = () => (setStopped(null), setFresh(false));
    const change = (name: string, v: DocValue) => (edited(), props.change(name, v));
    const patch = (next: Record<string, DocValue | Row[]>) => {
        edited();
        for (const [name, v] of Object.entries(next)) props.set(name, v);
    };
    const has = Object.fromEntries(fields.map((f) => [f.name, f])) as Record<string, DocFieldDef | undefined>;
    const value = (name: string) => values[name] as DocValue;
    const text = (name: string) => (blank(value(name)) ? '' : String(value(name)));
    const error = (path: string) => errors[`values.${path}`];
    const rows = (values.items ?? NONE) as Row[];

    // ---- Which sale
    const noReceipt = yes(value('without_receipt'));
    const against = figure(value('return_against_id'));
    // Kept while the server works out the next answer.
    const sale = useRef<Sale | null>(null);
    if (info.invoice) sale.current = info.invoice;
    const inv = !noReceipt && sale.current?.id === against ? sale.current : null;
    const ready = noReceipt || against > 0;
    const cur = info.currency ?? { id: 0, code: '', digits: 0 };
    const money = (v: unknown) => `${cur.code} ${amount(String(blank(v) ? '0' : v))}`;
    const company = info.company ?? figure(value('company_id'));

    /** Everything that belonged to the sale before. */
    const fromTheStart = { items: [] as Row[], taxes: [] as Row[], set_warehouse_id: null, cash_first: false, payment_method_id: null, goods_condition: 'Good', currency_id: null, conversion_rate: null, price_list_id: null, tax_template_id: null, territory_id: null };
    const choose = (without: boolean) => {
        if (without === noReceipt) return;
        setTyped({});
        patch({ ...fromTheStart, without_receipt: without, return_against_id: null, customer_id: null, update_stock: true, refund_mode: without ? 'Refund' : 'Credit on account' });
    };
    const pickSale = (hit: Found) => {
        setTyped({});
        patch({ ...fromTheStart, return_against_id: hit.id, customer_id: hit.customerId, company_id: hit.company, update_stock: hit.stock, refund_mode: 'Credit on account' });
    };
    const dropSale = () => {
        setTyped({});
        patch({ ...fromTheStart, return_against_id: null, customer_id: null });
    };

    // ---- What came back
    const lines = (inv?.lines ?? []).filter((l) => figure(l.left) > 0 || figure(l.free?.left) > 0 || rows.some((r) => [l.id, l.free?.id].includes(figure(r.invoice_detail_id))));
    const order = new Map(lines.flatMap((l, i) => [[`paid:${l.id}`, i * 3], ...(l.free ? [[`free:${l.free.id}`, i * 3 + 1], [`kept:${l.free.id}`, i * 3 + 2]] : [])] as [string, number][]));
    const freeIds = new Set(lines.flatMap((l) => (l.free ? [l.free.id] : [])));
    const kindOf = (r: Row): Kind => (yes(r.is_kept) ? 'kept' : freeIds.has(figure(r.invoice_detail_id)) ? 'free' : 'paid');
    const slotOf = (r: Row) => `${kindOf(r)}:${figure(r.invoice_detail_id)}`;
    const rowOf = (kind: Kind, id: number, among = rows) => among.find((r) => slotOf(r) === `${kind}:${id}`);
    // A 0 typed for free ones is an answer, though it makes no row.
    const [typed, setTyped] = useState<Record<string, string>>(() => {
        const first = (info.invoice?.lines ?? []).filter((l) => l.free && !rows.some((r) => figure(r.invoice_detail_id) === l.free!.id));
        return document ? Object.fromEntries(first.flatMap((l) => [[`free:${l.free!.id}`, '0'], [`kept:${l.free!.id}`, '0']])) : {};
    });
    const qtyText = (kind: Kind, id: number, among = rows) => {
        const row = rowOf(kind, id, among);
        return row ? String(row.qty ?? '') : (typed[`${kind}:${id}`] ?? '');
    };
    const sold = (l: SaleLine) => figure(qtyText('paid', l.id));
    const auto = (l: SaleLine, qty: number) => (l.free && !l.gift ? freeShare(qty, figure(l.sold), figure(l.free.sold), figure(l.free.left)) : null) ?? '';

    const [freeBack, setFreeBack] = useState(() => !document || rows.some((r) => yes(r.is_free_item)) || !rows.some((r) => lines.some((l) => l.free && l.id === figure(r.invoice_detail_id))));
    const [paysKept, setPaysKept] = useState(() => rows.some((r) => yes(r.is_kept)));
    const asksFree = lines.some((l) => l.free && figure(l.free.left) > 0 && (l.gift || sold(l) > 0)) && rows.some((r) => !yes(r.is_free_item) && !yes(r.is_kept));

    const mixed = text('goods_condition') === 'Some damaged';
    const damagedOf = (among: Row[]) => among.reduce((sum, r) => sum + figure(r.damaged_qty), 0);
    /** The rows with some quantities changed: none for 0, in the invoice's order, the damaged ones spread over them again. */
    const putQuantities = (next: Record<string, { text: string; serials?: string }>, lineOf: (slot: string) => FreeLine | undefined) => {
        const left = { ...typed };
        let all = [...rows];
        for (const [slot, { text: q, serials }] of Object.entries(next)) {
            const at = all.findIndex((r) => slotOf(r) === slot);
            const line = lineOf(slot);
            const [kind, id] = [slot.split(':')[0] as Kind, Number(slot.split(':')[1])];
            const counts = figure(q) > 0;
            if (counts) delete left[slot];
            else left[slot] = q;
            if (!counts) all = all.filter((_, i) => i !== at);
            else if (at >= 0) all[at] = { ...all[at], qty: q, ...(serials === undefined ? {} : { serial_nos: serials || null }) };
            else if (line) {
                const empty = Object.fromEntries((has.items?.rowFields ?? []).map((f) => [f.name, f.type === 'check' ? false : null]));
                all.push({ ...empty, invoice_detail_id: id, item_id: line.item, item_name: line.name, uom_id: line.uom, qty: q, serial_nos: serials || null, is_free_item: kind === 'free', is_kept: kind === 'kept', _key: newKey() });
            }
        }
        all.sort((a, b) => (order.get(slotOf(a)) ?? 0) - (order.get(slotOf(b)) ?? 0));
        if (mixed)
            for (const l of lines) {
                const own = all.map((r, i) => ({ r, i })).filter(({ r }) => !yes(r.is_kept) && [l.id, l.free?.id].includes(figure(r.invoice_detail_id)));
                const spread = spreadDamaged(Math.min(damagedOf(own.map(({ r }) => r)), own.reduce((sum, { r }) => sum + figure(r.qty), 0)), own.map(({ r }) => figure(r.qty)));
                own.forEach(({ i }, n) => (all[i] = { ...all[i], damaged_qty: spread[n] }));
            }
        setTyped(left);
        patch({ items: all });
    };
    const lineAt = (slot: string): FreeLine | undefined => {
        const [kind, id] = [slot.split(':')[0], Number(slot.split(':')[1])];
        return kind === 'paid' ? lines.find((l) => l.id === id) : (lines.find((l) => l.free?.id === id)?.free ?? undefined);
    };
    /** Goods typed: the free ones that go with them follow, until staff typed their own number. */
    const typeQty = (l: SaleLine, q: string, serials?: string) => {
        const next: Record<string, { text: string; serials?: string }> = { [`paid:${l.id}`]: { text: q, serials } };
        if (l.free && !l.gift && !l.free.serial) {
            const kind = freeBack ? 'free' : paysKept ? 'kept' : null;
            if (kind && (qtyText(kind, l.free.id) === auto(l, sold(l)) || figure(q) === 0)) next[`${kind}:${l.free.id}`] = { text: auto(l, figure(q)) };
        }
        putQuantities(next, lineAt);
    };
    /** Everything free moves to another answer: back, kept, or kept and paid for. */
    const answerFree = (back: boolean, pays: boolean, full = false) => {
        setFreeBack(back);
        setPaysKept(pays);
        const next: Record<string, { text: string; serials?: string }> = {};
        for (const l of lines) {
            if (full && !l.gift) next[`paid:${l.id}`] = { text: l.left, serials: l.serial ? l.serials.join('\n') : undefined };
            if (!l.free) continue;
            const share = full ? (figure(l.free.left) > 0 ? l.free.left : '') : auto(l, sold(l));
            next[`free:${l.free.id}`] = { text: back ? share : '', serials: back && full && l.free.serial ? l.free.serials.join('\n') : undefined };
            next[`kept:${l.free.id}`] = { text: !back && pays ? share : '' };
        }
        putQuantities(next, lineAt);
    };
    const keeping = asksFree && !freeBack;
    const showFree = asksFree && freeBack;

    /** What the server said of a row, while it still is that row. */
    const told = (row: Row) => {
        const found = info.rows?.[rows.indexOf(row)];
        return found && (noReceipt ? found.item?.id === figure(row.item_id) : found.line === figure(row.invoice_detail_id) && found.kept === yes(row.is_kept)) ? found : undefined;
    };
    const rowWrongs = (...own: (Row | undefined)[]) => [...new Set(own.filter((r): r is Row => !!r).flatMap((r) => Object.keys(errors).filter((k) => k.startsWith(`values.items.${rows.indexOf(r)}.`)).map((k) => errors[k])))];

    // Without a receipt: items found by name or barcode, at today's price.
    const known = useRef<Record<number, ItemFacts>>({});
    for (const r of info.rows ?? []) if (r.item) known.current[r.item.id] = r.item;
    const changeRow = (row: Row, next: Record<string, DocValue>) => patch({ items: rows.map((r) => (r === row ? { ...r, ...next } : r)) });
    const addItem = (hit: Hit) => {
        known.current[hit.id] = hit;
        if (hit.batch) return setStopped(t('":item" is kept in batches, so find the invoice it was sold on.', { item: hit.name }));
        const there = rows.find((r) => figure(r.item_id) === hit.id && figure(r.uom_id) === hit.uom);
        if (there) return changeRow(there, { qty: rounded(figure(there.qty) + 1, 6) });
        const empty = Object.fromEntries((has.items?.rowFields ?? []).map((f) => [f.name, f.type === 'check' ? false : null]));
        patch({ items: [...rows, { ...empty, item_id: hit.id, item_name: hit.name, uom_id: hit.uom, qty: '1', _key: newKey() }] });
    };

    const came = rows.filter((r) => !yes(r.is_kept));
    const pieces = came.filter((r) => !yes(r.is_free_item)).reduce((sum, r) => sum + figure(r.qty), 0);
    const freePieces = came.filter((r) => yes(r.is_free_item)).reduce((sum, r) => sum + figure(r.qty), 0);
    const totals = rows.length > 0 ? info.totals : undefined;
    const total = editable ? (totals?.total ?? '0') : text('grand_total') || '0';
    const count = pieces + freePieces === 0 ? t('Nothing typed yet')
        : freePieces > 0 ? t(':count pieces and :free free came back', { count: amount(rounded(pieces, 6)), free: amount(rounded(freePieces, 6)) })
        : t(pieces === 1 ? '1 piece came back' : ':count pieces came back', { count: amount(rounded(pieces, 6)) });

    // ---- The money
    const refund = value('refund_mode') === 'Refund';
    const split = rows.length > 0 || !editable ? info.money : undefined;
    const given = figure(split?.refunded);
    const offDebt = figure(split?.applied) + figure(split?.credit);
    const methods = screen.methods.filter((m) => m.currency === cur.id && m.company === company);
    const method = figure(value('payment_method_id'));
    const noMethod = t('No payment method takes :currency. Add one under Accounting, Payment Methods.', { currency: cur.code });
    const usual = (methods.find((m) => m.id === info.method) ?? methods[0])?.id ?? null;
    const giveBack = () => {
        if (!usual) return setStopped(noMethod);
        patch({ refund_mode: 'Refund', cash_first: true, payment_method_id: method || usual });
    };
    // A return without a receipt starts as money back: its cash box is known once the company's currency is.
    useEffect(() => {
        if (editable && refund && !method && usual && ready) props.set('payment_method_id', usual);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [usual, refund, method, ready]);
    const who = inv?.customer ?? info.customer?.name ?? info.walkIn ?? t('The customer');
    const result: string[] = [];
    if (split && figure(total) > 0) {
        if (given > 0) result.push(t(':name gets :amount now.', { name: who, amount: money(split.refunded) }));
        if (refund && inv && given < figure(total) && figure(split.applied) > 0 && (figure(inv.paid) > 0 ? yes(value('cash_first')) : true))
            result.push(figure(inv.paid) > 0 ? t('They only paid :amount, so the rest comes off the invoice.', { amount: money(inv.paid) }) : t('They have not paid anything yet, so it comes off the invoice.'));
        if (inv && figure(split.applied) > 0)
            result.push(figure(split.after) > 0 ? t(':invoice goes from :before left to pay to :after.', { invoice: inv.name, before: money(split.owed), after: money(split.after) }) : t(':invoice has nothing left to pay.', { invoice: inv.name }));
        if (figure(split.credit) > 0) result.push(t(':amount stays as credit for their other invoices.', { amount: money(split.credit) }));
    }

    // ---- The goods
    const toStock = yes(value('update_stock'));
    const goods = !toStock ? 'none' : text('goods_condition') || 'Good';
    const putGoods = (to: string) =>
        patch({ update_stock: to !== 'none', goods_condition: to === 'none' ? 'Good' : to, ...(to === 'Some damaged' ? { items: rows.map((r) => ({ ...r, damaged_qty: null })) } : {}) });
    const standing = (info.rows ?? []).filter((r) => !r.kept).map((r) => r.warehouse);
    const places = [...new Map(standing.filter((w) => w !== null).map((w) => [w.id, w])).values()];
    const warehouses = screen.warehouses.filter((w) => w.company === company);
    const place = figure(value('set_warehouse_id')) || (places.length === 1 && standing.every(Boolean) ? places[0].id : 0);
    const placeName = warehouses.find((w) => w.id === place)?.name ?? places.find((w) => w.id === place)?.name ?? props.linkLabel('set_warehouse_id', place);
    const pickPlace = (id: number | null) => patch({ set_warehouse_id: id, items: rows.map((r) => ({ ...r, warehouse_id: null })) });
    useEffect(() => {
        if (editable && noReceipt && !place && warehouses.length === 1) props.set('set_warehouse_id', warehouses[0].id);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [noReceipt, place, warehouses.length]);
    /** What came back, one entry per item of the sale: its paid and its free ones are damaged together. */
    const heaps = noReceipt ? came.map((r) => ({ key: String(r._key ?? r.id), name: known.current[figure(r.item_id)]?.name ?? String(r.item_name ?? ''), rows: [r] }))
        : lines.map((l) => ({ key: String(l.id), name: l.name, rows: came.filter((r) => [l.id, l.free?.id].includes(figure(r.invoice_detail_id))) })).filter((h) => h.rows.length > 0);
    const typeDamaged = (own: Row[], v: string) => {
        const spread = v === '' ? own.map(() => null) : spreadDamaged(figure(v), own.map((r) => figure(r.qty)));
        patch({ items: rows.map((r) => (own.includes(r) ? { ...r, damaged_qty: spread[own.indexOf(r)] } : r)) });
    };

    // ---- Approval, saving, then submitting
    const approved = !!props.approvedBy && !blank(value('approved_by_id')) && (blank(value('approved_for')) || !info.approval || value('approved_for') === info.approval.key);
    const askPin = editable && !!info.approval && figure(total) > 0 && !approved;
    const over = (() => {
        for (const l of lines) {
            if (sold(l) > figure(l.left)) return t('Only :count of :item can come back.', { count: amount(l.left), item: l.name });
            if (l.free && figure(qtyText('free', l.free.id)) + figure(qtyText('kept', l.free.id)) > figure(l.free.left)) return t('Only :count of :item were free.', { count: amount(l.free.left), item: l.free.name });
        }
        return null;
    })();
    const missing = (): string | null => {
        if (!ready) return t('Choose the invoice first.');
        if (came.length === 0) return t('Type how many came back first.');
        if (over) return over;
        const follows = lines.filter((l) => l.free && !l.gift && figure(l.free.left) > 0 && sold(l) > 0);
        if (showFree && follows.some((l) => qtyText('free', l.free!.id) === '')) return t('Type how many free ones came back.');
        if (keeping && paysKept && follows.some((l) => qtyText('kept', l.free!.id) === '')) return t('Type how many free ones they pay for.');
        if (toStock && mixed && damagedOf(came) <= 0) return t('Type how many are damaged.');
        if (toStock && mixed && heaps.some((h) => damagedOf(h.rows) > h.rows.reduce((s, r) => s + figure(r.qty), 0))) return t('More are damaged than came back.');
        if (noReceipt && blank(value('customer_id')) && (!refund || !info.walkIn)) return refund ? t('Choose a customer first.') : t('Choose the customer, so Zanix knows whose debt goes down.');
        if (refund && !method) return methods.length > 0 ? t('Choose the payment method.') : noMethod;
        if (noReceipt && toStock && goods !== 'Damaged' && !place && warehouses.length > 0) return t('Choose the warehouse the goods go to.');
        return null;
    };
    const save = (extra = {}) => {
        const why = missing();
        setStopped(why);
        if (!why) props.save(extra);
    };
    const isSaved = !!document && !changed;
    const submit = () => {
        const why = missing();
        if (why) return setStopped(why);
        if (!isSaved) return setStopped(t('Save it first, then submit.'));
        if (askPin) return setStopped(t('A manager must approve it first.'));
        props.submit?.();
    };

    const wrong = [...new Set(Object.values(errors))];
    const status = document?.status;
    const draft = editable || (!!status && status.color === 'gray');
    const pill = !document ? [t('Not saved'), 'bg-[#fff0d9] text-zanix-late'] : editable && changed ? [t('Changes not saved'), 'bg-[#fff0d9] text-zanix-late']
        : status?.color === 'success' ? [status.label, 'bg-[#e3f1e8] text-[#1f5c38]'] : status?.color === 'danger' ? [status.label, 'bg-zanix-blush/50 text-zanix-deep-red'] : [status?.label ?? '', 'bg-[#e8eefa] text-[#1d4c91]'];
    const next = !editable ? (status?.color === 'success' ? t('The return is recorded.') : '')
        : over ?? (came.length === 0 || (noReceipt && !place && ['Good', 'Some damaged'].includes(goods)) ? '' : goods === 'none' ? t('Stock does not change.') : goods === 'Damaged' ? t('Goods go to the damaged goods warehouse.')
            : mixed ? t('Good ones go to :warehouse, damaged ones are kept apart.', { warehouse: placeName ?? t('where they were sold from') }) : t('Goods go back to :warehouse.', { warehouse: placeName ?? t('where they were sold from') }));

    const [more, setMore] = useState(false);
    const [books, setBooks] = useState(false);
    const extra = fields.filter((f) => !PLACED.has(f.name) && (editable || !blank(values[f.name])));
    const companies = new Set(screen.warehouses.map((w) => w.company)).size > 1 || !!error('company_id');
    const inMore = ['posting_date', 'return_reason', 'remarks', 'territory_id', 'company_id', ...extra.map((f) => f.name)];
    const marked = Object.keys(errors).map((k) => k.replace(/^values\./, '').split('.')[0]).join('|');
    useEffect(() => {
        if (marked.split('|').some((n) => inMore.includes(n))) setMore(true);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [marked]);

    const field = (name: string, own: { label?: string; placeholder?: string; className?: string } = {}) => {
        const f = has[name];
        if (!f) return null;
        return (
            <Labelled label={own.label ?? f.label} htmlFor={`f-${name}`} error={error(name)} className={own.className}>
                {editable && !f.readOnly ? (
                    <DocInput id={`f-${name}`} field={f} value={value(name)} onChange={(v) => change(name, v)} disabled={false} invalid={!!error(name)} search={f.type === 'link' ? props.search(f) : undefined}
                        linkLabel={props.linkLabel(name, value(name))} placeholder={own.placeholder} look={f.type === 'text' ? `${BOX} px-3.5 py-2.5` : TALL} />
                ) : (
                    <span id={`f-${name}`} className="flex min-h-11 items-center whitespace-pre-line text-[15px]">
                        {blank(value(name)) ? '—' : (props.linkLabel(name, value(name)) ?? f.options?.find((o) => String(o.value) === text(name))?.label ?? text(name))}
                    </span>
                )}
            </Labelled>
        );
    };
    const wrongs = (...own: (Row | undefined)[]) => rowWrongs(...own).map((m) => <Wrong key={m}>{m}</Wrong>);
    const cell = 'py-2.5 pe-2';

    return (
        <div className="flex flex-col gap-5">
            <div>
                <nav className="text-[13px] text-zanix-graphite" aria-label={t('Where you are')}>
                    {props.module} <span aria-hidden="true">/</span>{' '}
                    <Link href={props.listUrl} className="hover:text-zanix-red">
                        {t('Sales returns')}
                    </Link>
                </nav>
                <div className="mt-2 flex flex-wrap items-center gap-x-3.5 gap-y-2">
                    <h1 className="text-[28px] font-semibold leading-tight tracking-tight">{document ? t('Return :name', { name: document.title }) : t('New return')}</h1>
                    <span className={`rounded-full px-3 py-1 text-sm font-medium ${pill[1]}`}>{pill[0]}</span>
                    {document?.amendedFrom && <span className="text-sm text-zanix-graphite">{t('Amended from :name', { name: document.amendedFrom })}</span>}
                </div>
                {document && <div className="mt-2 flex flex-wrap items-center gap-2 empty:hidden">{props.toolbar}</div>}
            </div>

            {wrong.length > 0 && (
                <div role="alert" className="rounded-xl border border-zanix-red/40 bg-zanix-blush/40 p-3 text-sm text-zanix-deep-red">
                    {wrong.map((message) => (
                        <p key={message}>{message}</p>
                    ))}
                </div>
            )}

            <div className={props.summary ? 'grid gap-5 xl:grid-cols-[minmax(0,1fr)_280px]' : undefined}>
                <div className="flex min-w-0 flex-col gap-5">
                    <section className={`${CARD} flex flex-col gap-4`}>
                        <div className="flex flex-wrap items-center justify-between gap-3">
                            <h2 className="text-lg font-semibold">{t('Which sale is it?')}</h2>
                            {editable ? (
                                <div role="group" aria-label={t('Which sale is it?')} className="flex flex-wrap gap-1 rounded-[11px] bg-[#ebe7e6] p-[3px]">
                                    {[false, true].map((without) => (
                                        <button key={String(without)} type="button" aria-pressed={noReceipt === without} onClick={() => choose(without)} className={`min-h-11 rounded-lg px-4 text-[15px] font-medium ${noReceipt === without ? 'bg-white shadow-sm' : 'hover:bg-white/50'}`}>
                                            {without ? t('No receipt') : t('They have the invoice')}
                                        </button>
                                    ))}
                                </div>
                            ) : (
                                noReceipt && <span className="text-zanix-graphite">{t('No receipt')}</span>
                            )}
                        </div>
                        {!noReceipt && !against && editable && <InvoiceFinder onPick={pickSale} />}
                        {!noReceipt && error('return_against_id') && <Wrong>{error('return_against_id')}</Wrong>}
                        {!noReceipt && against > 0 && (
                            <div className="flex flex-wrap items-center gap-x-8 gap-y-2 rounded-[10px] bg-[#f6f5f4] px-4 py-3.5">
                                <div className="flex-[1_1_200px]">
                                    <div className="font-semibold">
                                        {inv ? (
                                            <>
                                                <Link href={`/next/d/sales_invoice/${inv.id}`} className="hover:text-zanix-red hover:underline">
                                                    {inv.name}
                                                </Link>
                                                , {inv.customer}
                                            </>
                                        ) : (
                                            (props.linkLabel('return_against_id', against) ?? t('Loading'))
                                        )}
                                    </div>
                                    {inv && <div className="text-[13px] text-zanix-graphite">{t('Sold on :date.', { date: inv.date })}</div>}
                                </div>
                                {inv &&
                                    ([[t('Invoice total'), inv.total], ...(editable ? [[t('They paid'), inv.paid]] : []), ...(figure(inv.returned) > 0 ? [[editable ? t('Came back before') : t('Came back'), inv.returned]] : []), [t('Left to pay'), inv.left]] as [string, string][]).map(([label, v]) => (
                                        <div key={label}>
                                            <div className="text-[13px] text-zanix-graphite">{label}</div>
                                            <bdi dir="ltr" className="font-medium tabular-nums">
                                                {money(v)}
                                            </bdi>
                                        </div>
                                    ))}
                                {editable && (
                                    <button type="button" onClick={dropSale} className={LINK}>
                                        {t('Change')}
                                    </button>
                                )}
                            </div>
                        )}
                        {noReceipt && (
                            <>
                                {field('customer_id', { label: t('Customer'), className: 'max-w-[520px]', placeholder: refund && info.walkIn ? t('Name or phone, or leave empty') : t('Name or phone') })}
                                {editable && <div className="rounded-[10px] bg-[#fff4e2] px-4 py-3 text-zanix-late">{t("Zanix uses today's price, and a manager must approve it.")}</div>}
                            </>
                        )}
                    </section>

                    {ready && (
                        <section className={`${CARD} flex flex-col gap-3.5`}>
                            <div className="flex flex-wrap items-center justify-between gap-x-4 gap-y-1">
                                <h2 className="text-lg font-semibold">{t('What came back?')}</h2>
                                {editable && inv && (
                                    <button type="button" className={LINK} onClick={() => answerFree(freeBack, paysKept, true)}>
                                        {t('Everything came back')}
                                    </button>
                                )}
                            </div>
                            {error('items') && <Wrong>{error('items')}</Wrong>}
                            {editable && noReceipt && <Finder doctype="sales_return" values={values} onPick={addItem} code={cur.code} />}

                            {editable && inv && (
                                <div className="relative overflow-x-auto pb-1">
                                    <table aria-label={t('What came back?')} className="w-full min-w-[680px] table-fixed text-[15px]">
                                        <thead>
                                            <tr className="border-b border-zanix-bar">
                                                <Head>{t('Item')}</Head>
                                                <Head end width="w-[96px]">{t('Sold')}</Head>
                                                <Head end width="w-[112px]">{t('Came back')}</Head>
                                                {showFree && <Head end width="w-[100px]">{t('Free back')}</Head>}
                                                <Head end width="w-[150px]">{t('Price they paid, :currency', { currency: cur.code })}</Head>
                                                <Head end width="w-[130px]">{t('Total, :currency', { currency: cur.code })}</Head>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            {lines.map((l) => {
                                                const [row, freeRow] = [rowOf('paid', l.id), l.free ? rowOf('free', l.free.id) : undefined];
                                                const many = sold(l) > figure(l.left);
                                                const before = figure(l.sold) - figure(l.left);
                                                const sub = l.gift ? t('Given free') : many ? (before > 0 ? t('Only :count can still come back', { count: amount(l.left) }) : t('Only :count were sold', { count: amount(l.sold) }))
                                                    : l.free ? t(':count more were free', { count: amount(l.free.sold) })
                                                    : figure(l.list) > figure(l.price) ? t('Was :price, less :percent%', { price: amount(l.list!), percent: rounded(((figure(l.list) - figure(l.price)) / figure(l.list)) * 100, 2) }) : l.unit;
                                                return (
                                                    <tr key={l.id} className="border-b border-[#eeeae9] align-top">
                                                        <th scope="row" className={`${cell} text-start font-medium`}>
                                                            <span className="block pt-0.5">{l.name}</span>
                                                            <span className={`block text-[13px] font-normal ${many ? 'text-zanix-late' : 'text-zanix-graphite'}`}>{sub}</span>
                                                            {(l.batch || (!many && before > 0)) && (
                                                                <span className="block text-[13px] font-normal text-zanix-graphite">
                                                                    {[l.batch && t('Batch :batch', { batch: l.batch }), !many && before > 0 && t(':count came back before', { count: amount(rounded(before, 6)) })].filter(Boolean).join(' · ')}
                                                                </span>
                                                            )}
                                                            {l.serial && !l.gift && <Serials line={l} row={row} onChange={(nos, q) => typeQty(l, q, nos)} />}
                                                            {showFree && l.free?.serial && <Serials line={l.free} row={freeRow} free onChange={(nos, q) => putQuantities({ [`free:${l.free!.id}`]: { text: q, serials: nos } }, lineAt)} />}
                                                            {wrongs(row, freeRow, l.free ? rowOf('kept', l.free.id) : undefined)}
                                                        </th>
                                                        <td className={cell}>
                                                            <Said>{amount(l.sold)}</Said>
                                                        </td>
                                                        <td className={cell}>
                                                            {!l.gift && (
                                                                <NumberBox id={`f-back-${l.id}`} label={t('How many came back of :item', { item: l.name })} look={CELL} placeholder="0" value={qtyText('paid', l.id)} onChange={(v) => typeQty(l, v)} invalid={many} disabled={figure(l.left) <= 0} />
                                                            )}
                                                        </td>
                                                        {showFree && (
                                                            <td className={cell}>
                                                                {l.free && figure(l.free.left) > 0 && (l.gift || sold(l) > 0) && (
                                                                    <NumberBox id={`f-free-${l.id}`} label={t('Free ones that came back of :item', { item: l.name })} look={CELL} placeholder="0" value={qtyText('free', l.free.id)} onChange={(v) => putQuantities({ [`free:${l.free!.id}`]: { text: v } }, lineAt)}
                                                                        invalid={figure(qtyText('free', l.free.id)) > figure(l.free.left)} />
                                                                )}
                                                            </td>
                                                        )}
                                                        <td className={cell}>
                                                            <Said>{l.gift ? '0' : amount(l.price)}</Said>
                                                        </td>
                                                        <td className={cell}>
                                                            <Said strong>{amount(blank(row?.amount) ? '0' : String(row!.amount))}</Said>
                                                        </td>
                                                    </tr>
                                                );
                                            })}
                                        </tbody>
                                    </table>
                                </div>
                            )}

                            {editable && noReceipt && rows.length > 0 && (
                                <div className="relative overflow-x-auto pb-1">
                                    <table aria-label={t('What came back?')} className="w-full min-w-[680px] table-fixed text-[15px]">
                                        <thead>
                                            <tr className="border-b border-zanix-bar">
                                                <Head>{t('Item')}</Head>
                                                <Head end width="w-[112px]">{t('Came back')}</Head>
                                                <Head width="w-[120px]">{t('Unit')}</Head>
                                                <Head end width="w-[150px]">{t("Today's price, :currency", { currency: cur.code })}</Head>
                                                <Head end width="w-[130px]">{t('Total, :currency', { currency: cur.code })}</Head>
                                                <th className="w-[52px]">
                                                    <span className="sr-only">{t('Change')}</span>
                                                </th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            {rows.map((row, i) => {
                                                const item = known.current[figure(row.item_id)];
                                                const name = item?.name ?? String(row.item_name ?? '');
                                                const answer = told(row);
                                                // Today's price follows the price list; only an item without one has its price typed.
                                                const typesPrice = !!answer && (blank(row.price_list_rate) || (!blank(row.rate) && figure(row.rate) !== figure(row.price_list_rate)));
                                                return (
                                                    <tr key={row._key ?? row.id ?? i} className="border-b border-[#eeeae9] align-top">
                                                        <th scope="row" className={`${cell} text-start font-medium`}>
                                                            <span className="block pt-2.5">{name}</span>
                                                            {item?.serial && toStock && (
                                                                <textarea rows={2} aria-label={t('Serial numbers of :item', { item: name })} placeholder={t('Serial numbers, one on each line')} className={`${BOX} mt-1.5 px-3 py-2 font-normal`} value={String(row.serial_nos ?? '')} onChange={(e) => changeRow(row, { serial_nos: e.target.value, qty: String(parse(e.target.value).length || '') })} />
                                                            )}
                                                            {wrongs(row)}
                                                        </th>
                                                        <td className={cell}>
                                                            <NumberBox id={`f-items.${i}.qty`} label={t('How many came back of :item', { item: name })} look={CELL} placeholder="0" value={String(row.qty ?? '')} onChange={(v) => changeRow(row, { qty: v || null })} invalid={!!error(`items.${i}.qty`)} />
                                                        </td>
                                                        <td className={cell}>
                                                            {item && item.units.length > 1 ? <UnitSelect label={t('Unit of :item', { item: name })} units={item.units} value={row.uom_id} onChange={(id) => changeRow(row, { uom_id: id })} /> : <Said start>{item?.unit}</Said>}
                                                        </td>
                                                        <td className={cell}>
                                                            {typesPrice ? (
                                                                <NumberBox id={`f-items.${i}.rate`} label={t('Price of :item', { item: name })} look={CELL} value={String(row.rate ?? '')} onChange={(v) => changeRow(row, { rate: v || null })} invalid={!!error(`items.${i}.rate`)} />
                                                            ) : (
                                                                <Said>{blank(row.rate) ? '' : amount(String(row.rate))}</Said>
                                                            )}
                                                        </td>
                                                        <td className={cell}>
                                                            <Said strong>{amount(blank(row.amount) ? '0' : String(row.amount))}</Said>
                                                        </td>
                                                        <td className="py-2.5 text-end">
                                                            <IconButton label={t('Remove :item', { item: name })} onClick={() => patch({ items: rows.filter((r) => r !== row) })}>
                                                                <XMarkIcon className="size-5" />
                                                            </IconButton>
                                                        </td>
                                                    </tr>
                                                );
                                            })}
                                        </tbody>
                                    </table>
                                </div>
                            )}

                            {/* Only read: what is on the return, whoever may see the invoice. */}
                            {(!editable || (!noReceipt && !inv)) && rows.length > 0 && (
                                <div className="relative overflow-x-auto pb-1">
                                    <table aria-label={t('What came back?')} className="w-full min-w-[520px] table-fixed text-[15px]">
                                        <thead>
                                            <tr className="border-b border-zanix-bar">
                                                <Head>{t('Item')}</Head>
                                                <Head end width="w-[130px]">{t('Came back')}</Head>
                                                <Head end width="w-[150px]">{t('Price, :currency', { currency: cur.code })}</Head>
                                                <Head end width="w-[130px]">{t('Total, :currency', { currency: cur.code })}</Head>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            {rows.map((row, i) => {
                                                const unit = props.rowLabels['items.uom_id']?.[String(row.uom_id ?? '')] ?? '';
                                                const notes = [
                                                    yes(row.is_kept) ? t(':count free ones they keep and pay for', { count: amount(String(row.qty ?? '0')) }) : yes(row.is_free_item) ? t('Free, not charged') : null,
                                                    figure(row.damaged_qty) > 0 ? t(':count damaged', { count: amount(String(row.damaged_qty)) }) : null,
                                                    blank(row.batch_id) ? null : t('Batch :batch', { batch: props.rowLabels['items.batch_id']?.[String(row.batch_id)] ?? '' }),
                                                    parse(row.serial_nos).join(', ') || null,
                                                ].filter(Boolean);
                                                return (
                                                    <tr key={row.id ?? i} className="border-b border-[#eeeae9] align-top">
                                                        <th scope="row" className={`${cell} text-start font-medium`}>
                                                            <span className="block pt-0.5">{blank(row.item_name) ? props.rowLabels['items.item_id']?.[String(row.item_id ?? '')] : String(row.item_name)}</span>
                                                            {notes.length > 0 && <span className="block text-[13px] font-normal text-zanix-graphite">{notes.join(' · ')}</span>}
                                                        </th>
                                                        <td className={cell}>
                                                            {!yes(row.is_kept) && (
                                                                <Said>
                                                                    {amount(String(row.qty ?? '0'))} {unit}
                                                                </Said>
                                                            )}
                                                        </td>
                                                        <td className={cell}>
                                                            <Said>{amount(blank(row.rate) ? '0' : String(row.rate))}</Said>
                                                        </td>
                                                        <td className={cell}>
                                                            <Said strong>{amount(blank(row.amount) ? '0' : String(row.amount))}</Said>
                                                        </td>
                                                    </tr>
                                                );
                                            })}
                                        </tbody>
                                    </table>
                                </div>
                            )}

                            {editable && asksFree && (
                                <div className={`${GREY} flex flex-wrap items-center gap-x-5 gap-y-2.5`}>
                                    <div className="flex-[1_1_260px]">
                                        <div className="font-semibold">{t('Do the free goods come back too?')}</div>
                                        {lines.filter((l) => l.free && !l.gift && sold(l) > 0).map((l) => {
                                            const share = freeShare(sold(l), figure(l.sold), figure(l.free!.sold), Infinity);
                                            const says = { free: amount(l.free!.sold), sold: amount(l.sold), count: amount(rounded(sold(l), 6)), share: amount(share ?? rounded((sold(l) * figure(l.free!.sold)) / figure(l.sold), 2)), item: l.name };
                                            return (
                                                <div key={l.id} className="text-[13px] text-zanix-graphite">
                                                    {lines.filter((x) => x.free).length > 1 && `${l.name}: `}
                                                    {share === null ? t('They got :free free with :sold. For :count, that is :share, so type how many came back.', says) : t('They got :free free with :sold. For :count, that is :share.', says)}
                                                </div>
                                            );
                                        })}
                                    </div>
                                    <div role="group" aria-label={t('Do the free goods come back too?')} className="flex flex-[0_1_260px] gap-2">
                                        <Card on={freeBack} onClick={() => !freeBack && answerFree(true, paysKept)} title={t('Yes')} />
                                        <Card on={!freeBack} onClick={() => freeBack && answerFree(false, paysKept)} title={t('No')} />
                                    </div>
                                </div>
                            )}
                            {editable && keeping && (
                                <div className={`${GREY} flex flex-col gap-2.5`}>
                                    <div className="font-semibold">{t('Should they pay for the free ones they keep?')}</div>
                                    <div role="group" aria-label={t('Should they pay for the free ones they keep?')} className="flex flex-wrap gap-2">
                                        <Card on={!paysKept} onClick={() => paysKept && answerFree(false, false)} title={t('No, they keep them free')} />
                                        <Card on={paysKept} onClick={() => !paysKept && answerFree(false, true)} title={t('Yes, take it off the return')} />
                                    </div>
                                    {paysKept &&
                                        lines.filter((l) => l.free && figure(l.free.left) > 0 && (l.gift || sold(l) > 0)).map((l) => {
                                            const q = qtyText('kept', l.free!.id);
                                            const price = l.free!.charge;
                                            return (
                                                <label key={l.id} className="flex flex-wrap items-center gap-x-3 gap-y-2">
                                                    <span className="flex-[1_1_200px]">{l.name}</span>
                                                    <span className="w-[100px]">
                                                        <NumberBox id={`f-kept-${l.id}`} label={t('Free ones they pay for of :item', { item: l.name })} look={CELL} placeholder="0" value={q} onChange={(v) => putQuantities({ [`kept:${l.free!.id}`]: { text: v } }, lineAt)} invalid={figure(q) > figure(l.free!.left)} />
                                                    </span>
                                                    <span className="min-w-[150px] text-end text-zanix-graphite">{price ? t('at :price = :amount', { price: amount(price), amount: amount(rounded(figure(price) * figure(q), cur.digits)) }) : t('No price')}</span>
                                                </label>
                                            );
                                        })}
                                </div>
                            )}

                            <div className="flex flex-wrap items-start justify-between gap-x-8 gap-y-2">
                                <span className="text-[15px] text-zanix-graphite">{count}</span>
                                <div className="flex w-full flex-col gap-2 sm:w-[340px]">
                                    {figure(totals?.kept) > 0 && (
                                        <>
                                            <Line label={t('Goods that came back')} value={amount(totals!.goods)} />
                                            <Line label={t('Free ones they keep')} value={`−${amount(totals!.kept)}`} />
                                        </>
                                    )}
                                    {figure(totals?.taxes) !== 0 && <Line label={t('Taxes')} value={amount(totals!.taxes)} />}
                                    <div className="flex items-baseline justify-between gap-4">
                                        <span>{t('Total to give back, :currency', { currency: cur.code })}</span>
                                        <bdi dir="ltr" id="f-grand_total" className="text-xl font-semibold tabular-nums">
                                            {amount(total)}
                                        </bdi>
                                    </div>
                                </div>
                            </div>
                        </section>
                    )}

                    {ready && (
                        <section className={`${CARD} flex flex-col gap-[18px]`}>
                            <div className="flex flex-col gap-2.5">
                                <h2 className="text-lg font-semibold">{t('What happens to the money?')}</h2>
                                {editable ? (
                                    <div role="group" aria-label={t('What happens to the money?')} className="flex flex-wrap gap-3">
                                        <Card on={!refund} onClick={() => patch({ refund_mode: 'Credit on account', cash_first: false, payment_method_id: null })} title={t('Take it off what they owe')} detail={t('No money moves')} />
                                        <Card on={refund} onClick={() => !refund && giveBack()} title={t('Give money back now')} detail={t('A manager must approve it')} />
                                    </div>
                                ) : (
                                    <div className="grid gap-4 sm:grid-cols-3">
                                        <Fact label={t('Off their debt')}>{money(rounded(offDebt, 3))}</Fact>
                                        <Fact label={t('Given back')}>{money(split?.refunded)}</Fact>
                                        {given > 0 && <Fact label={t('Paid from')}>{props.linkLabel('payment_method_id', method) ?? '—'}</Fact>}
                                    </div>
                                )}
                            </div>
                            {editable && refund && (
                                <div>
                                    <Choices label={t('Pay it from')}>
                                        {methods.map((m) => (
                                            <Card key={m.id} on={m.id === method} onClick={() => patch({ payment_method_id: m.id })} title={m.name} detail={m.account} />
                                        ))}
                                    </Choices>
                                    {methods.length === 0 && info.currency && <p className="mt-2 text-sm text-zanix-late">{noMethod}</p>}
                                    {error('payment_method_id') && <Wrong>{error('payment_method_id')}</Wrong>}
                                </div>
                            )}
                            {editable && refund && split?.orders && (
                                <Choices label={t('They paid part of it. What comes first?')}>
                                    <Card on={yes(value('cash_first'))} onClick={() => patch({ cash_first: true })} title={t('Money back first')}
                                        detail={t(':given given back, :debt off the invoice', { given: money(split.orders.cash.refunded), debt: money(split.orders.cash.applied) })} />
                                    <Card on={!yes(value('cash_first'))} onClick={() => patch({ cash_first: false })} title={t('Their debt first')}
                                        detail={t(':debt off the invoice, :given given back', { given: money(split.orders.debt.refunded), debt: money(split.orders.debt.applied) })} />
                                </Choices>
                            )}
                            {editable && (
                                <div role="status" className="rounded-[10px] bg-[#f6f5f4] px-4 py-3">
                                    {result.join(' ') || t('Type how many came back, and Zanix shows the result here.')}
                                </div>
                            )}

                            <div className="flex flex-col gap-2.5">
                                <h2 className="text-lg font-semibold">{t('Where do the goods go?')}</h2>
                                {(() => {
                                    const answers: [string, string, string][] = [
                                        ['Good', t('Back to stock'), t('They can be sold again')],
                                        ['Damaged', t('All damaged'), t('Kept apart, not for sale')],
                                        ['Some damaged', t('Some of each'), t('Say how many are damaged')],
                                        ['none', t('Not with us'), t('Stock stays the same')],
                                    ];
                                    const now = answers.find(([key]) => key === goods) ?? answers[0];
                                    return editable ? (
                                        <div role="group" aria-label={t('Where do the goods go?')} className="flex flex-wrap gap-3">
                                            {answers.map(([key, title, detail]) => (
                                                <Card key={key} on={goods === key} onClick={() => goods !== key && putGoods(key)} title={title} detail={detail} />
                                            ))}
                                        </div>
                                    ) : (
                                        <span className="text-[15px]">{[now[1], goods !== 'none' && goods !== 'Damaged' && (placeName ?? places.map((w) => w.name).join(', '))].filter(Boolean).join(' · ')}</span>
                                    );
                                })()}
                                {error('goods_condition') && <Wrong>{error('goods_condition')}</Wrong>}
                            </div>
                            {editable && toStock && mixed && heaps.length > 0 && (
                                <div className={`${GREY} flex flex-col gap-2.5`}>
                                    <div className="font-semibold">{t('How many are damaged?')}</div>
                                    {heaps.map((h) => {
                                        const got = h.rows.reduce((sum, r) => sum + figure(r.qty), 0);
                                        const bad = damagedOf(h.rows);
                                        const none = h.rows.every((r) => blank(r.damaged_qty));
                                        return (
                                            <label key={h.key} className="flex flex-wrap items-center gap-x-3 gap-y-2">
                                                <span className="flex-[1_1_200px]">
                                                    <span className="block">{h.name}</span>
                                                    <span className="block text-[13px] text-zanix-graphite">{t(':count came back', { count: amount(rounded(got, 6)) })}</span>
                                                </span>
                                                <span className="w-[100px]">
                                                    <NumberBox id={`f-damaged-${h.key}`} label={t('Damaged ones of :item', { item: h.name })} look={CELL} placeholder="0" value={none ? '' : rounded(bad, 6)} onChange={(v) => typeDamaged(h.rows, v)} invalid={bad > got} />
                                                </span>
                                                <span className={`min-w-[150px] text-end ${bad > got ? 'text-zanix-late' : 'text-zanix-graphite'}`}>{bad > got ? t('Too many') : t(':count good', { count: amount(rounded(got - bad, 6)) })}</span>
                                            </label>
                                        );
                                    })}
                                </div>
                            )}
                            {editable && toStock && goods !== 'Damaged' && warehouses.length + places.length > 0 && (
                                <Labelled label={mixed ? t('Where do the good ones go?') : t('Which warehouse?')} htmlFor="f-set_warehouse_id" error={error('set_warehouse_id')} className="max-w-[380px]">
                                    <select id="f-set_warehouse_id" className={TALL} value={place || ''} onChange={(e) => pickPlace(Number(e.target.value) || null)}>
                                        {(!place || !noReceipt) && <option value="">{noReceipt ? t('Choose a warehouse') : t('Where each was sold from')}</option>}
                                        {/* One the goods left from that is no longer offered (a van, a closed one) still shows. */}
                                        {place > 0 && !warehouses.some((w) => w.id === place) && <option value={place}>{placeName}</option>}
                                        {warehouses.map((w) => (
                                            <option key={w.id} value={w.id}>
                                                {w.name}
                                            </option>
                                        ))}
                                    </select>
                                </Labelled>
                            )}
                        </section>
                    )}

                    <Fold title={t('More options')} detail={t('Date, reason, note')} open={more} onToggle={() => setMore(!more)}>
                        <div className="flex flex-wrap items-start gap-3">
                            {companies && noReceipt && field('company_id', { className: 'min-w-0 flex-[1_1_240px]' })}
                            {field('posting_date', { label: t('Date of the return'), className: 'min-w-0 flex-[1_1_200px]' })}
                            {has.return_reason && (
                                <Labelled label={t('Why did it come back?')} htmlFor="f-return_reason" error={error('return_reason')} className="min-w-0 flex-[1_1_200px]">
                                    {editable ? (
                                        <select id="f-return_reason" className={TALL} value={text('return_reason')} onChange={(e) => patch({ return_reason: e.target.value || null })}>
                                            <option value="">{t('Not said')}</option>
                                            {(has.return_reason.options ?? []).filter((o) => !blank(o.value)).map((o) => (
                                                <option key={o.value} value={o.value}>
                                                    {o.label}
                                                </option>
                                            ))}
                                        </select>
                                    ) : (
                                        <span id="f-return_reason" className="flex min-h-11 items-center text-[15px]">
                                            {(has.return_reason.options ?? []).find((o) => String(o.value) === text('return_reason'))?.label ?? t('Not said')}
                                        </span>
                                    )}
                                </Labelled>
                            )}
                            {field('remarks', { label: t('Note'), className: 'min-w-0 basis-full', placeholder: t('Optional') })}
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

                    {info.entries && info.entries.rows.length > 0 && (
                        <Fold title={t('Accounting details')} detail={t('Filled in by Zanix. Open to check.')} open={books} onToggle={() => setBooks(!books)}>
                            <EntriesTable entries={info.entries} code={info.baseCurrency?.code ?? cur.code} />
                        </Fold>
                    )}
                </div>
                {props.summary}
            </div>

            {askPin && has.approval_pin && (
                <ManagerApproval title={t('A manager must approve this return')} reasons={info.approval!.reasons} error={error('approval_pin')} busy={props.busy} onApprove={(pin) => (pin ? save({ approval_pin: pin }) : setStopped(t('Type the manager PIN first.')))} />
            )}
            {approved && draft && <div className="rounded-xl bg-[#e3f1e8] px-5 py-3 font-medium text-[#1f5c38]">{t('Approved by :name. Changing the items or the money asks again.', { name: props.approvedBy! })}</div>}

            <aside aria-label={t('Total and next step')} className="sticky bottom-2 z-10 flex flex-wrap items-center gap-x-[18px] gap-y-3 rounded-[14px] bg-zanix-wine px-4 py-3 text-white sm:bottom-4 sm:px-5 sm:py-3.5">
                <Figure label={t('Return total')} large>
                    {money(total)}
                </Figure>
                <Figure label={t('Off their debt')}>{amount(rounded(offDebt, 3))}</Figure>
                <Figure label={draft ? t('Given back now') : t('Given back')}>{amount(split?.refunded ?? '0')}</Figure>
                <div role="status" className="flex-[1_1_130px] text-sm text-[#f7e3e6]">
                    {stopped ?? (fresh && wrong.length > 0 ? wrong[0] : next)}
                </div>
                <div className="ms-auto flex flex-wrap gap-2.5">
                    {editable && !isSaved && (
                        <>
                            <BarButton main onClick={() => save()} disabled={props.busy}>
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
                                <BarButton main onClick={submit} disabled={props.busy}>
                                    {t('2. Submit')}
                                </BarButton>
                            )}
                        </>
                    )}
                    {!editable && (
                        <>
                            <Link href={props.listUrl} className="inline-flex min-h-12 items-center rounded-[10px] border border-[#a65465] px-4 text-base font-medium text-[#f0d3d8] hover:bg-white/10">
                                {t('All returns')}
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

/** Which serial numbers came back: ticked from those the line sold, or typed when it doesn't know them. */
function Serials({ line, row, free, onChange }: { line: FreeLine; row?: Row; free?: boolean; onChange: (serials: string, qty: string) => void }) {
    const t = useT();
    const on = parse(row?.serial_nos);
    const put = (next: string[]) => onChange(next.join('\n'), next.length > 0 ? String(next.length) : '');
    const label = free ? t('Serial numbers of the free :item', { item: line.name }) : t('Serial numbers of :item', { item: line.name });
    if (line.serials.length === 0)
        return figure(line.left) > 0 && row ? <textarea rows={2} aria-label={label} placeholder={t('Serial numbers, one on each line')} className={`${BOX} mt-1.5 px-3 py-2 font-normal`} value={String(row.serial_nos ?? '')} onChange={(e) => onChange(e.target.value, String(row.qty ?? ''))} /> : null;
    return (
        <span role="group" aria-label={label} className="mt-1.5 flex max-h-40 flex-wrap gap-1.5 overflow-y-auto">
            {line.serials.map((no) => (
                <button key={no} type="button" aria-pressed={on.includes(no)} onClick={() => put(on.includes(no) ? on.filter((s) => s !== no) : line.serials.filter((s) => s === no || on.includes(s)))} className={`min-h-9 rounded-lg border px-2.5 text-[13px] ${on.includes(no) ? 'border-zanix-red bg-[#fff6f7] font-medium' : 'border-[#cfc8c7] bg-white font-normal hover:border-zanix-graphite'}`}>
                    <bdi dir="ltr">{no}</bdi>
                </button>
            ))}
        </span>
    );
}

/** Scan the receipt, or type the invoice's number or its customer. */
function InvoiceFinder({ onPick }: { onPick: (hit: Found) => void }) {
    const t = useT();
    const [typed, setTyped] = useState('');
    const [hits, setHits] = useState<Found[] | null>(null);
    const [active, setActive] = useState(0);
    const [failed, setFailed] = useState<string | null>(null);
    const ask = async (q: string): Promise<Found[]> => {
        const response = await fetch(`/next/d/sales_return/invoices?${new URLSearchParams({ q })}`, { headers: { Accept: 'application/json' } });
        if (!response.ok) throw new Error(String(response.status));
        return response.json();
    };
    const offline = () => setFailed(t('The invoices could not be loaded. Check the connection and try again.'));
    useEffect(() => {
        const q = typed.trim();
        setFailed(null);
        setHits(null);
        if (q === '') return;
        let live = true;
        const timer = window.setTimeout(() => {
            ask(q)
                .then((found) => live && (setHits(found), setActive(Math.max(found.findIndex((h) => h.open), 0))))
                .catch(() => live && offline());
        }, 180);
        return () => {
            live = false;
            window.clearTimeout(timer);
        };
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [typed]);
    const pick = (hit?: Found) => {
        if (!hit) return;
        if (!hit.open) return setFailed(t('All of :invoice came back already.', { invoice: hit.name }));
        onPick(hit);
    };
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
            if (hits) return pick(hits[active]);
            // A scanner presses Enter before the list comes: the invoice with exactly that number.
            ask(q)
                .then((found) => {
                    const exact = found.find((h) => h.name.toLowerCase() === q.toLowerCase()) ?? (found.length === 1 ? found[0] : undefined);
                    if (exact) pick(exact);
                    else setHits(found);
                })
                .catch(offline);
        }
    };

    return (
        <div>
            <Labelled label={t('Find the invoice')} htmlFor="f-return_against_id">
                <div className="relative">
                    <MagnifyingGlassIcon className="pointer-events-none absolute start-3.5 top-1/2 size-5 -translate-y-1/2 text-zanix-graphite" aria-hidden="true" />
                    <input id="f-return_against_id" type="text" role="combobox" autoComplete="off" aria-expanded={!!hits?.length} aria-controls="invoices-found" aria-activedescendant={hits?.length ? `invoice-${active}` : undefined}
                        placeholder={t('Invoice number or customer, or scan the receipt')} className={`${TALL} ps-11`} value={typed} onChange={(e) => setTyped(e.target.value)} onKeyDown={onKeyDown} />
                </div>
            </Labelled>
            {hits && typed.trim() !== '' && (
                <div id="invoices-found" role="listbox" aria-label={t('Sales invoices')} className="mt-1.5 rounded-xl border border-zanix-line bg-white p-1.5">
                    {hits.length === 0 && <p className="px-3 py-2.5 text-[15px] text-zanix-graphite">{t('No submitted invoice matches ":text".', { text: typed.trim() })}</p>}
                    {hits.map((h, i) => (
                        <button key={h.id} id={`invoice-${i}`} type="button" role="option" aria-selected={i === active} aria-disabled={!h.open} onMouseEnter={() => setActive(i)} onClick={() => pick(h)}
                            className={`flex min-h-12 w-full items-center justify-between gap-3 rounded-lg px-3 py-1.5 text-start text-[15px] ${i === active ? 'bg-[#f6f5f4]' : ''} ${h.open ? '' : 'text-zanix-graphite'}`}>
                            <span>
                                <span className="block font-medium">
                                    {h.name}, {h.customer}
                                </span>
                                <span className="block text-[13px] text-zanix-graphite">{[h.date, !h.open && t('All of it came back already')].filter(Boolean).join(' · ')}</span>
                            </span>
                            <bdi dir="ltr" className="whitespace-nowrap tabular-nums">
                                {h.total}
                            </bdi>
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
