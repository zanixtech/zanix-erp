<?php

namespace App\Metadata\AutoRepeat;

use App\Metadata\DocumentService;
use App\Models\DocType;
use App\Models\User;
use App\Notifications\RecurringDocumentFailed;
use App\Support\ErrorReference;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Makes the copies that are due. Each copy goes through DocumentService as the
 * person who set the repeat up, so permissions, numbering, rates, budgets and
 * closed years apply exactly as if they had made it by hand. A copy that fails
 * stops that repeat until the next run, and its owner is told why (once per
 * problem).
 */
class AutoRepeatRunner
{
    /** At most this many missed dates are caught up in one run. */
    private const CATCH_UP = 24;

    public function __construct(private readonly DocumentService $documents) {}

    /** @return int copies made */
    public function run(?string $today = null): int
    {
        $today ??= now()->toDateString();
        $made = 0;

        $due = DB::table('auto_repeats')->where('is_enabled', true)->whereNotNull('next_date')->where('next_date', '<=', $today)->orderBy('id')->get();
        foreach ($due as $repeat) {
            for ($i = 0; $i < self::CATCH_UP && $repeat->next_date <= $today; $i++) {
                if ($repeat->end_date && $repeat->next_date > $repeat->end_date) {
                    break;
                }
                try {
                    $copy = $this->copy($repeat, $repeat->next_date);
                } catch (Throwable $e) {
                    $this->failed($repeat, $e);

                    continue 2;
                }
                $made++;
                $repeat->next_date = Schedule::after($repeat, $repeat->next_date);
                DB::table('auto_repeats')->where('id', $repeat->id)->update(['next_date' => $repeat->next_date, 'last_created' => $copy, 'last_error' => null, 'updated_at' => now()]);
            }

            if ($repeat->end_date && $repeat->next_date > $repeat->end_date) {
                DB::table('auto_repeats')->where('id', $repeat->id)->update(['is_enabled' => false]); // finished
            }
        }

        return $made;
    }

    /** @return string the new document's number */
    private function copy(object $repeat, string $date): string
    {
        $owner = User::query()->where('is_active', true)->find($repeat->owner_id);
        if (! $owner) {
            throw ValidationException::withMessages(['owner_id' => __('The person who set this up no longer has access. Open the recurring document and save it under your name.')]);
        }

        $docType = DocType::named($repeat->reference_doctype);
        $source = $docType->newDocumentQuery()->where('name', $repeat->reference_name)->firstOrFail();

        $data = Arr::except($source->getAttributes(), ['id', 'name', 'docstatus', 'amended_from', 'created_at', 'updated_at']);
        $data[$docType->date_field] = $date;
        foreach ($docType->tableFields() as $table) {
            $data[$table->fieldname] = $this->documents->rows($source, $table->fieldname)
                ->map(fn ($row) => Arr::except($row->getAttributes(), ['id', 'parent_type', 'parent_id', 'parent_field', 'idx', 'created_at', 'updated_at']))->all();
        }

        if (filled($from = $source->getAttribute($docType->date_field))) {
            $data = $docType->controllerInstance()->copiedTo(Carbon::parse($from)->toDateString(), $date, $data);
        }

        $previous = Auth::guard('web')->user();
        Auth::guard('web')->setUser($owner);
        try {
            return DB::transaction(function () use ($docType, $data, $owner, $repeat) {
                $copy = $this->documents->create($docType, $data, $owner);
                if ($repeat->submit_on_create && $docType->is_submittable) {
                    $copy = $this->documents->submit($copy, $owner);
                }

                return (string) $copy->name;
            });
        } finally {
            $previous ? Auth::guard('web')->setUser($previous) : Auth::guard('web')->forgetUser();
        }
    }

    private function failed(object $repeat, Throwable $e): void
    {
        if (! $e instanceof ValidationException) {
            report($e); // logged with the reference code
        }
        $message = $e instanceof ValidationException ? collect($e->errors())->flatten()->first() : __('Something went wrong (reference :ref).', ['ref' => ErrorReference::current()]);
        $message = __('The copy for :date wasn\'t made: :reason', ['date' => $repeat->next_date, 'reason' => $message]);

        if ($repeat->last_error !== $message) {
            DB::table('auto_repeats')->where('id', $repeat->id)->update(['last_error' => $message, 'updated_at' => now()]);
            User::query()->find($repeat->owner_id)?->notify(new RecurringDocumentFailed((int) $repeat->id, (string) $repeat->title, $message));
        }
    }
}
