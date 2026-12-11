<?php

use App\Selling\Territories;
use Illuminate\Database\Migrations\Migration;

/**
 * Sales documents saved before territories existed (or without one) take their
 * customer's territory, so lists and the Sales by Territory report show it.
 * Nothing to undo: a territory chosen on a document is never replaced.
 */
return new class extends Migration
{
    public function up(): void
    {
        Territories::fillFromCustomers();
    }

    public function down(): void {}
};
