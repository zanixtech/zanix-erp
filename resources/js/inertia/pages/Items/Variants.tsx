import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { ChevronRightIcon, PencilSquareIcon, PlusIcon, Squares2X2Icon, TrashIcon, XMarkIcon } from '@heroicons/react/24/outline';
import { useEffect, useState } from 'react';
import Shell from '../../components/Shell';
import { control } from '../../components/DocInput';
import { Button, Dialog } from '../../components/ui';
import { useT } from '../../lib/i18n';
import type { SharedProps } from '../../lib/types';

type Attribute = { id: number; name: string; several: boolean; values: { value: string; code: string | null }[] };
type Variant = { id: number; code: string; name: string; url: string; enabled: boolean; usedIn: string | null; values: Record<number, string>; barcode: string; prices: OwnPrice[]; inherited: ShownPrice[]; stockUnit: Unit; units: Unit[] };
type PriceList = { id: number; name: string; currency: string };
type ShownPrice = { list: string; unit: string | null; rate: string };
/** "from": the day it starts, when it has one. */
type OwnPrice = ShownPrice & { id: number; from: string | null };
type Price = { price_list_id: string; uom_id: string; rate: string };
type Unit = { id: number; name: string };
type Row = { key: string; name: string; values: Record<number, string[]>; barcode: string; prices: Price[] };
type Props = SharedProps & {
    item: { id: number; code: string; name: string; url: string };
    attributes: Attribute[];
    chosen: number[];
    used: number[];
    priceLists: PriceList[];
    stockUnit: string;
    units: Unit[];
    seesPrices: boolean;
    canAddPrices: boolean;
    canPrice: boolean;
    canUnprice: boolean;
    variants: Variant[];
    saveUrl: string;
    newAttributeUrl: string;
    canDelete: boolean;
};

let keys = 0;
const newRow = (values: Record<number, string[]> = {}): Row => ({ key: `row-${++keys}`, name: '', values, barcode: '', prices: [{ price_list_id: '', uom_id: '', rate: '' }] });
const same = (a: string, b: string) => a.trim().toLowerCase() === b.trim().toLowerCase();

/**
 * An item's variants (App\Inventory\ItemVariants): choose the attributes that apply to the item, then one row per
 * variant with its name, a value for each attribute (several where allowed), a barcode and its prices.
 */
