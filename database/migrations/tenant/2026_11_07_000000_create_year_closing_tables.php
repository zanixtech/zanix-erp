<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Partners with their shares, and year closing (spec §6.1). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->string('chart_template', 60)->nullable();
            $table->foreignId('retained_earnings_account_id')->nullable()->index()->constrained('accounts')->nullOnDelete();
        });

        Schema::table('fiscal_years', function (Blueprint $table) {
            $table->timestamp('closing_reminded_at')->nullable();
        });

        // Companies set up before this release: recognise their chart by its retained earnings account.
        foreach (['standard' => ['3300', 'Retained Earnings'], 'iraqi_unified' => ['2631', 'الفائض المتراكم']] as $template => [$number, $name]) {
            foreach (DB::table('accounts')->where(['account_number' => $number, 'account_name' => $name])->get(['id', 'company_id']) as $account) {
                DB::table('companies')->where('id', $account->company_id)->whereNull('chart_template')
                    ->update(['chart_template' => $template, 'retained_earnings_account_id' => $account->id]);
            }
        }

        Schema::create('partners', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->index()->constrained();
            $table->string('partner_name', 140)->index();
            $table->decimal('share_percent', 21, 9);
            $table->foreignId('capital_account_id')->nullable()->index()->constrained('accounts');
            $table->foreignId('withdrawal_account_id')->nullable()->index()->constrained('accounts');
            $table->boolean('is_enabled')->default(true)->index();
            $table->timestamps();
            $table->unique(['company_id', 'partner_name']);
        });

        Schema::create('year_closings', function (Blueprint $table) {
            $table->id();
            $table->string('name', 140)->unique();
            $table->foreignId('company_id')->index()->constrained();
            $table->foreignId('fiscal_year_id')->index()->constrained();
            $table->date('posting_date')->index();
            $table->foreignId('closing_account_id')->nullable()->index()->constrained('accounts');
            $table->boolean('split_among_partners')->default(false);
            $table->decimal('net_profit', 21, 3)->default(0);
            $table->text('remarks')->nullable();
            $table->unsignedSmallInteger('docstatus')->default(0)->index();
            $table->foreignId('amended_from')->nullable()->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('year_closings');
        Schema::dropIfExists('partners');
        Schema::table('fiscal_years', fn (Blueprint $table) => $table->dropColumn('closing_reminded_at'));
        Schema::table('companies', function (Blueprint $table) {
            $table->dropConstrainedForeignId('retained_earnings_account_id');
            $table->dropColumn('chart_template');
        });
    }
};
