<?php

namespace App\Accounting\Controllers;

use App\Metadata\DocStatus;
use App\Metadata\DocumentAction;
use App\Metadata\DocumentController;
use App\Metadata\DocumentService;
use App\Models\Account;
use App\Models\DocType;
use App\Models\Document;
use App\Models\User;
use App\Permissions\Permissions;
use App\Permissions\PermissionType;
use App\Support\Digits;
use Filament\Forms\Components\FileUpload;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Bank reconciliation (spec §6.1): each line of the bank's statement is
 * matched to the ledger entry on the bank account that moved the same money
 * (a payment, a cleared cheque, a journal entry). A submitted statement keeps
 * its entries from being cancelled, and the reconciliation report shows what
 * the bank hasn't seen yet.
 */
class BankStatementController extends DocumentController
{
    /** How far before the bank's date the books may have the entry (a cheque takes days to clear). */
    private const DAYS_BEFORE = 14;

    private const DAYS_AFTER = 3;

    public function __construct(private readonly DocumentService $documents) {}

    public function prepare(array $data): array
    {
        $deposits = $withdrawals = '0';
        $unmatched = 0;
        $used = [];
        foreach ($data['lines'] ?? [] as $i => $line) {
            $deposits = bcadd($deposits, is_numeric($line['deposit'] ?? null) ? (string) $line['deposit'] : '0', 3);
            $withdrawals = bcadd($withdrawals, is_numeric($line['withdrawal'] ?? null) ? (string) $line['withdrawal'] : '0', 3);
            $line['matched_voucher'] = filled($line['matched_voucher'] ?? null) ? trim((string) $line['matched_voucher']) : null;
            $entry = $line['matched_voucher'] && filled($data['account_id'] ?? null)
                ? $this->free((int) $data['account_id'], self::amount($line), (int) ($data['id'] ?? 0), $used)->where('voucher_no', $line['matched_voucher'])->first() : null;
            $line['gl_entry_id'] = $entry?->id;
            $line['matched_type'] = $entry?->voucher_type;
            $entry ? $used[] = $entry->id : $unmatched++;
            $data['lines'][$i] = $line;
        }
        $data['total_deposits'] = $deposits;
        $data['total_withdrawals'] = $withdrawals;
        $data['unmatched'] = $unmatched;
        $data['difference'] = bcsub(bcsub(bcadd(bcadd((string) ($data['opening_balance'] ?? '0'), '0', 3), $deposits, 3), $withdrawals, 3), bcadd((string) ($data['closing_balance'] ?? '0'), '0', 3), 3);
        $data['status'] = $unmatched ? 'Not Matched' : 'Matched';

        return $data;
    }

