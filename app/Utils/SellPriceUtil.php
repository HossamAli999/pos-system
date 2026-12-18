<?php

namespace App\Utils;

use App\TaxRate;
use App\TransactionSellLine;
use App\Unit;
use App\Variation;
use InvalidArgumentException;

/**
 * The POS and sell forms send each line's price, discount and price with
 * tax; the screen only lets a user change them with the "edit price" and
 * "edit discount" permissions. This checks the same on the server, so a
 * request built by hand cannot sell below the price the screen offers.
 *
 * A user without "edit price" may not go below the lowest price the screen
 * could have filled in (the list price for the customer group or price
 * group, the sales order line, the line being edited, or the last price
 * this customer paid). A user without "edit discount" may not give more
 * discount than the discount rules, the order line or the line being
 * edited. For them the price with tax must also follow from price,
 * discount and tax. Higher prices are always accepted.
 */
class SellPriceUtil extends Util
{
    private const TOLERANCE = 0.011;

    /**
     * @param  array  $products  the form's product lines (unformatted numbers are read with num_uf)
     * @param  \App\Transaction|null  $transaction  the sale being edited, if any
     *
     * @throws InvalidArgumentException
     */
    public function checkLines($business_id, $location_id, array $products, $price_group, $customer_id, bool $is_direct_sale, $transaction = null): void
    {
        $user = auth()->user();
        $can_edit_price = $is_direct_sale ? $user->can('edit_product_price_from_sale_screen') : $user->can('edit_product_price_from_pos_screen');
        $can_edit_discount = $is_direct_sale ? $user->can('edit_product_discount_from_sale_screen') : $user->can('edit_product_discount_from_pos_screen');

        $productUtil = new ProductUtil();
        $cg = (new ContactUtil())->getCustomerGroup($business_id, $customer_id);
        $cg_percent = (empty($cg) || empty($cg->amount) || $cg->price_calculation_type != 'percentage') ? 0 : (float) $cg->amount;

        foreach ($products as $line) {
            if (empty($line['variation_id']) || ! isset($line['unit_price'])) {
                continue;
            }
            $unit_price = (float) $this->num_uf($line['unit_price']);
            $discount_amount = (float) $this->num_uf($line['line_discount_amount'] ?? 0);
            $discount_type = ($line['line_discount_type'] ?? 'fixed') == 'percentage' ? 'percentage' : 'fixed';
            if ($unit_price < 0 || $discount_amount < 0 || ($discount_type == 'percentage' && $discount_amount > 100)) {
                throw new InvalidArgumentException(__('lang_v1.error_sell_price_invalid'));
            }
            if ($can_edit_price && $can_edit_discount) {
                continue;
            }

            $variation = Variation::with('product')->find($line['variation_id']);
            if (empty($variation) || empty($variation->product) || $variation->product->business_id != $business_id) {
                continue; // createOrUpdateSellLines refuses it
            }

            $multiplier = 1;
            if (! empty($line['sub_unit_id']) && $line['sub_unit_id'] != $variation->product->unit_id) {
                $unit = Unit::where('business_id', $business_id)->find($line['sub_unit_id']);
                $multiplier = ! empty($unit->base_unit_multiplier) ? (float) $unit->base_unit_multiplier : 1;
            }

            // prices the screen could have put on this line, per the line's unit
            $list = (float) $variation->default_sell_price * (1 + $cg_percent / 100);
            if (! empty($price_group)) {
                $group = $productUtil->getVariationGroupPrice($variation->id, $price_group, $variation->product->tax);
                if (! empty($group['price_inc_tax'])) {
                    $list = (float) $group['price_exc_tax'];
                }
            }
            $prices = [$list * $multiplier];
            $discounts = [];

            $rule = $productUtil->getProductDiscount($variation->product, $business_id, $location_id, ! empty($cg->id), $price_group, $variation->id);
            if (! empty($rule)) {
                $discounts[] = $rule->discount_type == 'percentage'
                    ? $unit_price * (float) $rule->discount_amount / 100
                    : (float) $rule->discount_amount * $multiplier;
            }
            foreach ($this->earlierLines($line, $transaction, $variation->id, $customer_id, $location_id, $is_direct_sale) as $earlier) {
                $prices[] = (float) $earlier->unit_price_before_discount;
                $discounts[] = $earlier->line_discount_type == 'percentage'
                    ? $unit_price * (float) $earlier->line_discount_amount / 100
                    : (float) $earlier->line_discount_amount;
            }

            if (! $can_edit_price && $unit_price < min($prices) - self::TOLERANCE) {
                throw new InvalidArgumentException(__('lang_v1.error_sell_price_below_list', ['product' => $variation->product->name]));
            }

            $discount = $discount_type == 'percentage' ? $unit_price * $discount_amount / 100 : $discount_amount;
            if (! $can_edit_discount && $discount > max(array_merge([0], $discounts)) + self::TOLERANCE) {
                throw new InvalidArgumentException(__('lang_v1.error_sell_discount_not_allowed', ['product' => $variation->product->name]));
            }

            if (! $can_edit_price && isset($line['unit_price_inc_tax'])) {
                $tax_percent = 0;
                if (! empty($line['tax_id'])) {
                    $tax_percent = (float) TaxRate::where('business_id', $business_id)->where('id', $line['tax_id'])->value('amount');
                }
                $expected = ($unit_price - $discount) * (1 + $tax_percent / 100);
                $posted = (float) $this->num_uf($line['unit_price_inc_tax']);
                if ($posted < $expected - self::TOLERANCE - 0.0005 * $expected) {
                    throw new InvalidArgumentException(__('lang_v1.error_sell_price_below_list', ['product' => $variation->product->name]));
                }
            }
        }
    }

