<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** "Who delivers?" on a sales invoice (Aga, 2027-01-02): the van that takes the goods; empty, the customer collects. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales_invoices', function (Blueprint $table) {
            $table->foreignId('delivery_van_id')->nullable()->index()->constrained('warehouses');
        });
    }

    public function down(): void
    {
        Schema::table('sales_invoices', function (Blueprint $table) {
            $table->dropConstrainedForeignId('delivery_van_id');
        });
    }
};
