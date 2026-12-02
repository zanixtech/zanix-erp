<?php

namespace App\Crm\Controllers;

use App\Crm\CrmDocTypes;
use App\Filament\App\Pages\Documents\CreateDocument;
use App\Metadata\DocumentAction;
use App\Metadata\DocumentController;
use App\Metadata\DocumentService;
use App\Models\DocType;
use App\Models\Document;
use App\Models\User;
use App\Permissions\Permissions;
use App\Permissions\PermissionType;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * A lead (spec §6.7): someone who may buy, moved through the pipeline,
 * followed up on the day set (the owner is reminded), and converted to a
 * customer when they buy.
 */
class LeadController extends DocumentController
{
    public function __construct(private readonly DocumentService $documents) {}

    public function prepare(array $data): array
    {
        if (blank($data['owner_id'] ?? null) && ($user = auth()->user()) instanceof User) {
            $data['owner_id'] = $user->getKey();
            $data['owner'] = $user->name;
        }
        $data['phone'] = filled($data['phone'] ?? null) ? preg_replace('/[^\d+]/', '', (string) $data['phone']) : null;
        if (! in_array($data['stage'] ?? 'New', CrmDocTypes::OPEN, true)) {
            $data['next_follow_up'] = null; // a won or lost lead isn't followed up
        }

        return $data;
    }

