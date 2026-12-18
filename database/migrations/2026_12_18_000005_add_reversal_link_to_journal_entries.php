<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Ledger entries now follow their documents: an edit or a deletion reverses
 * what was posted, and reversal_of_id ties each reversal to the entry it
 * cancels, so an entry is reversed once and "live" entries are those with
 * no reversal. Returns get their own entry types.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('journal_entries', function (Blueprint $table) {
            $table->integer('reversal_of_id')->unsigned()->nullable()->after('source_id');
            $table->foreign('reversal_of_id', 'je_reversal_of_fk')->references('id')->on('journal_entries')->onDelete('set null');
        });

        DB::statement("ALTER TABLE journal_entries MODIFY entry_type ENUM('sell', 'purchase', 'payment', 'expense', 'payroll', 'stock_adjustment', 'manual', 'opening_balance', 'fixed_asset', 'depreciation', 'fx_revaluation', 'sell_return', 'purchase_return') NOT NULL");
    }

    public function down(): void
    {
        Schema::table('journal_entries', function (Blueprint $table) {
            $table->dropForeign('je_reversal_of_fk');
            $table->dropColumn('reversal_of_id');
        });
    }
};
