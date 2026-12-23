<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Invoice and quote links issued before December 2026 carry a token made
 * from the time (md5(rand(1,10).microtime())): guessable, and sometimes the
 * same for two sales. Every existing token is replaced by a random one, as
 * new links get (Util::generateToken). Links sent before this stop opening;
 * the invoice's "share" button gives the new one.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('transactions')->whereNotNull('invoice_token')->where('invoice_token', '!=', '')
            ->select('id')->orderBy('id')
            ->chunkById(500, function ($rows) {
                foreach ($rows as $row) {
                    DB::table('transactions')->where('id', $row->id)->update(['invoice_token' => bin2hex(random_bytes(20))]);
                }
            });
    }

    public function down(): void
    {
        // the old tokens are not kept: nothing to put back
    }
};
