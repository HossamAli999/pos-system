<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * @return void
     */
    public function up()
    {
        Schema::create('saved_reports', function (Blueprint $table) {
            $table->increments('id');
            $table->integer('business_id')->unsigned();
            $table->foreign('business_id', 'sr_business_fk')->references('id')->on('business')->onDelete('cascade');
            $table->string('name');
            $table->text('description')->nullable();
            // Key of a ReportBuilderUtil entity (sales, sale_items, purchases, ...).
            $table->string('entity', 50);
            // Columns, group_by, metrics, filters, sort, limit, chart: validated against the
            // entity whitelist on every save and every run; never contains SQL.
            $table->json('definition');
            $table->boolean('is_shared')->default(0);
            $table->integer('created_by')->unsigned()->nullable();
            $table->timestamps();

            $table->index(['business_id', 'created_by'], 'sr_business_user_idx');
        });
    }

    /**
     * Reverse the migrations.
     *
     * @return void
     */
    public function down()
    {
        Schema::dropIfExists('saved_reports');
    }
};
