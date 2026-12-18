<?php

namespace App\Utils;

use App\FixedAsset;
use App\FixedAssetCategory;
use App\FixedAssetDepreciationEntry;
use DB;

class FixedAssetUtil extends Util
{
    protected $journalUtil;

    public function __construct(JournalUtil $journalUtil)
    {
        $this->journalUtil = $journalUtil;
    }

    public function createCategory(array $input, $business_id)
    {
        $this->assertBelongsToBusiness($business_id, ['chart_of_accounts' => [
            $input['default_asset_account_id'] ?? null,
            $input['default_depreciation_account_id'] ?? null,
            $input['default_accumulated_depreciation_account_id'] ?? null,
        ]]);
        return FixedAssetCategory::create([
            'business_id' => $business_id,
            'name' => $input['name'],
            'default_asset_account_id' => $input['default_asset_account_id'] ?? null,
            'default_depreciation_account_id' => $input['default_depreciation_account_id'] ?? null,
            'default_accumulated_depreciation_account_id' => $input['default_accumulated_depreciation_account_id'] ?? null,
        ]);
    }

    /**
     * Rejects values the depreciation can't work with. The forms show these
     * messages as a toast, so they are plain sentences.
     *
     * @throws \InvalidArgumentException
     */
    protected function validateAsset(array $input, $purchase_cost, $purchase_date)
    {
        if (trim($input['name'] ?? '') === '') {
            throw new \InvalidArgumentException(__('fixed_asset.error_name_required'));
        }
        if (empty($purchase_date) || strtotime($purchase_date) === false) {
            throw new \InvalidArgumentException(__('fixed_asset.error_purchase_date'));
        }
        if (! is_numeric($purchase_cost) || $purchase_cost <= 0) {
            throw new \InvalidArgumentException(__('fixed_asset.error_purchase_cost'));
        }
        $salvage = $input['salvage_value'] ?? 0;
        if (! is_numeric($salvage) || $salvage < 0 || $salvage >= $purchase_cost) {
            throw new \InvalidArgumentException(__('fixed_asset.error_salvage_value'));
        }
        $life = $input['useful_life_months'] ?? null;
        if (filter_var($life, FILTER_VALIDATE_INT) === false || $life < 1 || $life > 1200) {
            throw new \InvalidArgumentException(__('fixed_asset.error_useful_life'));
        }
    }

    public function createAsset(array $input, $business_id, $user_id)
    {
        $this->validateAsset($input, $input['purchase_cost'] ?? null, $input['purchase_date'] ?? null);
        $this->assertBelongsToBusiness($business_id, [
            'business_locations' => $input['location_id'] ?? null,
            'fixed_asset_categories' => $input['fixed_asset_category_id'] ?? null,
            'chart_of_accounts' => [
                $input['asset_account_id'] ?? null,
                $input['depreciation_account_id'] ?? null,
                $input['accumulated_depreciation_account_id'] ?? null,
            ],
        ]);
        return FixedAsset::create([
            'business_id' => $business_id,
            'location_id' => $input['location_id'] ?? null,
            'fixed_asset_category_id' => $input['fixed_asset_category_id'] ?? null,
            'name' => $input['name'],
            'code' => $input['code'] ?? null,
            'purchase_date' => $input['purchase_date'],
            'purchase_cost' => $input['purchase_cost'],
            'salvage_value' => $input['salvage_value'] ?? 0,
            'useful_life_months' => $input['useful_life_months'],
            'depreciation_method' => 'straight_line',
            'asset_account_id' => $input['asset_account_id'] ?? null,
            'depreciation_account_id' => $input['depreciation_account_id'] ?? null,
            'accumulated_depreciation_account_id' => $input['accumulated_depreciation_account_id'] ?? null,
            'status' => 'active',
            'created_by' => $user_id,
        ]);
    }

    public function updateAsset($asset_id, array $input, $business_id)
    {
        $asset = FixedAsset::where('business_id', $business_id)->findOrFail($asset_id);
        $this->validateAsset($input, (float) $asset->purchase_cost, $asset->purchase_date->toDateString());
        if (($input['useful_life_months'] ?? 0) < $asset->depreciation_entries()->count()) {
            throw new \InvalidArgumentException(__('fixed_asset.error_useful_life_posted'));
        }
        $this->assertBelongsToBusiness($business_id, [
            'business_locations' => $input['location_id'] ?? null,
            'fixed_asset_categories' => $input['fixed_asset_category_id'] ?? null,
            'chart_of_accounts' => [
                $input['asset_account_id'] ?? null,
                $input['depreciation_account_id'] ?? null,
                $input['accumulated_depreciation_account_id'] ?? null,
            ],
        ]);
        $asset->fill([
            'location_id' => $input['location_id'] ?? null,
            'fixed_asset_category_id' => $input['fixed_asset_category_id'] ?? null,
            'name' => $input['name'],
            'code' => $input['code'] ?? null,
            'salvage_value' => $input['salvage_value'] ?? 0,
            'useful_life_months' => $input['useful_life_months'],
            'asset_account_id' => $input['asset_account_id'] ?? null,
            'depreciation_account_id' => $input['depreciation_account_id'] ?? null,
            'accumulated_depreciation_account_id' => $input['accumulated_depreciation_account_id'] ?? null,
        ]);
        $asset->save();

        return $asset;
    }

