<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up()
    {
        Schema::create('webhooks', function (Blueprint $table) {
            $table->increments('id');
            $table->integer('business_id')->unsigned();
            $table->foreign('business_id', 'wh_business_fk')->references('id')->on('business')->onDelete('cascade');
            $table->string('url', 2048);
            $table->text('secret');
            $table->json('events');
            $table->boolean('is_active')->default(1);
            $table->integer('created_by')->unsigned()->nullable();
            $table->foreign('created_by', 'wh_created_by_fk')->references('id')->on('users')->onDelete('set null');
            $table->timestamps();
        });

        Schema::create('webhook_deliveries', function (Blueprint $table) {
            $table->increments('id');
            $table->integer('webhook_id')->unsigned();
            $table->foreign('webhook_id', 'whd_webhook_fk')->references('id')->on('webhooks')->onDelete('cascade');
            $table->string('event');
            $table->json('payload');
            $table->integer('response_status')->nullable();
            $table->text('response_body')->nullable();
            $table->string('error', 1000)->nullable();
            $table->timestamps();
            $table->index(['webhook_id', 'created_at'], 'whd_webhook_created_idx');
        });
    }

    public function down()
    {
        Schema::dropIfExists('webhook_deliveries');
        Schema::dropIfExists('webhooks');
    }
};
