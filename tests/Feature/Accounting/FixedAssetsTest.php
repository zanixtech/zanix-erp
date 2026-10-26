<?php

namespace Tests\Feature\Accounting;

use App\Accounting\Assets\Depreciation;
use App\Filament\App\Pages\Documents\EditDocument;
use App\Metadata\DocumentService;
use App\Models\DocType;
use App\Models\Document;
use App\Reports\Accounting\AssetRegisterReport;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

class FixedAssetsTest extends AccountingTestCase
{
    private DocumentService $documents;

    private int $vehicles;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(now()->year, 5, 10)); // four month-ends are due, whatever today is

        $this->documents = app(DocumentService::class);
        $this->vehicles = $this->documents->create(DocType::named('asset_category'), ['category_name' => 'Vehicles', 'company_id' => $this->company->id,
            'fixed_asset_account_id' => $this->account('1230')->id, 'accumulated_depreciation_account_id' => $this->account('1290')->id,
            'depreciation_expense_account_id' => $this->account('5900')->id, 'depreciation_method' => 'Straight Line', 'useful_life_months' => 60, 'frequency_months' => '1'], $this->admin)->id;
    }

    public function test_straight_line_depreciation_is_posted_each_month_once(): void
    {
        $car = $this->asset(['gross_amount' => '60000000']);

        $schedule = $this->documents->rows($car, 'schedule');
        $this->assertCount(60, $schedule);
        $this->assertSame([now()->startOfYear()->endOfMonth()->toDateString(), '1000000.000'], [$schedule->first()->schedule_date->toDateString(), (string) $schedule->first()->amount]);
        $this->assertSame('60000000.000', (string) $schedule->last()->accumulated);

        $this->artisan('zanix:assets:depreciate')->assertSuccessful();
        $this->artisan('zanix:assets:depreciate')->assertSuccessful();

        $due = now()->month - 1; // every month-end before today
        $this->assertSame($due, DB::table('journal_entries')->where('entry_type', 'Depreciation Entry')->where('docstatus', 1)->count(), 'Each due line once');
        $car->refresh();
        $this->assertSame([bcmul((string) $due, '1000000', 3), 'Partly Depreciated'], [(string) $car->accumulated_depreciation, $car->status]);
        $this->assertSame(bcmul((string) $due, '1000000', 3), $this->balance('5900'));
        $this->assertSame(bcmul((string) -$due, '1000000', 3), $this->balance('1290'));
    }

    public function test_written_down_value_and_an_asset_owned_before_zanix(): void
    {
        $wdv = app(Depreciation::class)->schedule(['asset_category_id' => $this->vehicles, 'gross_amount' => '10000000', 'salvage_value' => '1000000',
            'depreciation_method' => 'Written Down Value', 'depreciation_rate' => '20', 'useful_life_months' => 60, 'frequency_months' => 12, 'available_for_use_date' => '2026-01-01'], 0);
        $this->assertSame(['2000000', '1600000', '1280000', '1024000', '3096000'], array_column($wdv, 'amount'), 'The last year takes it down to the salvage value');
        $this->assertSame('2026-12-31', $wdv[0]['schedule_date']);

        $old = app(Depreciation::class)->schedule(['asset_category_id' => $this->vehicles, 'gross_amount' => '12000000', 'opening_accumulated_depreciation' => '6000000',
            'useful_life_months' => 12, 'available_for_use_date' => '2026-01-01'], 0);
        $this->assertSame(['500000', '12000000.000'], [$old[0]['amount'], end($old)['accumulated']]);
    }

    public function test_cancelling_a_depreciation_entry_makes_it_due_again_and_blocks_cancelling_the_asset(): void
    {
        $car = $this->asset(['gross_amount' => '60000000']);
        Livewire::test(EditDocument::class, ['doctype' => 'asset', 'id' => $car->id])->callAction('postDepreciation')->assertHasNoActionErrors();

        try {
            $this->documents->cancel($car->refresh(), $this->admin);
            $this->fail();
        } catch (ValidationException $e) {
            $this->assertStringContainsString('Depreciation is already posted', $e->errors()['docstatus'][0]);
        }

        $last = Document::for(DocType::named('journal_entry'))->newQuery()->where('entry_type', 'Depreciation Entry')->latest('id')->firstOrFail();
        $this->documents->cancel($last, $this->admin);
        $this->assertSame(bcmul((string) (now()->month - 2), '1000000', 3), (string) $car->refresh()->accumulated_depreciation);
        $this->assertNull(DB::table('asset_depreciation_schedules')->where('journal_entry_id', $last->id)->value('id'));
    }

    public function test_scrapping_posts_depreciation_to_date_and_charges_the_rest_as_a_loss(): void
    {
        $car = $this->asset(['gross_amount' => '60000000']);
        $car = app(Depreciation::class)->scrap($car, now()->toDateString(), $this->account('5700')->id);

        $done = bcmul((string) (now()->month - 1), '1000000', 3);
        $this->assertSame(['Scrapped', '0.000'], [$car->status, (string) $car->value_after_depreciation]);
        $this->assertSame(['-60000000.000', '0.000', bcsub('60000000', $done, 3)], [$this->balance('1230'), $this->balance('1290'), $this->balance('5700')]);
        $this->assertSame(0, DB::table('asset_depreciation_schedules')->where('parent_id', $car->id)->whereNull('journal_entry_id')->count(), 'No more depreciation');

        $register = fn (string $date) => app(AssetRegisterReport::class)->run(['company_id' => $this->company->id, 'to_date' => $date], $this->admin)->rows;
        $this->assertCount(1, $register(now()->subDay()->toDateString()));
        $this->assertCount(0, $register(now()->toDateString()));
    }

    public function test_settings_are_checked(): void
    {
        try {
            $this->asset(['gross_amount' => '1000', 'salvage_value' => '2000', 'useful_life_months' => 7, 'frequency_months' => '3']);
            $this->fail();
        } catch (ValidationException $e) {
            $this->assertSame(['salvage_value', 'useful_life_months'], array_keys($e->errors()));
        }
    }

    private function asset(array $values): Document
    {
        return $this->documents->submit($this->documents->create(DocType::named('asset'), $values + ['asset_name' => 'Toyota Hilux', 'asset_category_id' => $this->vehicles,
            'company_id' => $this->company->id, 'purchase_date' => now()->startOfYear()->toDateString(), 'available_for_use_date' => now()->startOfYear()->toDateString()], $this->admin), $this->admin);
    }

    private function balance(string $number): string
    {
        return bcadd((string) DB::table('gl_entries')->where(['account_id' => $this->account($number)->id, 'is_cancelled' => false])->sum(DB::raw('debit - credit')), '0', 3);
    }
}
