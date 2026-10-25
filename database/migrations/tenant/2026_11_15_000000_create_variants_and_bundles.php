<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Item variants from user-defined attributes, and product bundles (spec §6.2). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('item_attributes', function (Blueprint $table) {
            $table->id();
            $table->string('attribute_name', 140)->unique();
            $table->timestamps();
        });

        Schema::create('item_attribute_values', function (Blueprint $table) {
            $table->id();
            $table->string('parent_type', 64);
            $table->unsignedBigInteger('parent_id');
            $table->string('parent_field', 64);
            $table->unsignedInteger('idx');
            $table->string('attribute_value', 140);
            $table->string('abbreviation', 20);
            $table->timestamps();
            $table->index(['parent_type', 'parent_id']);
        });

        Schema::table('items', function (Blueprint $table) {
            $table->boolean('has_variants')->default(false)->index();
            $table->foreignId('variant_of_id')->nullable()->index()->constrained('items');
        });

        Schema::create('item_variant_attributes', function (Blueprint $table) {
            $table->id();
            $table->string('parent_type', 64);
            $table->unsignedBigInteger('parent_id');
            $table->string('parent_field', 64);
            $table->unsignedInteger('idx');
            $table->foreignId('attribute_id')->index()->constrained('item_attributes');
            $table->string('attribute_value', 500)->nullable();
            $table->timestamps();
            $table->index(['parent_type', 'parent_id']);
        });

        Schema::create('product_bundles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('item_id')->unique()->constrained('items');
            $table->string('bundle_name', 140)->nullable()->index();
            $table->boolean('is_enabled')->default(true)->index();
            $table->timestamps();
        });

        Schema::create('product_bundle_items', function (Blueprint $table) {
            $table->id();
            $table->string('parent_type', 64);
            $table->unsignedBigInteger('parent_id');
            $table->string('parent_field', 64);
            $table->unsignedInteger('idx');
            $table->foreignId('item_id')->index()->constrained('items');
            $table->decimal('qty', 21, 9);
            $table->timestamps();
            $table->index(['parent_type', 'parent_id']);
        });
    }

    public function down(): void
    {
        foreach (['product_bundle_items', 'product_bundles', 'item_variant_attributes'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::table('items', function (Blueprint $table) {
            $table->dropConstrainedForeignId('variant_of_id');
            $table->dropColumn('has_variants');
        });
        Schema::dropIfExists('item_attribute_values');
        Schema::dropIfExists('item_attributes');
    }
};
