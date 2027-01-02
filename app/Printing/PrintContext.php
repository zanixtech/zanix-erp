<?php

namespace App\Printing;

use App\Accounting\ExchangeRates;
use App\Attachments\AttachmentService;
use App\I18n\NumberWords;
use App\Metadata\DataTranslations;
use App\Metadata\DocStatus;
use App\Metadata\DocumentService;
use App\Metadata\FieldType;
use App\Models\Company;
use App\Models\Currency;
use App\Models\DocField;
use App\Models\DocType;
use App\Models\Document;
use App\Models\Language;
use App\Selling\DeliveryNoteScreen;
use App\Support\Decimal;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * What a print template sees: plain arrays only (no objects), so sandboxed
 * templates can't reach application code. Built in the print language, so
 * labels, Yes/No and dates are in that language (spec §4.6).
 */
class PrintContext
{
    public function __construct(
        private readonly DocumentService $documents,
        private readonly NumberWords $words,
        private readonly AttachmentService $attachments,
    ) {}

    /** @return array<string, mixed> */
    /**
     * @param  ?string  $alsoIn  a currency code: the total is also shown in it, for reference (spec §4.6)
     * @param  ?bool  $withImages  overrides the saved "Show Item Images When Printed"; null keeps the saved choice
     */
    public function build(Document $document, string $locale, ?string $alsoIn = null, ?bool $withImages = null): array
    {
        $docType = $document->docType();
        $company = $this->company($document);
        // Amounts are in the document's own currency (a USD invoice of an IQD company prints dollars).
        $currency = ($docType->field('currency_id') && $document->getAttribute('currency_id') ? Currency::query()->find($document->getAttribute('currency_id')) : null)
            ?? $company?->defaultCurrency;

        $doc = ['name' => $document->getAttribute('name'), 'title' => $document->title()];
        $raw = [];
        foreach ($docType->dataFields() as $field) {
            $value = $document->getAttribute($field->fieldname);
            $raw[$field->fieldname] = $this->raw($value);
            $doc[$field->fieldname] = $field->is_translatable
                ? (string) app(DataTranslations::class)->value($docType, $document, $field->fieldname, $locale)
                : $this->display($field, $value, $currency, $locale);
        }

        // Item images (spec §6.2): the saved choice, overridden by the print dialog when the user ticks/unticks for this print.
        $withImages = $withImages ?? ! empty($raw['print_item_images']);
        foreach ($docType->tableFields() as $table) {
            $child = $docType->childDocType($table);
            $rows = $this->documents->rows($document, $table->fieldname);
            $itemIds = $child->field('item_id') ? $rows->pluck('item_id')->filter()->map(fn ($id) => (int) $id)->values()->all() : [];
            $images = $withImages && $child->field('item_id') ? $this->attachments->itemImages($itemIds) : null;
            $codes = $itemIds ? DB::table('items')->whereIn('id', $itemIds)->pluck('name', 'id') : collect();
            $doc[$table->fieldname] = $rows
                ->map(function (Document $row) use ($child, $currency, $locale, $images, $codes) {
                    $values = ['idx' => $row->getAttribute('idx')];
                    foreach ($child->dataFields() as $field) {
                        $values[$field->fieldname] = $this->display($field, $row->getAttribute($field->fieldname), $currency, $locale);
                    }
                    if ($child->field('item_id')) {
                        $values['item_code'] = (string) ($codes[(int) $row->getAttribute('item_id')] ?? '');
                    }
                    if ($images !== null) {
                        $values['image'] = $images[(int) $row->getAttribute('item_id')] ?? null;
                    }

                    return $values;
                })->all();
        }

        // A delivery of which something came back: the total of what the customer kept.
        $total = $docType->total_field ? ($raw[$docType->total_field] ?? null) : null;
        if ($docType->name === 'delivery_note' && filled($total)) {
            $taken = DeliveryNoteScreen::taken((int) $document->getKey(), (string) $total);
            if (bccomp($taken, (string) $total, 3) !== 0) {
                $doc['taken_total'] = Money::exact($total = $taken, (int) ($currency?->fraction_digits ?? 0));
            }
        }

        // Total in words, in the print language (spec §4.6).
        if (filled($total)) {
            $doc['in_words'] = $this->words->spell((string) $total, $locale, $currency);
        }

        if ($docType->is_submittable && $document->docstatus instanceof DocStatus) {
            $doc['status'] = $document->docstatus->label();
            $doc['is_cancelled'] = $document->docstatus === DocStatus::Cancelled;
            $doc['is_draft'] = $document->docstatus === DocStatus::Draft;
        }

        return [
            'doc' => $doc,
            'raw' => $raw,
            'labels' => $this->labels($docType),
            'layout' => $this->layout($docType),
            'party' => $this->party($document, $locale),
            'company' => [
                'name' => $company?->name,
                'abbreviation' => $company?->abbreviation,
                'tax_id' => $company?->tax_id,
                'address' => $company?->address,
                'phone' => $company?->phone,
                'email' => $company?->email,
                'logo' => $this->attachments->logoDataUri($company), // data: URI, works in browser and PDF
                'currency' => $company?->defaultCurrency?->code,
                'currency_digits' => $company?->defaultCurrency?->fraction_digits,
            ],
            'currency' => ['code' => $currency?->code, 'digits' => $currency?->fraction_digits],
            'second' => $alsoIn ? $this->second($document, $company, $currency, $raw, $alsoIn) : null,
            'print' => [
                'doctype' => $docType->displayLabel(),
                'layout' => self::isTrade($docType) ? 'trade' : 'standard',
                'language' => $locale,
                'direction' => Language::directionOf($locale),
                'date' => now()->toDateString(),
                'user' => auth()->user()?->name,
                'created_by' => DB::table('document_activities')->join('users', 'users.id', '=', 'document_activities.user_id')
                    ->where(['doc_type_id' => $docType->id, 'document_id' => $document->getKey(), 'action' => 'created'])->value('users.name'),
            ],
        ];
    }

