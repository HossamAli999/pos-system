<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A disposal now posts a journal entry: the asset leaves the books at cost,
 * its accumulated depreciation is cleared, the proceeds land in the account
 * chosen on the form and the difference goes to gain/loss on disposal.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('fixed_assets', function (Blueprint $table) {
            $table->integer('disposal_account_id')->unsigned()->nullable()->after('disposed_amount');
            $table->foreign('disposal_account_id', 'fa_disposal_account_fk')->references('id')->on('chart_of_accounts')->onDelete('set null');
            $table->integer('disposal_journal_entry_id')->unsigned()->nullable()->after('disposal_account_id');
            $table->foreign('disposal_journal_entry_id', 'fa_disposal_je_fk')->references('id')->on('journal_entries')->onDelete('set null');
        });
    }

    public function down(): void
    {
        Schema::table('fixed_assets', function (Blueprint $table) {
            $table->dropForeign('fa_disposal_account_fk');
            $table->dropForeign('fa_disposal_je_fk');
            $table->dropColumn(['disposal_account_id', 'disposal_journal_entry_id']);
        });
    }
};
