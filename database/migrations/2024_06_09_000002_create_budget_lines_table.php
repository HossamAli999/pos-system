<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up()
    {
        Schema::create('budget_lines', function (Blueprint $table) {
            $table->increments('id');

            $table->integer('budget_id')->unsigned();
            $table->foreign('budget_id', 'budget_lines_budget_fk')->references('id')->on('budgets')->onDelete('cascade');

            $table->integer('chart_of_account_id')->unsigned();
            $table->foreign('chart_of_account_id', 'budget_lines_coa_fk')->references('id')->on('chart_of_accounts')->onDelete('cascade');

            //Optional cost-center split by HR department (Phase 1) — null means
            //the line applies to the whole business regardless of department.
            $table->integer('department_id')->unsigned()->nullable();
            $table->foreign('department_id', 'budget_lines_dept_fk')->references('id')->on('hr_departments')->onDelete('cascade');

            $table->integer('period_month');
            $table->decimal('budgeted_amount', 22, 4)->default(0);

            $table->timestamps();

            $table->unique(['budget_id', 'chart_of_account_id', 'department_id', 'period_month'], 'budget_lines_unique');
        });
    }

    public function down()
    {
        Schema::dropIfExists('budget_lines');
    }
};
