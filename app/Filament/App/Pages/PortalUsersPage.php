<?php

namespace App\Filament\App\Pages;

use App\Models\DocType;
use App\Models\PortalUser;
use App\Navigation\SidebarLayout;
use App\Permissions\Permissions;
use App\Permissions\PermissionType;
use App\Portal\PortalInvites;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Panel;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;

/** Who from which customer can use the customer portal (spec §6.3). Invite them from the customer's page. */
class PortalUsersPage extends Page implements HasTable
{
    use InteractsWithTable;

    protected static ?string $slug = 'portal-users';

    public static function canAccess(): bool
    {
        $user = auth()->user();

        return $user && app(Permissions::class)->can($user, DocType::named('customer'), PermissionType::Write);
    }

    public static function getRelativeRouteName(Panel $panel): string
    {
        return 'portal-users';
    }

    public static function getNavigationSort(): ?int
    {
        return SidebarLayout::itemSort('customer_portal');
    }

    public static function getNavigationGroup(): ?string
    {
        return __('Selling');
    }

    public static function getNavigationLabel(): string
    {
        return __('Customer Portal');
    }

    public function getTitle(): string|Htmlable
    {
        return __('Customer portal users');
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Text::make(__('Customers\' people sign in at :url to see their invoices. Invite them from the customer\'s page (Invite to portal).', ['url' => url('/portal')])),
            EmbeddedTable::make(),
        ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn () => PortalUser::query())
            ->defaultSort('name')
            ->columns([
                TextColumn::make('name')->label(__('Name'))->searchable()->sortable(),
                TextColumn::make('email')->label(__('Email'))->searchable(),
                TextColumn::make('customer')->label(__('Customer'))->state(fn (PortalUser $r) => $r->customerName()),
                IconColumn::make('is_active')->label(__('Active'))->boolean(),
                TextColumn::make('password_set')->label(__('Password'))->state(fn (PortalUser $r) => $r->password ? __('Set') : __('Invited')),
                TextColumn::make('last_login_at')->label(__('Last signed in'))->since()->placeholder(__('Never')),
            ])
            ->recordActions([
                Action::make('resend')->label(__('New link'))->icon('heroicon-o-envelope')
                    ->action(function (PortalUser $record) {
                        $result = app(PortalInvites::class)->invite($record->customer_id, $record->name, $record->email, (string) request()->route('subdomain'));
                        $result['emailed']
                            ? Notification::make()->success()->title(__('Invitation emailed to :email.', ['email' => $record->email]))->send()
                            : Notification::make()->warning()->persistent()->title(__('Your email isn\'t set up, so nothing was sent.'))
                                ->body(__('Send :name this link (it works once, for 7 days): :link', ['name' => $record->name, 'link' => $result['link']]))->send();
                    }),
                Action::make('toggle')->label(fn (PortalUser $r) => $r->is_active ? __('Disable') : __('Enable'))
                    ->icon(fn (PortalUser $r) => $r->is_active ? 'heroicon-o-no-symbol' : 'heroicon-o-check-circle')
                    ->color(fn (PortalUser $r) => $r->is_active ? 'danger' : 'gray')->requiresConfirmation()
                    ->action(function (PortalUser $record) {
                        $record->forceFill(['is_active' => ! $record->is_active, 'remember_token' => null])->save();
                        Notification::make()->success()->title($record->is_active ? __(':name can sign in again.', ['name' => $record->name]) : __(':name can no longer sign in.', ['name' => $record->name]))->send();
                    }),
            ]);
    }
}
