<?php

namespace App\Http\Controllers\Next;

use App\Attachments\AttachmentService;
use App\Documents\FormLayout;
use App\Forms\Input;
use App\Metadata\DataTranslations;
use App\Metadata\DocStatus;
use App\Metadata\DocumentAction;
use App\Metadata\DocumentService;
use App\Metadata\FieldDefaults;
use App\Metadata\FieldType;
use App\Metadata\LinkOptions;
use App\Metadata\NamingSeriesGenerator;
use App\Metadata\UserFormPreferences;
use App\Models\Attachment;
use App\Models\DocField;
use App\Models\DocType;
use App\Models\Document;
use App\Models\User;
use App\Navigation\SidebarLayout;
use App\Notices\Notice;
use App\Permissions\PermissionDenied;
use App\Permissions\Permissions;
use App\Permissions\PermissionType;
use Carbon\CarbonInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The form of any doc type on the React screens (spec §3, §4.2): new, edit
 * and read-only, built from metadata (App\Documents\FormLayout), and the
 * lifecycle steps (save, submit, cancel, amend, delete, the doc type's own
 * buttons). Every write goes through DocumentService, so validation,
 * numbering, calculations and messages are those of the imports and the
 * API. Errors come back at the field ("items.2.qty").
 */
final class DocumentFormController
{
    public function __construct(private readonly DocumentService $documents, private readonly Permissions $permissions) {}

    public function create(Request $request, string $subdomain, string $doctype): Response
    {
        [$docType, $user] = $this->open($request, $doctype, PermissionType::Create);
        $company = $user->currentCompany();
        $patterns = app(NamingSeriesGenerator::class)->patternsFor($docType, $company);

        // Values in the address prefill the form, e.g. "Add sub-account" opens /d/account/new?parent_account_id=12.
        $prefill = collect($request->query())->only($docType->dataFields()->pluck('fieldname'))->all();
        $values = array_merge(app(FieldDefaults::class)->for($docType, $user, $company), $prefill);
        if (count($patterns) > 1) {
            $values['naming_pattern'] = $patterns[0];
        }

        return $this->render($docType, $user, null, $this->forScreen($docType, $values), FormLayout::for($docType, 'create', $this->hidden($user, $docType), $patterns),
            app(DocumentExtras::class)->forNew($docType, $user));
    }

    public function store(Request $request, string $subdomain, string $doctype): RedirectResponse
    {
        [$docType, $user] = $this->open($request, $doctype, PermissionType::Create);
        $input = $this->fromScreen($docType, (array) $request->input('values', []));
        $pattern = is_string($input['naming_pattern'] ?? null) ? $input['naming_pattern'] : null;
        unset($input['naming_pattern']);

        $document = $this->attempt(fn () => $this->documents->create($docType, $input, $user, $pattern));
        if (! $document instanceof Document) {
            return $document;
        }
        // Item image or company logo picked before the record existed.
        if (($image = $request->file('image')) && in_array($docType->name, ['item', 'company'], true)) {
            try {
                app(AttachmentService::class)->store($document, $image, $user, $docType->name === 'item' ? Attachment::ITEM_IMAGE : Attachment::LOGO);
            } catch (ValidationException $e) {
                Notice::warning(__('Saved without the image: :reason', ['reason' => collect($e->errors())->flatten()->first()]))->persistent()->send();
            }
        }
        Notice::success(__(':doctype :title saved.', ['doctype' => $docType->displayLabel(), 'title' => $document->title()]))->send();

        return redirect()->to($this->url($docType, $document));
    }

    public function show(Request $request, string $subdomain, string $doctype, int $id): Response
    {
        [$docType, $user] = $this->open($request, $doctype, PermissionType::Read);
        $document = $this->find($docType, $user, $id);

        $activity = max(DocumentExtras::ACTIVITY_PAGE, min(1000, (int) $request->query('activity', DocumentExtras::ACTIVITY_PAGE)));

        return $this->render($docType, $user, $document, $this->values($docType, $document), FormLayout::for($docType, 'edit', $this->hidden($user, $docType)),
            app(DocumentExtras::class)->forDocument($docType, $user, $document, $activity));
    }

    public function update(Request $request, string $subdomain, string $doctype, int $id): RedirectResponse
    {
        [$docType, $user] = $this->open($request, $doctype, PermissionType::Read);
        $document = $this->find($docType, $user, $id);

        $saved = $this->attempt(fn () => $this->documents->update($document, $this->fromScreen($docType, (array) $request->input('values', [])), $user));
        if ($saved instanceof Document) {
            Notice::success(__('Changes saved.'))->send();
        }

        return $saved instanceof Document ? back() : $saved;
    }

