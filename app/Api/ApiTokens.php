<?php

namespace App\Api;

use App\Models\User;
use App\Notices\Notice;
use App\Permissions\SecurityLog;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;

/** A user's personal API tokens (spec §4.13): they act as the user, with the user's permissions. Created and revoked tokens are logged. */
final class ApiTokens
{
    public function __construct(private readonly SecurityLog $log) {}

    /** @return array<string, string> */
    public static function expiries(): array
    {
        return ['30' => __('In 30 days'), '90' => __('In 90 days'), '365' => __('In a year'), 'never' => __('Never')];
    }

    /** @return Collection<int, PersonalAccessToken> newest first */
    public function of(User $user): Collection
    {
        return PersonalAccessToken::query()->where('tokenable_type', User::class)->where('tokenable_id', $user->id)->latest('id')->get();
    }

    /**
     * @return string the token, shown to the user only this once
     *
     * @throws ValidationException
     */
    public function create(User $user, string $name, string $expires): string
    {
        Validator::make(['name' => $name, 'expires' => $expires], [
            'name' => ['required', 'string', 'max:100'],
            'expires' => ['required', Rule::in(array_keys(self::expiries()))],
        ], [], ['name' => __('Name'), 'expires' => __('Expires')])->validate();

        $token = $user->createToken($name, ['*'], $expires === 'never' ? null : now()->addDays((int) $expires));
        $this->log->record(SecurityLog::API_TOKEN_CREATED, ['token' => $name, 'expires' => $expires], $user);

        return $token->plainTextToken;
    }

    public function revoke(User $user, PersonalAccessToken $token): Notice
    {
        abort_unless($token->tokenable_type === User::class && (int) $token->tokenable_id === $user->id, 404);
        $token->delete();
        $this->log->record(SecurityLog::API_TOKEN_REVOKED, ['token' => $token->name], $user);

        return Notice::success(__('Token ":name" revoked.', ['name' => $token->name]));
    }
}
