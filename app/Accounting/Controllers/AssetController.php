<?php

namespace App\Accounting\Controllers;

use App\Accounting\Assets\Depreciation;
use App\Forms\Input;
use App\Metadata\DocStatus;
use App\Metadata\DocumentAction;
use App\Metadata\DocumentController;
use App\Models\Account;
use App\Models\DocType;
use App\Models\Document;
use App\Models\User;
use App\Permissions\Permissions;
use App\Permissions\PermissionType;
use App\Support\Decimal;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * A fixed asset (spec §6.1). Its cost is booked by the purchase invoice (or
 * the opening balance), so submitting posts nothing: it makes the
 * depreciation schedule, whose lines are posted on their dates.
 */
class AssetController extends DocumentController
{
    public function __construct(private readonly Depreciation $depreciation) {}

    public function prepare(array $data): array
    {
        $data['value_after_depreciation'] = bcsub(bcadd((string) ($data['gross_amount'] ?? '0'), '0', 3), bcadd((string) ($data['opening_accumulated_depreciation'] ?? '0'), '0', 3), 3);
        $data['accumulated_depreciation'] = bcadd((string) ($data['opening_accumulated_depreciation'] ?? '0'), '0', 3);
        $data['status'] ??= 'Draft';

        return $data;
    }

    /** Checks depreciation settings (an asset's, merged with its category's, or a category's own). */
    public static function settingsErrors(array $data, bool $merge = true): array
    {
        $settings = $merge ? Depreciation::settings($data) : [
            'method' => $data['depreciation_method'] ?? 'Straight Line', 'life' => (int) ($data['useful_life_months'] ?? 0),
            'frequency' => (int) ($data['frequency_months'] ?? 1), 'rate' => (string) ($data['depreciation_rate'] ?? '0'),
        ];
        $errors = [];
        if ($merge || filled($data['useful_life_months'] ?? null)) {
            if ($settings['life'] <= 0) {
                $errors['useful_life_months'] = __('Enter the useful life in months, here or on the category.');
            } elseif ($settings['life'] % $settings['frequency'] !== 0) {
                $errors['useful_life_months'] = __('The useful life (:life months) must be a whole number of periods of :frequency months.', $settings);
            }
        }
        if ($settings['method'] === 'Written Down Value' && ($merge || $data['depreciation_method'] === 'Written Down Value')
            && (! Decimal::is($settings['rate']) || bccomp($settings['rate'], '0', 9) <= 0 || bccomp($settings['rate'], '100', 9) >= 0)) {
            $errors['depreciation_rate'] = __('Written Down Value needs a yearly rate between 0 and 100%, here or on the category.');
        }

        return $errors;
    }

    public function validate(array $data, ?Document $existing): void
    {
        $errors = [];
        $category = DB::table('asset_categories')->find($data['asset_category_id'] ?? null);
        if (! $category || (int) $category->company_id !== (int) $data['company_id']) {
            $errors['asset_category_id'] = __('Choose an asset category of this company.');
        }
        $gross = (string) ($data['gross_amount'] ?? '0');
        if (! Decimal::is($gross) || bccomp($gross, '0', 3) <= 0) {
            $errors['gross_amount'] = __('The cost must be more than 0.');
        } elseif (bccomp(bcadd((string) ($data['salvage_value'] ?? '0'), (string) ($data['opening_accumulated_depreciation'] ?? '0'), 3), $gross, 3) > 0) {
            $errors['salvage_value'] = __('Salvage value plus what is already depreciated can\'t be more than the cost.');
        }
        if (filled($data['available_for_use_date'] ?? null) && filled($data['purchase_date'] ?? null) && $data['available_for_use_date'] < $data['purchase_date']) {
            $errors['available_for_use_date'] = __('Depreciation can\'t start before the purchase date.');
        }
        if (filled($data['purchase_invoice'] ?? null) && ! DB::table('purchase_invoices')->where(['name' => trim($data['purchase_invoice']), 'company_id' => $data['company_id'], 'docstatus' => 1])->exists()) {
            $errors['purchase_invoice'] = __(':name isn\'t a submitted purchase invoice of this company.', ['name' => $data['purchase_invoice']]);
        }
        if ($category) {
            $errors += self::settingsErrors($data);
        }
        // Already partly depreciated: the life is what is left (the category's is a new asset's whole life).
        if (Decimal::is($data['opening_accumulated_depreciation'] ?? null) && bccomp((string) $data['opening_accumulated_depreciation'], '0', 3) > 0
            && blank($data['useful_life_months'] ?? null) && ! isset($errors['useful_life_months'])) {
            $errors['useful_life_months'] = __('This asset is already partly depreciated: enter its remaining life in months, from "Depreciation Starts".');
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
    }

    public function onSubmit(Document $document): void
    {
        $this->depreciation->createSchedule($document);
        $this->depreciation->refresh($document);
    }

    public function beforeCancel(Document $document): void
    {
        $entries = DB::table('asset_depreciation_schedules')->where(['parent_type' => 'asset', 'parent_id' => $document->getKey()])->whereNotNull('journal_entry_id')->pluck('journal_entry');
        if ($entries->isNotEmpty() || $document->status === 'Scrapped') {
            throw ValidationException::withMessages(['docstatus' => $document->status === 'Scrapped'
                ? __('A scrapped asset can\'t be cancelled.')
                : __('Depreciation is already posted (:entries). Cancel those journal entries first, newest first.', ['entries' => $entries->join(', ')])]);
        }
    }

    public function onCancel(Document $document): void
    {
        DB::table('asset_depreciation_schedules')->where(['parent_type' => 'asset', 'parent_id' => $document->getKey()])->delete();
        DB::table('assets')->where('id', $document->getKey())->update(['status' => 'Cancelled']);
    }

    public function actions(): array
    {
        $journals = fn (User $u) => app(Permissions::class)->can($u, DocType::named('journal_entry'), PermissionType::Submit);
        $live = fn (Document $d) => $d->docstatus === DocStatus::Submitted && $d->status !== 'Scrapped';

        return [
            new DocumentAction('postDepreciation', __('Post due depreciation'), 'heroicon-o-arrow-trending-down',
                fn (Document $d, User $u) => $live($d) && $journals($u) && DB::table('asset_depreciation_schedules')
                    ->where(['parent_type' => 'asset', 'parent_id' => $d->getKey()])->whereNull('journal_entry_id')->where('schedule_date', '<=', now()->toDateString())->exists(),
                fn (Document $d, User $u) => tap($d, fn () => $this->depreciation->postDue($d, now()->toDateString()))->refresh(),
                __('Depreciation due up to today was posted. Zanix also does this by itself every night.')),
            new DocumentAction('scrapAsset', __('Scrap'), 'heroicon-o-trash',
                fn (Document $d, User $u) => $live($d) && $journals($u),
                fn (Document $d, User $u, array $data) => $this->depreciation->scrap($d, Carbon::parse($data['date'])->toDateString(), (int) $data['loss_account_id']),
                __('The asset was taken out of the books: depreciation up to the date was posted, and what was left of its value went to the loss account.'),
                form: fn (Document $d) => [
                    Input::date('date', __('Scrapped on'))->required()->default(now()->toDateString()),
                    Input::select('loss_account_id', __('Loss account'), Account::query()->where(['company_id' => $d->company_id, 'is_group' => false, 'root_type' => 'Expense'])
                        ->orderBy('account_number')->get()->mapWithKeys(fn (Account $a) => [$a->id => $a->label()])->all())
                        ->required()->searchable()->help(__('What is left of its book value is charged here.')),
                ]),
        ];
    }
}
