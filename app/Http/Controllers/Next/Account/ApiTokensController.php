<?php

namespace App\Http\Controllers\Next\Account;

use App\Api\ApiTokens;
use App\Frontend\ReactUrl;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Laravel\Sanctum\PersonalAccessToken;

/** Personal API tokens (spec §4.13), and this company's API documentation. */
final class ApiTokensController
{
    private const NEW_TOKEN = 'zanix.new_api_token';

    public function index(Request $request, ApiTokens $tokens): Response
    {
        return Inertia::render('Account/ApiTokens', [
            // Shown once, right after it is made.
            'newToken' => $request->session()->get(self::NEW_TOKEN),
            'apiUrl' => url('/api/v1'),
            'docsUrl' => ReactUrl::to('api-docs', absolute: false),
            'expiries' => collect(ApiTokens::expiries())->map(fn ($label, $value) => ['value' => (string) $value, 'label' => $label])->values()->all(),
            'tokens' => $tokens->of($request->user())->map(fn (PersonalAccessToken $t) => [
                'id' => $t->id,
                'name' => $t->name,
                'created' => $t->created_at?->format('Y-m-d H:i'),
                'lastUsed' => $t->last_used_at?->diffForHumans(),
                'expires' => $t->expires_at?->toDateString(),
                'revokeUrl' => ReactUrl::to("api-tokens/{$t->id}", absolute: false),
            ])->all(),
            'createUrl' => ReactUrl::to('api-tokens', absolute: false),
        ]);
    }

    public function create(Request $request, ApiTokens $tokens): RedirectResponse
    {
        $plain = $tokens->create($request->user(), $request->string('name')->toString(), $request->string('expires')->toString());
        $request->session()->flash(self::NEW_TOKEN, $plain);

        return back();
    }

    public function revoke(Request $request, ApiTokens $tokens, string $subdomain, int $id): RedirectResponse
    {
        $tokens->revoke($request->user(), PersonalAccessToken::query()->findOrFail($id))->send();

        return back();
    }

    public function docs(): Response
    {
        return Inertia::render('Account/ApiDocs', [
            'specUrl' => route('zanix.openapi', ['subdomain' => tenant()->subdomain()]),
            'tokensUrl' => ReactUrl::to('api-tokens', absolute: false),
        ]);
    }
}
