<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Only Arabic and English are shipped now; users who had picked one of
     * the removed languages go back to English.
     */
    public function up(): void
    {
        DB::table('users')->whereNotIn('language', ['en', 'ar'])->update(['language' => 'en']);
    }

    public function down(): void
    {
    }
};