    /**
     * The grand total in another currency, for reference only (spec §4.6: "about $850 at 1,470"):
     * through the company's currency at the document's own rate, then that day's rate.
     * Nothing saved changes.
     *
     * @param  array<string, mixed>  $raw
     * @return array{code: string, amount: string, rate: string}|array{code: string, error: string}|null
     */
    private function second(Document $document, ?Company $company, ?Currency $currency, array $raw, string $code): ?array
    {
        $target = Currency::query()->where('code', $code)->first();
        if (! $target || ! $company || ! $currency || $target->id === $currency->id || ! Decimal::is($raw['grand_total'] ?? null)) {
            return null;
        }
        $date = (string) ($raw['posting_date'] ?? now()->toDateString());
        $toCompany = (string) (Decimal::is($raw['conversion_rate'] ?? null) && (float) $raw['conversion_rate'] > 0 ? $raw['conversion_rate'] : '1');

        try {
            $onward = app(ExchangeRates::class)->rate($company->id, $company->default_currency_id, $target->id, $date)['rate'];
        } catch (ValidationException) {
            return ['code' => $code, 'error' => __('No :from → :to rate on or before :date, so the total in :to isn\'t shown.', ['from' => $company->defaultCurrency?->code, 'to' => $code, 'date' => $date])];
        }
        $rate = bcmul($toCompany, $onward, 9); // 1 document currency = $rate target
        $amount = ExchangeRates::convert((string) $raw['grand_total'], $rate);

        // "1 USD = 1,470 IQD", the way round people say it.
        [$one, $other, $per] = bccomp($rate, '1', 9) >= 0 ? [$currency, $target, $rate] : [$target, $currency, bcdiv('1', $rate, 9)];

        return [
            'code' => $code,
            'amount' => Money::format($amount, (int) $target->fraction_digits),
            'rate' => '1 '.$one->code.' = '.Money::format($per, bccomp($per, '100', 9) >= 0 ? 0 : 4).' '.$other->code,
        ];
    }