    /** Submit (saving the draft first), cancel or amend. */
    public function lifecycle(Request $request, string $subdomain, string $doctype, int $id, string $step): RedirectResponse
    {
        [$docType, $user] = $this->open($request, $doctype, PermissionType::Read);
        $document = $this->find($docType, $user, $id);
        abort_unless($docType->is_submittable, 404);

        $result = $this->attempt(fn () => match ($step) {
            'submit' => $this->documents->submit(
                $request->has('values') && $this->editable($docType, $user, $document)
                    ? $this->documents->update($document, $this->fromScreen($docType, (array) $request->input('values')), $user) : $document,
                $user),
            'cancel' => $this->documents->cancel($document, $user),
            'amend' => $this->documents->amend($document, $user),
        }, asNotice: true);
        if (! $result instanceof Document) {
            return $result;
        }

        Notice::success(match ($step) {
            'submit' => __('Submitted.'),
            'cancel' => __('Cancelled.'),
            'amend' => __('Amended copy created as a draft.'),
        })->send();

        return redirect()->to($this->url($docType, $result));
    }

    public function destroy(Request $request, string $subdomain, string $doctype, int $id): RedirectResponse
    {
        [$docType, $user] = $this->open($request, $doctype, PermissionType::Read);
        $document = $this->find($docType, $user, $id);

        $done = $this->attempt(function () use ($document, $user) {
            $this->documents->delete($document, $user);

            return $document;
        }, asNotice: true);
        if (! $done instanceof Document) {
            return $done;
        }
        Notice::success(__('Deleted.'))->send();

        return redirect()->to('/next/d/'.$docType->name);
    }

    /** A button the doc type adds (e.g. "Receive" on a transfer in transit), with its questions answered. */
    public function action(Request $request, string $subdomain, string $doctype, int $id, string $name): RedirectResponse
    {
        [$docType, $user] = $this->open($request, $doctype, PermissionType::Read);
        $document = $this->find($docType, $user, $id);
        $custom = collect($docType->controllerInstance()->actions())->first(fn (DocumentAction $a) => $a->name === $name);
        abort_unless($custom && ($custom->visible)($document, $user), 404);

        $inputs = $custom->form instanceof \Closure ? ($custom->form)($document) : $custom->form;
        $data = collect($inputs)->mapWithKeys(fn (Input $input) => [$input->name => $input->type === Input::FILE
            ? $this->storeUpload($request, $input)
            : $request->input('data.'.$input->name)])->all();
        $missing = collect($inputs)->first(fn (Input $input) => $input->required && $input->isVisible($data) && blank($data[$input->name]));
        if ($missing) {
            throw ValidationException::withMessages(['data.'.$missing->name => __(':attribute is required. Enter a value for it.', ['attribute' => $missing->label])]);
        }

        $url = null;
        $result = $this->attempt(function () use ($custom, $document, $user, $data, &$url) {
            // All or nothing: a button's steps (e.g. using credit: allocations, then what is owed) commit together, under their locks.
            $result = DB::transaction(fn () => ($custom->handler)($document, $user, $data));
            is_string($result) && $url = $result;

            return $result instanceof Document ? $result : $document;
        }, asNotice: true);
        if (! $result instanceof Document) {
            return $result;
        }

        // A file to open (e.g. labels as PDF) comes as a link: browsers block windows the page opens by itself.
        $notice = Notice::success($custom->success ?: __('Done.'));
        $url && $notice->link(__('Open'), $url);
        $notice->send();

        $moved = $result->getKey() !== $document->getKey() || $result->docType()->name !== $docType->name;

        return $moved ? redirect()->to($this->url($result->docType(), $result)) : back();
    }

    /** Search a record question of a doc type's button (e.g. the supplier for "Make purchase order"). */
    public function actionOptions(Request $request, string $subdomain, string $doctype, int $id, string $name, string $field): JsonResponse
    {
        [$docType, $user] = $this->open($request, $doctype, PermissionType::Read);
        $document = $this->find($docType, $user, $id);
        $custom = collect($docType->controllerInstance()->actions())->first(fn (DocumentAction $a) => $a->name === $name);
        abort_unless($custom && ($custom->visible)($document, $user), 404);
        $input = collect($custom->form instanceof \Closure ? ($custom->form)($document) : $custom->form)->first(fn (Input $i) => $i->name === $field && $i->link !== null);
        abort_unless($input, 404);

        return response()->json(collect(app(LinkOptions::class)->search($input->link, (string) $request->query('q')))
            ->map(fn ($label, $value) => ['value' => (string) $value, 'label' => (string) $label])->values());
    }

