<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** ERPNext → Zanix migration (spec §9.4): which ERPNext record became which Zanix record, so a run can continue and later steps find them. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('erpnext_links', function (Blueprint $table) {
            $table->id();
            $table->string('doctype', 140);      // ERPNext doctype, e.g. "Sales Invoice"
            $table->string('erpnext_name', 190); // its name in ERPNext, e.g. "ACC-SINV-2026-00012"
            $table->unsignedBigInteger('zanix_id');
            $table->timestamps();
            $table->unique(['doctype', 'erpnext_name']);
            $table->index(['doctype', 'zanix_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('erpnext_links');
    }
};