    /** A quotation, order, delivery, receipt or invoice: a customer or supplier, item lines and a grand total. */
    public static function isTrade(DocType $docType): bool
    {
        $items = $docType->tableFields()->firstWhere('fieldname', 'items');

        return $items !== null && $docType->field('grand_total') !== null && $docType->childDocType($items)->field('item_id') !== null
            && ($docType->field('customer_id') !== null || $docType->field('supplier_id') !== null);
    }

    /**
     * The customer or supplier, for the "Bill to" block: name in the print language, tax ID (spec §6.1), phone, address.
     *
     * @return array{type: string, label: string, name: string, tax_id: ?string, phone: ?string, address: ?string}|null
     */
    private function party(Document $document, string $locale): ?array
    {
        $docType = $document->docType();
        foreach (['customer_id' => 'customer', 'supplier_id' => 'supplier'] as $fieldname => $target) {
            $field = $docType->field($fieldname);
            if (! $field || ! $document->getAttribute($fieldname)) {
                continue;
            }
            $record = DB::table($target === 'customer' ? 'customers' : 'suppliers')->find($document->getAttribute($fieldname));

            if (! $record) {
                return null;
            }

            // What they owed (customer) or were owed (supplier) before this document, and right after it.
            $party = DB::table('gl_entries')->where(['company_id' => $document->getAttribute('company_id'), 'party_type' => $target, 'party_id' => $record->id, 'is_cancelled' => false]);
            // "Before" follows the books' order: earlier posting dates, then on the same date the
            // entries posted before this document's (a draft has none yet, so the whole day counts).
            $mine = (clone $party)->where(['voucher_type' => $docType->name, 'voucher_id' => $document->getKey()]);
            $first = (clone $mine)->min('id');
            $date = Carbon::parse($document->getAttribute('posting_date') ?? $document->getAttribute('created_at'))->toDateString();
            $before = (string) (clone $party)->where(fn ($q) => $q->where('voucher_type', '<>', $docType->name)->orWhere('voucher_id', '<>', $document->getKey()))
                ->where(fn ($q) => $q->where('posting_date', '<', $date)->orWhere(fn ($q) => $q->where('posting_date', $date)->when($first, fn ($q) => $q->where('id', '<', $first))))
                ->selectRaw('coalesce(sum(debit) - sum(credit), 0) as v')->value('v');
            $own = (string) (clone $mine)->selectRaw('coalesce(sum(debit) - sum(credit), 0) as v')->value('v');
            $sign = $target === 'customer' ? '1' : '-1'; // a supplier's balance is what we owe them
            $before = bcmul($before, $sign, 3);
            $after = bcadd($before, bcmul($own, $sign, 3), 3);
            $currency = DB::table('currencies')->where('id', DB::table('companies')->where('id', $document->getAttribute('company_id'))->value('default_currency_id'))->first(['code', 'fraction_digits']);
            $digits = (int) ($currency->fraction_digits ?? 0);

            return [
                'type' => $target,
                'label' => $field->displayLabel(),
                'code' => $record->name,
                'name' => $this->linkTitle($field, $record->id, $locale),
                'tax_id' => $record->tax_id ?? null,
                'phone' => $record->phone ?? null,
                'address' => $record->address ?? null,
                'balance_before' => Money::exact($before, $digits), 'balance_before_raw' => $before,
                'balance_after' => Money::exact($after, $digits), 'balance_after_raw' => $after,
                'balance_currency' => $currency->code ?? null, // balances are in the company currency, whatever the document's
            ];
        }
        // An offer to someone who isn't a customer yet (spec §6.3).
        if (filled($document->getAttribute('new_customer_name'))) {
            return ['type' => 'customer', 'label' => $docType->field('customer_id')->displayLabel(), 'name' => $document->getAttribute('new_customer_name'),
                'phone' => $document->getAttribute('new_customer_phone'), 'code' => null, 'tax_id' => null, 'address' => null,
                'balance_before' => null, 'balance_before_raw' => null, 'balance_after' => null, 'balance_after_raw' => null, 'balance_currency' => null];
        }

        return null;
    }

