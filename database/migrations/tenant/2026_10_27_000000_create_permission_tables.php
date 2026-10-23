<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Users and permissions (spec §4.11): roles with per-doc-type permissions,
 * record restrictions (e.g. only these branches), branches (spec §4.1) and
 * the security log (spec §4.9).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('branches', function (Blueprint $table) {
            $table->id();
            $table->string('branch_name', 140)->unique();
            $table->foreignId('company_id')->index()->constrained('companies');
            $table->timestamps();
        });

        Schema::create('roles', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100)->unique();
            $table->text('description')->nullable();
            $table->timestamps();
        });

        Schema::create('role_user', function (Blueprint $table) {
            $table->foreignId('role_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->primary(['role_id', 'user_id']);
            $table->index('user_id');
        });

        // One row per role and doc type (ERPNext DocPerm).
        Schema::create('role_permissions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('role_id')->constrained()->cascadeOnDelete();
            $table->foreignId('doc_type_id')->constrained()->cascadeOnDelete();
            $table->boolean('can_read')->default(false);
            $table->boolean('can_create')->default(false);
            $table->boolean('can_write')->default(false);
            $table->boolean('can_delete')->default(false);
            $table->boolean('can_submit')->default(false);
            $table->boolean('can_cancel')->default(false);
            $table->boolean('can_backdate')->default(false);
            $table->timestamps();
            $table->unique(['role_id', 'doc_type_id']);
            $table->index('doc_type_id');
        });

        // "This user only sees these branches / companies / warehouses" (ERPNext User Permission).
        Schema::create('user_restrictions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('doc_type_id')->constrained()->cascadeOnDelete(); // e.g. branch
            $table->unsignedBigInteger('value_id');                             // e.g. the Erbil branch
            $table->timestamps();
            $table->unique(['user_id', 'doc_type_id', 'value_id']);
        });

        Schema::create('security_events', function (Blueprint $table) {
            $table->id();
            $table->string('event', 60);
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();         // who did it
            $table->foreignId('subject_user_id')->nullable()->constrained('users')->nullOnDelete(); // who it was about
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->jsonb('details')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['event', 'created_at']);
            $table->index(['user_id', 'created_at']);
            $table->index(['subject_user_id', 'created_at']);
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('security_events');
        Schema::dropIfExists('user_restrictions');
        Schema::dropIfExists('role_permissions');
        Schema::dropIfExists('role_user');
        Schema::dropIfExists('roles');
        Schema::dropIfExists('branches');
    }
};