export default function ItemVariantsPage() {
    const t = useT();
    const { item, attributes, chosen: savedChosen, used, priceLists, variants, saveUrl, newAttributeUrl, canDelete, seesPrices, canAddPrices, canPrice, canUnprice, stockUnit, units } = usePage<Props>().props;
    const form = useForm<{ attributes: number[]; rows: Row[] }>({ attributes: savedChosen, rows: variants.length === 0 ? [newRow()] : [] });
    const [combining, setCombining] = useState(false);
    // Narrows "Variants made" by value: Size = XL shows every XL.
    const [filters, setFilters] = useState<Record<number, string>>({});
    const [deleting, setDeleting] = useState<Variant | null>(null);
    // One save at a time on this page: a second one would cut off the first one's answer.
    const [busy, setBusy] = useState(false);
    // The variants whose prices are being edited, each on its own row.
    const [pricing, setPricing] = useState<number[]>([]);
    // "New attribute" opens in another tab: coming back here brings the attributes made there.
    useEffect(() => {
        const refresh = () => router.reload({ only: ['attributes'] });
        window.addEventListener('focus', refresh);
        return () => window.removeEventListener('focus', refresh);
    }, []);
    const byId = Object.fromEntries(attributes.map((a) => [a.id, a]));
    const columns = form.data.attributes.map((id) => byId[id]).filter((a): a is Attribute => !!a);
    // Every value of the attribute ("Fill in every combination" lets the user leave some out).
    const allowed = (a: Attribute) => a.values;
    const errors = form.errors as Record<string, string | undefined>;
    const title = t('Variants of :item', { item: item.name });

    const parts = (value: string | undefined) => (value ?? '').split(',').map((v) => v.trim()).filter(Boolean);
    // Only values some variant has, and only attributes with a choice between them.
    const filterable = columns
        .map((a) => ({ ...a, values: a.values.map((v) => v.value).filter((v) => variants.some((x) => parts(x.values[a.id]).some((p) => same(p, v)))) }))
        .filter((a) => a.values.length > 1);
    const shownVariants = variants.filter((v) => filterable.every((a) => !a.values.includes(filters[a.id]) || parts(v.values[a.id]).some((p) => same(p, filters[a.id]))));
    // One price for all of them: also in a unit only some variants have (the server names one that hasn't).
    const priceableUnits = [...units, ...shownVariants.flatMap((v) => [v.stockUnit, ...v.units])].filter((u, i, all) => u.name !== stockUnit && all.findIndex((x) => x.id === u.id) === i);
    const change = { preserveScroll: true, preserveState: true, onStart: () => setBusy(true), onFinish: () => (setBusy(false), setDeleting(null)) };

    const setRow = (i: number, change: Partial<Row>) => form.setData('rows', form.data.rows.map((r, j) => (j === i ? { ...r, ...change } : r)));
    const autoName = (row: Row) => columns.map((a) => (row.values[a.id] ?? []).join(', ')).filter(Boolean).join(' / ');
    const save = () => {
        form.transform((data) => ({ attributes: data.attributes, rows: data.rows.map((r) => ({ name: r.name, values: r.values, barcode: r.barcode, prices: r.prices })) }));
        // Saved rows move up to "Variants made"; the table starts empty again.
        form.post(saveUrl, { preserveScroll: true, onStart: () => setBusy(true), onFinish: () => setBusy(false), onSuccess: () => form.setData('rows', []) });
    };

    return (
        <Shell title={title}>
            <Head title={title} />
            <div className="mb-6">
                <div className="flex flex-wrap items-center gap-1.5 text-sm text-zanix-graphite">
                    <span>{t('Items')}</span>
                    <ChevronRightIcon className="size-3.5 rtl:rotate-180" aria-hidden="true" />
                    <Link href={item.url} className="hover:text-zanix-red">
                        {item.code}
                    </Link>
                    <ChevronRightIcon className="size-3.5 rtl:rotate-180" aria-hidden="true" />
                    <span className="text-zanix-ink">{t('Variants')}</span>
                </div>
                <h2 className="mt-1 text-2xl font-semibold text-zanix-ink">{title}</h2>
            </div>

            {/* 1. The attributes that apply to this item: the columns of the table. */}
            <section className="mb-6 rounded-2xl border border-zanix-orbit/60 bg-white p-6">
                <h3 className="text-sm font-semibold uppercase tracking-wider text-zanix-graphite">{t('Attributes of this item')}</h3>
                <p className="mt-1 text-sm text-zanix-graphite">{t('Choose the attributes that apply to this item; each becomes a column below.')}</p>
                <div className="mt-4 flex flex-wrap items-center gap-2">
                    {columns.map((a) => (
                        <span key={a.id} className="inline-flex items-center gap-1 rounded-full bg-zanix-paper px-3 py-1 text-sm ring-1 ring-inset ring-zanix-orbit">
                            {a.name}
                            {a.several && <span className="text-xs text-zanix-graphite">({t('several values')})</span>}
                            {!used.includes(a.id) && (
                                <button
                                    type="button"
                                    aria-label={t('Remove :name', { name: a.name })}
                                    className="ms-1 text-zanix-graphite hover:text-zanix-red"
                                    onClick={() => form.setData((d) => ({ ...d, attributes: d.attributes.filter((x) => x !== a.id) }))}
                                >
                                    <XMarkIcon className="size-4" />
                                </button>
                            )}
                        </span>
                    ))}
                    <select
                        aria-label={t('Add an attribute')}
                        className={`${control} w-auto`}
                        value=""
                        onChange={(e) => e.target.value && form.setData((d) => ({ ...d, attributes: [...d.attributes, Number(e.target.value)] }))}
                    >
                        <option value="">{t('Add an attribute…')}</option>
                        {attributes
                            .filter((a) => !form.data.attributes.includes(a.id))
                            .map((a) => (
                                <option key={a.id} value={a.id}>
                                    {a.name}
                                </option>
                            ))}
                    </select>
                    <a href={newAttributeUrl} target="_blank" rel="noreferrer" className="text-sm text-zanix-red hover:underline">
                        {t('New attribute')}
                    </a>
                </div>
                {errors.attributes && <p className="mt-2 text-sm text-zanix-red">{errors.attributes}</p>}
            </section>

            {/* 2. The variants already made. */}
            {variants.length > 0 && (
                <section className="mb-6 rounded-2xl border border-zanix-orbit/60 bg-white p-6">
                    <div className="mb-3 flex flex-wrap items-center justify-between gap-3">
                        <h3 className="text-sm font-semibold uppercase tracking-wider text-zanix-graphite">
                            {t('Variants made')} ({shownVariants.length === variants.length ? variants.length : `${shownVariants.length} / ${variants.length}`})
                        </h3>
                        <div className="flex flex-wrap items-center gap-2">
                            {filterable.map((a) => (
                                <select key={a.id} aria-label={a.name} className={`${control} w-auto`} value={a.values.includes(filters[a.id]) ? filters[a.id] : ''} onChange={(e) => setFilters({ ...filters, [a.id]: e.target.value })}>
                                    <option value="">{t(':name: all', { name: a.name })}</option>
                                    {a.values.map((v) => (
                                        <option key={v} value={v}>
                                            {a.name}: {v}
                                        </option>
                                    ))}
                                </select>
                            ))}
                        </div>
                    </div>
                    <div className="overflow-x-auto">
                        <table className="w-full text-sm">
                            <thead className="text-xs text-zanix-graphite">
                                <tr className="border-b border-zanix-orbit/60">
                                    <th className="px-3 py-2 text-start font-semibold">{t('Code')}</th>
                                    <th className="px-3 py-2 text-start font-semibold">{t('Name')}</th>
                                    {columns.map((a) => (
                                        <th key={a.id} className="px-3 py-2 text-start font-semibold">
                                            {a.name}
                                        </th>
                                    ))}
                                    <th className="px-3 py-2 text-start font-semibold">{t('Barcode')}</th>
                                    {seesPrices && <th className="px-3 py-2 text-start font-semibold">{t('Prices')}</th>}
                                    {canDelete && <th className="w-10" />}
                                </tr>
                            </thead>
                            <tbody>
                                {/* A row being edited is only hidden by the filters, so what was typed in it stays. */}
                                {variants.filter((v) => shownVariants.includes(v) || pricing.includes(v.id)).map((v) => (
                                    <tr key={v.id} hidden={!shownVariants.includes(v)} className={`${v.enabled ? '' : 'text-zanix-graphite'} border-t border-zanix-orbit/40`}>
                                        <td className="whitespace-nowrap px-3 py-2">
                                            <Link href={v.url} className="text-zanix-red hover:underline">
                                                {v.code}
                                            </Link>
                                        </td>
                                        <td className="px-3 py-2">
                                            {v.name}
                                            {!v.enabled && <span className="ms-2 rounded-full bg-zanix-paper px-2 py-0.5 text-xs ring-1 ring-inset ring-zanix-orbit">{t('Disabled')}</span>}
                                        </td>
                                        {columns.map((a) => (
                                            <td key={a.id} className="px-3 py-2" dir="auto">
                                                {v.values[a.id] ?? '—'}
                                            </td>
                                        ))}
                                        <td className="px-3 py-2" dir="ltr">
                                            {v.barcode || '—'}
                                        </td>
                                        {seesPrices && (
                                            <td className="px-3 py-2">
                                                {pricing.includes(v.id) ? (
                                                    <EditPrices variant={v} mainUnit={stockUnit} priceLists={priceLists} canRemove={canUnprice} busy={busy} setBusy={setBusy} url={`${saveUrl}/${v.id}/prices`} onClose={() => setPricing((open) => open.filter((id) => id !== v.id))} />
                                                ) : (
                                                    <div className="flex items-start justify-between gap-2">
                                                        <div>
                                                            {v.prices.map((p) => (
                                                                <div key={p.id}>
                                                                    {priceName(p)}: <span className="tabular-nums">{p.rate}</span>
                                                                    {p.from && <span className="text-xs text-zanix-graphite"> ({t('from :date', { date: p.from })})</span>}
                                                                </div>
                                                            ))}
                                                            {v.inherited.map((p, i) => (
                                                                <div key={i} className="text-zanix-graphite">
                                                                    {priceName(p)}: <span className="tabular-nums">{p.rate}</span> <span className="text-xs">({t('from the main item')})</span>
                                                                </div>
                                                            ))}
                                                            {v.prices.length + v.inherited.length === 0 && '—'}
                                                        </div>
                                                        {canPrice && (
                                                            <button type="button" aria-label={t('Edit prices of :name', { name: v.name })} title={t('Edit prices')} className="p-1 text-zanix-graphite hover:text-zanix-red" onClick={() => setPricing((open) => [...open, v.id])}>
                                                                <PencilSquareIcon className="size-4" />
                                                            </button>
                                                        )}
                                                    </div>
                                                )}
                                            </td>
                                        )}
                                        {canDelete && (
                                            <td className="px-1 py-1 text-end">
                                                <button type="button" aria-label={t('Delete :name', { name: v.name })} title={t('Delete')} className="p-1.5 text-zanix-graphite hover:text-zanix-red" onClick={() => setDeleting(v)}>
                                                    <TrashIcon className="size-4" />
                                                </button>
                                            </td>
                                        )}
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                    {canPrice && shownVariants.length > 0 && <PriceForAll key={variants.length} variants={shownVariants.map((v) => v.id)} priceLists={priceLists} units={priceableUnits} stockUnit={stockUnit} url={`${saveUrl}/prices`} busy={busy} setBusy={setBusy} />}
                </section>
            )}

            {/* 3. New variants: one row each. */}
            <section className="rounded-2xl border border-zanix-orbit/60 bg-white p-6">
                <div className="mb-1 flex flex-wrap items-center justify-between gap-3">
                    <h3 className="text-sm font-semibold uppercase tracking-wider text-zanix-graphite">{t('New variants')}</h3>
                    <div className="flex flex-wrap items-center gap-2">
                        <button
                            type="button"
                            disabled={columns.length === 0}
                            onClick={() => setCombining(true)}
                            className="inline-flex h-8 items-center gap-1 rounded-xl border border-zanix-orbit px-3 text-xs text-zanix-graphite hover:border-zanix-red hover:text-zanix-red disabled:opacity-50"
                        >
                            <Squares2X2Icon className="size-4" aria-hidden="true" />
                            {t('Fill in every combination')}
                        </button>
                        <button
                            type="button"
                            onClick={() => form.setData('rows', [...form.data.rows, newRow()])}
                            className="inline-flex h-8 items-center gap-1 rounded-xl border border-zanix-orbit px-3 text-xs text-zanix-graphite hover:border-zanix-red hover:text-zanix-red"
                        >
                            <PlusIcon className="size-4" aria-hidden="true" />
                            {t('Add row')}
                        </button>
                    </div>
                </div>
                <p className="mb-3 text-sm text-zanix-graphite">{t('One row per variant: its name, a value for each attribute, a barcode and its prices. Left without a name, a variant is named after its values.')}</p>
                {columns.length === 0 ? (
                    <p className="rounded-xl bg-zanix-paper px-4 py-6 text-center text-sm text-zanix-graphite">{t('Choose the item\'s attributes above first.')}</p>
                ) : (
                    <div className="overflow-x-auto rounded-xl border border-zanix-orbit/60">
                        <table className="w-full text-sm">
                            <thead className="bg-white text-xs text-zanix-graphite">
                                <tr className="border-b border-zanix-orbit/60">
                                    <th className="w-10 px-3 py-2.5 text-start font-semibold">#</th>
                                    <th className="px-3 py-2.5 text-start font-semibold">{t('Variant name')}</th>
                                    {columns.map((a) => (
                                        <th key={a.id} className="px-3 py-2.5 text-start font-semibold">
                                            {a.name}
                                        </th>
                                    ))}
                                    <th className="px-3 py-2.5 text-start font-semibold">{t('Barcode')}</th>
                                    {canAddPrices && <th className="px-3 py-2.5 text-start font-semibold">{t('Price list and price')}</th>}
                                    <th className="w-10" />
                                </tr>
                            </thead>
                            <tbody>
                                {form.data.rows.map((row, i) => (
                                    <tr key={row.key} className="border-t border-zanix-orbit/40 align-top">
                                        <td className="px-3 py-3 text-zanix-graphite">{i + 1}</td>
                                        <td className="min-w-48 px-1 py-2">
                                            <input
                                                aria-label={t('Variant name')}
                                                className={control}
                                                value={row.name}
                                                placeholder={autoName(row) || t('e.g. Starter')}
                                                onChange={(e) => setRow(i, { name: e.target.value })}
                                            />
                                            {errors[`rows.${i}.name`] && <p className="mt-1 text-xs text-zanix-red">{errors[`rows.${i}.name`]}</p>}
                                        </td>
                                        {columns.map((a, c) => (
                                            <td key={a.id} className="min-w-40 px-1 py-2">
                                                {a.several ? (
                                                    <SeveralValues
                                                        label={a.name}
                                                        options={allowed(a).map((v) => v.value)}
                                                        value={row.values[a.id] ?? []}
                                                        onChange={(values) => setRow(i, { values: { ...row.values, [a.id]: values } })}
                                                    />
                                                ) : (
                                                    <select
                                                        aria-label={a.name}
                                                        className={control}
                                                        value={row.values[a.id]?.[0] ?? ''}
                                                        onChange={(e) => setRow(i, { values: { ...row.values, [a.id]: e.target.value ? [e.target.value] : [] } })}
                                                    >
                                                        <option value="">{t('Choose…')}</option>
                                                        {allowed(a).map((v) => (
                                                            <option key={v.value} value={v.value}>
                                                                {v.value}
                                                            </option>
                                                        ))}
                                                    </select>
                                                )}
                                                {c === 0 && errors[`rows.${i}.values`] && <p className="mt-1 text-xs text-zanix-red">{errors[`rows.${i}.values`]}</p>}
                                            </td>
                                        ))}
                                        <td className="min-w-40 px-1 py-2">
                                            <input aria-label={t('Barcode')} dir="ltr" className={control} value={row.barcode} onChange={(e) => setRow(i, { barcode: e.target.value })} />
                                            {errors[`rows.${i}.barcode`] && <p className="mt-1 text-xs text-zanix-red">{errors[`rows.${i}.barcode`]}</p>}
                                        </td>
                                        {canAddPrices && (
                                            <td className="min-w-80 px-1 py-2">
                                                <div className="space-y-2">
                                                    {row.prices.map((price, p) => (
                                                        <NewPrice
                                                            key={p}
                                                            price={price}
                                                            priceLists={priceLists}
                                                            units={units}
                                                            stockUnit={stockUnit}
                                                            onChange={(next) => setRow(i, { prices: row.prices.map((x, q) => (q === p ? next : x)) })}
                                                            onRemove={row.prices.length > 1 ? () => setRow(i, { prices: row.prices.filter((_, q) => q !== p) }) : undefined}
                                                            error={errors[`rows.${i}.prices.${p}`]}
                                                        />
                                                    ))}
                                                    <button type="button" className="text-xs text-zanix-red hover:underline" onClick={() => setRow(i, { prices: [...row.prices, { price_list_id: '', uom_id: '', rate: '' }] })}>
                                                        + {t('Add price')}
                                                    </button>
                                                </div>
                                            </td>
                                        )}
                                        <td className="px-1 py-2">
                                            <button type="button" aria-label={t('Remove row')} className="p-1.5 text-zanix-graphite hover:text-zanix-red" onClick={() => form.setData('rows', form.data.rows.filter((_, j) => j !== i))}>
                                                <TrashIcon className="size-4" />
                                            </button>
                                        </td>
                                    </tr>
                                ))}
                                {form.data.rows.length === 0 && (
                                    <tr>
                                        <td colSpan={columns.length + 5} className="px-3 py-6 text-center text-sm text-zanix-graphite">
                                            {t('No new rows. Use "Add row" or "Fill in every combination".')}
                                        </td>
                                    </tr>
                                )}
                            </tbody>
                        </table>
                    </div>
                )}
                {canAddPrices && form.data.rows.length > 1 && columns.length > 0 && (
                    <PriceBar
                        text={t('Put one price on all the new rows above (:count). You can still change it on a row.', { count: form.data.rows.length })}
                        button={t('Fill in price')}
                        priceLists={priceLists}
                        units={units}
                        stockUnit={stockUnit}
                        onSet={(price, done) => {
                            form.setData('rows', form.data.rows.map((r) => ({ ...r, prices: withPrice(r.prices, price) })));
                            done();
                        }}
                    />
                )}
                <div className="mt-6 flex flex-wrap items-center gap-2">
                    <Button tone="primary" onClick={save} disabled={busy || columns.length === 0}>
                        {t('Save variants')}
                    </Button>
                    <Link href={item.url} className="rounded-lg border border-zanix-orbit bg-white px-3 py-2 text-sm font-medium hover:border-zanix-red">
                        {t('Back to the item')}
                    </Link>
                </div>
            </section>

            {deleting &&
                (deleting.usedIn ? (
                    <Dialog
                        title={t(':item can\'t be deleted', { item: deleting.name })}
                        detail={deleting.enabled ? `${deleting.usedIn} ${t('Disable it instead: it stays in your history, and new documents no longer offer it.')}` : deleting.usedIn}
                        yes={t('Disable')}
                        blocked={!deleting.enabled}
                        busy={busy}
                        onYes={() => router.post(`${saveUrl}/${deleting.id}/disable`, {}, change)}
                        onNo={() => setDeleting(null)}
                    />
                ) : (
                    <Dialog
                        title={t('Delete :name?', { name: deleting.name })}
                        detail={t('Its prices are deleted with it.')}
                        yes={t('Delete')}
                        danger
                        busy={busy}
                        onYes={() => router.delete(`${saveUrl}/${deleting.id}`, change)}
                        onNo={() => setDeleting(null)}
                    />
                ))}

            {combining && (
                <Combinations
                    columns={columns}
                    allowed={allowed}
                    onClose={() => setCombining(false)}
                    onAdd={(combos) => {
                        // Leave out combinations already made, or already in the table: the same values for the attributes combined (several in any order).
                        const set = (values: string[] | undefined) => (values ?? []).map((v) => v.trim().toLowerCase()).filter(Boolean).sort().join('|');
                        const taken = [
                            ...variants.map((v) => Object.fromEntries(columns.map((a) => [a.id, (v.values[a.id] ?? '').split(',')]))),
                            ...form.data.rows.map((r) => r.values),
                        ];
                        const fresh = combos.filter((combo) => !taken.some((t) => Object.entries(combo).every(([id, vs]) => set(t[Number(id)]) === set(vs))));
                        const blank = (r: Row) => !r.name && !r.barcode && Object.values(r.values).every((v) => v.length === 0);
                        form.setData('rows', [...form.data.rows.filter((r) => !blank(r)), ...fresh.map((values) => newRow(values))]);
                        setCombining(false);
                    }}
                />
            )}
        </Shell>
    );
}

/** Several values of one attribute for one variant (a plan's modules): ticks in a small list. */
function SeveralValues({ label, options, value, onChange }: { label: string; options: string[]; value: string[]; onChange: (values: string[]) => void }) {
    const t = useT();
    const [open, setOpen] = useState(false);
    return (
        <div className="relative">
            <button type="button" aria-expanded={open} aria-label={label} className={`${control} text-start`} onClick={() => setOpen(!open)}>
                {value.length ? value.join(', ') : <span className="text-zanix-graphite">{t('Choose…')}</span>}
            </button>
            {open && (
                <div className="absolute z-20 mt-1 max-h-64 w-full min-w-48 overflow-auto rounded-lg border border-zanix-orbit bg-white py-1 shadow-lg" onMouseLeave={() => setOpen(false)}>
                    {options.length === 0 && <p className="px-3 py-2 text-sm text-zanix-graphite">{t('This attribute has no values yet. Add them under Items → Item Attribute.')}</p>}
                    {options.map((o) => (
                        <label key={o} className="flex cursor-pointer items-center gap-2 px-3 py-1.5 text-sm hover:bg-zanix-orbit/30">
                            <input type="checkbox" className="size-4 accent-zanix-red" checked={value.some((v) => same(v, o))} onChange={(e) => onChange(e.target.checked ? [...value, o] : value.filter((v) => !same(v, o)))} />
                            {o}
                        </label>
                    ))}
                </div>
            )}
        </div>
    );
}

/** The most rows "Fill in every combination" adds at once, so a big choice can't freeze the page. */
const MAX_COMBINATIONS = 500;

/**
 * "Fill in every combination": tick the values to combine; a row is added for each combination not made yet.
 * Attributes with one value each start with every value ticked; those that allow several start empty (filled in
 * on each row), and a value ticked there makes rows with that one value.
 */
function Combinations({ columns, allowed, onClose, onAdd }: { columns: Attribute[]; allowed: (a: Attribute) => Attribute['values']; onClose: () => void; onAdd: (combos: Record<number, string[]>[]) => void }) {
    const t = useT();
    const [picked, setPicked] = useState<Record<number, string[]>>(Object.fromEntries(columns.map((a) => [a.id, a.several ? [] : allowed(a).map((v) => v.value)])));
    const combined = columns.filter((a) => (picked[a.id] ?? []).length > 0);
    const count = combined.length === 0 ? 0 : combined.reduce((n, a) => n * (picked[a.id] ?? []).length, 1);
    const combos = () => combined.reduce<Record<number, string[]>[]>((all, a) => all.flatMap((combo) => (picked[a.id] ?? []).map((v) => ({ ...combo, [a.id]: [v] }))), [{}]);
    const tooMany = count > MAX_COMBINATIONS;
    return (
        <Dialog
            title={t('Fill in every combination')}
            detail={t('Tick the values to combine. A row is added for each combination not made yet; remove the ones you don\'t sell.')}
            yes={t('Add :count rows', { count })}
            busy={count === 0 || tooMany}
            onYes={() => onAdd(combos())}
            onNo={onClose}
        >
            <div className="max-h-80 space-y-4 overflow-auto">
                {columns.map((a) => (
                    <fieldset key={a.id}>
                        <legend className="mb-1 text-sm font-medium">
                            {a.name}
                            {a.several && <span className="ms-1 text-xs font-normal text-zanix-graphite">({t('several values: leave empty to fill in on each row')})</span>}
                        </legend>
                        {allowed(a).length === 0 && <p className="text-xs text-zanix-graphite">{t('This attribute has no values yet. Add them under Items → Item Attribute.')}</p>}
                        <div className="flex flex-wrap gap-x-4 gap-y-1">
                            {allowed(a).map((v) => (
                                <label key={v.value} className="flex items-center gap-1.5 text-sm">
                                    <input
                                        type="checkbox"
                                        className="size-4 accent-zanix-red"
                                        checked={(picked[a.id] ?? []).includes(v.value)}
                                        onChange={(e) => setPicked({ ...picked, [a.id]: e.target.checked ? [...(picked[a.id] ?? []), v.value] : (picked[a.id] ?? []).filter((x) => x !== v.value) })}
                                    />
                                    {v.value}
                                </label>
                            ))}
                        </div>
                    </fieldset>
                ))}
            </div>
            {count === 0 && <p className="mt-3 text-sm text-zanix-graphite">{t('Tick at least one value to combine.')}</p>}
            {tooMany && <p className="mt-3 text-sm text-zanix-red">{t('That makes :count rows, more than :max at once. Untick some values.', { count, max: MAX_COMBINATIONS })}</p>}
        </Dialog>
    );
}

/** What a price is for: one of the stock unit, or a set. Shown when the item has other units, or "always". */
function UnitSelect({ units, stockUnit, always, value, onChange }: { units: Unit[]; stockUnit: string; always?: boolean; value: string; onChange: (value: string) => void }) {
    const t = useT();
    if (units.length === 0 && !always) return null;
    return (
        <select aria-label={t('Unit')} className={`${control} shrink-0`} style={{ width: '7rem' }} value={value} onChange={(e) => onChange(e.target.value)}>
            <option value="">{stockUnit}</option>
            {units.map((u) => (
                <option key={u.id} value={u.id}>
                    {u.name}
                </option>
            ))}
        </select>
    );
}

const priceName = (p: ShownPrice) => `${p.list}${p.unit ? ` (${p.unit})` : ''}`;
const noPrice = (): Price => ({ price_list_id: '', uom_id: '', rate: '' });

/** A row's prices with this one: in place of its price for the same list and unit, else in an empty line. */
function withPrice(prices: Price[], price: Price): Price[] {
    let at = prices.findIndex((p) => p.price_list_id === price.price_list_id && p.uom_id === price.uom_id);
    if (at === -1) at = prices.findIndex((p) => !p.price_list_id && !p.rate);
    return at === -1 ? [...prices, price] : prices.map((p, i) => (i === at ? price : p));
}

/** A price not saved yet: its list, its unit and the amount. */
function NewPrice({ price, priceLists, units, stockUnit, showUnit, onChange, onRemove, error }: { price: Price; priceLists: PriceList[]; units: Unit[]; stockUnit: string; showUnit?: boolean; onChange: (price: Price) => void; onRemove?: () => void; error?: string }) {
    const t = useT();
    return (
        <div>
            <div className="flex items-center gap-1">
                <select aria-label={t('Price list')} className={`${control} shrink-0`} style={{ width: '11rem' }} value={price.price_list_id} onChange={(e) => onChange({ ...price, price_list_id: e.target.value })}>
                    <option value="">{t('Price list…')}</option>
                    {priceLists.map((l) => (
                        <option key={l.id} value={l.id}>
                            {l.name} ({l.currency})
                        </option>
                    ))}
                </select>
                <UnitSelect units={units} stockUnit={stockUnit} always={showUnit} value={price.uom_id} onChange={(uom_id) => onChange({ ...price, uom_id })} />
                <Amount value={price.rate} onChange={(rate) => onChange({ ...price, rate })} />
                {onRemove && (
                    <button type="button" aria-label={t('Remove')} className="p-1 text-zanix-graphite hover:text-zanix-red" onClick={onRemove}>
                        <XMarkIcon className="size-4" />
                    </button>
                )}
            </div>
            {error && <p className="mt-1 text-xs text-zanix-red">{error}</p>}
        </div>
    );
}

function Amount({ value, onChange, label, autoFocus }: { value: string; onChange: (value: string) => void; label?: string; autoFocus?: boolean }) {
    const t = useT();
    return (
        <input
            aria-label={label ?? t('Price')}
            inputMode="decimal"
            dir="ltr"
            autoFocus={autoFocus}
            className={`${control} flex-1 text-right tabular-nums rtl:text-left`}
            style={{ minWidth: '6rem' }}
            value={value}
            onChange={(e) => onChange(e.target.value)}
        />
    );
}

/** One variant's own prices, edited in its row: change, add or remove. They are the item prices themselves. */
function EditPrices({ variant, mainUnit, priceLists, canRemove, busy, setBusy, url, onClose }: { variant: Variant; mainUnit: string; priceLists: PriceList[]; canRemove: boolean; busy: boolean; setBusy: (busy: boolean) => void; url: string; onClose: () => void }) {
    const t = useT();
    // The prices as they were when this opened. The page can refresh meanwhile (a price set on all, a save that
    // was refused): what this person didn't see or touch is neither changed back nor removed.
    const [opened] = useState(variant.prices);
    const form = useForm<{ saved: { id: number; rate: string }[]; added: Price[] }>({ saved: opened.map((p) => ({ id: p.id, rate: p.rate })), added: opened.length ? [] : [noPrice()] });
    const errors = form.errors as Record<string, string | undefined>;
    const { saved, added } = form.data;
    const save = () => {
        if (busy) return;
        form.transform((data) => ({ prices: [...data.saved.map((s) => ({ ...s, was: opened.find((p) => p.id === s.id)?.rate })), ...data.added], removed: opened.map((p) => p.id).filter((id) => !data.saved.some((s) => s.id === id)) }));
        form.put(url, { preserveScroll: true, preserveState: true, onStart: () => setBusy(true), onFinish: () => setBusy(false), onSuccess: onClose });
    };

    return (
        <form
            className="space-y-2"
            style={{ minWidth: '22rem' }}
            onSubmit={(e) => {
                e.preventDefault();
                save();
            }}
            onKeyDown={(e) => e.key === 'Escape' && onClose()}
        >
            {saved.map((row, i) => {
                const price = opened.find((p) => p.id === row.id);
                if (!price) return null;
                const name = `${priceName(price)}${price.from ? ` ${t('from :date', { date: price.from })}` : ''}`;
                return (
                    <div key={row.id}>
                        <div className="flex items-center gap-2">
                            <span className="flex-1">{name}</span>
                            <div className="flex" style={{ width: '9rem' }}>
                                <Amount autoFocus={i === 0} label={name} value={row.rate} onChange={(rate) => form.setData('saved', saved.map((x) => (x.id === row.id ? { ...x, rate } : x)))} />
                            </div>
                            {canRemove && (
                                <button type="button" aria-label={t('Remove :name', { name })} className="p-1 text-zanix-graphite hover:text-zanix-red" onClick={() => (form.clearErrors(), form.setData('saved', saved.filter((x) => x.id !== row.id)))}>
                                    <XMarkIcon className="size-4" />
                                </button>
                            )}
                        </div>
                        {errors[`prices.${i}`] && <p className="mt-1 text-xs text-zanix-red">{errors[`prices.${i}`]}</p>}
                    </div>
                );
            })}
            {added.map((price, i) => (
                <NewPrice
                    key={i}
                    price={price}
                    priceLists={priceLists}
                    units={variant.units}
                    stockUnit={variant.stockUnit.name}
                    showUnit={variant.stockUnit.name !== mainUnit}
                    onChange={(next) => form.setData('added', added.map((x, j) => (j === i ? next : x)))}
                    onRemove={() => (form.clearErrors(), form.setData('added', added.filter((_, j) => j !== i)))}
                    error={errors[`prices.${saved.length + i}`]}
                />
            ))}
            <div className="flex flex-wrap items-center gap-2">
                <Button type="submit" tone="primary" disabled={busy}>
                    {t('Save')}
                </Button>
                <Button onClick={onClose}>{t('Cancel')}</Button>
                <button type="button" className="text-xs text-zanix-red hover:underline" onClick={() => form.setData('added', [...added, noPrice()])}>
                    + {t('Add price')}
                </button>
            </div>
        </form>
    );
}

/** A price list, a unit and an amount, for many rows at once. */
function PriceBar({ text, button, priceLists, units, stockUnit, onSet, busy, error }: { text: string; button: string; priceLists: PriceList[]; units: Unit[]; stockUnit: string; onSet: (price: Price, done: () => void) => void; busy?: boolean; error?: string }) {
    const [typed, setPrice] = useState<Price>(noPrice);
    // A unit the filters took off the list isn't sent unseen.
    const price = units.some((u) => String(u.id) === typed.uom_id) ? typed : { ...typed, uom_id: '' };
    return (
        <div className="mt-4 border-t border-zanix-orbit/40 pt-4">
            <p className="mb-2 text-sm text-zanix-graphite">{text}</p>
            <div className="flex flex-wrap items-center gap-2">
                <NewPrice price={price} priceLists={priceLists} units={units} stockUnit={stockUnit} onChange={setPrice} />
                <Button onClick={() => onSet(price, () => setPrice((now) => ({ ...now, rate: '' })))} disabled={busy || !price.price_list_id || !price.rate}>
                    {button}
                </Button>
            </div>
            {error && <p className="mt-2 text-sm text-zanix-red">{error}</p>}
        </div>
    );
}

/** One price for every variant shown above: filter Size = XL, then price every XL at once. */
function PriceForAll({ variants, url, busy, setBusy, ...lists }: { variants: number[]; busy: boolean; setBusy: (busy: boolean) => void; priceLists: PriceList[]; units: Unit[]; stockUnit: string; url: string }) {
    const t = useT();
    const [error, setError] = useState<string>();
    return (
        <PriceBar
            {...lists}
            text={t('Set one price for all the variants shown above (:count). Use the filters to choose which.', { count: variants.length })}
            button={t('Set price')}
            busy={busy}
            error={error}
            onSet={(price, done) =>
                router.post(url, { ...price, variants }, { preserveScroll: true, preserveState: true, onStart: () => (setBusy(true), setError(undefined)), onSuccess: done, onError: (e) => setError(Object.values(e)[0]), onFinish: () => setBusy(false) })
            }
        />
    );
}
