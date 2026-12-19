<?php

namespace App\Metadata;

use App\Models\Document;

/**
 * Business rules of one doc type (ERPNext's doctype controller). Modules
 * extend this and name the class on their DocTypeDefinition. Every hook runs
 * inside the transaction that saves the document; throw a
 * ValidationException to stop it with a message for the user.
 */
abstract class DocumentController
{
    /**
     * Before validation on every save of a draft: compute derived values.
     * Values are not validated yet: skip ones that aren't usable (e.g. a
     * quantity that isn't a number) and let validation report them.
     *
     * @param  array<string, mixed>  $data  parent fields plus child rows under each table field
     * @return array<string, mixed>
     */
    public function prepare(array $data): array
    {
        return $data;
    }

    /**
     * Fields the form fills from prepare() while they are left empty, as saving
     * would (e.g. how an amount paid now was paid). Others are left to the user.
     *
     * @return list<string>
     */
    public function formFills(): array
    {
        return [];
    }

    /**
     * The same for table rows: row fields the form fills from prepare() while
     * they are left empty (e.g. a stock entry line's unit and warehouses).
     *
     * @return array<string, list<string>> table field => row field names
     */
    public function rowFills(): array
    {
        return [];
    }

    /**
     * After field validation on every save: rules across fields (a balanced
     * journal entry, accounts of the right company ...). Throw a
     * ValidationException keyed by field (rows as "items.1.qty").
     *
     * @param  array<string, mixed>  $data
     */
    public function validate(array $data, ?Document $existing): void {}

    /**
     * Defaults the form fills in as soon as $field is chosen, before saving (e.g. a customer's
     * territory's warehouse). The same rules apply again on save; the form keeps what the user typed.
     *
     * @param  array<string, mixed>  $context  the form's plain values (company_id ...)
     * @return array<string, mixed> field name => value
     */
    public function defaultsFor(string $field, mixed $value, array $context): array
    {
        return [];
    }

    /** After a save, inside its transaction (e.g. a new company gets its chart of accounts). */
    public function afterSave(Document $document, bool $created): void {}

    /** Before a draft becomes submitted: last checks (stock available, credit limit ...). */
    public function beforeSubmit(Document $document): void {}

    /** After submit: post stock and accounting entries. */
    public function onSubmit(Document $document): void {}

    /** Before a submitted document is cancelled (closed fiscal year, linked documents ...). */
    public function beforeCancel(Document $document): void {}

    /** After cancel: reverse what onSubmit posted. Never delete (spec §6.1). */
    public function onCancel(Document $document): void {}

    /** @return list<DocumentAction> extra buttons on the document page */
    public function actions(): array
    {
        return [];
    }
}
