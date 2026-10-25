<?php

namespace App\Console\Commands;

use App\Crm\CrmDocTypes;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\FollowUpsDue;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

#[Signature('zanix:crm:remind-follow-ups {--tenant=* : Only these tenant IDs}')]
#[Description('Remind each lead\'s owner of the follow-ups due today or overdue (once per follow-up date)')]
class RemindFollowUps extends Command
{
    public function handle(): int
    {
        Tenant::query()->when($this->option('tenant'), fn ($q, $ids) => $q->whereIn('id', $ids))->lazyById()
            ->each(fn (Tenant $tenant) => $tenant->run(function () {
                $due = DB::table('leads')->whereIn('stage', CrmDocTypes::OPEN)->whereNotNull('owner_id')->where('next_follow_up', '<=', now()->toDateString())
                    ->where(fn ($q) => $q->whereNull('reminded_for')->orWhereColumn('reminded_for', '!=', 'next_follow_up'))
                    ->orderBy('next_follow_up')->get();
                foreach ($due->groupBy('owner_id') as $ownerId => $leads) {
                    $owner = User::query()->where('is_active', true)->find($ownerId);
                    $owner?->notify(new FollowUpsDue($leads->map(fn ($l) => trim($l->lead_name.($l->organisation ? ' ('.$l->organisation.')' : '').($l->phone ? ', '.$l->phone : '')
                        .($l->follow_up_note ? ': '.$l->follow_up_note : '').((string) $l->next_follow_up < now()->toDateString() ? ' — '.__('due :date', ['date' => $l->next_follow_up]) : '')))->values()->all()));
                    foreach ($leads as $lead) {
                        DB::table('leads')->where('id', $lead->id)->update(['reminded_for' => $lead->next_follow_up]);
                    }
                }
            }));

        return self::SUCCESS;
    }
}
