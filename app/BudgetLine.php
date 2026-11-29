<?php

namespace App;

use Illuminate\Database\Eloquent\Model;

class BudgetLine extends Model
{
    protected $guarded = ['id'];

    public function budget()
    {
        return $this->belongsTo(\App\Budget::class, 'budget_id');
    }

    public function chart_of_account()
    {
        return $this->belongsTo(\App\ChartOfAccount::class, 'chart_of_account_id');
    }

    public function department()
    {
        return $this->belongsTo(\App\HrDepartment::class, 'department_id');
    }
}
