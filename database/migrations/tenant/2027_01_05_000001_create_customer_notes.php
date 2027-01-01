<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The Notes tab of a customer's page: notes with files, and private details (sign-ins, API keys) (Aga, 2027-01-01). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_notes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->constrained('customers')->cascadeOnDelete();
            $table->text('body')->nullable();              // empty when the note is only files
            $table->boolean('is_pinned')->default(false);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('edited_at')->nullable();
            $table->timestamps();
            $table->index(['customer_id', 'is_pinned']);
        });

        Schema::create('customer_private_details', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->index()->constrained('customers')->cascadeOnDelete();
            $table->string('kind', 20);
            $table->string('title', 140);
            $table->string('url', 500)->nullable();
            $table->text('username')->nullable();          // encrypted
            $table->text('secret')->nullable();            // encrypted
            $table->text('details')->nullable();           // encrypted
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::table('attachments', function (Blueprint $table) {
            $table->foreignId('customer_note_id')->nullable()->index()->constrained('customer_notes')->cascadeOnDelete();
            $table->foreignId('private_detail_id')->nullable()->index()->constrained('customer_private_details')->cascadeOnDelete(); // its file is encrypted
        });

        Schema::table('roles', fn (Blueprint $table) => $table->boolean('can_see_private')->default(false));
    }

    public function down(): void
    {
        Schema::table('roles', fn (Blueprint $table) => $table->dropColumn('can_see_private'));
        Schema::table('attachments', fn (Blueprint $table) => $table->dropColumn(['customer_note_id', 'private_detail_id']));
        Schema::dropIfExists('customer_private_details');
        Schema::dropIfExists('customer_notes');
    }
};
