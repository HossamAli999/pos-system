<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Older payments were saved without business_id. Take it from the payment's
 * invoice, or for a contact payment (pay due, advance) from its contact, so
 * every payment can be checked against the business that owns it.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('UPDATE transaction_payments tp JOIN transactions t ON t.id = tp.transaction_id
            SET tp.business_id = t.business_id WHERE tp.business_id IS NULL');
        DB::statement('UPDATE transaction_payments tp JOIN contacts c ON c.id = tp.payment_for
            SET tp.business_id = c.business_id WHERE tp.business_id IS NULL AND tp.transaction_id IS NULL');
    }

    public function down(): void
    {
    }
};
