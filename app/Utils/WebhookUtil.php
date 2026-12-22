<?php

namespace App\Utils;

use App\Jobs\DispatchWebhookJob;
use App\Webhook;
use App\WebhookDelivery;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class WebhookUtil extends Util
{
    public function availableEvents()
    {
        return [
            'sell.saved' => __('webhook.event_sell_saved'),
            'purchase.saved' => __('webhook.event_purchase_saved'),
            'purchase.deleted' => __('webhook.event_purchase_deleted'),
            'payment.added' => __('webhook.event_payment_added'),
            'ping' => __('webhook.event_ping'),
        ];
    }

    public function generateSecret()
    {
        return 'whsec_'.Str::random(40);
    }

    /**
     * Queues one delivery per active webhook subscribed to $event. The app runs
     * QUEUE_CONNECTION=sync by default, so the HTTP call is deferred until after
     * the response is sent rather than slowing down (or breaking) a POS checkout.
     */
    public function dispatch($business_id, $event, array $data)
    {
        $webhooks = Webhook::where('business_id', $business_id)
            ->where('is_active', 1)
            ->whereJsonContains('events', $event)
            ->get();

        foreach ($webhooks as $webhook) {
            $payload = $this->buildPayload($business_id, $event, $data);
            if (config('queue.default') == 'sync') {
                DispatchWebhookJob::dispatchAfterResponse($webhook->id, $event, $payload);
            } else {
                DispatchWebhookJob::dispatch($webhook->id, $event, $payload);
            }
        }

        return $webhooks->count();
    }

    public function buildPayload($business_id, $event, array $data)
    {
        return [
            'id' => (string) Str::uuid(),
            'event' => $event,
            'business_id' => $business_id,
            'occurred_at' => \Carbon::now()->toIso8601String(),
            'data' => $data,
        ];
    }

    /**
     * Sends one signed delivery and records the outcome. Never throws: a broken
     * subscriber endpoint must not surface as an error anywhere in the app.
     * Consumers verify X-Webhook-Signature = sha256=HMAC_SHA256(secret, "{timestamp}.{body}").
     */
    public function deliver(Webhook $webhook, $event, array $payload)
    {
        $body = json_encode($payload);
        $timestamp = time();
        $signature = hash_hmac('sha256', $timestamp.'.'.$body, $webhook->secret);

        $delivery = WebhookDelivery::create([
            'webhook_id' => $webhook->id,
            'event' => $event,
            'payload' => $payload,
        ]);

        try {
            $target = $this->resolveSafeTarget($webhook->url);
            if (empty($target)) {
                throw new \InvalidArgumentException(__('webhook.unsafe_url'));
            }

            // Connect to the address that was just checked, not whatever the
            // name resolves to a moment later (DNS rebinding), and only over
            // the IP family that was checked.
            $curl = [];
            if (! empty($target['pin'])) {
                $curl[CURLOPT_RESOLVE] = [$target['pin']];
                $curl[CURLOPT_IPRESOLVE] = CURL_IPRESOLVE_V4;
            }

            $response = Http::timeout(10)
                ->withOptions(['allow_redirects' => false, 'curl' => $curl])
                ->withHeaders([
                    'X-Webhook-Event' => $event,
                    'X-Webhook-Delivery' => $payload['id'] ?? (string) $delivery->id,
                    'X-Webhook-Timestamp' => (string) $timestamp,
                    'X-Webhook-Signature' => 'sha256='.$signature,
                    'User-Agent' => config('app.name').'-Webhooks',
                ])
                ->withBody($body, 'application/json')
                ->post($webhook->url);

            $delivery->response_status = $response->status();
            $delivery->response_body = Str::limit((string) $response->body(), 1000);
        } catch (\Throwable $e) {
            $delivery->error = Str::limit($e->getMessage(), 1000);
        }

        $delivery->save();

        return $delivery;
    }

    /**
     * Blocks requests to loopback/private/link-local/reserved addresses (e.g. the
     * cloud metadata endpoint), since tenants choose these URLs. Checked at send
     * time, not only on save, so a DNS change can't point an approved host inward.
     */
    public function isSafeUrl($url)
    {
        return ! empty($this->resolveSafeTarget($url));
    }

    /**
     * Resolve the URL's host and check every address. Returns null if the URL
     * is not allowed, otherwise ['pin' => "host:port:ip"] (a CURLOPT_RESOLVE
     * entry) so the request goes to the checked address; 'pin' is null when the
     * host is already an IP literal or private targets are allowed.
     */
    public function resolveSafeTarget($url)
    {
        $parts = parse_url($url);
        if (empty($parts['scheme']) || empty($parts['host']) || ! in_array(strtolower($parts['scheme']), ['http', 'https'])) {
            return null;
        }

        if (config('constants.webhook_allow_private_targets', false)) {
            return ['pin' => null];
        }

        $host = trim($parts['host'], '[]');
        $is_ip = (bool) filter_var($host, FILTER_VALIDATE_IP);
        $ips = $is_ip ? [$host] : (gethostbynamel($host) ?: []);
        if (empty($ips)) {
            return null;
        }

        foreach ($ips as $ip) {
            if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                return null;
            }
        }

        if ($is_ip) {
            return ['pin' => null];
        }

        $port = $parts['port'] ?? (strtolower($parts['scheme']) == 'https' ? 443 : 80);

        return ['pin' => $host.':'.$port.':'.$ips[0]];
    }

    public function transactionPayload($transaction)
    {
        return [
            'id' => $transaction->id,
            'type' => $transaction->type,
            'status' => $transaction->status,
            'payment_status' => $transaction->payment_status,
            'invoice_no' => $transaction->invoice_no,
            'ref_no' => $transaction->ref_no,
            'transaction_date' => (string) $transaction->transaction_date,
            'final_total' => (float) $transaction->final_total,
            'contact_id' => $transaction->contact_id,
            'location_id' => $transaction->location_id,
        ];
    }
}
