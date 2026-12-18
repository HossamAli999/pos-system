<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Empty min/max amounts on approval workflows used to be saved as 0 instead of
 * "no limit", and a max of 0 matched no request, so the workflow never ran.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('approval_workflows')->where('min_amount', 0)->update(['min_amount' => null]);
        DB::table('approval_workflows')->where('max_amount', 0)->update(['max_amount' => null]);
    }

    public function down(): void
    {
    }
};
