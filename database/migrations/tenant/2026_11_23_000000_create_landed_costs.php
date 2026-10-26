<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Landed costs (spec §6.2): shipping, customs and similar added to the cost of received goods. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('landed_cost_vouchers', function (Blueprint $table) {
            $table->id();
            $table->string('name', 140)->unique();
            $table->foreignId('company_id')->index()->constrained();
            $table->date('posting_date')->index();
            $table->string('distribute_by', 20)->default('Amount');
            $table->decimal('total_charges', 21, 3)->default(0);
            $table->text('remarks')->nullable();
            $table->unsignedSmallInteger('docstatus')->default(0)->index();
            $table->foreignId('amended_from')->nullable()->index();
            $table->timestamps();
        });

        foreach (['landed_cost_receipts', 'landed_cost_charges', 'landed_cost_items'] as $rows) {
            Schema::create($rows, function (Blueprint $table) use ($rows) {
                $table->id();
                $table->string('parent_type', 64);
                $table->unsignedBigInteger('parent_id');
                $table->string('parent_field', 64);
                $table->unsignedInteger('idx');
                match ($rows) {
                    'landed_cost_receipts' => [$table->string('receipt_type', 64), $table->string('receipt_name', 140)->index(), $table->unsignedBigInteger('receipt_id')->nullable()->index()],
                    'landed_cost_charges' => [$table->foreignId('account_id')->index()->constrained('accounts'), $table->string('description', 140)->nullable(), $table->decimal('amount', 21, 3)->nullable()],
                    default => [$table->string('receipt_type', 64)->nullable(), $table->string('receipt_name', 140)->nullable(), $table->unsignedBigInteger('receipt_line_id')->nullable()->index(),
                        $table->foreignId('item_id')->nullable()->index()->constrained('items'), $table->decimal('qty', 21, 6)->nullable(),
                        $table->decimal('amount', 21, 3)->nullable(), $table->decimal('applicable_charges', 21, 3)->nullable()],
                };
                $table->timestamps();
                $table->index(['parent_type', 'parent_id']);
            });
        }
    }

    public function down(): void
    {
        foreach (['landed_cost_items', 'landed_cost_charges', 'landed_cost_receipts', 'landed_cost_vouchers'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
