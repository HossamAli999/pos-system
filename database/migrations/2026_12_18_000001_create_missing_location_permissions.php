<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Locations made before the BusinessLocation model created their
     * permission (van sales vehicles, seeded branches) have none, and saving
     * a user then fails with "There is no permission named location.N".
     */
    public function up(): void
    {
        foreach (DB::table('business_locations')->pluck('id') as $id) {
            \Spatie\Permission\Models\Permission::findOrCreate('location.'.$id, 'web');
        }
    }

    public function down(): void
    {
    }
};
