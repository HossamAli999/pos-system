<?php

namespace App;

use App\Traits\BusinessAuditable;
use Illuminate\Database\Eloquent\Model;

class Webhook extends Model
{
    use BusinessAuditable;

    protected $guarded = ['id'];

    protected $hidden = ['secret'];

    protected $casts = [
        'secret' => 'encrypted',
        'events' => 'array',
        'is_active' => 'boolean',
    ];

    public function deliveries()
    {
        return $this->hasMany(\App\WebhookDelivery::class, 'webhook_id');
    }

    public function created_by_user()
    {
        return $this->belongsTo(\App\User::class, 'created_by');
    }
}