    /** Records a link field can choose, with its filters filled from the form ("$company_id"); in a line, the row's values first. */
    public function links(Request $request, string $subdomain, string $doctype, string $field): JsonResponse
    {
        [$docType] = $this->open($request, $doctype, PermissionType::Read);
        $table = $request->query('table');
        $owner = is_string($table) && ($tableField = $docType->field($table)) && $tableField->fieldtype === FieldType::Table
            ? $docType->childDocType($tableField) : $docType;
        $link = $owner->field($field);
        abort_unless($link && $link->fieldtype === FieldType::Link && ($owner === $docType || $table), 404);

        $row = (array) $request->query('row', []);
        $values = (array) $request->query('values', []);
        $filters = $link->resolvedLinkFilters(fn (string $name) => $row[$name] ?? $values[$name] ?? null);

        return response()->json(collect(app(LinkOptions::class)->search((string) $link->linkTarget(), (string) $request->query('q'), $filters))
            ->map(fn ($label, $value) => ['value' => (string) $value, 'label' => (string) $label])->values());
    }

    /**
     * The fields filled from the record a link now points at (ERPNext's "fetch
     * from"), e.g. a sales invoice's territory from its customer: the form
     * shows them as soon as the link is chosen.
     *
     * @return JsonResponse list of {name, value, label}
     */
    /**
     * The worked-out fields (line amounts, totals, outstanding …) for the values on the
     * form, as saving would make them. Only read-only fields come back, so nothing typed is changed.
     */
    public function calculate(Request $request, string $subdomain, string $doctype): JsonResponse
    {
        [$docType, $user] = $this->open($request, $doctype, PermissionType::Read);
        try {
            $data = $this->documents->preview($docType, $this->fromScreen($docType, (array) $request->input('values', [])), $user);
        } catch (\Throwable) {
            return response()->json(['values' => (object) [], 'fills' => (object) [], 'labels' => (object) []]); // not enough on the form yet: nothing to show
        }

        $values = [];
        $labels = [];
        foreach ($docType->dataFields() as $field) {
            if ($field->is_read_only && array_key_exists($field->fieldname, $data) && $field->fieldtype !== FieldType::Table) {
                $values[$field->fieldname] = $data[$field->fieldname];
                if ($field->fieldtype === FieldType::Link && filled($data[$field->fieldname])) {
                    $labels[$field->fieldname] = [(string) $data[$field->fieldname] => app(LinkOptions::class)->label((string) $field->linkTarget(), $data[$field->fieldname])];
                }
            }
        }
        // Fields saving fills when left empty (sent empty by the form when it filled them itself).
        $fills = [];
        foreach ($docType->controllerInstance()->formFills() as $name) {
            $field = $docType->field($name);
            $fills[$name] = $data[$name] ?? null;
            if ($field?->fieldtype === FieldType::Link && filled($fills[$name])) {
                $labels[$name] = [(string) $fills[$name] => app(LinkOptions::class)->label((string) $field->linkTarget(), $fills[$name])];
            }
        }
        $rowFills = [];
        $rowFillNames = $docType->controllerInstance()->rowFills();
        foreach ($docType->tableFields() as $table) {
            $child = $docType->childDocType($table);
            // With "is free": a free line the rules add may move, so the form pairs free and paid lines apart.
            $readOnly = $child->dataFields()->filter(fn (DocField $f) => $f->is_read_only || $f->fieldname === 'is_free_item')->pluck('fieldname');
            $fillNames = $rowFillNames[$table->fieldname] ?? [];
            $rows = collect($data[$table->fieldname] ?? [])->values()->map(fn ($row) => (array) $row);
            $values[$table->fieldname] = $rows->map(fn (array $row) => collect($row)->only($readOnly->merge($fillNames))->all())->all();
            if ($fillNames) {
                $rowFills[$table->fieldname] = $fillNames;
            }
            // Names for the links the rows show (a unit, a warehouse ...), or the form would show their numbers.
            foreach ($child->dataFields() as $field) {
                if ($field->fieldtype !== FieldType::Link || (! $field->is_read_only && ! in_array($field->fieldname, $fillNames, true))) {
                    continue;
                }
                foreach ($rows->pluck($field->fieldname)->filter(fn ($v) => filled($v))->unique() as $id) {
                    $labels[$table->fieldname.'.'.$field->fieldname][(string) $id] = app(LinkOptions::class)->label((string) $field->linkTarget(), $id);
                }
            }
        }

        return response()->json(['values' => (object) $values, 'fills' => (object) $fills, 'rowFills' => (object) $rowFills, 'labels' => (object) $labels]);
    }

