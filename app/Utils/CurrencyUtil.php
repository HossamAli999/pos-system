<?php

namespace App\Utils;

use App\Business;
use App\CurrencyExchangeRate;
use DB;

class CurrencyUtil extends Util
{
    /**
     * Records the rate (base-currency units per 1 unit of $currency_id) and, if
     * that currency is the business's configured purchase or sell currency,
     * refreshes the default rate those forms pre-fill. Note the two defaults use
     * opposite directions: p_exchange_rate multiplies a foreign amount into base
     * (PurchaseController), while s_exchange_rate multiplies a base total into
     * the foreign display total (pos.js), so the sell default is the inverse.
     */
    public function setRate($business_id, $currency_id, $rate, $effective_date, $user_id)
    {
        return DB::transaction(function () use ($business_id, $currency_id, $rate, $effective_date, $user_id) {
            $exchange_rate = CurrencyExchangeRate::updateOrCreate(
                ['business_id' => $business_id, 'currency_id' => $currency_id, 'effective_date' => $effective_date],
                ['rate' => $rate, 'created_by' => $user_id]
            );

            $latest = $this->getLatestRate($business_id, $currency_id);
            if ($latest !== null && (float) $latest > 0) {
                $business = Business::findOrFail($business_id);
                $updates = [];
                if ($business->purchase_in_diff_currency && $business->purchase_currency_id == $currency_id) {
                    $updates['p_exchange_rate'] = $latest;
                }
                if ($business->sell_in_diff_currency && $business->sell_currency_id == $currency_id) {
                    $updates['s_exchange_rate'] = round(1 / $latest, 6);
                }
                if (! empty($updates)) {
                    Business::where('id', $business_id)->update($updates);
                }
            }

            return $exchange_rate;
        });
    }

    public function getLatestRate($business_id, $currency_id, $as_of_date = null)
    {
        $query = CurrencyExchangeRate::where('business_id', $business_id)
            ->where('currency_id', $currency_id);

        if (! empty($as_of_date)) {
            $query->whereDate('effective_date', '<=', $as_of_date);
        }

        return $query->orderBy('effective_date', 'desc')->value('rate');
    }

    public function convertToBase($amount, $business_id, $currency_id, $as_of_date = null)
    {
        $rate = $this->getLatestRate($business_id, $currency_id, $as_of_date);

        return $rate === null ? null : $amount * $rate;
    }
}
