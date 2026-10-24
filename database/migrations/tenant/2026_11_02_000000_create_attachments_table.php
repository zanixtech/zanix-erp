<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Files and images attached to any record (spec §4.13). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('attachments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('doc_type_id')->constrained();
            $table->unsignedBigInteger('document_id');
            $table->string('path');                        // on the tenant's private disk
            $table->string('file_name');                   // as uploaded
            $table->string('mime_type', 120);
            $table->unsignedBigInteger('size');            // bytes
            $table->string('role', 20)->nullable();        // e.g. "logo" for a company's logo
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['doc_type_id', 'document_id']);
            $table->index('size');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('attachments');
    }
};
