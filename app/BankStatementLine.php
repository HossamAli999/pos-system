<?php

namespace App;

use Illuminate\Database\Eloquent\Model;

class BankStatementLine extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'transaction_date' => 'date',
        'matched_at' => 'datetime',
    ];

    public function import()
    {
        return $this->belongsTo(\App\BankStatementImport::class, 'bank_statement_import_id');
    }

    public function matched_account_transaction()
    {
        return $this->belongsTo(\App\AccountTransaction::class, 'matched_account_transaction_id');
    }

    public function matched_by_user()
    {
        return $this->belongsTo(\App\User::class, 'matched_by');
    }
}
