<?php

namespace App;

use App\Traits\BusinessAuditable;
use Illuminate\Database\Eloquent\Model;

class CurrencyExchangeRate extends Model
{
    use BusinessAuditable;

    protected $guarded = ['id'];

    protected $casts = [
        'effective_date' => 'date',
    ];

    public function currency()
    {
        return $this->belongsTo(\App\Currency::class, 'currency_id');
    }

    public function created_by_user()
    {
        return $this->belongsTo(\App\User::class, 'created_by');
    }
}
