<?php

namespace App\Metadata\AutoRepeat;

use App\Metadata\DocumentController;
use App\Models\DocType;
use App\Models\Document;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Recurring documents (spec §4.13): which document is copied, how often, from when until when. */
class AutoRepeatController extends DocumentController
{
    public function prepare(array $data): array
    {
        $docType = filled($data['reference_doctype'] ?? null) ? DocType::query()->where('name', $data['reference_doctype'])->first() : null;
        if ($docType && filled($data['reference_name'] ?? null)) {
            $data['title'] = __(':frequency: :doctype :name', ['frequency' => __($data['frequency'] ?? 'Monthly'), 'doctype' => $docType->displayLabel(), 'name' => $data['reference_name']]);
        }

        return $data;
    }

    public function validate(array $data, ?Document $existing): void
    {
        $docType = DocType::query()->where('name', $data['reference_doctype'])->where('is_child', false)->first();
        if (! $docType || ! $docType->date_field || ! $docType->hasNameColumn()) {
            throw ValidationException::withMessages(['reference_doctype' => __('This kind of document can\'t repeat: only numbered documents with a date can. Use the Repeat button on the document you want to copy.')]);
        }

        $source = $docType->newDocumentQuery()->where('name', $data['reference_name'])->first();
        if (! $source) {
            throw ValidationException::withMessages(['reference_name' => __(':doctype :name doesn\'t exist. Type the number of the document to copy, for example from its page.', ['doctype' => $docType->displayLabel(), 'name' => $data['reference_name']])]);
        }
        if ((int) ($source->docstatus?->value ?? $source->docstatus ?? 0) === 2) {
            throw ValidationException::withMessages(['reference_name' => __(':name is cancelled. Copy its amended version or another document instead.', ['name' => $data['reference_name']])]);
        }

        if (filled($data['end_date'] ?? null) && Carbon::parse($data['end_date'])->lt(Carbon::parse($data['start_date']))) {
            throw ValidationException::withMessages(['end_date' => __('The end date must be on or after the start date.')]);
        }
    }

    public function afterSave(Document $document, bool $created): void
    {
        $changes = [];
        // The copies are made as this person; whoever saves it takes over when they no longer have access.
        if (auth()->id() && ! User::query()->where('is_active', true)->whereKey($document->owner_id)->exists()) {
            $changes['owner_id'] = auth()->id();
        }

        $start = Carbon::parse($document->start_date)->toDateString();
        $next = $document->next_date ? Carbon::parse($document->next_date)->toDateString() : null;
        if (! $document->last_created && $next !== $start) {
            $changes['next_date'] = $start; // nothing copied yet: begin at the (new) start date
        } elseif ($document->last_created && $next === null) {
            $changes['next_date'] = Schedule::firstOnOrAfter($document, now()->toDateString());
        }

        if ($changes) {
            DB::table('auto_repeats')->where('id', $document->getKey())->update($changes);
        }
    }
}
