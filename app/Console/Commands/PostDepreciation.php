<?php

namespace App\Console\Commands;

use App\Accounting\Assets\Depreciation;
use App\Models\DocType;
use App\Models\Document;
use App\Models\Tenant;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

#[Signature('zanix:assets:depreciate {--date= : Post lines due by this date (default today)} {--tenant=* : Only these tenant IDs}')]
#[Description('Post the depreciation of fixed assets that is due (spec §6.1: automatic depreciation)')]
class PostDepreciation extends Command
{
    public function handle(Depreciation $depreciation): int
    {
        $date = $this->option('date') ?: now()->toDateString();
        $failed = 0;

        Tenant::query()->when($this->option('tenant'), fn ($q, $ids) => $q->whereIn('id', $ids))->lazyById()
            ->each(fn (Tenant $tenant) => $tenant->run(function () use ($depreciation, $date, $tenant, &$failed) {
                if (! DocType::query()->where('name', 'asset')->exists()) {
                    return;
                }
                $assets = Document::for(DocType::named('asset'))->newQuery()->where('docstatus', 1)->whereIn('status', ['Submitted', 'Partly Depreciated'])->get();
                foreach ($assets as $asset) {
                    try {
                        $depreciation->postDue($asset, $date);
                    } catch (Throwable $e) {
                        // One asset (e.g. a closed fiscal year) must not stop the others.
                        $failed++;
                        Log::warning('Depreciation failed', ['tenant' => $tenant->id, 'asset' => $asset->name, 'error' => $e->getMessage()]);
                    }
                }
            }));

        $failed && $this->warn(__(':count assets could not be depreciated; see the log.', ['count' => $failed]));

        return self::SUCCESS;
    }
}
