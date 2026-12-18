<?php

namespace App;

use App\Traits\BusinessAuditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class FixedAsset extends Model
{
    use SoftDeletes;
    use BusinessAuditable;

    protected $guarded = ['id'];

    protected $casts = [
        'purchase_date' => 'date',
        'disposed_date' => 'date',
    ];

    public function category()
    {
        return $this->belongsTo(\App\FixedAssetCategory::class, 'fixed_asset_category_id');
    }

    public function location()
    {
        return $this->belongsTo(\App\BusinessLocation::class, 'location_id');
    }

    public function disposal_account()
    {
        return $this->belongsTo(\App\ChartOfAccount::class, 'disposal_account_id');
    }

    public function depreciation_entries()
    {
        return $this->hasMany(\App\FixedAssetDepreciationEntry::class, 'fixed_asset_id')->orderBy('depreciation_date', 'asc');
    }

    public function getAssetAccountIdEffectiveAttribute()
    {
        return $this->attributes['asset_account_id'] ?? $this->category->default_asset_account_id ?? null;
    }

    public function getDepreciationAccountIdEffectiveAttribute()
    {
        return $this->attributes['depreciation_account_id'] ?? $this->category->default_depreciation_account_id ?? null;
    }

    public function getAccumulatedDepreciationAccountIdEffectiveAttribute()
    {
        return $this->attributes['accumulated_depreciation_account_id'] ?? $this->category->default_accumulated_depreciation_account_id ?? null;
    }

    /**
     * Monthly straight-line depreciation amount: (cost - salvage) / useful life,
     * capped so accumulated depreciation never exceeds the depreciable base.
     * The last month of the useful life takes whatever rounding left over.
     */
    public function monthlyDepreciationAmount($is_last_month = false)
    {
        if ($this->useful_life_months <= 0) {
            return 0;
        }

        $depreciable_base = $this->purchase_cost - $this->salvage_value;
        $monthly = round($depreciable_base / $this->useful_life_months, 4);

        $remaining = round($depreciable_base - $this->accumulated_depreciation, 4);

        return max(0, $is_last_month ? $remaining : min($monthly, $remaining));
    }

    /**
     * The dates on which a month of depreciation fell due up to $until and has
     * not been posted yet: month k ends k months after the purchase date, and
     * there are useful_life_months of them. Counting the entries already
     * posted (not matching dates) makes a re-run in the same month a no-op and
     * lets a run after missed months catch up.
     *
     * @return array [month number => 'Y-m-d']
     */
    public function depreciationDatesDue($until)
    {
        $until = \Carbon::parse($until)->startOfDay();
        $start = \Carbon::parse($this->purchase_date)->startOfDay();
        $posted = $this->depreciation_entries()->count();

        $due = [];
        for ($month = $posted + 1; $month <= $this->useful_life_months; $month++) {
            $date = $start->copy()->addMonthsNoOverflow($month);
            if ($date->gt($until)) {
                break;
            }
            $due[$month] = $date->toDateString();
        }

        return $due;
    }

    public function getNetBookValueAttribute()
    {
        return $this->purchase_cost - $this->accumulated_depreciation;
    }
}
