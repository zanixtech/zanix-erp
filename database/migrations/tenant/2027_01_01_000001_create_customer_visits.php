<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Customer visits (Hunar, 2026-12-28): a rep checks in at a customer's
 * location from the field app and checks out with what came of it. Customers
 * get a location (saved by the first check-in when they have none), and each
 * company sets how close a check-in must be and whether selling, collecting
 * and delivering wait for one.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->decimal('latitude', 9, 6)->nullable();
            $table->decimal('longitude', 9, 6)->nullable();
        });

        Schema::table('companies', function (Blueprint $table) {
            $table->unsignedInteger('visit_distance')->default(50);
            $table->boolean('visit_required')->default(false);
        });

        Schema::create('customer_visits', function (Blueprint $table) {
            $table->id();
            $table->string('name', 140)->unique();
            $table->foreignId('company_id')->index()->constrained('companies');
            $table->foreignId('customer_id')->index()->constrained('customers');
            $table->string('rep', 255)->nullable()->index();
            $table->unsignedBigInteger('rep_id')->nullable()->index();
            $table->timestamp('checkin_at')->nullable()->index();
            $table->decimal('checkin_lat', 9, 6)->nullable();
            $table->decimal('checkin_lng', 9, 6)->nullable();
            $table->decimal('distance', 12, 1)->nullable();
            $table->boolean('saved_location')->default(false);
            $table->boolean('is_failed')->default(false)->index();
            $table->timestamp('checkout_at')->nullable()->index();
            $table->string('outcome', 40)->nullable()->index();
            $table->text('reason')->nullable();
            $table->timestamps();
            $table->index(['rep_id', 'checkout_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_visits');
        Schema::table('companies', fn (Blueprint $table) => $table->dropColumn(['visit_distance', 'visit_required']));
        Schema::table('customers', fn (Blueprint $table) => $table->dropColumn(['latitude', 'longitude']));
    }
};
