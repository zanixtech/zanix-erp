<?php

namespace App\Filament\App\Pages\Documents;

use App\Filament\App\Documents\DocumentForm;
use App\Metadata\DefaultScope;
use App\Metadata\FieldDefaults;
use App\Metadata\UserFormPreferences;
use App\Models\DocField;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Illuminate\Validation\ValidationException;

/** "My form": each user hides optional fields and sets their own defaults (spec §4.2). */
trait ManagesMyForm
{
    protected function myFormAction(): Action
    {
        return Action::make('myForm')
            ->label(__('My form'))
            ->icon('heroicon-o-eye-slash')
            ->color('gray')
            ->modalHeading(__('My form: :doctype', ['doctype' => $this->docType()->displayLabel()]))
            ->modalDescription(__('These settings apply to you only.'))
            ->fillForm(fn () => [
                'hidden' => app(UserFormPreferences::class)->hiddenFields($this->user(), $this->docType()),
                'defaults' => app(FieldDefaults::class)->at($this->docType(), DefaultScope::User, $this->user()->id),
            ])
            ->schema(fn () => [
                Section::make(__('Hide fields'))
                    ->description(__('Optional fields you don\'t use. Required fields are always shown.'))
                    ->schema([
                        CheckboxList::make('hidden')->hiddenLabel()->columns(2)
                            ->options($this->docType()->dataFields()
                                ->filter(fn (DocField $f) => $f->canBeHidden() && ! $f->is_hidden)
                                ->mapWithKeys(fn (DocField $f) => [$f->fieldname => $f->displayLabel()])->all()),
                    ]),
                Section::make(__('My default values'))
                    ->description(__('Filled in on new records. Your own default wins over company and role defaults.'))
                    ->collapsed()
                    ->schema([
                        Group::make($this->docType()->dataFields()
                            ->reject(fn (DocField $f) => $f->is_read_only)
                            ->map(fn (DocField $f) => DocumentForm::field($f)->markAsRequired(false))
                            ->all())->statePath('defaults')->columns(2),
                    ]),
            ])
            ->action(function (array $data) {
                try {
                    app(UserFormPreferences::class)->setHiddenFields($this->user(), $this->docType(), $data['hidden'] ?? []);
                } catch (ValidationException $e) {
                    $this->rethrowForForm($e, 'mountedActions.0.data');
                }

                foreach ($this->docType()->dataFields() as $field) {
                    if (array_key_exists($field->fieldname, $data['defaults'] ?? [])) {
                        $value = $data['defaults'][$field->fieldname];
                        app(FieldDefaults::class)->set($this->docType(), $field->fieldname, DefaultScope::User, $this->user()->id,
                            is_bool($value) ? ($value ? '1' : null) : ($value === null ? null : (string) $value));
                    }
                }

                Notification::make()->success()->title(__('Your form settings are saved.'))->send();
                $this->redirect(request()->header('Referer') ?? static::getUrl(['doctype' => $this->doctype]), navigate: true);
            });
    }
}
