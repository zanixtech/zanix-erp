<?php

namespace App\Http\Controllers\Next\Settings;

use App\Frontend\ReactUrl;
use App\Models\DocType;
use App\Models\Webhook;
use App\Models\WebhookDelivery;
use App\Notices\Notice;
use App\Webhooks\UrlGuard;
use App\Webhooks\WebhookPing;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** Settings → Webhooks (spec §4.13): where to tell other systems that documents changed. Administrators only. */
final class WebhooksController
{
    /** Deliveries shown on a webhook's page, newest first. */
    private const DELIVERIES = 50;

    public function index(): Response
    {
        $labels = Webhook::eventLabels();

        return Inertia::render('Settings/Webhooks/Index', [
            'webhooks' => Webhook::query()->with('docType')->orderBy('name')->get()->map(fn (Webhook $w) => [
                'id' => $w->id,
                'name' => $w->name,
                'url' => $w->url,
                'docType' => $w->docType?->displayLabel(),
                'events' => array_map(fn ($e) => $labels[$e] ?? $e, $w->events ?? []),
                'active' => (bool) $w->is_active,
                'editUrl' => ReactUrl::to("settings/webhooks/{$w->id}/edit", absolute: false),
            ])->all(),
            'createUrl' => ReactUrl::to('settings/webhooks/create', absolute: false),
        ]);
    }

    public function create(): Response
    {
        return $this->form(null);
    }

    public function edit(string $subdomain, int $id): Response
    {
        return $this->form(Webhook::query()->findOrFail($id));
    }

    public function store(Request $request): RedirectResponse
    {
        $webhook = Webhook::query()->create($this->input($request) + ['secret' => Str::random(48)]);
        Notice::success(__('Saved.'))->send();

        return redirect(ReactUrl::to("settings/webhooks/{$webhook->id}/edit", absolute: false)); // shows the secret
    }

    public function update(Request $request, string $subdomain, int $id): RedirectResponse
    {
        Webhook::query()->findOrFail($id)->update($this->input($request));
        Notice::success(__('Saved.'))->send();

        return back();
    }

    public function destroy(string $subdomain, int $id): RedirectResponse
    {
        Webhook::query()->findOrFail($id)->delete();
        Notice::success(__('Deleted.'))->send();

        return redirect(ReactUrl::to('settings/webhooks', absolute: false));
    }

    public function test(WebhookPing $ping, string $subdomain, int $id): RedirectResponse
    {
        $ping->send(Webhook::query()->findOrFail($id))->send();

        return back();
    }

    public function retry(string $subdomain, int $id, int $delivery): RedirectResponse
    {
        $row = WebhookDelivery::query()->where('webhook_id', $id)->findOrFail($delivery);
        abort_unless($row->status === 'failed', 409, __('Only failed deliveries can be tried again.'));
        $row->retry()->send();

        return back();
    }

    private function form(?Webhook $webhook): Response
    {
        return Inertia::render('Settings/Webhooks/Form', [
            'webhook' => $webhook ? [
                'id' => $webhook->id,
                'name' => $webhook->name,
                'url' => $webhook->url,
                'doc_type_id' => $webhook->doc_type_id ? (string) $webhook->doc_type_id : '',
                'is_active' => (bool) $webhook->is_active,
                'events' => $webhook->events ?? [],
            ] : null,
            'secret' => $webhook?->secret,
            'deliveries' => $webhook ? $webhook->deliveries()->latest('id')->limit(self::DELIVERIES)->get()->map(fn (WebhookDelivery $d) => [
                'id' => $d->id,
                'when' => $d->created_at?->timezone(config('app.timezone'))->format('Y-m-d H:i'),
                'event' => $d->event,
                'document' => isset($d->payload['doctype']) ? $d->payload['doctype'].' #'.$d->payload['id'] : null,
                'status' => $d->status,
                'code' => $d->response_code,
                'attempts' => $d->attempts,
                'error' => $d->error,
                'retryUrl' => $d->status === 'failed' ? ReactUrl::to("settings/webhooks/{$webhook->id}/deliveries/{$d->id}/retry", absolute: false) : null,
            ])->all() : [],
            'events' => collect(Webhook::eventLabels())->map(fn ($label, $value) => ['value' => $value, 'label' => $label])->values()->all(),
            'docTypes' => DocType::query()->where('is_child', false)->orderBy('id')->get()->map(fn (DocType $d) => ['value' => (string) $d->id, 'label' => $d->displayLabel()])->values()->all(),
            'saveUrl' => ReactUrl::to($webhook ? "settings/webhooks/{$webhook->id}" : 'settings/webhooks', absolute: false),
            'testUrl' => $webhook ? ReactUrl::to("settings/webhooks/{$webhook->id}/test", absolute: false) : null,
            'listUrl' => ReactUrl::to('settings/webhooks', absolute: false),
        ]);
    }

    /** @return array<string, mixed> */
    private function input(Request $request): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'url' => ['required', 'url', 'max:500', function (string $attribute, mixed $value, Closure $fail) {
                if ($problem = app(UrlGuard::class)->problem((string) $value)) {
                    $fail($problem);
                }
            }],
            'doc_type_id' => ['nullable', 'integer', Rule::exists('doc_types', 'id')->where('is_child', false)],
            'is_active' => ['boolean'],
            'events' => ['required', 'array', 'min:1'], 'events.*' => [Rule::in(Webhook::EVENTS)],
        ], ['events.required' => __('Choose at least one event to send.'), 'events.min' => __('Choose at least one event to send.')],
            ['name' => __('Name'), 'url' => __('Address (URL)')]);

        return ['events' => array_values(array_unique($data['events']))] + $data + ['doc_type_id' => null, 'is_active' => false];
    }
}
