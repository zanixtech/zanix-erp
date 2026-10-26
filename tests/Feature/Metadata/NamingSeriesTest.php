<?php

namespace Tests\Feature\Metadata;

use App\Metadata\DocumentService;
use App\Metadata\NamingSeriesGenerator;
use App\Models\Company;
use App\Models\NamingSeries;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

class NamingSeriesTest extends MetadataTestCase
{
    public function test_patterns_resolve_like_erpnext(): void
    {
        $generator = app(NamingSeriesGenerator::class);
        $date = Carbon::parse('2026-03-21');
        $this->company->abbreviation = 'ZT';

        $this->assertSame(['INV-2026-', 4, ''], $generator->resolve('INV-.YYYY.-.####', $date, $this->company));
        $this->assertSame(['ZT/26/03/', 5, '/A'], $generator->resolve('.ABBR./.YY./.MM./.#####./A', $date, $this->company));
        $this->assertNotNull($generator->patternError('INV-2026'));
        $this->assertNotNull($generator->patternError('INV-.##.-.##'));
        $this->assertNull($generator->patternError('INV-.YYYY.-.####'));
    }

    public function test_numbers_count_up_per_prefix_and_restart_each_year(): void
    {
        $docType = $this->createTestOrderDocType();
        NamingSeries::query()->create(['doc_type_id' => $docType->id, 'pattern' => 'ORD-.YYYY.-.####', 'is_default' => true]);
        $generator = app(NamingSeriesGenerator::class);

        $this->assertSame('ORD-2026-0001', $generator->next($docType, $this->company, Carbon::parse('2026-12-31')));
        $this->assertSame('ORD-2026-0002', $generator->next($docType, $this->company, Carbon::parse('2026-12-31')));
        $this->assertSame('ORD-2027-0001', $generator->next($docType, $this->company, Carbon::parse('2027-01-01')));
        $this->assertSame('ORD-2026-0003', $generator->next($docType, $this->company, Carbon::parse('2026-06-01')));
    }

    public function test_each_company_can_have_its_own_series(): void
    {
        $docType = $this->createTestOrderDocType();
        $other = Company::query()->create(['name' => 'Second Co', 'abbreviation' => 'SC', 'default_currency_id' => $this->currencyId('USD')]);
        NamingSeries::query()->create(['doc_type_id' => $docType->id, 'pattern' => 'ORD-.####']);
        NamingSeries::query()->create(['doc_type_id' => $docType->id, 'company_id' => $other->id, 'pattern' => '.ABBR.-ORD-.####', 'is_default' => true]);

        $generator = app(NamingSeriesGenerator::class);
        $this->assertSame('ORD-0001', $generator->next($docType, $this->company));
        $this->assertSame('SC-ORD-0001', $generator->next($docType, $other));
        $this->assertSame(['.ABBR.-ORD-.####', 'ORD-.####'], $generator->patternsFor($docType, $other));
    }

    public function test_documents_get_their_number_from_their_date_and_company(): void
    {
        $docType = $this->createTestOrderDocType();
        NamingSeries::query()->create(['doc_type_id' => $docType->id, 'pattern' => 'ORD-.YYYY.-.####']);

        $order = app(DocumentService::class)->create($docType, [
            'customer_name' => 'Jaff Home', 'posting_date' => '2025-12-30', 'amount' => '1500',
        ], $this->admin);

        $this->assertSame('ORD-2025-0001', $order->name);
        $this->assertSame($this->company->id, $order->company_id);
    }

    public function test_a_missing_series_explains_how_to_fix_it(): void
    {
        $docType = $this->createTestOrderDocType();

        try {
            app(DocumentService::class)->create($docType, ['customer_name' => 'X', 'amount' => '1'], $this->admin);
            $this->fail('Expected a validation error.');
        } catch (ValidationException $e) {
            $this->assertSame(
                'No numbering pattern is set up for Test Order in Acme Trading. An administrator can add one under Settings → Naming series.',
                $e->errors()['name'][0],
            );
        }
    }
}
