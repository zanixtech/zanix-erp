<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Metadata core (spec §4.2): document types, their fields (standard and
 * custom), naming series, field defaults and per-user hidden fields.
 * Mirrors ERPNext's DocType / DocField / Custom Field / Series so ERPNext
 * data maps cleanly (spec §9.4).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('doc_types', function (Blueprint $table) {
            $table->id();
            $table->string('name', 64)->unique();           // e.g. "company"; used in URLs
            $table->string('table_name', 64)->unique();
            $table->string('module', 64)->index();
            $table->jsonb('label');                         // {"en": "Company", "ckb": "...", "ar": "..."}
            $table->string('naming_rule', 20);              // see App\Metadata\NamingRule
            $table->string('title_field', 64)->nullable();
            $table->string('date_field', 64)->nullable();   // date used by naming series
            $table->boolean('is_company_scoped')->default(false);
            $table->boolean('allow_custom_fields')->default(true);
            $table->timestamps();
        });

        Schema::create('doc_fields', function (Blueprint $table) {
            $table->id();
            $table->foreignId('doc_type_id')->constrained()->cascadeOnDelete();
            $table->string('fieldname', 64);
            $table->string('fieldtype', 20);                // see App\Metadata\FieldType
            $table->jsonb('label');
            $table->jsonb('description')->nullable();
            $table->text('options')->nullable();            // select: one option per line; link: target doc type
            $table->unsignedSmallInteger('length')->nullable();
            $table->text('default_value')->nullable();
            $table->boolean('is_custom')->default(false)->index();
            $table->boolean('is_required')->default(false);
            $table->boolean('is_unique')->default(false);
            $table->boolean('is_indexed')->default(false);
            $table->boolean('is_read_only')->default(false);
            $table->boolean('is_hidden')->default(false);   // hidden for everyone (optional fields only)
            $table->boolean('is_archived')->default(false); // removed custom field; column and data kept
            $table->boolean('in_list_view')->default(false);
            $table->boolean('in_filter')->default(false);
            $table->boolean('in_search')->default(false);
            $table->unsignedInteger('position')->default(0);
            // Properties of a standard field the customer changed (ERPNext "Property Setter");
            // syncing the code definition leaves these alone.
            $table->jsonb('customized')->default('[]');
            $table->timestamps();

            $table->unique(['doc_type_id', 'fieldname']);
            $table->index(['doc_type_id', 'position']);
        });

        Schema::create('naming_series', function (Blueprint $table) {
            $table->id();
            $table->foreignId('doc_type_id')->constrained()->cascadeOnDelete();
            $table->foreignId('company_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('pattern', 140);                 // ERPNext syntax, e.g. "INV-.YYYY.-.####"
            $table->boolean('is_default')->default(false);
            $table->timestamps();

            $table->unique(['doc_type_id', 'company_id', 'pattern']);
        });

        // Current number per resolved prefix, e.g. "INV-2026-" => 41 (ERPNext tabSeries).
        Schema::create('naming_series_counters', function (Blueprint $table) {
            $table->string('prefix', 140)->primary();
            $table->unsignedBigInteger('current')->default(0);
        });

        Schema::create('field_defaults', function (Blueprint $table) {
            $table->id();
            $table->foreignId('doc_type_id')->constrained()->cascadeOnDelete();
            $table->string('fieldname', 64);
            $table->string('scope', 10);                    // user | role | company
            $table->unsignedBigInteger('scope_id');
            $table->text('value')->nullable();
            $table->timestamps();

            $table->unique(['doc_type_id', 'fieldname', 'scope', 'scope_id']);
            $table->index(['scope', 'scope_id']);
        });

        Schema::create('user_hidden_fields', function (Blueprint $table) {
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('doc_type_id')->constrained()->cascadeOnDelete();
            $table->string('fieldname', 64);
            $table->primary(['user_id', 'doc_type_id', 'fieldname']);
        });

        Schema::table('users', function (Blueprint $table) {
            $table->foreignId('default_company_id')->nullable()->after('locale')->constrained('companies')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('users', fn (Blueprint $table) => $table->dropConstrainedForeignId('default_company_id'));
        Schema::dropIfExists('user_hidden_fields');
        Schema::dropIfExists('field_defaults');
        Schema::dropIfExists('naming_series_counters');
        Schema::dropIfExists('naming_series');
        Schema::dropIfExists('doc_fields');
        Schema::dropIfExists('doc_types');
    }
};
