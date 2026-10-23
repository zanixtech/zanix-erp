<?php

namespace Tests\Feature\Metadata;

use App\Metadata\DocTypeDefinition;
use App\Metadata\DocTypeRegistry;
use App\Metadata\FieldDefinition as Field;
use App\Metadata\FieldType;
use App\Metadata\MetadataSync;
use App\Metadata\NamingRule;
use App\Models\Company;
use App\Models\Currency;
use App\Models\DocType;
use App\Models\Tenant;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Tests\TenantTestCase;

/** Runs inside a freshly provisioned tenant, signed in as its admin. */
abstract class MetadataTestCase extends TenantTestCase
{
    protected Tenant $tenant;

    protected User $admin;

    protected Company $company;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = $this->provisionTenant('acme');
        tenancy()->initialize($this->tenant);
        Filament::setCurrentPanel('app');

        $this->admin = User::query()->firstOrFail();
        $this->company = Company::query()->firstOrFail();
        $this->actingAs($this->admin);
    }

    protected function currencyId(string $code): int
    {
        return Currency::query()->where('code', $code)->value('id');
    }

    /**
     * A test-only doc type using every kind of field: "test_order", numbered
     * by series, company-scoped, with a link, select, date, money, check, text
     * and a section break.
     */
    protected function createTestOrderDocType(): DocType
    {
        Schema::create('test_orders', function (Blueprint $table) {
            $table->id();
            $table->string('name', 140)->unique();
            $table->foreignId('company_id')->index();
            $table->string('customer_name', 140)->index();
            $table->date('posting_date')->index();
            $table->string('status', 140)->nullable()->index();
            $table->decimal('amount', 21, 3)->nullable();
            $table->boolean('is_paid')->default(false);
            $table->text('notes')->nullable();
            $table->timestamps();
        });

        app(DocTypeRegistry::class)->register('test_order', fn () => DocTypeDefinition::make('test_order', 'test_orders')
            ->module('testing')
            ->label('Test Order')
            ->naming(NamingRule::Series)
            ->titleField('customer_name')
            ->dateField('posting_date')
            ->companyScoped()
            ->fields([
                Field::link('company_id', 'company', 'Company')->required()->inFilter(),
                Field::data('customer_name')->required()->inListView()->inSearch(),
                Field::make('posting_date', FieldType::Date)->required()->default('Today')->inListView()->inFilter(),
                Field::select('status', ['Draft', 'Paid', 'Cancelled'])->default('Draft')->inListView()->inFilter(),
                Field::section('totals_section', 'Totals'),
                Field::make('amount', FieldType::Currency)->required()->inListView(),
                Field::make('is_paid', FieldType::Check),
                Field::make('notes', FieldType::Text),
            ]));

        app(MetadataSync::class)->sync();

        return DocType::named('test_order');
    }
}
