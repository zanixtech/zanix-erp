<?php

namespace App\Setup;

use App\Metadata\DocumentService;
use App\Models\Company;
use App\Models\Currency;
use App\Models\DocType;
use App\Models\Document;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The setup wizard after signup (spec §5.1): the company's details, its owners
 * and their shares (each gets capital and withdrawal accounts), and optional
 * sample data. A new customer is sent here until it is finished.
 */
class SetupWizard
{
    public const PENDING = 'setup_pending';

    public function __construct(private readonly DocumentService $documents, private readonly SampleData $sample) {}

    /** Administrators open setup while it is unfinished, and afterwards while the sample data is there to delete. */
    public static function canOpen(mixed $user): bool
    {
        return $user instanceof User && $user->is_admin && (self::pending() || SampleData::exists());
    }

    public static function pending(): bool
    {
        return (bool) Setting::get(self::PENDING);
    }

    /** @return array<string, mixed> what the wizard starts with: the company as signup made it, and the administrator as the only owner */
    public static function defaults(User $admin): array
    {
        $company = Company::query()->orderBy('id')->firstOrFail();

        return [
            'name' => $company->name, 'tax_id' => $company->tax_id, 'taxes_enabled' => (bool) $company->taxes_enabled,
            'currency_id' => $company->default_currency_id, 'stock_valuation_method' => $company->stock_valuation_method ?: 'FIFO',
            'owners' => [['partner_name' => $admin->name, 'share_percent' => 100]], 'sample_data' => false,
        ];
    }

    /** @param  list<array{share_percent: mixed}>  $owners */
    public static function checkShares(array $owners): void
    {
        $total = collect($owners)->reduce(fn (string $sum, array $o) => bcadd($sum, (string) ($o['share_percent'] ?? '0'), 9), '0');
        if (! $owners || bccomp($total, '100', 9) !== 0) {
            throw ValidationException::withMessages(['owners' => __('The owners\' shares add up to :total%. They must add up to exactly 100%; for two equal owners enter 50 and 50.', [
                'total' => rtrim(rtrim(bcadd($total, '0', 3), '0'), '.') ?: '0',
            ])]);
        }
    }

    /**
     * @param  array{name: string, tax_id?: ?string, taxes_enabled?: bool, currency_id: int, stock_valuation_method: string}  $company
     * @param  list<array{partner_name: string, share_percent: string|float}>  $owners
     */
    public function finish(User $admin, array $company, array $owners, bool $sampleData): void
    {
        self::checkShares($owners);

        DB::transaction(function () use ($admin, $company, $owners, $sampleData) {
            $record = Company::query()->orderBy('id')->firstOrFail();
            Currency::query()->whereKey($company['currency_id'])->update(['is_enabled' => true]);
            $this->documents->update(Document::for(DocType::named('company'))->newQuery()->findOrFail($record->id), [
                'name' => $company['name'], 'tax_id' => $company['tax_id'] ?? null, 'taxes_enabled' => (bool) ($company['taxes_enabled'] ?? false),
                'default_currency_id' => $company['currency_id'], 'stock_valuation_method' => $company['stock_valuation_method'],
            ], $admin);
            if ((int) $record->default_currency_id !== (int) $company['currency_id']) { // the standard price lists follow, while they have no prices
                DB::table('price_lists')->where('currency_id', $record->default_currency_id)
                    ->whereNotExists(fn ($q) => $q->from('item_prices')->whereColumn('item_prices.price_list_id', 'price_lists.id'))->update(['currency_id' => $company['currency_id']]);
            }
            tenant()?->update(['name' => $company['name']]);

            foreach ($owners as $owner) {
                $this->documents->create(DocType::named('partner'), ['partner_name' => $owner['partner_name'], 'share_percent' => (string) $owner['share_percent'], 'company_id' => $record->id], $admin);
            }

            if ($sampleData) {
                $this->sample->create($admin);
            }

            Setting::put(self::PENDING, false);
        });
    }
}
