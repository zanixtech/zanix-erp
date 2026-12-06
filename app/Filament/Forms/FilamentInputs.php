<?php

namespace App\Filament\Forms;

use App\Forms\Input;
use App\Metadata\LinkOptions;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;

/**
 * Shows App\Forms\Input fields on the screens still built with Filament
 * (spec §3: moving to React). The business code declares its fields once;
 * this is the only place that turns them into Filament components.
 */
final class FilamentInputs
{
    /**
     * @param  list<Input>  $inputs
     * @param  bool  $live  re-run on every change (report filters) rather than only on submit
     * @return list<Field>
     */
    public static function components(array $inputs, bool $live = false): array
    {
        $names = array_map(fn (Input $input) => $input->name, $inputs);
        $values = fn (Get $get): array => array_combine($names, array_map(fn (string $name) => $get($name), $names));

        return array_map(fn (Input $input) => self::component($input, $live, $values), $inputs);
    }

    /** @param  callable(Get): array<string, mixed>  $values */
    private static function component(Input $input, bool $live, callable $values): Field
    {
        $field = match ($input->type) {
            Input::DATE => DatePicker::make($input->name),
            Input::SELECT => self::select($input, $values),
            Input::TOGGLE => Toggle::make($input->name),
            Input::TEXTAREA => Textarea::make($input->name)->rows($input->rows ?? 3),
            Input::FILE => FileUpload::make($input->name)->disk($input->storage[0])->directory($input->storage[1])
                ->acceptedFileTypes($input->accept ?: null),
            default => self::text($input),
        };

        $field->label($input->label)->required($input->required);
        if ($input->help !== null) {
            $field->helperText($input->help);
        }
        if ($input->default !== null) {
            $field->default($input->default);
        }
        if ($input->visibleWhen !== null) {
            $field->visible(fn (Get $get) => $input->isVisible($values($get)));
        }
        if ($input->afterOrEqual !== null && $field instanceof DatePicker) {
            $field->afterOrEqual($input->afterOrEqual);
        }
        if ($input->onChange !== null) {
            $field->afterStateUpdated(function (mixed $state, Get $get, Set $set) use ($input, $values) {
                foreach (($input->onChange)($state, $values($get)) as $name => $value) {
                    $set($name, $value);
                }
            });
        }
        if ($live || $input->onChange !== null) {
            match ($input->type) {
                Input::DATE => $field->live(onBlur: true),
                Input::TEXT, Input::NUMBER, Input::EMAIL, Input::TEXTAREA => $field->live(debounce: 500),
                default => $field->live(),
            };
        }

        return $field;
    }

    /** @param  callable(Get): array<string, mixed>  $values */
    private static function select(Input $input, callable $values): Select
    {
        $select = Select::make($input->name)->searchable($input->searchable)->selectablePlaceholder(! $input->noEmptyOption);

        if ($input->link !== null) {
            return $select
                ->getSearchResultsUsing(fn (?string $search) => app(LinkOptions::class)->search($input->link, $search))
                ->getOptionLabelUsing(fn ($value) => app(LinkOptions::class)->label($input->link, $value));
        }

        return $select->options(fn (Get $get) => $input->optionsFor($values($get)));
    }

    private static function text(Input $input): TextInput
    {
        $text = TextInput::make($input->name);
        if ($input->type === Input::EMAIL) {
            $text->email();
        }
        if ($input->type === Input::NUMBER) {
            $input->integer ? $text->integer() : $text->numeric();
        }
        if ($input->min !== null) {
            $text->minValue($input->min);
        }
        if ($input->max !== null) {
            $text->maxValue($input->max);
        }
        if ($input->maxLength !== null) {
            $text->maxLength($input->maxLength);
        }

        return $text;
    }
}