    /**
     * The discount on the whole sale: never negative or above 100%, within
     * the user's maximum sales discount, and on the POS screen without "edit
     * discount" only the business's default discount (or none).
     *
     * @throws InvalidArgumentException
     */
    public function checkOrderDiscount($business_id, array $input, $subtotal, bool $is_direct_sale): void
    {
        $type = ($input['discount_type'] ?? '') == 'percentage' ? 'percentage' : 'fixed';
        $amount = (float) $this->num_uf($input['discount_amount'] ?? 0);
        if ($amount < 0 || ($type == 'percentage' && $amount > 100)) {
            throw new InvalidArgumentException(__('lang_v1.error_sell_price_invalid'));
        }
        if ($amount == 0) {
            return;
        }
        $percent = $type == 'percentage' ? $amount : ($subtotal > 0 ? $amount * 100 / $subtotal : 100);

        $user = auth()->user();
        if (! is_null($user->max_sales_discount_percent) && $percent > (float) $user->max_sales_discount_percent + 0.01) {
            throw new InvalidArgumentException(__('lang_v1.max_discount_error_msg', ['discount' => $this->num_f($user->max_sales_discount_percent)]));
        }

        if (! $is_direct_sale && ! $user->can('edit_product_discount_from_pos_screen')) {
            $default = (float) \App\Business::where('id', $business_id)->value('default_sales_discount');
            if (abs($percent - $default) > 0.01) {
                throw new InvalidArgumentException(__('lang_v1.error_sell_order_discount_not_allowed'));
            }
        }
    }

    /** Lines whose price the screen may have copied onto this one. */
    private function earlierLines(array $line, $transaction, $variation_id, $customer_id, $location_id, bool $is_direct_sale): array
    {
        $lines = [];
        $ids = array_filter([$line['so_line_id'] ?? null, $line['transaction_sell_lines_id'] ?? null]);
        foreach ($ids as $id) {
            $earlier = TransactionSellLine::join('transactions as t', 't.id', '=', 'transaction_sell_lines.transaction_id')
                ->where('t.business_id', auth()->user()->business_id)
                ->where('transaction_sell_lines.id', $id)
                ->where('transaction_sell_lines.variation_id', $variation_id)
                ->select('transaction_sell_lines.*')
                ->first();
            if ($earlier) {
                $lines[] = $earlier;
            }
        }
        if ($is_direct_sale && ! empty($customer_id)) {
            $last = TransactionSellLine::join('transactions as t', 't.id', '=', 'transaction_sell_lines.transaction_id')
                ->where('t.location_id', $location_id)
                ->where('t.contact_id', $customer_id)
                ->where('t.type', 'sell')
                ->where('t.status', 'final')
                ->where('transaction_sell_lines.variation_id', $variation_id)
                ->orderBy('t.transaction_date', 'desc')
                ->select('transaction_sell_lines.*')
                ->first();
            if ($last) {
                $lines[] = $last;
            }
        }

        return $lines;
    }
}