    public function fetched(Request $request, string $subdomain, string $doctype, string $field): JsonResponse
    {
        [$docType] = $this->open($request, $doctype, PermissionType::Read);
        $link = $docType->field($field);
        abort_unless($link && $link->fieldtype === FieldType::Link, 404);

        $id = $request->query('value');
        $source = filled($id) && is_scalar($id) ? Document::for(DocType::named((string) $link->linkTarget()))->newQuery()->find($id) : null;

        $entry = fn (DocField $target, mixed $value, bool $default) => ['name' => $target->fieldname,
            'value' => $value === null ? null : ($target->fieldtype === FieldType::Link ? (string) $value : $value),
            'label' => $target->fieldtype === FieldType::Link && filled($value) ? app(LinkOptions::class)->label((string) $target->linkTarget(), $value) : null,
        ] + ($default ? ['default' => true] : []);

        // Fields that copy the chosen record's value (ERPNext's "fetch from"), e.g. the customer's territory.
        $fetched = $docType->dataFields()
            ->filter(fn (DocField $target) => str_starts_with((string) $target->fetch_from, $field.'.'))
            ->map(fn (DocField $target) => $entry($target, $source?->getAttribute(substr((string) $target->fetch_from, strpos((string) $target->fetch_from, '.') + 1)), false));

        // Defaults the document's rules give for that choice, e.g. the territory's warehouse: the form keeps what the user typed.
        $context = array_filter((array) $request->query('context', []), fn ($v) => is_scalar($v));
        $defaults = collect($source ? $docType->controllerInstance()->defaultsFor($field, $source->getKey(), $context) : [])
            ->map(fn ($value, $name) => ($target = $docType->field((string) $name)) && ! $target->is_hidden ? $entry($target, $value, true) : null)
            ->filter()->reject(fn (array $e) => $fetched->contains('name', $e['name']));

        return response()->json($fetched->values()->concat($defaults->values()));
    }

    /** @return array{0: DocType, 1: User} */
    private function open(Request $request, string $name, PermissionType $permission): array
    {
        $docType = DocType::query()->with('fields')->where('name', $name)->where('is_child', false)->first();
        abort_unless($docType, 404);
        /** @var User $user */
        $user = $request->user();
        try {
            $this->permissions->authorize($user, $docType, $permission);
        } catch (PermissionDenied $e) {
            abort(403, $e->getMessage()); // says which permission is missing (spec §4.10)
        }

        return [$docType, $user];
    }

    /**
     * A file a button asks for (e.g. a bank statement's CSV): kept where the
     * question says, and handed to the button as its path there.
     */
    private function storeUpload(Request $request, Input $input): ?string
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

    /** A record outside the user's restrictions doesn't exist for them. */
    private function find(DocType $docType, User $user, int $id): Document
    {
        abort_unless($this->permissions->canSee($user, $docType, $id), 404);

        return Document::for($docType)->newQuery()->findOrFail($id);
    }

    /**
     * Runs a write; field errors go back to the form, a refusal (permission,
     * "already submitted") is shown as a notice.
     *
     * @param  callable(): Document  $write
     */
    private function attempt(callable $write, bool $asNotice = false): Document|RedirectResponse
    {
        try {
            return $write();
        } catch (ValidationException $e) {
            // A button's own question (data.*) shows its message under that question in the dialog.
            if ($asNotice && collect($e->errors())->keys()->every(fn ($key) => str_starts_with($key, 'data.'))) {
                throw $e;
            }
            if (! $asNotice) {
                throw ValidationException::withMessages(collect($e->errors())->mapWithKeys(fn ($messages, $key) => ["values.{$key}" => $messages])->all());
            }
            Notice::danger((string) collect($e->errors())->flatten()->first())->persistent()->send();
        } catch (PermissionDenied $e) {
            Notice::danger($e->getMessage())->persistent()->send();
        }

        return back();
    }

