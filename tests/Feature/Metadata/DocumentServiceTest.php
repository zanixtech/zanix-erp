<?php

namespace Tests\Feature\Metadata;

use App\Metadata\CustomFieldManager;
use App\Metadata\DefaultScope;
use App\Metadata\DocumentService;
use App\Metadata\FieldDefaults;
use App\Metadata\UserFormPreferences;
use App\Models\Company;
use App\Models\DocType;
use App\Models\NamingSeries;
use App\Models\User;
use Illuminate\Validation\ValidationException;

class DocumentServiceTest extends MetadataTestCase
{
    private DocType $orders;

    protected function setUp(): void
    {
        parent::setUp();

        $this->orders = $this->createTestOrderDocType();
        NamingSeries::query()->create(['doc_type_id' => $this->orders->id, 'pattern' => 'ORD-.####']);
    }

    public function test_errors_name_the_field_and_say_how_to_fix_it(): void
    {
        $errors = $this->errorsFor([
            'customer_name' => '', 'posting_date' => '21/03/2026', 'status' => 'Shipped', 'amount' => '12.3456', 'company_id' => 999,
        ]);

        $this->assertSame('Customer Name is required. Enter a value for it.', $errors['customer_name'][0]);
        $this->assertSame('Posting Date must be a date in the form YYYY-MM-DD, for example 2026-03-21.', $errors['posting_date'][0]);
        $this->assertSame('Status must be one of: Draft, Paid, Cancelled. Choose one from the list.', $errors['status'][0]);
        $this->assertSame('Amount can have at most 3 decimal places. Remove the extra digits.', $errors['amount'][0]);
        $this->assertSame('The Company you chose for Company no longer exists. Choose another one from the list.', $errors['company_id'][0]);
    }

    public function test_unique_fields_say_which_value_is_taken(): void
    {
        try {
            app(DocumentService::class)->create(DocType::named('company'), ['name' => 'Acme Trading', 'abbreviation' => 'X', 'default_currency_id' => $this->currencyId('USD')]);
            $this->fail('Expected a validation error.');
        } catch (ValidationException $e) {
            $this->assertSame('Company Name "Acme Trading" is already used by another Company. Enter a different value.', $e->errors()['name'][0]);
        }
    }

    public function test_defaults_are_applied_with_the_users_own_default_winning(): void
    {
        $defaults = app(FieldDefaults::class);
        $defaults->set($this->orders, 'status', DefaultScope::Company, $this->company->id, 'Paid');
        $defaults->set($this->orders, 'notes', DefaultScope::Company, $this->company->id, 'Company note');
        $defaults->set($this->orders, 'notes', DefaultScope::User, $this->admin->id, 'My note');

        $values = $defaults->for($this->orders, $this->admin, $this->company);

        $this->assertSame('Paid', $values['status'], 'Company default beats the field default');
        $this->assertSame('My note', $values['notes'], 'User default beats the company default');
        $this->assertSame(now()->toDateString(), $values['posting_date'], '"Today" resolves to the date');
        $this->assertSame($this->company->id, $values['company_id']);

        $other = User::query()->create(['name' => 'Cashier', 'email' => 'cashier@acme.test', 'password' => 'secret-secret']);
        $this->assertSame('Company note', $defaults->for($this->orders, $other, $this->company)['notes'], 'Another user gets the company default');
    }

    public function test_documents_are_created_with_defaults_and_cast_values(): void
    {
        $order = app(DocumentService::class)->create($this->orders, ['customer_name' => 'Jaff Home', 'amount' => '2500000.125'], $this->admin);

        $this->assertSame('ORD-0001', $order->name);
        $this->assertSame('Draft', $order->status);
        $this->assertSame('2500000.125', $order->amount);
        $this->assertSame(now()->toDateString(), $order->posting_date->toDateString());
        $this->assertFalse($order->is_paid);
    }

    public function test_updates_keep_the_document_number(): void
    {
        $service = app(DocumentService::class);
        $order = $service->create($this->orders, ['customer_name' => 'Jaff Home', 'amount' => '10'], $this->admin);

        $order = $service->update($order, ['name' => 'HACKED', 'status' => 'Paid', 'unknown_column' => 'x']);

        $this->assertSame('ORD-0001', $order->name);
        $this->assertSame('Paid', $order->status);
    }

    public function test_custom_fields_are_validated_and_saved_like_standard_ones(): void
    {
        app(CustomFieldManager::class)->add($this->orders, ['label' => 'Delivery phone', 'fieldtype' => 'phone', 'is_required' => true]);
        $orders = DocType::named('test_order');

        $this->assertSame('Delivery phone is required. Enter a value for it.', $this->errorsFor(['customer_name' => 'A', 'amount' => '1'], $orders)['custom_delivery_phone'][0]);

        $order = app(DocumentService::class)->create($orders, ['customer_name' => 'A', 'amount' => '1', 'custom_delivery_phone' => '07501234567'], $this->admin);
        $this->assertSame('07501234567', $order->custom_delivery_phone);
    }

    public function test_users_can_hide_optional_fields_but_never_required_ones(): void
    {
        $preferences = app(UserFormPreferences::class);
        $preferences->setHiddenFields($this->admin, $this->orders, ['notes', 'is_paid']);

        $this->assertEqualsCanonicalizing(['notes', 'is_paid'], $preferences->hiddenFields($this->admin, $this->orders));

        $this->expectException(ValidationException::class);
        $preferences->setHiddenFields($this->admin, $this->orders, ['customer_name']);
    }

    public function test_a_second_company_gets_its_own_documents(): void
    {
        $other = Company::query()->create(['name' => 'Second Co', 'abbreviation' => 'SC', 'default_currency_id' => $this->currencyId('USD')]);

        $order = app(DocumentService::class)->create($this->orders, ['customer_name' => 'A', 'amount' => '1', 'company_id' => $other->id], $this->admin);

        $this->assertSame($other->id, $order->company_id);
    }

    /** @return array<string, list<string>> */
    private function errorsFor(array $input, ?DocType $docType = null): array
    {
        try {
            app(DocumentService::class)->create($docType ?? $this->orders, $input, $this->admin);
        } catch (ValidationException $e) {
            return $e->errors();
        }

        $this->fail('Expected validation errors.');
    }
}
