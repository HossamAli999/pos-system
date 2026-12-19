<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A completed work order keeps the two stock transactions it made: the raw
 * materials it used (production_sell) and the finished goods it added
 * (production_purchase), so stock value and cost follow the work.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('work_orders', function (Blueprint $table) {
            if (! Schema::hasColumn('work_orders', 'production_sell_id')) {
                $table->unsignedInteger('production_sell_id')->nullable()->after('produced_quantity');
                $table->unsignedInteger('production_purchase_id')->nullable()->after('production_sell_id');
                $table->decimal('production_cost', 22, 4)->nullable()->after('production_purchase_id');
            }
        });
    }

    public function down(): void
    {
        Schema::table('work_orders', function (Blueprint $table) {
            $table->dropColumn(['production_sell_id', 'production_purchase_id', 'production_cost']);
        });
    }
};
