<?php

namespace App\Navigation;

use App\Documents\DocumentUrls;
use App\Metadata\LinkOptions;
use App\Models\DocType;
use App\Models\Document;
use App\Models\User;
use App\Permissions\Permissions;
use App\Permissions\PermissionType;

/**
 * The search box on top of every screen (spec §4.13, global search): pages by their name, then customers, items,
 * suppliers and the everyday documents, by what their lists are searched by. Only what the user may open.
 */
final class GlobalSearch
{
    public const DOC_TYPES = ['customer', 'item', 'supplier', 'sales_invoice', 'quotation', 'sales_order', 'purchase_invoice', 'payment_entry'];

    /** Shown of each kind. */
    private const EACH = 5;

    public function __construct(private readonly User $user, private readonly LinkOptions $options, private readonly Permissions $permissions) {}

    /** @return list<array{label: string, items: list<array{label: string, url: string}>}> by kind, those that found something */
    public function find(string $search): array
    {
        $search = trim($search);
        if (mb_strlen($search) < 2) {
            return [];
        }
        $pages = collect(Screens::app($this->user))->filter(fn (Screen $screen) => mb_stripos($screen->label, $search) !== false)
            ->sortBy(fn (Screen $screen) => mb_stripos($screen->label, $search) === 0 ? 0 : 1)->take(self::EACH)
            ->map(fn (Screen $screen) => ['label' => $screen->label, 'url' => $screen->url])->values()->all();
        $found = $pages ? [['label' => __('Pages'), 'items' => $pages]] : [];

        foreach (self::DOC_TYPES as $name) {
            $docType = DocType::byName($name);
            if (! $docType || ! $this->permissions->can($this->user, $docType, PermissionType::Read)) {
                continue;
            }
            $options = $this->options->search($name, $search);
            // Someone limited to a company or a branch finds only its documents.
            $allowed = $options === [] ? [] : $this->permissions->scope(Document::for($docType)->newQuery(), $docType, $this->user)->whereKey(array_keys($options))->pluck('id')->all();
            $options = array_slice(array_intersect_key($options, array_flip($allowed)), 0, self::EACH, true);
            if ($options) {
                $found[] = ['label' => $docType->displayLabel(),
                    'items' => collect($options)->map(fn (string $label, int $id) => ['label' => $label, 'url' => DocumentUrls::edit($name, $id)])->values()->all()];
            }
        }

        return $found;
    }
}
