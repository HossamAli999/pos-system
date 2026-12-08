<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Composite indexes for the queries every dashboard and report runs:
 * "this business, this type/status, in this date range". With only
 * single-column indexes MySQL intersects business_id and type, then scans;
 * on 400k transactions this took the dashboard sales total from ~200ms to
 * ~15ms.
 */
return new class extends Migration
{
    private $indexes = [
        'transactions' => [
            'transactions_biz_type_status_date' => ['business_id', 'type', 'status', 'transaction_date'],
        ],
        'transaction_payments' => [
            'transaction_payments_biz_paid_on' => ['business_id', 'paid_on'],
        ],
    ];

    public function up()
    {
        foreach ($this->indexes as $table => $indexes) {
            foreach ($indexes as $name => $columns) {
                if (! $this->hasIndex($table, $name)) {
                    Schema::table($table, function (Blueprint $t) use ($columns, $name) {
                        $t->index($columns, $name);
                    });
                }
            }
        }
    }

    public function down()
    {
        foreach ($this->indexes as $table => $indexes) {
            foreach ($indexes as $name => $columns) {
                if ($this->hasIndex($table, $name)) {
                    Schema::table($table, function (Blueprint $t) use ($name) {
                        $t->dropIndex($name);
                    });
                }
            }
        }
    }

    private function hasIndex($table, $name)
    {
        $db = Schema::getConnection();
        $table = $db->getTablePrefix().$table;

        switch ($db->getDriverName()) {
            case 'mysql':
                return count($db->select("SHOW INDEX FROM `{$table}` WHERE Key_name = ?", [$name])) > 0;
            case 'sqlite':
                return collect($db->select("PRAGMA index_list('{$table}')"))->contains('name', $name);
            default:
                return false;
        }
    }
};
