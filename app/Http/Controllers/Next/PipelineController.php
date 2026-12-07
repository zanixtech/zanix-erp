<?php

namespace App\Http\Controllers\Next;

use App\Crm\CrmDocTypes;
use App\Crm\Pipeline;
use App\Documents\DocumentUrls;
use App\Models\DocType;
use App\Models\Document;
use App\Models\User;
use App\Permissions\PermissionDenied;
use App\Permissions\Permissions;
use App\Permissions\PermissionType;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** The leads pipeline (spec §4.12): a column per stage; leads move by dragging or with "Move to". */
final class PipelineController
{
    public function show(Request $request): Response
    {
        $user = $this->user($request);
        $mine = $request->boolean('mine');
        $pipeline = new Pipeline($user);
        $today = now()->toDateString();

        return Inertia::render('Crm/Pipeline', [
            'mine' => $mine,
            'canMove' => $pipeline->canMove(),
            'newUrl' => DocumentUrls::create('lead'),
            'stages' => collect($pipeline->columns($mine))->map(fn ($leads, string $stage) => [
                'stage' => $stage,
                'label' => __($stage),
                'count' => $leads->count(),
                'total' => ($sum = $leads->sum(fn (Document $l) => (float) $l->expected_value)) ? $pipeline->money((string) $sum) : null,
                'leads' => $leads->map(fn (Document $lead) => [
                    'id' => $lead->id,
                    'name' => $lead->lead_name,
                    'organisation' => $lead->organisation,
                    'value' => $lead->expected_value ? $pipeline->money((string) $lead->expected_value) : null,
                    'owner' => $lead->owner,
                    'followUp' => $lead->next_follow_up?->format('Y-m-d'),
                    'due' => $lead->next_follow_up === null ? null : ($lead->next_follow_up->toDateString() < $today ? 'late' : ($lead->next_follow_up->toDateString() === $today ? 'today' : null)),
                    'lostReason' => $lead->stage === 'Lost' ? $lead->lost_reason : null,
                    'url' => DocumentUrls::edit('lead', $lead->id),
                ])->all(),
            ])->values()->all(),
        ]);
    }

    public function move(Request $request, string $subdomain, int $id): RedirectResponse
    {
        $data = $request->validate(['stage' => ['required', 'string'], 'reason' => ['nullable', 'string', 'max:500']]);
        abort_unless(in_array($data['stage'], CrmDocTypes::STAGES, true), 404);
        (new Pipeline($this->user($request)))->move($id, $data['stage'], $data['reason'] ?? null);

        return back();
    }

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();
        try {
            app(Permissions::class)->authorize($user, DocType::named('lead'), PermissionType::Read);
        } catch (PermissionDenied $e) {
            abort(403, $e->getMessage());
        }

        return $user;
    }
}
