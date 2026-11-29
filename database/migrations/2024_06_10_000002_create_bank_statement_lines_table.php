<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up()
    {
        Schema::create('bank_statement_lines', function (Blueprint $table) {
            $table->increments('id');

            $table->integer('bank_statement_import_id')->unsigned();
            $table->foreign('bank_statement_import_id', 'bsl_import_fk')->references('id')->on('bank_statement_imports')->onDelete('cascade');

            $table->date('transaction_date');
            $table->string('description')->nullable();
            $table->string('reference_number')->nullable();
            $table->decimal('debit', 22, 4)->default(0);
            $table->decimal('credit', 22, 4)->default(0);

            $table->integer('matched_account_transaction_id')->unsigned()->nullable();
            $table->foreign('matched_account_transaction_id', 'bsl_txn_fk')->references('id')->on('account_transactions')->onDelete('set null');

            $table->enum('match_status', ['unmatched', 'auto_matched', 'manual_matched', 'ignored'])->default('unmatched');

            $table->integer('matched_by')->unsigned()->nullable();
            $table->foreign('matched_by', 'bsl_matched_by_fk')->references('id')->on('users')->onDelete('set null');
            $table->timestamp('matched_at')->nullable();

            $table->timestamps();
        });
    }

    public function down()
    {
        Schema::dropIfExists('bank_statement_lines');
    }
};
