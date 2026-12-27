<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * "Has Variants" and "Variant Of" move into their own part of the item form, just before the
 * attributes. The metadata sync keeps each company's field order, so existing companies are moved
 * here; a company that arranged this form itself keeps its own order.
 */
return new class extends Migration
{
    private const MOVED = ['has_variants', 'variant_of_id'];

    public function up(): void
    {
        $item = DB::table('doc_types')->where('name', 'item')->value('id');
        $fields = DB::table('doc_fields')->where('doc_type_id', $item)->orderBy('position')->orderBy('id')->get(['id', 'fieldname', 'customized']);
        $arranged = $fields->contains(fn ($f) => in_array('position', (array) json_decode((string) $f->customized, true), true));
        if (! $item || $arranged || ! $fields->contains('fieldname', 'attributes_section') || $fields->contains('fieldname', 'variants_section')) {
            return; // new companies get the order from code
        }

        $moved = $fields->whereIn('fieldname', self::MOVED);
        $order = $fields->reject(fn ($f) => in_array($f->fieldname, self::MOVED, true))
            ->flatMap(fn ($f) => $f->fieldname === 'attributes_section' ? [...$moved, $f] : [$f])->values();
        foreach ($order as $i => $field) {
            DB::table('doc_fields')->where('id', $field->id)->update(['position' => $i + 1]);
        }
    }

    /** The order of a form isn't data to bring back. */
    public function down(): void {}
};
