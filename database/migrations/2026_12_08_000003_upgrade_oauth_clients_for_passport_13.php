<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;

/**
 * Brings the Passport 11 oauth_clients table in line with Passport 13,
 * keeping integer ids and existing client secrets working:
 *
 * - grant_types: without it Passport 13 guesses each client's grants, and
 *   counts every confidential first-party client (the personal access
 *   client included) as a client_credentials client. A token whose user id
 *   equals its client id is then taken for a machine token and refused,
 *   so e.g. user 1 could not use the API through client 1.
 * - Passport 13 checks secrets with Hash::check(); Passport 11 stored them
 *   in plain text. Hash them once: apps keep sending the same secret.
 * - The old flag columns get defaults, since new clients no longer set them.
 */
return new class extends Migration
{
    public function up()
    {
        if (! Schema::hasColumn('oauth_clients', 'grant_types')) {
            Schema::table('oauth_clients', function (Blueprint $table) {
                $table->text('grant_types')->nullable()->after('redirect');
                $table->string('secret', 100)->nullable()->change();
                $table->boolean('personal_access_client')->default(false)->change();
                $table->boolean('password_client')->default(false)->change();
            });
        }

        DB::table('oauth_clients')->orderBy('id')->each(function ($client) {
            $update = [];

            if (is_null($client->grant_types)) {
                if ($client->personal_access_client) {
                    $update['grant_types'] = json_encode(['personal_access']);
                } elseif ($client->password_client) {
                    $update['grant_types'] = json_encode(['password', 'refresh_token']);
                }
                // other clients keep Passport's derived grants, as before
            }

            if (! empty($client->secret) && Hash::info($client->secret)['algoName'] === 'unknown') {
                $update['secret'] = Hash::make($client->secret);
            }

            if ($update) {
                DB::table('oauth_clients')->where('id', $client->id)->update($update);
            }
        });
    }

    public function down()
    {
        // hashed secrets can't be turned back; the columns can go
        Schema::table('oauth_clients', function (Blueprint $table) {
            $table->dropColumn('grant_types');
        });
    }
};
