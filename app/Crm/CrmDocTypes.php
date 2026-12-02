<?php

namespace App\Crm;

use App\Crm\Controllers\LeadController;
use App\Metadata\DocTypeDefinition;
use App\Metadata\DocTypeRegistry;
use App\Metadata\FieldDefinition as Field;
use App\Metadata\FieldType;
use App\Metadata\NamingRule;

/** CRM (spec §6.7): leads and their follow-ups. */
final class CrmDocTypes
{
    public const STAGES = ['New', 'Contacted', 'Interested', 'Quotation Sent', 'Won', 'Lost'];

    public const OPEN = ['New', 'Contacted', 'Interested', 'Quotation Sent'];

    public const SOURCES = ['Walk-in', 'Phone call', 'Website', 'Facebook', 'Instagram', 'WhatsApp', 'Referral', 'Campaign', 'Exhibition', 'Other'];

    public static function register(DocTypeRegistry $registry): void
    {
        $registry->register('lead_follow_up', fn () => DocTypeDefinition::make('lead_follow_up', 'lead_follow_ups')
            ->module('crm')->label('Follow-up')->child()
            ->fields([
                Field::make('happened_at', FieldType::Datetime, 'When')->readOnly()->inListView(),
                Field::data('note', 'What Happened')->length(500)->readOnly()->inListView(),
                Field::data('stage', 'Stage')->length(30)->readOnly()->inListView(),
                Field::data('by_user', 'By')->readOnly()->inListView(),
            ]));

        $registry->register('lead', fn () => DocTypeDefinition::make('lead', 'leads')
            ->module('crm')->label('Lead')->naming(NamingRule::Series)->titleField('lead_name')->subtitleField('organisation')
            ->totalField('expected_value')->companyScoped()->controller(LeadController::class)
            ->fields([
                Field::data('lead_name', 'Name')->required()->inListView()->inSearch()->description('The person you are talking to.'),
                Field::data('organisation', 'Organisation')->inListView()->inSearch()->description('Their company or shop, if any.'),
                Field::make('phone', FieldType::Phone, 'Phone')->length(40)->inListView()->inSearch(),
                Field::make('email', FieldType::Email, 'Email')->inSearch(),
                Field::select('source', CrmDocTypes::SOURCES, 'Source')->inListView()->inFilter()->description('How they found you.'),
                Field::link('territory_id', 'territory', 'Territory')->inFilter()->description('Where they are, e.g. Erbil. The customer made from the lead gets it.'),
                Field::column('column_break_1'),
                Field::select('stage', CrmDocTypes::STAGES, 'Stage')->required()->default('New')->inListView()->inFilter(),
                Field::data('owner', 'Owner')->readOnly()->inListView()->inFilter()->description('Who follows this lead up (Assign to change).'),
                Field::make('expected_value', FieldType::Currency, 'Expected Value')->inListView()->description('What a sale could bring, roughly.'),
                Field::make('next_follow_up', FieldType::Date, 'Next Follow-up')->inListView()->inFilter()->description('The owner is reminded on this day.'),
                Field::data('follow_up_note', 'About')->length(255)->description('What to do then, e.g. "send prices for 20 units".'),
                Field::data('lost_reason', 'Lost Because')->length(255)->description('Needed when the stage is Lost.'),
                Field::link('company_id', 'company', 'Company')->required()->inFilter(),
                Field::link('customer_id', 'customer', 'Customer')->readOnly()->description('Made from this lead (Make customer).'),
                Field::make('owner_id', FieldType::Int, 'Owner (User)')->readOnly()->hidden(),
                Field::section('history_section', 'Follow-ups'),
                Field::table('follow_ups', 'lead_follow_up', 'Follow-ups')->readOnly()->description('Use "Log follow-up" after each call or visit.'),
                Field::make('notes', FieldType::Text, 'Notes'),
            ]));
    }
}
