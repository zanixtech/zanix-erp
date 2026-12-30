<?php

namespace Tests\Feature\Frontend;

use App\Frontend\UiStrings;
use App\Http\Middleware\HandleInertiaRequests;
use App\I18n\DatabaseTranslationLoader;
use App\I18n\TranslationEditor;
use App\Models\DocType;
use App\Models\TranslationKey;
use Illuminate\Cache\Events\CacheHit;
use Illuminate\Cache\Events\CacheMissed;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Metadata\MetadataTestCase;

/** What made every click slow must not come back (Aga, 2026-12-31). */
class PageSpeedTest extends MetadataTestCase
{
    public function test_the_interface_words_take_a_few_lookups_not_one_each(): void
    {
        foreach (['en', 'ckb'] as $locale) {
            app()->setLocale($locale);
            app('translator')->setLoaded([]);
            DatabaseTranslationLoader::forgetVersions();
            $lookups = 0;
            Event::listen([CacheHit::class, CacheMissed::class], function () use (&$lookups) {
                $lookups++;
            });
            $queries = $this->queries(fn () => $this->assertGreaterThan(500, count(UiStrings::all())));

            $this->assertLessThan(15, $lookups, "{$locale}: cache");
            $this->assertLessThan(15, $queries, "{$locale}: database");
        }
    }

    public function test_the_words_are_sent_once_and_again_when_a_translation_changes(): void
    {
        $this->withoutVite();
        $this->admin->update(['locale' => 'ckb']);
        $first = $this->visit();
        $key = collect($first->json('onceProps'))->search(fn (array $once) => $once['prop'] === 'strings');
        $this->assertIsString($key);
        $this->assertNotEmpty($first->json('props.strings'));

        $again = $this->visit($key);
        $this->assertNull($again->json('props.strings'), 'The browser has them');
        $this->assertLessThan(strlen($first->getContent()) / 2, strlen($again->getContent()), 'Less than half of the page is left to send');

        $word = TranslationKey::query()->firstOrCreate(['namespace' => '', 'group' => '*', 'key_hash' => md5('Save'), 'key' => 'Save'], ['source' => 'Save', 'source_hash' => md5('Save'), 'last_seen_at' => now()]);
        app(TranslationEditor::class)->save($word, 'ckb', 'هەڵیبگرە', null);
        $this->assertSame('هەڵیبگرە', $this->visit($key)->json('props.strings.Save'));

        $this->admin->update(['locale' => 'en']);
        $this->assertSame('Save', $this->visit($key)->json('props.strings.Save'), 'Another language, other words');
    }

    public function test_a_page_reads_the_document_types_a_few_times_not_dozens(): void
    {
        $this->withoutVite();
        $this->visit();
        $read = 0;
        DB::listen(function ($query) use (&$read) {
            $read += str_contains($query->sql, 'from "doc_types"') ? 1 : 0;
        });
        $this->visit(url: 'sales_invoice/new')->assertOk();

        $this->assertLessThan(25, $read, 'It was 62');
    }

    public function test_a_changed_document_type_is_read_again(): void
    {
        $customer = DocType::byName('customer');
        $this->assertSame(DocType::named('customer')->id, $customer->id);
        $this->assertNotSame($customer, DocType::byName('customer'), 'A copy each time');
        $this->assertNull(DocType::byName('nothing'));
        $this->assertNull(DocType::byName(null));

        $customer->update(['label' => ['en' => 'Buyer']]);
        $this->assertSame('Buyer', DocType::byName('customer')->label['en']);
        DB::beginTransaction();
        $customer->update(['label' => ['en' => 'Guest']]);
        DocType::byName('customer');
        DB::rollBack();
        $this->assertSame('Buyer', DocType::byName('customer')->label['en'], 'What was undone is forgotten');
    }

    private function visit(?string $has = null, string $url = 'customer'): TestResponse
    {
        return $this->actingAs($this->admin->refresh())->get("http://acme.zanix.test/next/d/{$url}", array_filter([
            'X-Inertia' => 'true', 'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request()), 'X-Inertia-Except-Once-Props' => $has,
        ]))->assertOk();
    }

    private function queries(callable $do): int
    {
        $count = 0;
        DB::listen(function () use (&$count) {
            $count++;
        });
        $do();

        return $count;
    }
}
