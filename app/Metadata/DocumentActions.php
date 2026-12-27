<?php

namespace App\Metadata;

use App\Forms\Input;
use App\Models\DocType;
use App\Models\Document;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The buttons a doc type adds (DocumentController::actions(), e.g. "Receive"
 * on a transfer in transit, "Add payment" on an invoice): which a person sees
 * on a document, their questions, and running one. The web form and the API
 * share it, so both check and run a button the same way.
 */
final class DocumentActions
{
    /** @return list<DocumentAction> the buttons $user sees on $document */
    public function available(DocType $docType, Document $document, User $user): array
    {
        return array_values(array_filter($docType->controllerInstance()->actions(), fn (DocumentAction $a) => ($a->visible)($document, $user)));
    }

    /** A button by name, or 404 when there is none or $user doesn't see it on $document. */
    public function find(DocType $docType, Document $document, User $user, string $name): DocumentAction
    {
        $action = collect($this->available($docType, $document, $user))->first(fn (DocumentAction $a) => $a->name === $name);
        abort_unless($action, 404, __('There is no ":action" button on this :doctype now. Its actions list shows the ones there are.', ['action' => $name, 'doctype' => $docType->displayLabel()]));

        return $action;
    }

    /** @return list<Input> the button's questions */
    public function inputs(DocumentAction $action, Document $document): array
    {
        return $action->form instanceof \Closure ? ($action->form)($document) : $action->form;
    }

    /**
     * The answers to the button's questions from a request (data.<name>); a
     * file is stored and answers as its path.
     *
     * @return array<string, mixed>
     */
    public function answers(Request $request, DocumentAction $action, Document $document): array
    {
        return collect($this->inputs($action, $document))->mapWithKeys(fn (Input $input) => [$input->name => $input->type === Input::FILE
            ? $this->store($request, $input)
            : $request->input('data.'.$input->name)])->all();
    }

    private function store(Request $request, Input $input): ?string
    {
        $file = $request->file('data.'.$input->name);
        if (! $file instanceof UploadedFile) {
            return null;
        }
        if (! $file->isValid()) {
            throw ValidationException::withMessages(['data.'.$input->name => __(':attribute didn\'t arrive complete. Choose the file again.', ['attribute' => $input->label])]);
        }
        if ($input->accept !== [] && ! in_array($file->getMimeType(), $input->accept, true) && ! in_array($file->getClientMimeType(), $input->accept, true)) {
            throw ValidationException::withMessages(['data.'.$input->name => __(':attribute needs another kind of file (:file isn\'t one). Choose the right file.', ['attribute' => $input->label, 'file' => $file->getClientOriginalName()])]);
        }
        [$disk, $directory] = $input->storage ?? ['local', 'uploads'];

        return $file->store($directory, $disk) ?: null;
    }

    /**
     * The button with its questions, as the form and the API describe it.
     *
     * @return array<string, mixed>
     */
    public function describe(DocumentAction $action, Document $document): array
    {
        return [
            'name' => $action->name,
            'label' => $action->label,
            'icon' => $action->icon,
            'primary' => $action->primary,
            'navigate' => $action->navigate,
            'hidden' => $action->hidden,
            'fields' => array_map(fn (Input $input) => $input->toArray([]) + ['value' => $input->default instanceof \Closure ? ($input->default)() : $input->default],
                $this->inputs($action, $document)),
        ];
    }

    /**
     * Runs the button with its answers (keyed by question name; a file is
     * already stored, as its path). All or nothing: a button's steps (e.g. using
     * credit: allocations, then what is owed) commit together, under their locks.
     *
     * @param  array<string, mixed>  $data
     * @return array{0: Document, 1: string|null} the document to show next, and a file to open (e.g. labels as PDF)
     *
     * @throws ValidationException a required question left empty (key data.<name>), or the button's own checks
     */
    public function run(DocumentAction $action, Document $document, User $user, array $data): array
    {
        $missing = collect($this->inputs($action, $document))->first(fn (Input $input) => $input->required && $input->isVisible($data) && blank($data[$input->name] ?? null));
        if ($missing) {
            throw ValidationException::withMessages(['data.'.$missing->name => __(':attribute is required. Enter a value for it.', ['attribute' => $missing->label])]);
        }

        $result = DB::transaction(fn () => ($action->handler)($document, $user, $data));

        return [$result instanceof Document ? $result : $document, is_string($result) ? $result : null];
    }
}