    public function disposeAsset($asset_id, $business_id, $disposed_date, $disposed_amount = 0)
    {
        $asset = FixedAsset::where('business_id', $business_id)->findOrFail($asset_id);

        if ($asset->status == 'disposed') {
            throw new \Exception(__('fixed_asset.already_disposed'));
        }
        if (empty($disposed_date) || strtotime($disposed_date) === false
            || \Carbon::parse($disposed_date)->lt($asset->purchase_date) || \Carbon::parse($disposed_date)->isFuture()) {
            throw new \InvalidArgumentException(__('fixed_asset.error_disposed_date'));
        }
        if ($disposed_amount < 0) {
            throw new \InvalidArgumentException(__('fixed_asset.error_disposed_amount'));
        }

        // the months it was used before disposal still depreciate (a missed
        // or not-yet-run monthly job would otherwise leave them out for good)
        $this->depreciateAsset($asset, $disposed_date, $this->journalUtil->isEnabled($business_id), auth()->id());

        $asset->status = 'disposed';
        $asset->disposed_date = $disposed_date;
        $asset->disposed_amount = $disposed_amount;
        $asset->save();

        return $asset;
    }

    /**
     * Runs straight-line depreciation for every active asset up to
     * $depreciation_date (defaults to today): one entry per month of use that
     * has ended and was not posted yet (see FixedAsset::depreciationDatesDue),
     * each with a matching journal entry when the business has GL enabled.
     * A scheduled/batch operation, so it calls JournalUtil directly rather
     * than through a listener. Running it again posts nothing new.
     */
    public function runMonthlyDepreciation($business_id, $depreciation_date = null, $user_id = null)
    {
        $depreciation_date = $depreciation_date ?? \Carbon::now()->toDateString();
        $gl_enabled = $this->journalUtil->isEnabled($business_id);

        $assets = FixedAsset::where('business_id', $business_id)->where('status', 'active')->with('category')->get();

        $results = ['posted' => 0, 'skipped' => 0];

        foreach ($assets as $asset) {
            $posted = $this->depreciateAsset($asset, $depreciation_date, $gl_enabled, $user_id);
            if ($posted > 0) {
                $results['posted'] += $posted;
            } else {
                $results['skipped']++;
            }
        }

        return $results;
    }

    /**
     * Posts the months of depreciation due on one asset up to $until.
     *
     * @return int entries posted
     */
    protected function depreciateAsset(FixedAsset $asset, $until, $gl_enabled, $user_id = null)
    {
        $posted = 0;

        foreach ($asset->depreciationDatesDue($until) as $month => $date) {
            $amount = $asset->monthlyDepreciationAmount($month == $asset->useful_life_months);

            DB::beginTransaction();
            try {
                $journal_entry_id = null;

                if ($gl_enabled && $amount > 0) {
                    $depreciation_account_id = $asset->depreciation_account_id_effective;
                    $accumulated_account_id = $asset->accumulated_depreciation_account_id_effective;

                    if (! empty($depreciation_account_id) && ! empty($accumulated_account_id)) {
                        $journal_entry = $this->journalUtil->postEntry($asset->business_id, [
                            ['chart_of_account_id' => $depreciation_account_id, 'debit' => $amount, 'credit' => 0],
                            ['chart_of_account_id' => $accumulated_account_id, 'debit' => 0, 'credit' => $amount],
                        ], $date, 'depreciation', $asset, __('fixed_asset.depreciation_narration', ['name' => $asset->name]), $user_id, $asset->location_id);

                        $journal_entry_id = $journal_entry->id ?? null;
                    } else {
                        \Log::emergency("FixedAssetUtil::depreciateAsset - asset {$asset->id} has no depreciation/accumulated-depreciation account configured");
                    }
                }

                // a zero month is still recorded: it counts as a month of the useful life
                FixedAssetDepreciationEntry::create([
                    'fixed_asset_id' => $asset->id,
                    'depreciation_date' => $date,
                    'amount' => $amount,
                    'journal_entry_id' => $journal_entry_id,
                    'created_by' => $user_id,
                ]);

                $asset->accumulated_depreciation += $amount;
                $asset->save();

                DB::commit();
                $posted++;
            } catch (\Exception $e) {
                DB::rollBack();
                \Log::emergency('File:'.$e->getFile().'Line:'.$e->getLine().'Message:'.$e->getMessage());

                break; // the later months wait for the next run, in order
            }
        }

        return $posted;
    }
}
