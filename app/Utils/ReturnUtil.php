<?php

namespace App\Utils;

use App\PurchaseLine;
use App\TaxRate;
use App\Transaction;
use App\VariationLocationDetails;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Checks shared by sell returns, purchase returns and the combined purchase
 * return: what may be returned, at what price, and what it totals.
 * Quantities from the form are only trusted after these checks.
 */
class ReturnUtil extends Util
{
    /**
     * The lines of a sell return, priced from the sale itself.
     *
     * @return array [sell_line_id => ['quantity' => in the line's unit, 'base_quantity' => ..., 'unit_price_inc_tax' => ...]]
     *
     * @throws InvalidArgumentException
     */
    public function sellReturnLines(Transaction $sell, array $products, bool $uf_number = true): array
    {
        $sell_lines = $sell->sell_lines->keyBy('id');
        $lines = [];
        foreach ($products as $product) {
            $line = $sell_lines->get($product['sell_line_id'] ?? null);
            if (empty($line)) {
                throw new InvalidArgumentException(__('lang_v1.error_return_line_not_found'));
            }
            $qty = $uf_number ? $this->num_uf($product['quantity'] ?? 0) : (float) ($product['quantity'] ?? 0);
            if (! is_numeric($qty) || $qty < 0) {
                throw new InvalidArgumentException(__('lang_v1.error_return_qty_negative'));
            }
            $multiplier = ! empty($line->sub_unit) ? (float) $line->sub_unit->base_unit_multiplier : 1;
            $multiplier = $multiplier > 0 ? $multiplier : 1;
            $base_qty = $qty * $multiplier;
            if ($base_qty > (float) $line->quantity + 0.0001) {
                throw new InvalidArgumentException(__('lang_v1.error_return_qty_more_than_sold'));
            }
            $lines[$line->id] = [
                'quantity' => $qty,
                'base_quantity' => $base_qty,
                // the price of one unit as it was sold (a sub unit costs base price × multiplier)
                'unit_price_inc_tax' => (float) $line->unit_price_inc_tax * $multiplier,
            ];
        }

        return $lines;
    }

    /**
     * The quantity (in base units) that may be returned from one purchase
     * line: no more than was bought, and no more than is still in stock at
     * the purchase's location beyond what is returned already.
     *
     * @throws InvalidArgumentException
     */
    public function checkPurchaseLineReturn(PurchaseLine $line, float $base_qty, $location_id): void
    {
        if ($base_qty < 0) {
            throw new InvalidArgumentException(__('lang_v1.error_return_qty_negative'));
        }
        if ($base_qty > (float) $line->quantity + 0.0001) {
            throw new InvalidArgumentException(__('lang_v1.error_return_qty_more_than_bought'));
        }
        $this->checkStockForReturn($line->product_id, $line->variation_id, $location_id, $base_qty - (float) $line->quantity_returned);
    }

    /**
     * Returning $extra more units must not take more than the location holds.
     *
     * @throws InvalidArgumentException
     */
    public function checkStockForReturn($product_id, $variation_id, $location_id, float $extra): void
    {
        if ($extra <= 0) {
            return;
        }
        $enable_stock = DB::table('products')->where('id', $product_id)->value('enable_stock');
        if (! $enable_stock) {
            return;
        }
        $available = (float) VariationLocationDetails::where('variation_id', $variation_id)
            ->where('product_id', $product_id)
            ->where('location_id', $location_id)
            ->value('qty_available');
        if ($extra > $available + 0.0001) {
            throw new InvalidArgumentException(__('lang_v1.error_return_qty_more_than_stock'));
        }
    }

    /**
     * Checks the rows of a combined purchase return and works out its total.
     * $return is the return being edited, if any: its own lines may be kept.
     *
     * @return array ['lines' => [...normalized rows], 'total_before_tax' => float]
     *
     * @throws InvalidArgumentException|\App\Exceptions\CrossBusinessReferenceException
     */
    public function combinedReturnLines($business_id, $location_id, array $products, ?Transaction $return = null): array
    {
        if (empty($products)) {
            throw new InvalidArgumentException(__('lang_v1.error_return_no_lines'));
        }
        $this->assertBelongsToBusiness($business_id, [
            'business_locations' => $location_id,
            'products' => array_column($products, 'product_id'),
            'variations' => array_column($products, 'variation_id'),
        ]);

        $own_lines = $return ? PurchaseLine::where('transaction_id', $return->id)->get()->keyBy('id') : collect();
        $lines = [];
        $total = 0;
        $extra_by_variation = [];
        foreach ($products as $product) {
            $belongs = DB::table('variations')->where('id', $product['variation_id'])->where('product_id', $product['product_id'])->exists();
            if (! $belongs) {
                throw new \App\Exceptions\CrossBusinessReferenceException();
            }
            $qty = $this->num_uf($product['quantity'] ?? 0);
            $price = $this->num_uf($product['unit_price'] ?? 0);
            if ($qty <= 0) {
                throw new InvalidArgumentException(__('lang_v1.error_return_qty_negative'));
            }
            if ($price < 0) {
                throw new InvalidArgumentException(__('lang_v1.error_return_price'));
            }
            $existing = null;
            if (! empty($product['purchase_line_id'])) {
                $existing = $own_lines->get($product['purchase_line_id']);
                if (empty($existing)) {
                    throw new InvalidArgumentException(__('lang_v1.error_return_line_not_found'));
                }
            }
            // stock given back by the old line comes back before the new quantity is taken
            $old = $existing && $existing->variation_id == $product['variation_id'] ? (float) $existing->quantity_returned : 0;
            $key = $product['product_id'].'-'.$product['variation_id'];
            $extra_by_variation[$key] = ($extra_by_variation[$key] ?? 0) + $qty - $old;

            $lines[] = array_merge($product, ['quantity' => $qty, 'unit_price' => $price, 'existing' => $existing]);
            $total += $qty * $price;
        }
        foreach ($extra_by_variation as $key => $extra) {
            [$product_id, $variation_id] = explode('-', $key);
            $this->checkStockForReturn($product_id, $variation_id, $location_id, $extra);
        }

        return ['lines' => $lines, 'total_before_tax' => $total];
    }

    /** Order tax on a return total, from the business's own tax rate. */
    public function taxOn($business_id, $tax_id, float $amount): float
    {
        if (empty($tax_id)) {
            return 0;
        }
        $rate = TaxRate::where('business_id', $business_id)->find($tax_id);
        if (empty($rate)) {
            throw new \App\Exceptions\CrossBusinessReferenceException();
        }

        return round($amount * (float) $rate->amount / 100, 4);
    }
}
