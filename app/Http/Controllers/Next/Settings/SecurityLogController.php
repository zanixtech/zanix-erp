<?php

namespace App\Http\Controllers\Next\Settings;

use App\Frontend\Paged;
use App\Models\SecurityEvent;
use App\Permissions\SecurityLog;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** The security log (spec §4.9): sign-ins and permission changes, newest first. Read-only; administrators only. */
final class SecurityLogController
{
    private const PER_PAGE = 50;

    public function __invoke(Request $request): Response
    {
        $event = $request->validate(['event' => ['nullable', Rule::in(SecurityLog::FILTERABLE)]])['event'] ?? null;
        $page = SecurityEvent::query()->with(['user', 'subjectUser'])
            ->when($event, fn ($q) => $q->where('event', $event))
            ->latest('created_at')->latest('id')
            ->paginate(self::PER_PAGE)->withQueryString();

        return Inertia::render('Settings/SecurityLog', [
            'event' => $event,
            'events' => collect(SecurityLog::FILTERABLE)->map(fn ($e) => ['value' => $e, 'label' => SecurityLog::describe($e)])->all(),
            'log' => Paged::of($page, fn (SecurityEvent $e) => [
                'id' => $e->id,
                'when' => $e->created_at?->timezone(config('app.timezone'))->format('Y-m-d H:i'),
                'what' => SecurityLog::describe($e->event),
                'by' => $e->user?->name,
                'affected' => $e->subjectUser?->name,
                'details' => SecurityLog::summary($e->details),
                'ip' => $e->ip_address,
            ]),
        ]);
    }
}