    /** Under the title, as on NLD: who it is for and its date ("Jaff Home · Dec 15, 2026"). */
    private function subtitle(DocType $docType, Document $document): ?string
    {
        $parts = [];
        foreach (['customer_id', 'supplier_id'] as $party) {
            $field = $docType->field($party);
            if ($field && filled($document->getAttribute($party))) {
                $parts[] = app(LinkOptions::class)->label((string) $field->linkTarget(), $document->getAttribute($party));
                break;
            }
        }
        if ($docType->date_field && filled($document->getAttribute($docType->date_field))) {
            $parts[] = Carbon::parse($document->getAttribute($docType->date_field))->translatedFormat('M j, Y');
        }

        return $parts ? implode(' · ', array_filter($parts)) : null;
    }

    private function render(DocType $docType, User $user, ?Document $document, array $values, array $layout, array $extras): Response
    {
        $what = fn () => ['doctype' => $docType->displayLabel(), 'name' => $document?->title()];
        $can = fn (PermissionType $p) => $this->permissions->can($user, $docType, $p);
        $status = $document && $docType->is_submittable ? $document->docstatus : null;
        $isDraft = ! $docType->is_submittable || $status === DocStatus::Draft;

        return Inertia::render('Documents/Form', [
            'docType' => ['name' => $docType->name, 'label' => $docType->displayLabel(), 'submittable' => (bool) $docType->is_submittable,
                'module' => SidebarLayout::label((string) $docType->module), 'totalField' => $docType->total_field],
            'document' => $document ? [
                'id' => (int) $document->getKey(),
                'title' => $document->title(),
                'subtitle' => $this->subtitle($docType, $document),
                'status' => $status ? ['label' => $status->label(), 'color' => $status->color()] : null,
                'amendedFrom' => $document->amended_from ? Document::for($docType)->newQuery()->whereKey($document->amended_from)->value('name') : null,
            ] : null,
            'layout' => $layout,
            'values' => $values,
            'labels' => $this->labels($docType, $values),
            'editable' => $document ? $this->editable($docType, $user, $document) : true,
            'steps' => $document ? array_filter([
                'submit' => $docType->is_submittable && $status === DocStatus::Draft && $can(PermissionType::Submit) ? [
                    'label' => __('Submit'), 'confirm' => __('Submit :doctype :name?', $what()),
                    'detail' => __('After submitting, it can\'t be changed. To correct it later, you cancel it and amend it.'),
                ] : null,
                'cancel' => $docType->is_submittable && $status === DocStatus::Submitted && $can(PermissionType::Cancel) ? [
                    'label' => __('Cancel'), 'confirm' => __('Cancel :doctype :name?', $what()), 'yes' => __('Yes, cancel it'),
                    'detail' => __('Cancelling reverses what this document posted. The document is kept, marked as cancelled, and can be amended into a corrected copy.'),
                ] : null,
                'amend' => $docType->is_submittable && $status === DocStatus::Cancelled && $can(PermissionType::Create) ? ['label' => __('Amend')] : null,
                'delete' => $isDraft && $can(PermissionType::Delete) ? ['label' => __('Delete'), 'confirm' => __('Delete :doctype :name?', $what())] : null,
            ]) : [],
            'actions' => $document ? collect($docType->controllerInstance()->actions())
                ->filter(fn (DocumentAction $a) => ($a->visible)($document, $user))
                ->map(fn (DocumentAction $a) => [
                    'name' => $a->name,
                    'label' => $a->label,
                    'icon' => $a->icon,
                    'primary' => $a->primary,
                    'fields' => array_map(fn (Input $input) => $input->toArray([]) + ['value' => $input->default instanceof \Closure ? ($input->default)() : $input->default],
                        $a->form instanceof \Closure ? ($a->form)($document) : $a->form),
                ])->values()->all() : [],
            'extras' => $extras,
            'urls' => [
                'list' => '/next/d/'.$docType->name,
            ],
        ]);
    }

    private function editable(DocType $docType, User $user, Document $document): bool
    {
        return $this->permissions->can($user, $docType, PermissionType::Write)
            && (! $docType->is_submittable || $document->docstatus === DocStatus::Draft);
    }

    /** @return list<string> */
    private function hidden(User $user, DocType $docType): array
    {
        return app(UserFormPreferences::class)->hiddenFields($user, $docType);
    }

    private function url(DocType $docType, Document $document): string
    {
        return '/next/d/'.$docType->name.'/'.$document->getKey();
    }

