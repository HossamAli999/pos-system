<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The cash flow and account book show a running balance per row: a sum of
 * the account's transactions up to that row's date. With only single-column
 * indexes each of those sums read every transaction of the account.
 */
return new class extends Migration
{
    public function up()
    {
        Schema::table('account_transactions', function (Blueprint $table) {
            $table->index(['account_id', 'operation_date'], 'account_transactions_account_date');
        });
    }

    public function down()
    {
        Schema::table('account_transactions', function (Blueprint $table) {
            $table->dropIndex('account_transactions_account_date');
        });
    }
};
