<?php

namespace App\Filament\App\Pages\Security;

use App\Models\User;
use App\Permissions\SecurityLog;
use App\Selling\Approvals;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Panel;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

/** A manager's approval PIN (spec §6.3: discounts above the limit, credit limits and refunds need it). */
class ApprovalPinPage extends Page
{
    protected static ?string $slug = 'approval-pin';

    protected static bool $shouldRegisterNavigation = false;

    /** @var array<string, mixed> */
    public ?array $data = [];

    public static function canAccess(): bool
    {
        $user = auth()->user();

        return $user instanceof User && app(Approvals::class)->canApprove($user);
    }

    public static function getRelativeRouteName(Panel $panel): string
    {
        return 'approval-pin';
    }

    public function getTitle(): string|Htmlable
    {
        return __('Approval PIN');
    }

    public function form(Schema $schema): Schema
    {
        return $schema->statePath('data')->components([
            Section::make(__('Your approval PIN'))
                ->description(__('When a cashier gives a bigger discount than allowed, sells over a customer\'s credit limit, or refunds money, you type this PIN on their screen to approve it. Every approval is recorded under your name. Keep it to yourself.'))
                ->schema([
                    TextInput::make('password')->label(__('Your password'))->password()->required()->helperText(__('To confirm it is you.')),
                    TextInput::make('pin')->label(__('New PIN'))->password()->required()->regex('/^\d{4,8}$/')
                        ->validationMessages(['regex' => __('The PIN is 4 to 8 digits.')]),
                    TextInput::make('pin_confirmation')->label(__('New PIN again'))->password()->required()->same('pin')
                        ->validationMessages(['same' => __('The two PINs are different.')]),
                ]),
        ]);
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Form::make([EmbeddedSchema::make('form')])->id('form')->livewireSubmitHandler('save')
                ->footer([Actions::make([Action::make('save')->label(__('Save PIN'))->submit('save')])]),
        ]);
    }

    public function save(): void
    {
        $data = $this->form->getState();
        /** @var User $user */
        $user = auth()->user();
        if (! Hash::check($data['password'], $user->getAuthPassword())) {
            throw ValidationException::withMessages(['data.password' => __('That isn\'t your password.')]);
        }
        $taken = User::query()->whereKeyNot($user->id)->whereNotNull('approval_pin')->get()->contains(fn (User $other) => Hash::check($data['pin'], $other->approval_pin));
        if ($taken) {
            throw ValidationException::withMessages(['data.pin' => __('Choose another PIN; this one is already used by someone else.')]);
        }

        $user->forceFill(['approval_pin' => Hash::make($data['pin'])])->save();
        app(SecurityLog::class)->record(SecurityLog::APPROVAL_PIN_SET, [], $user);
        $this->form->fill();
        Notification::make()->success()->title(__('Your approval PIN is saved.'))->send();
    }
}
