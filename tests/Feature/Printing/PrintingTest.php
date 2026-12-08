<?php

namespace Tests\Feature\Printing;

use App\Audit\AuditTrail;
use App\I18n\TranslationEditor;
use App\Metadata\DocumentService;
use App\Models\DocType;
use App\Models\Document;
use App\Models\NamingSeries;
use App\Models\PrintFormat;
use App\Models\TranslationKey;
use App\Permissions\UserManager;
use App\Printing\Exceptions\TemplateError;
use App\Printing\Money;
use App\Printing\PrintRenderer;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Metadata\MetadataTestCase;

class PrintingTest extends MetadataTestCase
{
    private DocType $orders;

    private Document $order;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        $this->orders = $this->createTestOrderDocType();
        NamingSeries::query()->create(['doc_type_id' => $this->orders->id, 'pattern' => 'ORD-.####']);
        $this->order = app(DocumentService::class)->create($this->orders, [
            'customer_name' => 'Jaff Home', 'notes' => 'Deliver after 4pm',
            'items' => [['item_name' => 'Fridge', 'qty' => '2', 'rate' => '1250000']],
        ], $this->admin);
        $this->company->update(['tax_id' => '300-111-222']);
    }

    public function test_the_standard_format_prints_fields_lines_and_the_company(): void
    {
        $html = app(PrintRenderer::class)->html($this->order->fresh(), null, 'en');

        foreach (['Acme Trading', '300-111-222', 'Test Order', 'ORD-0001', 'Customer Name', 'Jaff Home', 'Deliver after 4pm', 'Fridge', '2,500,000', '1,250,000'] as $text) {
            $this->assertStringContainsString($text, $html);
        }
        $this->assertStringContainsString('dir="ltr"', $html);
    }

    public function test_any_document_prints_in_any_language_without_changing_the_screen_language(): void
    {
        $key = TranslationKey::query()->create(['namespace' => '', 'group' => '*', 'key' => 'Customer Name', 'key_hash' => md5('Customer Name'), 'source' => 'Customer Name', 'source_hash' => md5('Customer Name'), 'last_seen_at' => now()]);
        app(TranslationEditor::class)->save($key, 'ar', 'اسم الزبون', null);
        app()->setLocale('en');

        $html = app(PrintRenderer::class)->html($this->order->fresh(), null, 'ar');

        $this->assertStringContainsString('dir="rtl"', $html);
        $this->assertStringContainsString('lang="ar"', $html);
        $this->assertStringContainsString('اسم الزبون', $html);
        $this->assertSame('en', app()->getLocale(), 'The screen stays in English');
    }

    public function test_money_is_shown_with_the_currency_decimals_without_changing_the_stored_value(): void
    {
        $this->assertSame('2,500,001', Money::format('2500000.500', 0));
        $this->assertSame('1,234.57', Money::format('1234.565', 2));
        $this->assertSame('1,000.00', Money::format('999.995', 2));
        $this->assertSame('-12.50', Money::format('-12.5', 2));
        $this->assertSame('1,500.25', Money::format('1500.250', null));
    }

    public function test_company_formats_render_in_the_sandbox(): void
    {
        $format = PrintFormat::query()->create(['doc_type_id' => $this->orders->id, 'name' => 'Shop receipt', 'paper' => '80mm', 'template' => <<<'TWIG'
            <h1>{{ company.name|upper }}</h1>
            <p>{{ label('customer_name') }}: {{ doc.customer_name }}</p>
            {% for row in doc.items %}<p>{{ row.idx }}. {{ row.item_name }} × {{ row.qty }} = {{ row.amount }}</p>{% endfor %}
            <p>{{ doc.notes }}</p>
            TWIG]);
        app(DocumentService::class)->update($this->order, ['notes' => '<b>not html</b>'], $this->admin);

        $html = app(PrintRenderer::class)->html($this->order->fresh(), $format, 'en');

        $this->assertStringContainsString('ACME TRADING', $html);
        $this->assertStringContainsString('Customer Name: Jaff Home', $html);
        $this->assertStringContainsString('1. Fridge × 2 = 2,500,000', $html);
        $this->assertStringContainsString('&lt;b&gt;not html&lt;/b&gt;', $html, 'Output is escaped');
    }

    public function test_the_sandbox_blocks_anything_beyond_safe_template_features(): void
    {
        $renderer = app(PrintRenderer::class);

        foreach (['{% include "x" %}', '{{ source("x") }}', '{% macro m() %}{% endmacro %}', '{{ doc.customer_name|raw }}'] as $template) {
            try {
                $renderer->validateTemplate($template, 'Evil');
                $this->fail("Expected the sandbox to refuse: {$template}");
            } catch (TemplateError $e) {
                $this->assertStringStartsWith('Print format "Evil", line 1:', $e->getMessage());
            }
        }

        $renderer->validateTemplate('{% for row in doc.items %}{{ row.item_name|upper }}{% endfor %}');
    }

    public function test_syntax_errors_name_the_line(): void
    {
        try {
            app(PrintRenderer::class)->validateTemplate("<p>ok</p>\n<p>{{ doc.name </p>", 'Invoice A5');
            $this->fail('Expected a template error.');
        } catch (TemplateError $e) {
            $this->assertStringStartsWith('Print format "Invoice A5", line 2:', $e->getMessage());
        }
    }

    public function test_the_print_page_and_pdf_are_served_and_logged(): void
    {
        $this->get("http://acme.zanix.test/print/test_order/{$this->order->id}?lang=ckb")
            ->assertOk()
            ->assertSee('dir="rtl"', false)
            ->assertSee('window.print()', false);

        $pdf = $this->get("http://acme.zanix.test/print/test_order/{$this->order->id}?pdf=1&lang=ar");
        $pdf->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', $pdf->getContent());

        $printed = app(AuditTrail::class)->for($this->order)->where('action', 'printed')->values();
        $this->assertCount(2, $printed);
        $this->assertSame(['format' => 'Standard', 'language' => 'العربية'], $printed->first()->details);
    }

    public function test_a_short_document_prints_on_one_page_in_every_language(): void
    {
        foreach (['en', 'ckb', 'ar'] as $locale) {
            $pdf = app(PrintRenderer::class)->pdf($this->order->fresh(), null, $locale);
            $this->assertSame(1, preg_match_all('#/Type\s*/Page[^s]#', $pdf), "{$locale}: one page");
        }
    }

    public function test_the_default_format_is_used_unless_another_is_chosen(): void
    {
        PrintFormat::query()->create(['doc_type_id' => $this->orders->id, 'name' => 'House style', 'is_default' => true, 'template' => '<p>HOUSE {{ doc.name }}</p>']);

        $this->get("http://acme.zanix.test/print/test_order/{$this->order->id}")->assertSee('HOUSE ORD-0001');
        $this->get("http://acme.zanix.test/print/test_order/{$this->order->id}?format=standard")->assertDontSee('HOUSE')->assertSee('Customer Name');
    }

    public function test_a_broken_format_explains_itself_instead_of_crashing(): void
    {
        $format = PrintFormat::query()->create(['doc_type_id' => $this->orders->id, 'name' => 'Broken', 'template' => '{% include "x" %}']);

        $this->get("http://acme.zanix.test/print/test_order/{$this->order->id}?format={$format->id}")
            ->assertStatus(422)
            ->assertSee('Print format &quot;Broken&quot;, line 1', false);
    }

    public function test_printing_needs_read_access_and_respects_restrictions(): void
    {
        $clerk = app(UserManager::class)->create(['name' => 'Clerk', 'email' => 'clerk@acme.test', 'password' => 'secret-secret-1']);
        $this->flushSession();

        $this->actingAs($clerk)->get("http://acme.zanix.test/print/test_order/{$this->order->id}")->assertForbidden();
    }

    public function test_the_print_button_offers_formats_and_languages(): void
    {
        $house = PrintFormat::query()->create(['doc_type_id' => $this->orders->id, 'name' => 'House style', 'is_default' => true, 'template' => '<p>{{ doc.name }}</p>']);

        $props = $this->props("http://acme.zanix.test/next/d/test_order/{$this->order->id}");
        $this->assertSame((string) $house->id, $props['extras']['print']['format'], 'The default format is chosen');
        $this->assertSame(['standard', (string) $house->id], array_column($props['extras']['print']['formats'], 'value'));
        $this->assertSame(['en', 'ckb', 'ar'], array_column($props['locale']['languages'], 'code'));

        $this->get($props['extras']['print']['url'].'?format='.$house->id.'&lang=ar')->assertOk()->assertSee('dir="rtl"', false);
    }

    public function test_admins_create_formats_with_template_checks(): void
    {
        $form = ['doc_type_id' => $this->orders->id, 'paper' => 'A4', 'orientation' => 'P'];
        $this->post('http://acme.zanix.test/next/settings/print-formats', $form + ['name' => 'Bad', 'template' => '{% include "x" %}'])
            ->assertSessionHasErrors(['template']);

        $starter = $this->props('http://acme.zanix.test/next/settings/print-formats/create')['starter'];
        $this->assertStringContainsString('company.name', $starter);
        $this->post('http://acme.zanix.test/next/settings/print-formats', $form + ['name' => 'Starter', 'is_default' => true, 'template' => $starter])
            ->assertSessionHasNoErrors();

        $html = app(PrintRenderer::class)->html($this->order->fresh(), PrintFormat::query()->where('name', 'Starter')->sole(), 'en');
        $this->assertStringContainsString('Jaff Home', $html);
    }

    /** @return array<string, mixed> */
    private function props(string $url): array
    {
        $props = [];
        $this->get($url)->assertOk()->assertInertia(function (Assert $page) use (&$props) {
            $props = $page->toArray()['props'];
        });

        return $props;
    }
}
