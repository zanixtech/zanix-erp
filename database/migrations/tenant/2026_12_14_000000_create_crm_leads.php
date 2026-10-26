<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** CRM (spec §6.7): leads in a pipeline, their follow-ups, and the customer each becomes. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('leads', function (Blueprint $table) {
            $table->id();
            $table->string('name', 140)->unique();
            $table->string('lead_name', 140)->index();
            $table->string('organisation', 140)->nullable()->index();
            $table->string('phone', 40)->nullable()->index();
            $table->string('email', 190)->nullable()->index();
            $table->string('source', 40)->nullable()->index();
            $table->string('stage', 30)->default('New')->index();
            $table->foreignId('company_id')->index()->constrained('companies');
            $table->foreignId('owner_id')->nullable()->index()->constrained('users');
            $table->string('owner', 140)->nullable()->index();
            $table->decimal('expected_value', 21, 3)->nullable();
            $table->date('next_follow_up')->nullable()->index();
            $table->string('follow_up_note', 255)->nullable();
            $table->string('lost_reason', 255)->nullable();
            $table->foreignId('customer_id')->nullable()->index()->constrained('customers');
            $table->timestamp('converted_at')->nullable();
            $table->date('reminded_for')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
        });

        Schema::create('lead_follow_ups', function (Blueprint $table) {
            $table->id();
            $table->string('parent_type', 64);
            $table->unsignedBigInteger('parent_id');
            $table->string('parent_field', 64);
            $table->unsignedInteger('idx');
            $table->timestamp('happened_at');
            $table->string('note', 500);
            $table->string('stage', 30)->nullable();
            $table->string('by_user', 140)->nullable();
            $table->timestamps();
            $table->index(['parent_type', 'parent_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lead_follow_ups');
        Schema::dropIfExists('leads');
    }
};
