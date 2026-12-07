<?php

namespace Tests\Feature\Frontend;

use App\Filament\App\Pages\CrmPipelinePage;
use App\Metadata\DocumentService;
use App\Models\DocType;
use App\Models\Document;
use App\Permissions\UserManager;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Metadata\MetadataTestCase;

/** The leads pipeline on the React screens (spec §4.12); the Filament page is switched off. */
class PipelineScreenTest extends MetadataTestCase
{
    private const APP = 'http://acme.zanix.test';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    public function test_it_shows_a_column_per_stage_with_its_leads(): void
    {
        $this->lead(['expected_value' => '500000']);
        $this->lead(['lead_name' => 'Other', 'phone' => '07707777777', 'next_follow_up' => now()->subDay()->toDateString()]);

        $props = $this->props(self::APP.'/next/crm/pipeline');

        $new = collect($props['stages'])->firstWhere('stage', 'New');
        $this->assertSame(2, $new['count']);
        $this->assertSame(['Other', 'Sara Ahmed'], array_column($new['leads'], 'name'), 'Follow-ups due first');
        $this->assertSame('late', $new['leads'][0]['due']);
        $this->assertSame('500,000', $new['leads'][1]['value']);
        $this->assertStringContainsString('/next/d/lead/', $new['leads'][1]['url']);
        $this->assertTrue($props['canMove']);
        $this->assertContains('Lost', array_column($props['stages'], 'stage'));
    }

    public function test_only_my_leads(): void
    {
        $this->lead();
        $clerk = app(UserManager::class)->create(['name' => 'Clerk', 'email' => 'clerk@acme.test', 'password' => 'secret-secret-1']);
        Document::for(DocType::named('lead'))->newQuery()->update(['owner_id' => $clerk->id]);

        $this->assertSame(0, collect($this->props(self::APP.'/next/crm/pipeline?mine=1')['stages'])->sum('count'));
        $this->assertSame(1, collect($this->props(self::APP.'/next/crm/pipeline')['stages'])->sum('count'));
    }

    public function test_moving_a_lead_follows_its_rules(): void
    {
        $lead = $this->lead();

        $this->from(self::APP.'/next/crm/pipeline')->post(self::APP."/next/crm/pipeline/{$lead->id}/move", ['stage' => 'Lost'])->assertRedirect(self::APP.'/next/crm/pipeline');
        $this->assertSame('New', $lead->refresh()->stage, 'Lost needs a reason');
        $this->assertSame('danger', $this->props(self::APP.'/next/crm/pipeline')['notices'][0]['level'] ?? null);

        $this->post(self::APP."/next/crm/pipeline/{$lead->id}/move", ['stage' => 'Lost', 'reason' => '  Too expensive '])->assertRedirect();
        $this->assertSame(['Lost', 'Too expensive'], [$lead->refresh()->stage, $lead->lost_reason]);

        $this->post(self::APP."/next/crm/pipeline/{$lead->id}/move", ['stage' => 'Made up'])->assertNotFound();
    }

    public function test_people_who_cannot_read_leads_are_refused(): void
    {
        $lead = $this->lead();
        $this->actingAs(app(UserManager::class)->create(['name' => 'Clerk', 'email' => 'clerk@acme.test', 'password' => 'secret-secret-1']));

        $this->get(self::APP.'/next/crm/pipeline')->assertForbidden();
        $this->post(self::APP."/next/crm/pipeline/{$lead->id}/move", ['stage' => 'Interested'])->assertForbidden();
        $this->assertSame('New', $lead->refresh()->stage);
    }

    public function test_the_old_address_leads_to_the_react_screen(): void
    {
        $this->get(self::APP.'/crm/pipeline?mine=1')->assertRedirect('/next/crm/pipeline?mine=1');
        $this->assertSame(self::APP.'/next/crm/pipeline', CrmPipelinePage::getUrl());
    }

    private function lead(array $values = []): Document
    {
        return app(DocumentService::class)->create(DocType::named('lead'), $values + ['lead_name' => 'Sara Ahmed', 'phone' => '07501234567', 'company_id' => $this->company->id], $this->admin);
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
