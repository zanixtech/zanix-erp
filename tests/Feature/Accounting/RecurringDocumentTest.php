<?php

namespace Tests\Feature\Accounting;

use App\Metadata\AutoRepeat\AutoRepeatRunner;
use App\Metadata\DocStatus;
use App\Metadata\DocumentService;
use App\Models\DocType;
use App\Models\Document;
use App\Models\FiscalYear;
use App\Models\GlEntry;
use App\Models\User;
use App\Notifications\RecurringDocumentFailed;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;

class RecurringDocumentTest extends AccountingTestCase
{
    private DocumentService $documents;

    private int $y;

    protected function setUp(): void
    {
        parent::setUp();

        $this->documents = app(DocumentService::class);
        $this->y = now()->year;
    }

    public function test_monthly_rent_is_copied_on_each_date_keeping_the_end_of_month(): void
    {
        $rent = $this->rent("{$this->y}-01-31");
        $repeat = $this->repeat($rent, "{$this->y}-01-31");
        $this->assertSame("Monthly: Journal Entry {$rent->name}", $repeat->title);
        $this->assertSame("{$this->y}-01-31", $this->next($repeat));

        $this->assertSame(3, app(AutoRepeatRunner::class)->run("{$this->y}-04-15"));

        $copies = $this->copies();
        $feb = now()->setDate($this->y, 2, 1)->endOfMonth()->toDateString();
        $this->assertSame(["{$this->y}-01-31", $feb, "{$this->y}-03-31"], $copies->map(fn ($d) => $d->posting_date->toDateString())->all());
        $this->assertTrue($copies->every(fn ($d) => $d->docstatus === DocStatus::Draft), 'Drafts for someone to check');
        $this->assertSame('1500000.000', $copies[0]->total_debit);
        $this->assertCount(2, $this->documents->rows($copies[0], 'accounts'));
        $this->assertSame("{$this->y}-04-30", $this->next($repeat));
        $this->assertSame($copies[2]->name, DB::table('auto_repeats')->value('last_created'));

        $this->assertSame(0, app(AutoRepeatRunner::class)->run("{$this->y}-04-15"), 'Nothing twice');
    }

    public function test_copies_can_be_submitted_automatically_and_stop_after_the_end_date(): void
    {
        $repeat = $this->repeat($this->rent("{$this->y}-01-10"), "{$this->y}-02-10", ['submit_on_create' => true, 'end_date' => "{$this->y}-03-31"]);

        app(AutoRepeatRunner::class)->run("{$this->y}-06-01");

        $this->assertCount(2, $this->copies(), 'February and March only');
        $this->assertTrue($this->copies()->every(fn ($d) => $d->docstatus === DocStatus::Submitted));
        $this->assertSame(4, GlEntry::query()->where('voucher_type', 'journal_entry')->whereIn('voucher_id', $this->copies()->pluck('id'))->count(), 'Posted to the ledger');
        $this->assertFalse((bool) DB::table('auto_repeats')->where('id', $repeat->id)->value('is_enabled'), 'Finished');
    }

    public function test_a_refused_copy_tells_the_owner_once_and_tries_again_later(): void
    {
        Notification::fake();
        FiscalYear::query()->where('company_id', $this->company->id)->update(['is_closed' => true]);
        $repeat = $this->repeat($this->rent("{$this->y}-01-10"), "{$this->y}-02-10", ['submit_on_create' => true]);

        app(AutoRepeatRunner::class)->run("{$this->y}-02-11");
        app(AutoRepeatRunner::class)->run("{$this->y}-02-12");

        $this->assertCount(0, $this->copies());
        $this->assertStringStartsWith("The copy for {$this->y}-02-10 wasn't made: Fiscal year {$this->y} is closed", DB::table('auto_repeats')->value('last_error'));
        $this->assertSame("{$this->y}-02-10", $this->next($repeat), 'Not skipped');
        Notification::assertSentToTimes($this->admin, RecurringDocumentFailed::class, 1);
    }

