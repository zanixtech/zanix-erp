<?php

namespace Tests\Feature\Crm;

use App\Crm\Controllers\LeadController;
use App\Metadata\DocumentService;
use App\Models\DocType;
use App\Models\Document;
use App\Notices\NoticeDisplay;
use App\Notifications\FollowUpsDue;
use App\Reports\Crm\CrmReport;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Metadata\MetadataTestCase;

class LeadsTest extends MetadataTestCase
{
    private DocumentService $documents;

    protected function setUp(): void
    {
        parent::setUp();
        $this->documents = app(DocumentService::class);
    }

    public function test_a_lead_is_owned_by_its_creator_reachable_and_not_entered_twice(): void
    {
        $lead = $this->lead(['phone' => '0750 123 4567']);
        $this->assertSame([$this->admin->name, '07501234567', 'New'], [$lead->owner, $lead->phone, $lead->stage]);

        $this->assertRefused(fn () => $this->lead(['lead_name' => 'Someone', 'phone' => '0750-123-4567']), 'phone', 'already has this phone');
        $this->assertRefused(fn () => $this->lead(['lead_name' => 'Nobody', 'phone' => null]), 'phone', 'Enter a phone number or an email');
    }

    public function test_follow_ups_are_logged_and_lost_needs_a_reason(): void
    {
        $lead = $this->lead();
        $controller = app(LeadController::class);
        $lead = $controller->logFollowUp($lead, $this->admin, ['note' => 'Called, wants prices for 20 fans', 'stage' => 'Interested', 'next_follow_up' => now()->addDays(2)->toDateString()]);

        $this->assertSame(['Interested', now()->addDays(2)->toDateString()], [$lead->stage, $lead->next_follow_up->toDateString()]);
        $this->assertSame([['Called, wants prices for 20 fans', 'Interested', $this->admin->name]], $this->documents->rows($lead, 'follow_ups')->map(fn ($r) => [$r->note, $r->stage, $r->by_user])->all());

        $this->assertRefused(fn () => $controller->logFollowUp($lead, $this->admin, ['note' => 'Said no', 'stage' => 'Lost']), 'lost_reason', 'Say why the lead was lost');
        $lead = $controller->logFollowUp($lead->refresh(), $this->admin, ['note' => 'Said no', 'stage' => 'Lost', 'lost_reason' => 'Price']);
        $this->assertSame(['Lost', null], [$lead->stage, $lead->next_follow_up], 'A lost lead isn\'t followed up');
    }

    public function test_the_owner_is_reminded_once_of_todays_and_late_follow_ups(): void
    {
        Notification::fake();
        $this->lead(['next_follow_up' => now()->toDateString(), 'follow_up_note' => 'Send prices']);
        $this->lead(['lead_name' => 'Late lead', 'phone' => '07709999999', 'next_follow_up' => now()->subDays(3)->toDateString()]);
        $this->lead(['lead_name' => 'Next week', 'phone' => '07708888888', 'next_follow_up' => now()->addWeek()->toDateString()]);

        $this->artisan('zanix:crm:remind-follow-ups')->assertSuccessful();
        $this->artisan('zanix:crm:remind-follow-ups')->assertSuccessful();

        Notification::assertSentToTimes($this->admin, FollowUpsDue::class, 1);
        $this->assertSame(2, DB::table('leads')->whereNotNull('reminded_for')->count());
    }

    public function test_a_lead_becomes_a_customer_and_then_a_quotation(): void
    {
        $lead = app(LeadController::class)->makeCustomer($this->lead(['organisation' => 'Jaff Home', 'email' => 'sara@jaffhome.example']), $this->admin);

        $customer = DB::table('customers')->find($lead->customer_id);
        $this->assertSame(['Jaff Home', 'Company', '07501234567', 'sara@jaffhome.example', 'Won'], [$customer->customer_name, $customer->party_type, $customer->phone, $customer->email, $lead->stage]);

        $actions = collect(app(LeadController::class)->actions())->keyBy('name');
        $this->assertFalse(($actions['makeCustomer']->visible)($lead, $this->admin), 'Only once');
        $this->assertStringContainsString('customer_id='.$customer->id, ($actions['makeQuotation']->handler)($lead, $this->admin, []));
    }

    public function test_the_pipeline_moves_leads_and_the_report_counts_them(): void
    {
        $lead = $this->lead(['source' => 'Instagram', 'expected_value' => '500000']);
        $this->lead(['lead_name' => 'Other', 'phone' => '07707777777', 'source' => 'Instagram', 'next_follow_up' => now()->subDay()->toDateString()]);
        $pipeline = 'http://acme.zanix.test/next/crm/pipeline';
        $this->withoutVite()->get($pipeline)->assertOk()
            ->assertInertia(fn ($page) => $page->component('Crm/Pipeline')->where('stages.0.leads.0.name', 'Other')->where('stages.0.leads.0.due', 'late')->etc());

        $this->from($pipeline)->post($pipeline.'/'.$lead->id.'/move', ['stage' => 'Lost'])->assertRedirect($pipeline);
        $this->assertSame('New', $lead->refresh()->stage, 'Lost needs a reason');
        $this->assertSame('danger', session(NoticeDisplay::SESSION_KEY)[0]['level']);
        $this->from($pipeline)->post($pipeline.'/'.$lead->id.'/move', ['stage' => 'Interested'])->assertRedirect($pipeline);
        $this->assertSame('Interested', $lead->refresh()->stage);
        $interested = collect($this->get($pipeline)->inertiaProps('stages'))->firstWhere('stage', 'Interested');
        $this->assertSame([1, ['Sara Ahmed']], [$interested['count'], array_column($interested['leads'], 'name')]);

        $row = app(CrmReport::class)->run(['company_id' => $this->company->id, 'from_date' => now()->startOfYear()->toDateString(), 'to_date' => now()->endOfYear()->toDateString(), 'by' => 'source'], $this->admin)->rows[0];
        $this->assertSame(['Instagram', '2', '2', '500000'], [$row['group'], $row['leads'], $row['open'], $row['value']]);
    }

    public function test_each_module_has_one_sidebar_group_for_its_pages_and_documents(): void
    {
        $sidebar = $this->withoutVite()->get('http://acme.zanix.test/next')->inertiaProps('sidebar');
        $groupOf = fn (string $url) => collect($sidebar)->first(fn (array $group) => in_array($url, array_column($group['items'], 'url'), true))['label'] ?? null;

        $this->assertSame(['CRM', 'CRM'], [$groupOf('http://acme.zanix.test/next/crm/pipeline'), $groupOf('http://acme.zanix.test/next/d/lead')]);
        $this->assertSame(['POS', 'POS', 'POS'], [$groupOf('http://acme.zanix.test/next/pos'), $groupOf('http://acme.zanix.test/next/d/pos_profile'), $groupOf('http://acme.zanix.test/next/d/pos_shift')], 'Not "Crm" or "Pos"');
    }

    private function lead(array $values = []): Document
    {
        return $this->documents->create(DocType::named('lead'), $values + ['lead_name' => 'Sara Ahmed', 'phone' => '07501234567', 'company_id' => $this->company->id], $this->admin);
    }

    private function assertRefused(callable $action, string $field, string $contains): void
    {
        try {
            $action();
            $this->fail('Expected a refusal');
        } catch (ValidationException $e) {
            $this->assertStringContainsString($contains, $e->errors()[$field][0]);
        }
    }
}