    /** @return array<string, string> fieldname => label, including child tables as "items.qty" */
    private function labels(DocType $docType): array
    {
        $labels = [];
        foreach ($docType->fields as $field) {
            $labels[$field->fieldname] = $field->displayLabel();
            if ($field->fieldtype === FieldType::Table && ! $field->is_archived) {
                foreach ($docType->childDocType($field)->dataFields() as $childField) {
                    $labels["{$field->fieldname}.{$childField->fieldname}"] = $childField->displayLabel();
                }
            }
        }

        return $labels;
    }

    /**
     * Sections of the form for the standard format: [{label, fields: [names]}, ...]
     * plus tables [{fieldname, label, columns: [names]}]. Hidden fields are left out.
     *
     * @return list<array<string, mixed>>
     */
    private function layout(DocType $docType): array
    {
        $sections = [['type' => 'section', 'label' => null, 'fields' => []]];

        foreach ($docType->fields as $field) {
            if ($field->is_archived || $field->is_hidden || $field->fieldname === 'print_item_images') { // a print setting, not something to print
                continue;
            }

            match (true) {
                in_array($field->fieldtype, [FieldType::SectionBreak, FieldType::TabBreak], true) => $sections[] = ['type' => 'section', 'label' => $field->displayLabel(), 'fields' => []],
                $field->fieldtype === FieldType::ColumnBreak => null,
                $field->fieldtype === FieldType::Table => array_push($sections,
                    ['type' => 'table', 'fieldname' => $field->fieldname, 'label' => $field->displayLabel(),
                        'columns' => $docType->childDocType($field)->dataFields()->reject(fn (DocField $f) => $f->is_hidden)->pluck('fieldname')->all()],
                    ['type' => 'section', 'label' => null, 'fields' => []]),
                default => $sections[array_key_last($sections)]['fields'][] = $field->fieldname,
            };
        }

        return array_values(array_filter($sections, fn ($s) => $s['type'] === 'table' || $s['fields'] !== []));
    }

    /** Values as printed: link titles, Yes/No, dates, money with the currency's decimals (IQD 0, USD 2). */
    private function display(DocField $field, mixed $value, ?Currency $currency, ?string $locale = null): string
    {
        if ($value === null || $value === '') {
            return '';
        }

        return match ($field->fieldtype) {
            FieldType::Check => $value ? __('Yes') : __('No'),
            FieldType::Link => $this->linkTitle($field, $value, $locale),
            FieldType::Date => $value instanceof CarbonInterface ? $value->toDateString() : substr((string) $value, 0, 10),
            FieldType::Datetime => $value instanceof CarbonInterface ? $value->format('Y-m-d H:i') : (string) $value,
            FieldType::Currency => Money::format((string) $value, $currency?->fraction_digits ?? 2),
            FieldType::Float => Money::format((string) $value, null),
            FieldType::Int => number_format((int) $value),
            default => (string) $value,
        };
    }

    private function raw(mixed $value): mixed
    {
        return match (true) {
            $value instanceof CarbonInterface => $value->toDateString(),
            $value instanceof \BackedEnum => $value->value,
            default => $value,
        };
    }

    /** The linked record's title, in the print language when it has one (e.g. the item's Arabic name). */
    private function linkTitle(DocField $field, mixed $id, ?string $locale): string
    {
        $target = DocType::byName($field->linkTarget());
        $record = $target ? Document::for($target)->newQuery()->find($id) : null;
        if (! $record) {
            return '';
        }

        return $target->title_field && $target->field($target->title_field)?->is_translatable
            ? (string) app(DataTranslations::class)->value($target, $record, $target->title_field, $locale)
            : $record->title();
    }

    private function company(Document $document): ?Company
    {
        $id = $document->docType()->name === 'company' ? $document->getKey() : $document->getAttribute('company_id');

        return ($id ? Company::query()->find($id) : null) ?? auth()->user()?->currentCompany();
    }
}
