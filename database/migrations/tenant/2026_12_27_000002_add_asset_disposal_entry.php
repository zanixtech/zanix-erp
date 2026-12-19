<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The journal entry that scrapped an asset: cancelling it brings the asset back. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('assets', fn (Blueprint $table) => $table->foreignId('disposal_entry_id')->nullable()->index()->constrained('journal_entries'));
    }

    public function down(): void
    {
        Schema::table('assets', fn (Blueprint $table) => $table->dropConstrainedForeignId('disposal_entry_id'));
    }
};
