<?php

namespace App\Utils;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Checks for a stock transfer before anything is saved: both locations are
 * the business's own and different, the user may work at the source, the
 * status is a known one, and every line moves a positive quantity.
 */
class StockTransferUtil extends Util
{
    public const STATUSES = ['pending', 'in_transit', 'completed'];

    /**
     * @throws InvalidArgumentException|\App\Exceptions\CrossBusinessReferenceException
     */
    public function checkTransfer($business_id, $from_location_id, $to_location_id, $status, $products): void
    {
        $this->checkStatus($status);
        if (empty($from_location_id) || empty($to_location_id)) {
            throw new InvalidArgumentException(__('lang_v1.error_transfer_locations'));
        }
        $this->assertBelongsToBusiness($business_id, ['business_locations' => [$from_location_id, $to_location_id]]);
        if ($from_location_id == $to_location_id) {
            throw new InvalidArgumentException(__('lang_v1.error_transfer_same_location'));
        }
        $permitted = auth()->user()->permitted_locations($business_id);
        if ($permitted != 'all' && ! in_array($from_location_id, (array) $permitted)) {
            throw new InvalidArgumentException(__('lang_v1.error_transfer_locations'));
        }

        $products = (array) $products;
        if (empty($products)) {
            throw new InvalidArgumentException(__('lang_v1.error_return_no_lines'));
        }
        $this->assertBelongsToBusiness($business_id, [
            'products' => array_column($products, 'product_id'),
            'variations' => array_column($products, 'variation_id'),
        ]);
        foreach ($products as $product) {
            if ($this->num_uf($product['quantity'] ?? 0) <= 0) {
                throw new InvalidArgumentException(__('lang_v1.error_transfer_quantity'));
            }
            if (! empty($product['base_unit_multiplier']) && (float) $product['base_unit_multiplier'] <= 0) {
                throw new InvalidArgumentException(__('lang_v1.error_transfer_quantity'));
            }
            if (! empty($product['lot_no_line_id'])) {
                // a lot of this variation, bought by this business
                $lot_ok = DB::table('purchase_lines as pl')
                    ->join('transactions as t', 't.id', '=', 'pl.transaction_id')
                    ->where('pl.id', $product['lot_no_line_id'])
                    ->where('pl.variation_id', $product['variation_id'])
                    ->where('t.business_id', $business_id)
                    ->exists();
                if (! $lot_ok) {
                    throw new \App\Exceptions\CrossBusinessReferenceException();
                }
            }
        }
    }

    /** @throws InvalidArgumentException */
    public function checkStatus($status): void
    {
        if (! in_array($status, self::STATUSES, true)) {
            throw new InvalidArgumentException(__('lang_v1.error_transfer_status'));
        }
    }
}
