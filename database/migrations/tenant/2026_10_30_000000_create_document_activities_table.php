<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The activity log shown at the bottom of every document (spec §4.5): who
 * created, changed (field by field), submitted, cancelled, amended, printed
 * or emailed it, and when. Never updated or deleted by the app.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('document_activities', function (Blueprint $table) {
            $table->id();
            $table->foreignId('doc_type_id')->constrained();
            $table->unsignedBigInteger('document_id');
            $table->string('action', 20);                 // see App\Audit\Activity
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->jsonb('details')->nullable();         // changes, rows, printer, recipient ...
            $table->timestamp('created_at')->useCurrent();
            $table->index(['doc_type_id', 'document_id', 'id']);
            $table->index(['user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('document_activities');
    }
};
