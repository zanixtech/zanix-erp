<?php

namespace App\Inventory;

use App\Metadata\DocumentService;
use App\Models\DocType;
use App\Models\Document;
use App\Models\User;
use App\Permissions\Permissions;
use App\Permissions\PermissionType;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Deleting an item with its variants (Aga, 2026-12-27): all of them or none. An item that any document
 * uses stays, because the history needs it; it can be disabled instead, so new documents don't offer it.
 */
final class ItemDeletion
{
    /** How many used variants a message names. */
    private const NAMED = 5;

    public function __construct(private readonly DocumentService $documents, private readonly ItemUsage $usage) {}

    /** @return int how many variants went with it */
    public function delete(Document $item, User $user): int
    {
        return DB::transaction(function () use ($item, $user) {
            $variants = $this->variants($item);
            if ($why = $this->blocked($item, $variants)) {
                throw ValidationException::withMessages(['id' => $why]);
            }
            foreach ($variants as $variant) {
                $this->documents->delete($variant, $user);
            }
            $this->documents->delete($item, $user);

            return $variants->count();
        });
    }

    /** Turns the item, and its variants with it, off: they stay in the history and are no longer offered. */
    public function disable(Document $item, User $user): Document
    {
        return DB::transaction(function () use ($item, $user) {
            foreach ($this->variants($item)->where('is_enabled', true) as $variant) {
                $this->documents->update($variant, ['is_enabled' => false], $user);
            }

            return $this->documents->update($item, ['is_enabled' => false], $user);
        });
    }

    /**
     * What the form's Delete button asks: with how many variants, or why it can't be and "Disable" instead.
     *
     * @return array{confirm: string, detail?: string, yes?: string, action?: string, blocked?: bool}
     */
    public function dialog(Document $item, User $user): array
    {
        $variants = $this->variants($item);
        if ($why = $this->blocked($item, $variants)) {
            $canDisable = app(Permissions::class)->can($user, DocType::named('item'), PermissionType::Write)
                && ($item->is_enabled || $variants->contains('is_enabled', true));

            return ['confirm' => __(':item can\'t be deleted', ['item' => $item->item_name]), 'blocked' => true]
                + ($canDisable
                    ? ['detail' => $why.' '.__('Disable it instead: it stays in your history, and new documents no longer offer it.'), 'yes' => __('Disable'), 'action' => 'disable']
                    : ['detail' => $why]);
        }

        return $variants->isEmpty()
            ? ['confirm' => __('Delete :doctype :name?', ['doctype' => $item->docType()->displayLabel(), 'name' => $item->title()]), 'detail' => __('Its prices are deleted with it.')]
            : ['confirm' => trans_choice('Delete :item and its :count variant?|Delete :item and its :count variants?', $variants->count(), ['item' => $item->item_name]),
                'detail' => __('Their prices are deleted with them. This can\'t be undone.'), 'yes' => __('Delete all')];
    }

    /** @param  Collection<int, Document>  $variants */
    private function blocked(Document $item, Collection $variants): ?string
    {
        $used = $this->usage->of([(int) $item->getKey(), ...$variants->map(fn (Document $v) => (int) $v->getKey())->all()]);
        if ($used === []) {
            return null;
        }
        if ($variants->isEmpty()) {
            return self::reason($used[(int) $item->getKey()]);
        }

        $names = $variants->keyBy(fn (Document $v) => (int) $v->getKey())->put((int) $item->getKey(), $item);
        $list = collect($used)->take(self::NAMED)->map(fn (array $uses, int $id) => $names[$id]->name.': '.ItemUsage::describe($uses))->implode('; ');

        return count($used) > self::NAMED
            ? __('Nothing is deleted, because some are used (:list; and :count more).', ['list' => $list, 'count' => count($used) - self::NAMED])
            : __('Nothing is deleted, because some are used (:list).', ['list' => $list]);
    }

    /** @param  array<string, int>  $uses */
    public static function reason(array $uses): string
    {
        return __('It is used in: :uses.', ['uses' => ItemUsage::describe($uses)]);
    }

    /** @return Collection<int, Document> */
    private function variants(Document $item): Collection
    {
        return Document::for(DocType::named('item'))->newQuery()->where('variant_of_id', $item->getKey())->orderBy('id')->get()->toBase();
    }
}
