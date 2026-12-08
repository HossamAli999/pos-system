<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up()
    {
        Schema::create('currency_exchange_rates', function (Blueprint $table) {
            $table->increments('id');
            $table->integer('business_id')->unsigned();
            $table->foreign('business_id', 'cer_business_fk')->references('id')->on('business')->onDelete('cascade');

            $table->integer('currency_id')->unsigned();
            $table->foreign('currency_id', 'cer_currency_fk')->references('id')->on('currencies')->onDelete('cascade');

            // Units of business base currency per 1 unit of currency_id.
            $table->decimal('rate', 20, 6);
            $table->date('effective_date');

            $table->integer('created_by')->unsigned()->nullable();
            $table->foreign('created_by', 'cer_created_by_fk')->references('id')->on('users')->onDelete('set null');

            $table->timestamps();

            $table->unique(['business_id', 'currency_id', 'effective_date'], 'cer_unique');
        });
    }

    public function down()
    {
        Schema::dropIfExists('currency_exchange_rates');
    }
};