    public function test_editing_after_copies_keeps_the_schedule(): void
    {
        $repeat = $this->repeat($this->rent("{$this->y}-01-10"), "{$this->y}-01-10");
        app(AutoRepeatRunner::class)->run("{$this->y}-02-15");
        $this->assertSame("{$this->y}-03-10", $this->next($repeat));

        $this->documents->update($repeat->refresh(), ['end_date' => "{$this->y}-12-31"], $this->admin);

        $this->assertSame("{$this->y}-03-10", $this->next($repeat), 'Changing the end date does not repeat past copies');

        // The owner leaves: whoever saves it next takes over.
        $this->admin->forceFill(['is_active' => false])->save();
        $other = User::query()->create(['name' => 'Second Admin', 'email' => 'second@acme.test', 'password' => 'secret-secret-1', 'is_admin' => true, 'is_active' => true]);
        $this->actingAs($other);
        $this->documents->update($repeat->refresh(), ['frequency' => 'Monthly'], $other);
        $this->assertSame($other->id, (int) DB::table('auto_repeats')->value('owner_id'));
    }

    public function test_the_document_to_copy_must_exist_and_not_be_cancelled(): void
    {
        $this->assertRefused(['reference_name' => 'JV-NOPE'], 'reference_name', 'Journal Entry JV-NOPE doesn\'t exist. Type the number of the document to copy, for example from its page.');
        $this->assertRefused(['reference_doctype' => 'company', 'reference_name' => 'x'], 'reference_doctype', 'This kind of document can\'t repeat: only numbered documents with a date can. Use the Repeat button on the document you want to copy.');

        $cancelled = $this->documents->cancel($this->documents->submit($this->rent("{$this->y}-01-10"), $this->admin), $this->admin);
        $this->assertRefused(['reference_name' => $cancelled->name], 'reference_name', "{$cancelled->name} is cancelled. Copy its amended version or another document instead.");
    }

    public function test_the_repeat_button_fills_in_the_form(): void
    {
        $rent = $this->rent("{$this->y}-01-31");

        $repeatUrl = '/next/d/auto_repeat/new?'.http_build_query([
            'reference_doctype' => 'journal_entry', 'reference_name' => $rent->name, 'frequency' => 'Monthly', 'start_date' => now()->setDate($this->y, 2, 1)->endOfMonth()->toDateString(),
        ]);
        $this->withoutVite();
        $this->get('http://acme.zanix.test/next/d/journal_entry/'.$rent->id)->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('extras.repeatUrl', $repeatUrl)->etc());

        $this->get('http://acme.zanix.test'.$repeatUrl)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('values.reference_doctype', 'journal_entry')
            ->where('values.reference_name', $rent->name)
            ->where('values.frequency', 'Monthly')
            ->etc());
    }

    private function rent(string $date): Document
    {
        return $this->journal([['5300', '1500000', '0'], ['1110', '0', '1500000']], ['posting_date' => $date, 'title' => 'Office rent']);
    }

    private function repeat(Document $source, string $start, array $extra = []): Document
    {
        return $this->documents->create(DocType::named('auto_repeat'), $extra + [
            'reference_doctype' => 'journal_entry', 'reference_name' => $source->name, 'frequency' => 'Monthly', 'start_date' => $start,
        ], $this->admin);
    }

    private function copies()
    {
        return DocType::named('journal_entry')->newDocumentQuery()->where('title', 'Office rent')->orderBy('posting_date')->get()
            ->reject(fn ($d) => $d->id === DocType::named('journal_entry')->newDocumentQuery()->where('title', 'Office rent')->min('id'))->values();
    }

    private function next(Document $repeat): ?string
    {
        return DB::table('auto_repeats')->where('id', $repeat->id)->value('next_date');
    }

    private function assertRefused(array $data, string $key, string $message): void
    {
        try {
            $this->documents->create(DocType::named('auto_repeat'), $data + ['reference_doctype' => 'journal_entry', 'frequency' => 'Monthly', 'start_date' => "{$this->y}-02-01"], $this->admin);
            $this->fail("Expected a refusal on {$key}");
        } catch (ValidationException $e) {
            $this->assertSame($message, $e->errors()[$key][0] ?? json_encode($e->errors()));
        }
    }
}
