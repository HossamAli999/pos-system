<?php

namespace App\Listeners;

use App\Events\PurchaseCreatedOrModified;
use App\Events\SellCreatedOrModified;
use App\Events\TransactionPaymentAdded;
use App\Utils\WebhookUtil;

class DispatchWebhooks
{
    protected $webhookUtil;

    public function __construct(WebhookUtil $webhookUtil)
    {
        $this->webhookUtil = $webhookUtil;
    }

    public function handle($event)
    {
        try {
            if ($event instanceof SellCreatedOrModified) {
                $t = $event->transaction;
                $this->webhookUtil->dispatch($t->business_id, 'sell.saved', $this->webhookUtil->transactionPayload($t));
            } elseif ($event instanceof PurchaseCreatedOrModified) {
                $t = $event->transaction;
                $name = $event->isDeleted ? 'purchase.deleted' : 'purchase.saved';
                $this->webhookUtil->dispatch($t->business_id, $name, $this->webhookUtil->transactionPayload($t));
            } elseif ($event instanceof TransactionPaymentAdded) {
                $p = $event->transactionPayment;
                $business_id = $p->business_id ?? optional($p->transaction)->business_id;
                if (empty($business_id)) {
                    return;
                }
                $this->webhookUtil->dispatch($business_id, 'payment.added', [
                    'id' => $p->id,
                    'transaction_id' => $p->transaction_id,
                    'amount' => (float) $p->amount,
                    'method' => $p->method,
                    'paid_on' => (string) $p->paid_on,
                    'payment_ref_no' => $p->payment_ref_no,
                ]);
            }
        } catch (\Throwable $e) {
            \Log::emergency('File:'.$e->getFile().'Line:'.$e->getLine().'Message:'.$e->getMessage());
        }
    }
}
