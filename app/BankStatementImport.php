<?php

namespace App;

use Illuminate\Database\Eloquent\Model;

class BankStatementImport extends Model
{
    protected $guarded = ['id'];

    public function account()
    {
        return $this->belongsTo(\App\Account::class, 'account_id');
    }

    public function lines()
    {
        return $this->hasMany(\App\BankStatementLine::class, 'bank_statement_import_id');
    }

    public function imported_by_user()
    {
        return $this->belongsTo(\App\User::class, 'imported_by');
    }
}
