<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up()
    {
        Schema::create('bank_statement_imports', function (Blueprint $table) {
            $table->increments('id');
            $table->integer('business_id')->unsigned();
            $table->foreign('business_id')->references('id')->on('business')->onDelete('cascade');

            $table->integer('account_id')->unsigned();
            $table->foreign('account_id', 'bsi_account_fk')->references('id')->on('accounts')->onDelete('cascade');

            $table->string('original_filename')->nullable();
            $table->integer('total_lines')->unsigned()->default(0);
            $table->integer('matched_lines')->unsigned()->default(0);

            $table->integer('imported_by')->unsigned()->nullable();
            $table->foreign('imported_by', 'bsi_imported_by_fk')->references('id')->on('users')->onDelete('set null');

            $table->timestamps();
        });
    }

    public function down()
    {
        Schema::dropIfExists('bank_statement_imports');
    }
};