    public function validate(array $data, ?Document $existing): void
    {
        $errors = [];
        if (blank($data['phone'] ?? null) && blank($data['email'] ?? null)) {
            $errors['phone'] = __('Enter a phone number or an email, so the lead can be reached.');
        }
        if (($data['stage'] ?? null) === 'Lost' && blank($data['lost_reason'] ?? null)) {
            $errors['lost_reason'] = __('Say why the lead was lost (for example price, chose a competitor, no budget). It helps to see why sales are lost.');
        }
        if (filled($data['phone'] ?? null)) {
            $other = DB::table('leads')->where(['phone' => $data['phone'], 'company_id' => $data['company_id']])->whereIn('stage', CrmDocTypes::OPEN)
                ->when($existing, fn ($q) => $q->where('id', '!=', $existing->getKey()))->first(['name', 'lead_name', 'owner']);
            if ($other) {
                $errors['phone'] = __('Lead :name (:person, followed by :owner) already has this phone. Update that lead instead.', ['name' => $other->name, 'person' => $other->lead_name, 'owner' => $other->owner]);
            }
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
    }

    public function actions(): array
    {
        $write = fn (User $u) => app(Permissions::class)->can($u, DocType::named('lead'), PermissionType::Write);

        return [
            new DocumentAction('logFollowUp', __('Log follow-up'), 'heroicon-o-chat-bubble-left-ellipsis',
                fn (Document $d, User $u) => in_array($d->stage, CrmDocTypes::OPEN, true) && $write($u),
                fn (Document $d, User $u, array $data) => $this->logFollowUp($d, $u, $data),
                __('The follow-up was logged.'),
                form: fn (Document $d) => [
                    Textarea::make('note')->label(__('What happened'))->required()->maxLength(500)->rows(3),
                    Select::make('stage')->label(__('Stage now'))->required()->default($d->stage)
                        ->options(collect(CrmDocTypes::STAGES)->mapWithKeys(fn ($s) => [$s => __($s)])->all()),
                    DatePicker::make('next_follow_up')->label(__('Next follow-up'))->helperText(__('Empty: no reminder.')),
                    Textarea::make('lost_reason')->label(__('Lost because'))->rows(2)->helperText(__('When the stage is Lost.')),
                ]),
            new DocumentAction('assignLead', __('Assign'), 'heroicon-o-user-circle',
                fn (Document $d, User $u) => $write($u),
                fn (Document $d, User $u, array $data) => $this->assign($d, (int) $data['owner_id']),
                __('The lead was assigned.'),
                form: fn (Document $d) => [Select::make('owner_id')->label(__('Followed by'))->required()->searchable()->default($d->owner_id)
                    ->options(User::query()->where('is_active', true)->orderBy('name')->get()
                        ->filter(fn (User $user) => app(Permissions::class)->can($user, DocType::named('lead'), PermissionType::Read))->pluck('name', 'id')->all())]),
            new DocumentAction('makeCustomer', __('Make customer'), 'heroicon-o-user-plus',
                fn (Document $d, User $u) => ! $d->customer_id && $d->stage !== 'Lost' && app(Permissions::class)->can($u, DocType::named('customer'), PermissionType::Create),
                fn (Document $d, User $u) => $this->makeCustomer($d, $u),
                __('The customer was made from the lead, which is now Won.')),
            new DocumentAction('makeQuotation', __('Make quotation'), 'heroicon-o-document-text',
                fn (Document $d, User $u) => (bool) $d->customer_id && app(Permissions::class)->can($u, DocType::named('quotation'), PermissionType::Create),
                fn (Document $d) => CreateDocument::getUrl(['doctype' => 'quotation']).'?'.http_build_query(['customer_id' => $d->customer_id, 'company_id' => $d->company_id]),
                __('A new quotation for the customer opened in a new tab; add the items.')),
        ];
    }

    public function logFollowUp(Document $lead, User $user, array $data): Document
    {
        return DB::transaction(function () use ($lead, $user, $data) {
            $idx = (int) DB::table('lead_follow_ups')->where(['parent_type' => 'lead', 'parent_id' => $lead->getKey()])->max('idx');
            DB::table('lead_follow_ups')->insert(['parent_type' => 'lead', 'parent_id' => $lead->getKey(), 'parent_field' => 'follow_ups', 'idx' => $idx + 1,
                'happened_at' => now(), 'note' => trim((string) $data['note']), 'stage' => $data['stage'], 'by_user' => $user->name, 'created_at' => now(), 'updated_at' => now()]);

            return $this->documents->update($lead, array_filter([
                'stage' => $data['stage'],
                'next_follow_up' => filled($data['next_follow_up'] ?? null) ? Carbon::parse($data['next_follow_up'])->toDateString() : null,
                'follow_up_note' => null,
                'lost_reason' => filled($data['lost_reason'] ?? null) ? trim((string) $data['lost_reason']) : $lead->lost_reason,
            ], fn ($v, $k) => $v !== null || in_array($k, ['next_follow_up', 'follow_up_note'], true), ARRAY_FILTER_USE_BOTH), $user);
        });
    }

    public function assign(Document $lead, int $userId): Document
    {
        $user = User::query()->where('is_active', true)->findOrFail($userId);
        DB::table('leads')->where('id', $lead->getKey())->update(['owner_id' => $user->getKey(), 'owner' => $user->name, 'reminded_for' => null]);

        return $lead->refresh();
    }

    /** The customer the lead becomes: its name, organisation and contact details carried over. */
    public function makeCustomer(Document $lead, User $user): Document
    {
        return DB::transaction(function () use ($lead, $user) {
            $company = filled($lead->organisation);
            $group = DB::table('customer_groups')->where('is_group', false)->where('customer_group_name', $company ? 'Commercial' : 'Individual')->value('id')
                ?? DB::table('customer_groups')->where('is_group', false)->orderBy('id')->value('id');
            $hasSeries = DB::table('naming_series')->where('doc_type_id', DocType::named('customer')->id)->exists();
            $customer = $this->documents->create(DocType::named('customer'), array_filter([
                'name' => $hasSeries ? null : 'C-'.str_pad((string) $lead->getKey(), 5, '0', STR_PAD_LEFT),
                'customer_name' => $company ? $lead->organisation : $lead->lead_name, 'party_type' => $company ? 'Company' : 'Individual',
                'customer_group_id' => $group, 'territory_id' => $lead->territory_id, 'phone' => $lead->phone, 'email' => $lead->email,
            ]), $user);
            DB::table('leads')->where('id', $lead->getKey())->update(['customer_id' => $customer->getKey(), 'converted_at' => now(), 'stage' => 'Won', 'next_follow_up' => null]);

            return $lead->refresh();
        });
    }
}
