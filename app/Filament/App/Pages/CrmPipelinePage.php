<?php

namespace App\Filament\App\Pages;

use App\Crm\CrmDocTypes;
use App\Filament\App\Pages\Documents\CreateDocument;
use App\Filament\App\Pages\Documents\EditDocument;
use App\Metadata\DocumentService;
use App\Models\DocType;
use App\Models\Document;
use App\Models\User;
use App\Navigation\SidebarLayout;
use App\Permissions\Permissions;
use App\Permissions\PermissionType;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Panel;
use Filament\Support\Enums\Width;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** The leads pipeline (spec §6.7): a column per stage; drag a lead to move it on. */
class CrmPipelinePage extends Page
{
    protected string $view = 'filament.app.pages.crm-pipeline';

    protected static ?string $slug = 'crm/pipeline';

    protected Width|string|null $maxContentWidth = Width::Full;

    public bool $mine = false;

    public static function canAccess(): bool
    {
        $user = auth()->user();

        return $user instanceof User && app(Permissions::class)->can($user, DocType::named('lead'), PermissionType::Read);
    }

    public static function getRelativeRouteName(Panel $panel): string
    {
        return 'crm.pipeline';
    }

    public static function getNavigationSort(): ?int
    {
        return SidebarLayout::itemSort('crm_pipeline');
    }

    public static function getNavigationGroup(): ?string
    {
        return DocType::moduleLabel('crm');
    }

    public static function getNavigationLabel(): string
    {
        return __('Pipeline');
    }

    public function getTitle(): string|Htmlable
    {
        return __('Leads pipeline');
    }

    /** @return array<string, Collection> stage => its leads (won and lost: the last 30 days) */
    public function columns(): array
    {
        $type = DocType::named('lead');
        $allowed = app(Permissions::class)->allowedIds(auth()->user(), $type);
        $leads = Document::for($type)->newQuery()
            ->when($allowed !== null, fn ($q) => $q->whereKey($allowed))
            ->when($this->mine, fn ($q) => $q->where('owner_id', auth()->id()))
            ->where(fn ($q) => $q->whereIn('stage', CrmDocTypes::OPEN)->orWhere('updated_at', '>=', now()->subDays(30)))
            ->orderByRaw('next_follow_up asc nulls last')->orderByDesc('id')->get();

        return collect(CrmDocTypes::STAGES)->mapWithKeys(fn ($stage) => [$stage => $leads->where('stage', $stage)->values()])->all();
    }

    public function canMove(): bool
    {
        return app(Permissions::class)->can(auth()->user(), DocType::named('lead'), PermissionType::Write);
    }

    public function move(int $id, string $stage, ?string $reason = null): void
    {
        abort_unless($this->canMove() && in_array($stage, CrmDocTypes::STAGES, true), 403);
        $lead = Document::for(DocType::named('lead'))->newQuery()->findOrFail($id);
        if ($lead->stage === $stage) {
            return;
        }
        try {
            app(DocumentService::class)->update($lead, array_filter(['stage' => $stage, 'lost_reason' => $reason ? trim($reason) : null]), auth()->user());
            Notification::make()->success()->title(__(':lead moved to :stage.', ['lead' => $lead->lead_name, 'stage' => __($stage)]))->send();
        } catch (ValidationException $e) {
            Notification::make()->danger()->title(collect($e->errors())->flatten()->first())->send();
        }
    }

    public function leadUrl(int $id): string
    {
        return EditDocument::getUrl(['doctype' => 'lead', 'id' => $id]);
    }

    public function newLeadUrl(): string
    {
        return CreateDocument::getUrl(['doctype' => 'lead']);
    }

    public function money(?string $value): string
    {
        $digits = (int) DB::table('currencies')->where('id', auth()->user()->currentCompany()?->default_currency_id)->value('fraction_digits');

        return $value === null ? '' : number_format((float) $value, $digits);
    }
}
