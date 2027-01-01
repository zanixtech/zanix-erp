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
use App\Models\Setting;
use App\Models\Tenant;
use App\Models\User;
use App\Security\SecuritySettings;
use App\Setup\SetupWizard;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Tests\TenantTestCase;

/** Runs inside a freshly provisioned tenant, signed in as its admin. */
abstract class MetadataTestCase extends TenantTestCase
{
    protected Tenant $tenant;

    protected User $admin;

    protected bool $cloneDefaultTenant = true;

    protected Company $company;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setBusinessClock();

        $this->tenant = $this->provisionTenant('acme');
        tenancy()->initialize($this->tenant);

        // Two-factor for admins (on by default) is covered by the security tests.
        (new SecuritySettings(twoFactorForAdmins: false))->save();
        Setting::put(SetupWizard::PENDING, false); // covered by SetupWizardTest

        $this->admin = User::query()->firstOrFail();
        $this->company = Company::query()->firstOrFail();
        $this->actingAs($this->admin);
    }

    /** Back to the business clock, not to the real date. */
    public function travelBack()
    {
        parent::travelBack();
        $this->setBusinessClock();
    }

    protected function currencyId(string $code): int
    {
        return Currency::query()->where('code', $code)->value('id');
    }

    /**
     * A test-only doc type using every kind of field: "test_order", numbered
     * by series, company-scoped, submittable, with a link, select, date,
     * money, check, text, a section break and child rows ("items").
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
            $table->unsignedSmallInteger('docstatus')->default(0)->index();
            $table->foreignId('amended_from')->nullable()->index();
            $table->timestamps();
        });

        Schema::create('test_order_items', function (Blueprint $table) {
            $table->id();
            $table->string('parent_type', 64);
            $table->unsignedBigInteger('parent_id');
            $table->string('parent_field', 64);
            $table->unsignedInteger('idx');
            $table->string('item_name', 140)->nullable();
            $table->decimal('qty', 21, 9)->nullable();
            $table->decimal('rate', 21, 3)->nullable();
            $table->decimal('amount', 21, 3)->nullable();
            $table->timestamps();
            $table->index(['parent_type', 'parent_id']);
        });

        app(DocTypeRegistry::class)->register('test_order_item', fn () => DocTypeDefinition::make('test_order_item', 'test_order_items')
            ->module('testing')
            ->label('Test Order Item')
            ->child()
            ->fields([
                Field::data('item_name')->required(),
                Field::make('qty', FieldType::Float, 'Qty')->required(),
                Field::make('rate', FieldType::Currency)->required(),
                Field::make('amount', FieldType::Currency)->readOnly(),
            ]));

        app(DocTypeRegistry::class)->register('test_order', fn () => DocTypeDefinition::make('test_order', 'test_orders')
            ->module('testing')
            ->label('Test Order')
            ->naming(NamingRule::Series)
            ->titleField('customer_name')
            ->dateField('posting_date')
            ->companyScoped()
            ->submittable()
            ->controller(TestOrderController::class)
            ->fields([
                Field::link('company_id', 'company', 'Company')->required()->inFilter(),
                Field::data('customer_name')->required()->inListView()->inSearch(),
                Field::make('posting_date', FieldType::Date)->required()->default('Today')->inListView()->inFilter(),
                Field::select('status', ['Draft', 'Paid', 'Cancelled'])->default('Draft')->inListView()->inFilter(),
                Field::section('totals_section', 'Totals'),
                Field::make('amount', FieldType::Currency)->required()->inListView(),
                Field::make('is_paid', FieldType::Check),
                Field::table('items', 'test_order_item'),
                Field::make('notes', FieldType::Text),
            ]));

        app(MetadataSync::class)->sync();

        return DocType::named('test_order');
    }
}
