<?php

namespace App;

use App\Traits\BusinessAuditable;
use Illuminate\Database\Eloquent\Model;

class SavedReport extends Model
{
    use BusinessAuditable;

    protected $guarded = ['id'];

    protected $casts = [
        'definition' => 'array',
        'is_shared' => 'boolean',
    ];

    public function creator()
    {
        return $this->belongsTo(\App\User::class, 'created_by');
    }

    /**
     * Reports the user may open: their own plus those shared within the business.
     */
    public function scopeVisibleTo($query, $business_id, $user_id)
    {
        return $query->where('business_id', $business_id)
            ->where(function ($q) use ($user_id) {
                $q->where('created_by', $user_id)->orWhere('is_shared', 1);
            });
    }
}
