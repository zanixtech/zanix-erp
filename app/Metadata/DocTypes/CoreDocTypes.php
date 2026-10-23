<?php

namespace App\Metadata\DocTypes;

use App\Metadata\DocTypeDefinition;
use App\Metadata\DocTypeRegistry;
use App\Metadata\FieldDefinition as Field;

/** Doc types of the core platform. */
final class CoreDocTypes
{
    public static function register(DocTypeRegistry $registry): void
    {
        $registry->register('company', fn () => DocTypeDefinition::make('company', 'companies')
            ->module('setup')
            ->label('Company')
            ->titleField('name')
            ->fields([
                Field::data('name', 'Company Name')->required()->unique()->inListView()->inSearch(),
                Field::data('abbreviation')->length(10)->required()->unique()->inListView()
                    ->description('Short code used in document numbers, for example ZT.'),
                Field::column('column_break_1'),
                Field::data('default_currency')->length(3)->required()->inListView()->inFilter()
                    ->description('Three-letter currency code, for example IQD or USD.'),
                Field::data('tax_id', 'Tax ID')->inSearch()
                    ->description('The unified tax number issued by the tax office. Printed on invoices.'),
            ]));
    }
}