    /** The record and its rows as the inputs take them. */
    private function values(DocType $docType, Document $document): array
    {
        $values = $document->attributesToArray();
        foreach ($docType->tableFields() as $table) {
            $values[$table->fieldname] = $this->documents->rows($document, $table->fieldname)->map->attributesToArray()->all();
        }
        $values['_translations'] = (object) app(DataTranslations::class)->for($docType, (int) $document->getKey());

        return $this->forScreen($docType, $values);
    }

    /** Dates as yyyy-mm-dd, date-times for the browser's picker, ticks as true/false; passwords are never sent. */
    private function forScreen(DocType $docType, array $values): array
    {
        $out = [];
        foreach (['id', 'name', 'naming_pattern', '_translations'] as $key) {
            array_key_exists($key, $values) && $out[$key] = $values[$key];
        }
        foreach ($docType->dataFields() as $field) {
            $out[$field->fieldname] = $this->valueForScreen($field, $values[$field->fieldname] ?? null);
        }
        foreach ($docType->tableFields() as $table) {
            $child = $docType->childDocType($table);
            $out[$table->fieldname] = array_map(fn (array $row) => ['id' => $row['id'] ?? null]
                + $child->dataFields()->mapWithKeys(fn (DocField $f) => [$f->fieldname => $this->valueForScreen($f, $row[$f->fieldname] ?? null)])->all(),
                array_values((array) ($values[$table->fieldname] ?? [])));
        }

        return $out;
    }

    private function valueForScreen(DocField $field, mixed $value): mixed
    {
        return match ($field->fieldtype) {
            FieldType::Password => null,
            FieldType::Check => (bool) $value,
            FieldType::Date => $value instanceof CarbonInterface ? $value->toDateString() : ($value === null || $value === '' ? null : substr((string) $value, 0, 10)),
            FieldType::Datetime => $value === null || $value === '' ? null : Carbon::parse($value)->format('Y-m-d\TH:i'),
            default => $value instanceof \BackedEnum ? $value->value : $value,
        };
    }

    /** What the form sends, as DocumentService takes it: empty inputs are empty, date-times get their seconds back. */
    private function fromScreen(DocType $docType, array $values): array
    {
        $convert = function (DocField $field, mixed $value) {
            if ($value === '') {
                return null;
            }

            return match ($field->fieldtype) {
                FieldType::Check => filter_var($value, FILTER_VALIDATE_BOOL),
                FieldType::Datetime => $value === null ? null : Carbon::parse((string) $value)->format('Y-m-d H:i:s'),
                default => $value,
            };
        };

        foreach ($docType->dataFields() as $field) {
            if (array_key_exists($field->fieldname, $values)) {
                $values[$field->fieldname] = $convert($field, $values[$field->fieldname]);
            }
        }
        foreach ($docType->tableFields() as $table) {
            if (! is_array($values[$table->fieldname] ?? null)) {
                continue;
            }
            $child = $docType->childDocType($table);
            $values[$table->fieldname] = array_map(function ($row) use ($child, $convert) {
                $row = (array) $row;
                foreach ($child->dataFields() as $f) {
                    array_key_exists($f->fieldname, $row) && $row[$f->fieldname] = $convert($f, $row[$f->fieldname]);
                }

                return $row;
            }, array_values($values[$table->fieldname]));
        }

        return $values;
    }

    /**
     * The chosen records' titles, so link inputs show names, not ids: "field" => [id => title], and "table.field" for rows.
     *
     * @return array<string, array<string, string>>
     */
    private function labels(DocType $docType, array $values): array
    {
        $labels = [];
        $add = function (string $key, DocField $field, mixed $id) use (&$labels) {
            if (filled($id) && ! isset($labels[$key][(string) $id])) {
                $labels[$key][(string) $id] = (string) (app(LinkOptions::class)->label((string) $field->linkTarget(), $id) ?? $id);
            }
        };
        foreach ($docType->dataFields()->where('fieldtype', FieldType::Link) as $field) {
            $add($field->fieldname, $field, $values[$field->fieldname] ?? null);
        }
        foreach ($docType->tableFields() as $table) {
            foreach ($docType->childDocType($table)->dataFields()->where('fieldtype', FieldType::Link) as $field) {
                foreach ((array) ($values[$table->fieldname] ?? []) as $row) {
                    $add($table->fieldname.'.'.$field->fieldname, $field, $row[$field->fieldname] ?? null);
                }
            }
        }

        return $labels;
    }
}
