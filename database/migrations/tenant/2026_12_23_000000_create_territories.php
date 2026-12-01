<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Territories (spec §6.3, ERPNext's Territory): a tree of areas such as
 * Erbil › Erbil Zone 1. Customers and leads have one; selling documents
 * keep the one they were made for, so sales can be reported per territory;
 * pricing rules can be limited to one.
 */
return new class extends Migration
{
    /** Tables that get a territory. */
    private const TABLES = ['customers', 'leads', 'quotations', 'sales_orders', 'delivery_notes', 'sales_invoices', 'sales_returns', 'pricing_rules'];

    public function up(): void
    {
        Schema::create('territories', function (Blueprint $table) {
            $table->id();
            $table->string('territory_name', 140)->unique();
            $table->foreignId('parent_territory_id')->nullable()->index()->constrained('territories');
            $table->boolean('is_group')->default(false)->index();
            $table->timestamps();
        });

        foreach (self::TABLES as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->foreignId('territory_id')->nullable()->index()->constrained('territories'));
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->dropConstrainedForeignId('territory_id'));
        }
        Schema::dropIfExists('territories');
    }
};
