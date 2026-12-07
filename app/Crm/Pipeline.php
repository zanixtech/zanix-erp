<?php

namespace App\Crm;

use App\Metadata\DocumentService;
use App\Models\DocType;
use App\Models\Document;
use App\Models\User;
use App\Notices\Notice;
use App\Permissions\Permissions;
use App\Permissions\PermissionType;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The leads pipeline (spec §4.12): a column per stage, open leads plus those
 * won or lost in the last 30 days, and moving a lead between stages. Moving
 * goes through DocumentService, so the lead's own rules apply (a lost lead
 * needs a reason).
 */
final class Pipeline
{
    /** Won and lost leads stay on the board this many days. */
    public const CLOSED_DAYS = 30;

    public function __construct(private readonly User $user) {}

    public static function canOpen(User $user): bool
    {
        return app(Permissions::class)->can($user, DocType::named('lead'), PermissionType::Read);
    }

    public function canMove(): bool
    {
        return app(Permissions::class)->can($this->user, DocType::named('lead'), PermissionType::Write);
    }

    /** @return array<string, Collection<int, Document>> stage => its leads, follow-ups due first */
    public function columns(bool $mine = false): array
    {
        $type = DocType::named('lead');
        $allowed = app(Permissions::class)->allowedIds($this->user, $type);
        $leads = Document::for($type)->newQuery()
            ->when($allowed !== null, fn ($q) => $q->whereKey($allowed))
            ->when($mine, fn ($q) => $q->where('owner_id', $this->user->id))
            ->where(fn ($q) => $q->whereIn('stage', CrmDocTypes::OPEN)->orWhere('updated_at', '>=', now()->subDays(self::CLOSED_DAYS)))
            ->orderByRaw('next_follow_up asc nulls last')->orderByDesc('id')->get();

        return collect(CrmDocTypes::STAGES)->mapWithKeys(fn ($stage) => [$stage => $leads->where('stage', $stage)->values()])->all();
    }

    /** Moves the lead and says how it went (a Notice, shown on either interface). */
    public function move(int $id, string $stage, ?string $reason = null): void
    {
        abort_unless($this->canMove() && in_array($stage, CrmDocTypes::STAGES, true), 403);
        $lead = Document::for(DocType::named('lead'))->newQuery()->findOrFail($id);
        abort_unless(app(Permissions::class)->canSee($this->user, DocType::named('lead'), $id), 404);
        if ($lead->stage === $stage) {
            return;
        }
        try {
            app(DocumentService::class)->update($lead, array_filter(['stage' => $stage, 'lost_reason' => $reason ? trim($reason) : null]), $this->user);
            Notice::success(__(':lead moved to :stage.', ['lead' => $lead->lead_name, 'stage' => __($stage)]))->send();
        } catch (ValidationException $e) {
            Notice::danger((string) collect($e->errors())->flatten()->first())->send();
        }
    }

    /** An amount in the company's currency digits, e.g. "1,500,000". */
    public function money(?string $value): string
    {
        $digits = (int) DB::table('currencies')->where('id', $this->user->currentCompany()?->default_currency_id)->value('fraction_digits');

        return $value === null ? '' : number_format((float) $value, $digits);
    }
}
