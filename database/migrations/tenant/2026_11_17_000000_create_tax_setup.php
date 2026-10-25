<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Tax setup (spec §6.1): per company on/off, templates, item and item-group rates, withholding categories. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->boolean('taxes_enabled')->default(false);
        });

        Schema::create('tax_templates', function (Blueprint $table) {
            $table->id();
            $table->string('template_name', 140)->index();
            $table->foreignId('company_id')->index()->constrained();
            $table->string('tax_type', 20)->index(); // Sales or Purchase
            $table->boolean('is_default')->default(false)->index();
            $table->boolean('is_enabled')->default(true)->index();
            $table->timestamps();
            $table->unique(['company_id', 'template_name']);
        });

        Schema::create('tax_template_rows', function (Blueprint $table) {
            $table->id();
            $table->string('parent_type', 64);
            $table->unsignedBigInteger('parent_id');
            $table->string('parent_field', 64);
            $table->unsignedInteger('idx');
            $table->foreignId('account_id')->index()->constrained('accounts');
            $table->decimal('rate', 21, 9);
            $table->string('description', 140)->nullable();
            $table->boolean('included_in_price')->default(false);
            $table->timestamps();
            $table->index(['parent_type', 'parent_id']);
        });

        Schema::create('item_tax_templates', function (Blueprint $table) {
            $table->id();
            $table->string('template_name', 140)->index();
            $table->foreignId('company_id')->index()->constrained();
            $table->timestamps();
            $table->unique(['company_id', 'template_name']);
        });

        Schema::create('item_tax_template_rows', function (Blueprint $table) {
            $table->id();
            $table->string('parent_type', 64);
            $table->unsignedBigInteger('parent_id');
            $table->string('parent_field', 64);
            $table->unsignedInteger('idx');
            $table->foreignId('account_id')->index()->constrained('accounts');
            $table->decimal('rate', 21, 9);
            $table->timestamps();
            $table->index(['parent_type', 'parent_id']);
        });

        // An item or item group points to its item tax template per company.
        Schema::create('item_taxes', function (Blueprint $table) {
            $table->id();
            $table->string('parent_type', 64);
            $table->unsignedBigInteger('parent_id');
            $table->string('parent_field', 64);
            $table->unsignedInteger('idx');
            $table->foreignId('item_tax_template_id')->index()->constrained('item_tax_templates');
            $table->timestamps();
            $table->index(['parent_type', 'parent_id']);
        });

        Schema::create('tax_withholding_categories', function (Blueprint $table) {
            $table->id();
            $table->string('category_name', 140)->index();
            $table->foreignId('company_id')->index()->constrained();
            $table->decimal('rate', 21, 9);
            $table->foreignId('account_id')->index()->constrained('accounts');
            $table->timestamps();
            $table->unique(['company_id', 'category_name']);
        });

        foreach (['customers', 'suppliers'] as $parties) {
            Schema::table($parties, function (Blueprint $table) {
                $table->foreignId('tax_withholding_category_id')->nullable()->index()->constrained('tax_withholding_categories');
            });
        }
    }

    public function down(): void
    {
        foreach (['customers', 'suppliers'] as $parties) {
            Schema::table($parties, fn (Blueprint $table) => $table->dropConstrainedForeignId('tax_withholding_category_id'));
        }
        foreach (['tax_withholding_categories', 'item_taxes', 'item_tax_template_rows', 'item_tax_templates', 'tax_template_rows', 'tax_templates'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::table('companies', fn (Blueprint $table) => $table->dropColumn('taxes_enabled'));
    }
};
