<?php

namespace App;

use Illuminate\Database\Eloquent\Model;

class WebhookDelivery extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'payload' => 'array',
    ];

    public function webhook()
    {
        return $this->belongsTo(\App\Webhook::class, 'webhook_id');
    }

    public function isSuccessful()
    {
        return ! empty($this->response_status) && $this->response_status >= 200 && $this->response_status < 300;
    }
}
