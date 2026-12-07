<?php

namespace App\Permissions;

use App\Models\DocType;
use App\Models\Language;
use App\Models\User;
use App\Models\UserRestriction;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Saving a user from the users screen (spec §4.11): the account, its roles
 * and its restrictions in one go, all through UserManager so every change is
 * logged. Used by both interfaces.
 */
final class UserAccounts
{
    public const ACCOUNT_FIELDS = ['name', 'email', 'password', 'locale', 'default_company_id', 'is_admin', 'is_active'];

    public function __construct(private readonly UserManager $users) {}

    /** @return array<string, string> enabled languages, by their own name (spec §4.3) */
    public static function languages(): array
    {
        return Language::enabled()->pluck('native_name', 'code')->all();
    }

    /**
     * @param  array<string, mixed>  $data  account fields, plus roles (ids) and restrictions (doc type name => ids)
     *
     * @throws ValidationException keyed by field
     */
    public function save(?User $user, array $data): User
    {
        return DB::transaction(function () use ($user, $data) {
            $account = collect($data)->only(self::ACCOUNT_FIELDS)->all();
            $user = $user ? $this->users->update($user, $account) : $this->users->create($account);
            $this->users->setRoles($user, array_map('intval', $data['roles'] ?? []));

            foreach ($data['restrictions'] ?? [] as $docType => $ids) {
                if (in_array($docType, Permissions::RESTRICTABLE, true)) {
                    $this->users->setRestrictions($user, DocType::named($docType), array_map('intval', (array) $ids));
                }
            }

            return $user;
        });
    }

    /** @return array<string, list<int>> doc type name => the records this user is limited to */
    public static function restrictions(User $user): array
    {
        return DocType::query()->whereIn('name', Permissions::RESTRICTABLE)->get()
            ->mapWithKeys(fn (DocType $docType) => [$docType->name => UserRestriction::query()
                ->where(['user_id' => $user->id, 'doc_type_id' => $docType->id])->pluck('value_id')->map(fn ($v) => (int) $v)->all()])
            ->all();
    }
}
