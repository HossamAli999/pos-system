<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up()
    {
        Schema::table('business', function (Blueprint $table) {
            $table->boolean('sell_in_diff_currency')->default(0)->after('p_exchange_rate');
            $table->integer('sell_currency_id')->unsigned()->nullable()->after('sell_in_diff_currency');
            $table->decimal('s_exchange_rate', 20, 6)->default(1)->after('sell_currency_id');
        });
    }

    public function down()
    {
        Schema::table('business', function (Blueprint $table) {
            $table->dropColumn(['sell_in_diff_currency', 'sell_currency_id', 's_exchange_rate']);
        });
    }
};
