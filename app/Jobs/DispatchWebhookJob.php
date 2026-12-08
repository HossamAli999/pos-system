<?php

namespace App\Jobs;

use App\Utils\WebhookUtil;
use App\Webhook;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class DispatchWebhookJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $webhook_id;

    public $event;

    public $payload;

    public function __construct($webhook_id, $event, array $payload)
    {
        $this->webhook_id = $webhook_id;
        $this->event = $event;
        $this->payload = $payload;
    }

    public function handle(WebhookUtil $webhookUtil)
    {
        $webhook = Webhook::find($this->webhook_id);
        if (empty($webhook) || ! $webhook->is_active) {
            return;
        }

        $webhookUtil->deliver($webhook, $this->event, $this->payload);
    }
}
