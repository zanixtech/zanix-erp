<?php

namespace App\Filament\App\Pages;

use App\Crm\Pipeline;
use App\Documents\DocumentUrls;
use App\Filament\MovedToReact;
use App\Models\DocType;
use App\Models\User;
use App\Navigation\SidebarLayout;
use Filament\Pages\Page;
use Filament\Panel;
use Filament\Support\Enums\Width;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Collection;

/** The leads pipeline (spec §6.7): a column per stage; drag a lead to move it on. */
class CrmPipelinePage extends Page
{
    use MovedToReact;

    protected string $view = 'filament.app.pages.crm-pipeline';

    protected static ?string $slug = 'crm/pipeline';

    protected Width|string|null $maxContentWidth = Width::Full;

    public bool $mine = false;

    public static function canAccess(): bool
    {
        $user = auth()->user();

        return $user instanceof User && Pipeline::canOpen($user);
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
        return $this->pipeline()->columns($this->mine);
    }

    public function canMove(): bool
    {
        return $this->pipeline()->canMove();
    }

    public function move(int $id, string $stage, ?string $reason = null): void
    {
        $this->pipeline()->move($id, $stage, $reason);
    }

    public function leadUrl(int $id): string
    {
        return DocumentUrls::edit('lead', $id);
    }

    public function newLeadUrl(): string
    {
        return DocumentUrls::create('lead');
    }

    public function money(?string $value): string
    {
        return $this->pipeline()->money($value);
    }

    private function pipeline(): Pipeline
    {
        /** @var User $user */
        $user = auth()->user();

        return new Pipeline($user);
    }
}