    public function validate(array $data, ?Document $existing): void
    {
        $errors = [];
        $account = Account::query()->find($data['account_id'] ?? null);
        if (! $account || (int) $account->company_id !== (int) $data['company_id'] || $account->is_group) {
            $errors['account_id'] = __('Choose the company\'s bank account (not a group) that this statement is for.');
        }
        if (filled($data['from_date'] ?? null) && filled($data['to_date'] ?? null) && $data['to_date'] < $data['from_date']) {
            $errors['to_date'] = __('The "To" date must be on or after the "From" date.');
        }
        foreach ($data['lines'] ?? [] as $i => $line) {
            $n = $i + 1;
            $in = is_numeric($line['deposit'] ?? null) && bccomp((string) $line['deposit'], '0', 3) > 0;
            $out = is_numeric($line['withdrawal'] ?? null) && bccomp((string) $line['withdrawal'], '0', 3) > 0;
            if ($in === $out) {
                $errors["lines.{$i}.deposit"] = __('Row :n: enter either a deposit or a withdrawal (more than 0).', ['n' => $n]);
            }
            if (filled($line['matched_voucher'] ?? null) && ! $line['gl_entry_id']) {
                $errors["lines.{$i}.matched_voucher"] = __('Row :n: :voucher has no free entry of :amount on this account. Check the number, or clear the field and use Match automatically.', [
                    'n' => $n, 'voucher' => $line['matched_voucher'], 'amount' => ltrim(self::amount($line), '-'),
                ]);
            }
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
    }

    public function beforeSubmit(Document $document): void
    {
        if ($document->unmatched > 0) {
            throw ValidationException::withMessages(['lines' => __(':count lines aren\'t matched yet. Match each to its entry; money the books don\'t have yet (for example bank charges) needs a journal entry first.', ['count' => $document->unmatched])]);
        }
        if (bccomp((string) $document->difference, '0', 3) !== 0) {
            throw ValidationException::withMessages(['closing_balance' => __('Opening balance plus the lines doesn\'t give the closing balance (:difference off). Check the balances and that no line is missing.', ['difference' => (string) $document->difference])]);
        }
        // Another statement may have taken an entry meanwhile, or an entry may have been cancelled.
        foreach ($this->documents->rows($document, 'lines') as $line) {
            if (! DB::table('gl_entries')->where(['id' => $line->gl_entry_id, 'is_cancelled' => false])->exists() || $this->takenElsewhere((int) $line->gl_entry_id, (int) $document->getKey())) {
                throw ValidationException::withMessages(['lines' => __('Row :n: :voucher was cancelled or matched on another statement. Save again to check the matches.', ['n' => $line->idx, 'voucher' => $line->matched_voucher])]);
            }
        }
    }

    public function onSubmit(Document $document): void
    {
        DB::table('bank_statements')->where('id', $document->getKey())->update(['status' => 'Reconciled']);
    }

    public function onCancel(Document $document): void
    {
        DB::table('bank_statements')->where('id', $document->getKey())->update(['status' => 'Cancelled']);
    }

    public function actions(): array
    {
        $canWrite = fn (Document $d, User $u) => $d->docstatus === DocStatus::Draft && app(Permissions::class)->can($u, DocType::named('bank_statement'), PermissionType::Write);

        return [
            new DocumentAction('matchLines', __('Match automatically'), 'heroicon-o-link',
                fn (Document $d, User $u) => $canWrite($d, $u) && $d->unmatched > 0,
                fn (Document $d, User $u) => $this->autoMatch($d, $u),
                __('Lines were matched to entries with the same amount and a close date (a matching reference first). Check the rest by hand.')),
            new DocumentAction('importCsv', __('Import CSV'), 'heroicon-o-arrow-up-tray', $canWrite,
                function (Document $d, User $u, array $data) {
                    $disk = Storage::disk('local');
                    try {
                        return $this->import($d, (string) $disk->get($data['file']), $u);
                    } finally {
                        $disk->delete($data['file']);
                    }
                },
                __('The statement lines were added. Now use Match automatically.'),
                form: [FileUpload::make('file')->label(__('Statement (CSV)'))->required()->disk('local')->directory('imports')
                    ->acceptedFileTypes(['text/csv', 'text/plain', 'application/vnd.ms-excel'])
                    ->helperText(__('A header row with Date, Description, Reference and either Deposit and Withdrawal columns or one signed Amount column.'))]),
        ];
    }

    /** Fills each unmatched line with the closest free entry of the same amount (a matching reference wins). */
    public function autoMatch(Document $statement, User $user): Document
    {
        $used = $this->documents->rows($statement, 'lines')->pluck('gl_entry_id')->filter()->all();
        $rows = [];
        foreach ($this->documents->rows($statement, 'lines') as $line) {
            $row = ['id' => $line->getKey(), 'matched_voucher' => $line->matched_voucher];
            if (! $line->gl_entry_id && $line->posting_date) {
                $date = Carbon::parse($line->posting_date);
                $candidates = $this->free((int) $statement->account_id, self::amount((array) $line->getAttributes()), (int) $statement->getKey(), $used)
                    ->whereBetween('posting_date', [$date->copy()->subDays(self::DAYS_BEFORE)->toDateString(), $date->copy()->addDays(self::DAYS_AFTER)->toDateString()])
                    ->get(['id', 'voucher_no', 'posting_date']);
                $text = mb_strtolower($line->reference.' '.$line->description);
                $best = $candidates->sortBy(fn ($e) => [$this->mentions($text, $e->voucher_no) ? 0 : 1, abs($date->diffInDays(Carbon::parse($e->posting_date)))])->first();
                if ($best) {
                    $row['matched_voucher'] = $best->voucher_no;
                    $used[] = $best->id;
                }
            }
            $rows[] = $row;
        }

        return $this->documents->update($statement, ['lines' => $rows], $user);
    }

    /** Adds the lines of a bank's CSV export. */
    public function import(Document $statement, string $csv, User $user): Document
    {
        $csv = Digits::normalize(preg_replace('/^\xEF\xBB\xBF/', '', $csv));
        $lines = array_values(array_filter(preg_split('/\r\n|\r|\n/', $csv), fn ($l) => trim($l) !== ''));
        if (count($lines) < 2) {
            throw ValidationException::withMessages(['file' => __('The file has no lines. Export the statement as CSV with a header row.')]);
        }
        $delimiter = substr_count($lines[0], ';') > substr_count($lines[0], ',') ? ';' : ',';
        $header = array_map(fn ($h) => mb_strtolower(trim($h)), str_getcsv($lines[0], $delimiter));
        $column = function (array $names) use ($header): ?int {
            foreach ($header as $i => $h) {
                if (in_array($h, $names, true)) {
                    return $i;
                }
            }

            return null;
        };
        $map = [
            'date' => $column(['date', 'posting date', 'value date', 'transaction date']),
            'description' => $column(['description', 'details', 'narration', 'particulars', 'remarks']),
            'reference' => $column(['reference', 'ref', 'ref no', 'reference no', 'cheque no', 'cheque']),
            'deposit' => $column(['deposit', 'deposits', 'credit', 'money in', 'in']),
            'withdrawal' => $column(['withdrawal', 'withdrawals', 'debit', 'money out', 'out']),
            'amount' => $column(['amount']),
        ];
        if ($map['date'] === null || ($map['amount'] === null && ($map['deposit'] === null || $map['withdrawal'] === null))) {
            throw ValidationException::withMessages(['file' => __('The header needs a Date column and either Deposit and Withdrawal columns or an Amount column. It has: :columns.', ['columns' => implode(', ', $header)])]);
        }

        $rows = $this->documents->rows($statement, 'lines')->map(fn ($r) => ['id' => $r->getKey()])->all();
        foreach (array_slice($lines, 1) as $i => $text) {
            $cells = str_getcsv($text, $delimiter);
            $cell = fn (string $key) => $map[$key] !== null ? trim((string) ($cells[$map[$key]] ?? '')) : '';
            $number = fn (string $value) => $value === '' ? null : str_replace([',', ' '], '', $value);
            $date = $this->date($cell('date'));
            if (! $date) {
                throw ValidationException::withMessages(['file' => __('Line :n: ":value" isn\'t a date. Use 2026-10-25 or 25/10/2026.', ['n' => $i + 2, 'value' => $cell('date')])]);
            }
            [$deposit, $withdrawal] = [$number($cell('deposit')), $number($cell('withdrawal'))];
            if ($map['amount'] !== null && ($amount = $number($cell('amount'))) !== null) {
                [$deposit, $withdrawal] = bccomp($amount, '0', 3) >= 0 ? [$amount, null] : [null, ltrim($amount, '-')];
            }
            foreach ([$deposit, $withdrawal] as $value) {
                if ($value !== null && ! is_numeric($value)) {
                    throw ValidationException::withMessages(['file' => __('Line :n: ":value" isn\'t an amount.', ['n' => $i + 2, 'value' => $value])]);
                }
            }
            $rows[] = ['posting_date' => $date, 'description' => mb_substr($cell('description'), 0, 255) ?: null, 'reference' => $cell('reference') ?: null,
                'deposit' => $deposit !== null && bccomp($deposit, '0', 3) > 0 ? $deposit : null, 'withdrawal' => $withdrawal !== null && bccomp($withdrawal, '0', 3) > 0 ? $withdrawal : null];
        }

        return $this->documents->update($statement, ['lines' => $rows], $user);
    }

    /** Money in is positive, money out negative: the same sign as debit − credit on the bank account. */
    private static function amount(array $line): string
    {
        $in = is_numeric($line['deposit'] ?? null) ? (string) $line['deposit'] : '0';
        $out = is_numeric($line['withdrawal'] ?? null) ? (string) $line['withdrawal'] : '0';

        return bcsub(bcadd($in, '0', 3), bcadd($out, '0', 3), 3);
    }

    /** Live entries on the account with this amount, not matched on another statement. */
    private function free(int $accountId, string $amount, int $statementId, array $exclude)
    {
        return DB::table('gl_entries')->where(['account_id' => $accountId, 'is_cancelled' => false])
            ->whereRaw('debit - credit = ?', [$amount])->whereNotIn('id', $exclude)
            ->whereNotIn('id', $this->matchedOnOthers($statementId))->orderBy('posting_date')->orderBy('id');
    }

    private function matchedOnOthers(int $statementId)
    {
        return DB::table('bank_statement_lines')->join('bank_statements', 'bank_statements.id', '=', 'bank_statement_lines.parent_id')
            ->where('bank_statement_lines.parent_type', 'bank_statement')->where('bank_statements.docstatus', '!=', 2)
            ->where('bank_statements.id', '!=', $statementId)->whereNotNull('gl_entry_id')->select('gl_entry_id');
    }

    private function takenElsewhere(int $entryId, int $statementId): bool
    {
        return DB::table('bank_statement_lines')->join('bank_statements', 'bank_statements.id', '=', 'bank_statement_lines.parent_id')
            ->where('bank_statement_lines.parent_type', 'bank_statement')->where('bank_statements.docstatus', '!=', 2)
            ->where('bank_statements.id', '!=', $statementId)->where('gl_entry_id', $entryId)->exists();
    }

    private function mentions(string $text, string $voucher): bool
    {
        if (str_contains($text, mb_strtolower($voucher))) {
            return true;
        }
        // A payment's reference or cheque number printed on the statement.
        $numbers = DB::table('payment_entries')->where('name', $voucher)->pluck('reference_no')
            ->merge(DB::table('cheques')->where('name', $voucher)->pluck('cheque_no'))->filter();

        return $numbers->contains(fn ($n) => preg_match('/\b'.preg_quote(mb_strtolower((string) $n), '/').'\b/u', $text) === 1);
    }

    private function date(string $value): ?string
    {
        foreach (['Y-m-d', 'd/m/Y', 'd-m-Y', 'd.m.Y', 'Y/m/d'] as $format) {
            try {
                $date = Carbon::createFromFormat('!'.$format, $value);
                if ($date && $date->format($format) === $value) {
                    return $date->toDateString();
                }
            } catch (Throwable) {
            }
        }

        return null;
    }
}
