<?php

namespace App\Console\Commands;

use App\ErpNext\StockRepair;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

#[Signature('zanix:erpnext:repair-stock
    {subdomain : The customer brought over from ERPNext, e.g. nld}
    {--apply : Save the repair (without it, it only shows what it would do)}')]
#[Description('Value the stock movements that came over from ERPNext with none (ERPNext never finished recalculating them) and correct the documents after them')]
class RepairErpNextStock extends Command
{
    public function handle(StockRepair $repair): int
    {
        $subdomain = Str::lower($this->argument('subdomain'));
        $tenant = Tenant::query()->whereHas('domains', fn ($q) => $q->where('domain', $subdomain))->first();
        if (! $tenant) {
            $this->error("There is no customer at {$subdomain}.");

            return self::FAILURE;
        }

        return $tenant->run(function () use ($repair) {
            DB::beginTransaction();
            try {
                $admin = User::query()->where('is_admin', true)->orderBy('id')->first();
                $result = $repair->run($admin);
            } catch (Throwable $e) {
                DB::rollBack();
                $this->error($e->getMessage());

                return self::FAILURE;
            }

            if (! $result['damaged']) {
                DB::rollBack();
                $this->info('Nothing to repair: every stock movement from ERPNext has its value.');

                return self::SUCCESS;
            }

            $this->info('Came over with no stock value: '.implode(', ', $result['damaged']).'.');
            $this->table(['Document', 'Account', 'Debit', 'Credit'], array_map(fn ($l) => [$l['voucher'], $l['account'], $l['debit'], $l['credit']], $result['lines']));

            if (! $this->option('apply')) {
                DB::rollBack();
                $this->warn('Nothing was saved. Run again with --apply to save the repair.');

                return self::SUCCESS;
            }

            DB::commit();
            $this->info('Repaired: the stock accounts now equal the stock ledger for these documents.');

            return self::SUCCESS;
        });
    }
}
