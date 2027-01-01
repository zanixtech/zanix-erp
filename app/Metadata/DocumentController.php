<?php

namespace App\Metadata;

use App\Models\Document;
use App\Models\User;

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
     * Row fields the form empties when another one is typed (a discount as a percentage replaces the amount),
     * each only while the row field named beside it has a value, or always (null).
     *
     * @return array<string, array<string, array<string, ?string>>> table field => typed field => [emptied field => needed field]
     */
    public function rowClears(): array
    {
        return [];
    }

    /**
     * What to say under a row's field before saving (why a line has no price).
     *
     * @param  array<string, mixed>  $data  as prepare() left it
     * @return array<string, array<int, array<string, string>>> table field => row number from 0 => row field => text
     */
    public function rowHints(array $data): array
    {
        return [];
    }

    /**
     * What a new form starts with that can't be a field's fixed default (the main price list); the user's and
     * the company's own defaults win. Only the form: the API and imports say what they mean.
     *
     * @return array<string, mixed> field name => value
     */
    public function newValues(): array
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

    /**
     * After a change to an existing document, inside its transaction, with what it was before (an item's new
     * units reach its variants).
     *
     * @param  array<string, mixed>  $before  parent fields plus child rows under each table field
     */
    public function afterChange(Document $document, array $before, ?User $user): void {}

    /** After a new document is made, inside its transaction, with who made it (a bundle's item and price). */
    public function afterCreate(Document $document, ?User $user): void {}

    /**
     * Fields of this record that are kept somewhere else (a bundle's price is its item's price): their values
     * now. The form, the API and the change log use them instead of the record's own columns.
     *
     * @return array<string, mixed>
     */
    public function liveValues(Document $document): array
    {
        return [];
    }

    /** @return list<string> optional fields this user may not see (a bundle's price, without access to prices) */
    public function hiddenFor(User $user): array
    {
        return [];
    }

    /** Before a draft becomes submitted: last checks (stock available, credit limit ...). */
    public function beforeSubmit(Document $document): void {}

    /** After submit: post stock and accounting entries. */
    public function onSubmit(Document $document): void {}

    /** Before a submitted document is cancelled (closed fiscal year, linked documents ...). */
    public function beforeCancel(Document $document): void {}

    /** After cancel: reverse what onSubmit posted. Never delete (spec §6.1). */
    public function onCancel(Document $document): void {}

    /**
     * Before a draft or record is deleted, inside the transaction that deletes it: refuse it (throw a
     * ValidationException), or remove what belongs to it (an item's prices).
     */
    public function beforeDelete(Document $document, ?User $user): void {}

    /**
     * What the form's Delete button asks, instead of the usual question. "action" runs that button of the
     * doc type instead of deleting (a used item: Disable); "blocked" without one only says why.
     *
     * @return array{confirm?: string, detail?: string, yes?: string, action?: string, blocked?: bool}
     */
    public function deleteDialog(Document $document, User $user): array
    {
        return [];
    }

    /** Deletes from the form, once confirmed, with whatever deleteDialog() said goes with it (an item's variants). */
    public function deleteFromForm(Document $document, User $user): void
    {
        app(DocumentService::class)->delete($document, $user);
    }

    /** The page to open after a new record is saved from the form, instead of the record (an item's variants). */
    public function openAfterCreate(Document $document, User $user): ?string
    {
        return null;
    }

    /**
     * Fields shown as one question with a few answers. Each answer says when it is the current one ("when":
     * field => has a value), what choosing it sets, the fields it shows (hidden under the other answers) and
     * the field it needs, with what to say while that is empty ("missing"). The fields stay ordinary ones for lists, imports and the API.
     *
     * @return array<string, array{label: string, options: list<array{value: string, label: string, help?: string, when: array<string, bool>, sets: array<string, mixed>, shows?: list<string>, needs?: string, missing?: string}>}> the field it replaces => the question
     */
    public function formChoices(): array
    {
        return [];
    }

    /** @return list<string> short tables shown right under the field before them, in its column (an item's other units under its stock unit) */
    public function inlineTables(): array
    {
        return [];
    }

    /**
     * The name of this doc type's own form design in the React screens (the sales invoice), or null for the
     * generic form. Either way the fields, their words and who sees them come from the metadata.
     */
    public function screen(): ?string
    {
        return null;
    }

    /**
     * What that design needs besides the form's values: what stays the same while typing (screenProps),
     * and what follows the values, as prepare() left them (screenInfo).
     *
     * @return array<string, mixed>
     */
    public function screenProps(User $user, ?Document $document): array
    {
        return [];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function screenInfo(array $data, User $user, ?Document $document = null): array
    {
        return [];
    }

    /**
     * The options on this doc type's own "My form" page, by part: the fields each one shows, and the field
     * whose default it can start with. Without any, "My form" is the generic list of fields.
     *
     * @return list<array{title: string, options: list<array{key: string, label: string, help?: string, fields: list<string>, start?: string, always?: bool, simple?: bool}>}>
     */
    public function personalForm(): array
    {
        return [];
    }

    /** @return list<string> optional fields the form can't do without, whatever a user hid */
    public function alwaysShown(): array
    {
        return [];
    }

    /**
     * A recurring document's copy, before it is made: dates that hang on the document's date move with it.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function copiedTo(string $from, string $to, array $data): array
    {
        return $data;
    }

    /** @return list<DocumentAction> extra buttons on the document page */
    public function actions(): array
    {
        return [];
    }

    /**
     * Fields whose choices this doc type lists itself, instead of the usual link
     * search (e.g. a payment's open invoices): "field", or "table.field" in rows.
     * Such a field is a dropdown even when it stores plain text.
     *
     * @return list<string>
     */
    public function optionFields(): array
    {
        return [];
    }

    /**
     * The choices for one of optionFields(), as the user focuses or types.
     *
     * @param  array<string, mixed>  $row  the row's values, for a field in a table
     * @param  array<string, mixed>  $values  the form's plain values
     * @param  list<string>  $taken  what the table's other rows already chose
     * @return array{options: list<array{value: string, label: string, display?: string}>, empty?: ?string} empty: what to say when there is nothing to choose
     */
    public function fieldOptions(string $field, string $search, array $row, array $values, array $taken, User $user): array
    {
        return ['options' => []];
    }

    /**
     * Tables a field empties when it changes, after the user confirms, because their
     * rows belong to its old value (e.g. a payment's invoices to its customer).
     *
     * @return array<string, list<string>> field => tables
     */
    public function clearsOnChange(): array
    {
        return [];
    }

    /** @return array<string, list<FormAction>> table field => buttons over that table, working on the unsaved form */
    public function tableActions(): array
    {
        return [];
    }
}
