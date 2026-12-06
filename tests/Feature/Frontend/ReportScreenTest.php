<?php

namespace Tests\Feature\Frontend;

use App\Metadata\DocumentService;
use App\Models\Company;
use App\Models\FiscalYear;
use App\Permissions\UserManager;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Accounting\AccountingTestCase;

/** A fixed report on the React screens: the same filters, figures and exports as the Filament page (spec §3, §5). */
class ReportScreenTest extends AccountingTestCase
{
    private const TB = 'http://acme.zanix.test/next/reports/trial-balance';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        app(DocumentService::class)->submit($this->journal([['1110', '1234567.891', '0'], ['4100', '0', '1234567.891']], ['posting_date' => now()->year.'-01-10']), $this->admin);
    }

    public function test_the_report_opens_with_its_filters_and_exact_figures(): void
    {
        $year = FiscalYear::query()->where('company_id', $this->company->id)->sole();

        $this->get(self::TB)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Reports/Show')
            ->where('report.label', 'Trial Balance')
            ->where('values.company_id', $this->company->id)
            ->where('values.fiscal_year_id', $year->id)
            ->where('fields.0.name', 'company_id')
            ->where('fields.0.live', true)
            ->where('fields.1.options.0', ['value' => (string) $year->id, 'label' => $year->year_name])
            ->where('error', null)
            ->where('classicUrl', '/reports/trial-balance')
        );

        $rows = collect($this->props()['result']['rows'])->keyBy(fn ($row) => trim($row['cells'][0]));
        $this->assertContains('1,234,567.891', $rows['1110 · Cash']['cells'], 'Never rounded, as on the Filament page');
        $this->assertGreaterThan(0, $rows['1110 · Cash']['indent'], 'The chart shows as a tree');
    }

    public function test_changing_a_filter_sets_the_filters_that_follow_from_it(): void
    {
        $year = FiscalYear::query()->where('company_id', $this->company->id)->sole();

        $this->get(self::TB.'?'.http_build_query(['company_id' => $this->company->id, 'fiscal_year_id' => $year->id, 'from_date' => '2001-01-01', 'to_date' => '2001-01-31', 'changed' => 'fiscal_year_id']))
            ->assertRedirect(self::TB.'?'.http_build_query(['company_id' => $this->company->id, 'fiscal_year_id' => $year->id,
                'from_date' => $year->year_start_date->toDateString(), 'to_date' => $year->year_end_date->toDateString(), 'include_closing' => 0, 'show_zero' => 0]));

        $other = Company::query()->create(['name' => 'Other Co', 'abbreviation' => 'OC', 'default_currency_id' => $this->company->default_currency_id]);
        $redirect = $this->get(self::TB.'?'.http_build_query(['company_id' => $other->id, 'fiscal_year_id' => $year->id, 'changed' => 'company_id']))->headers->get('Location');
        parse_str(parse_url($redirect, PHP_URL_QUERY), $query);
        $this->assertSame('', $query['fiscal_year_id'], 'Another company: its own fiscal year must be chosen');
    }

    public function test_a_filter_emptied_on_purpose_stays_empty_and_wrong_dates_say_why(): void
    {
        $this->get(self::TB.'?fiscal_year_id=')->assertInertia(fn (Assert $page) => $page->where('values.fiscal_year_id', null)->etc());

        $this->get(self::TB.'?from_date=2026-03-01&to_date=2026-02-01')->assertInertia(fn (Assert $page) => $page
            ->where('result', null)->where('error', 'The "To" date must be on or after the "From" date.')->etc());
    }

    public function test_csv_and_pdf_come_from_the_same_filters(): void
    {
        $csv = $this->get(self::TB.'/export/csv?include_closing=0')->assertOk();
        $this->assertStringContainsString('1234567.891', $csv->streamedContent(), 'CSV keeps the exact amount');

        $pdf = $this->get(self::TB.'/export/pdf?locale=ar')->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', $pdf->streamedContent());
        $this->assertSame('en', app()->getLocale(), 'The screen language is put back');

        $this->get(self::TB.'/export/xlsx')->assertNotFound();
        $this->get(self::TB.'/export/csv?from_date=2026-03-01&to_date=2026-02-01')->assertRedirect();
    }

    public function test_only_a_reports_own_record_filters_can_be_searched(): void
    {
        $this->get('http://acme.zanix.test/next/reports/accounts-receivable/options/party_id?q=')->assertOk()->assertJsonIsArray();
        $this->get('http://acme.zanix.test/next/reports/accounts-receivable/options/summary')->assertNotFound();
        $this->get(self::TB.'/options/company_id')->assertNotFound();
    }

    public function test_people_who_cannot_read_accounts_cannot_open_it(): void
    {
        $this->actingAs(app(UserManager::class)->create(['name' => 'Clerk', 'email' => 'clerk@acme.test', 'password' => 'secret-secret-1']));

        $this->get(self::TB)->assertNotFound();
        $this->get(self::TB.'/export/csv')->assertNotFound();
        $this->get('http://acme.zanix.test/next/reports/nope')->assertNotFound();
    }

    public function test_the_new_sidebar_opens_reports_on_the_new_screen(): void
    {
        $this->get(self::TB)->assertInertia(function (Assert $page) {
            $items = collect($page->toArray()['props']['sidebar'])->pluck('items')->flatten(1);
            $this->assertTrue($items->firstWhere('url', self::TB)['active'], 'The report links to its React screen and is marked as open');
            $this->assertTrue($items->pluck('url')->contains(fn (string $url) => ! str_contains($url, '/next/')), 'Screens not moved yet still open the current interface');
        });
    }

    /** @return array<string, mixed> */
    private function props(): array
    {
        $props = [];
        $this->get(self::TB)->assertInertia(function (Assert $page) use (&$props) {
            $props = $page->toArray()['props'];
        });

        return $props;
    }
}
