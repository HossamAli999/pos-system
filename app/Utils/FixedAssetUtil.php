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

    public function glEnabled($business_id)
    {
        return $this->journalUtil->isEnabled($business_id);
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

    /**
     * Disposes of (sells or writes off) an asset. Months of use before the
     * disposal date are depreciated first; then, with GL enabled, one entry
     * takes the asset off the books: its accumulated depreciation is
     * debited, the proceeds debit $disposal_account_id (cash or bank), its
     * cost is credited to the asset account and the difference goes to the
     * "gain/loss on asset disposal" mapping. All of it commits together.
     *
     * @throws \InvalidArgumentException with a message for the user
     */
    public function disposeAsset($asset_id, $business_id, $disposed_date, $disposed_amount = 0, $disposal_account_id = null)
    {
        $asset = FixedAsset::where('business_id', $business_id)->findOrFail($asset_id);

        if ($asset->status == 'disposed') {
            throw new \InvalidArgumentException(__('fixed_asset.already_disposed'));
        }
        if (empty($disposed_date) || strtotime($disposed_date) === false
            || \Carbon::parse($disposed_date)->lt($asset->purchase_date) || \Carbon::parse($disposed_date)->isFuture()) {
            throw new \InvalidArgumentException(__('fixed_asset.error_disposed_date'));
        }
        if (! is_numeric($disposed_amount) || $disposed_amount < 0) {
            throw new \InvalidArgumentException(__('fixed_asset.error_disposed_amount'));
        }
        $disposal_account_id = ! empty($disposal_account_id) ? (int) $disposal_account_id : null;
        $this->assertBelongsToBusiness($business_id, ['chart_of_accounts' => $disposal_account_id]);

        $gl_enabled = $this->journalUtil->isEnabled($business_id);
        if ($gl_enabled) {
            if (empty($asset->asset_account_id_effective) || empty($asset->accumulated_depreciation_account_id_effective)) {
                throw new \InvalidArgumentException(__('fixed_asset.error_disposal_accounts'));
            }
            if ($disposed_amount > 0 && empty($disposal_account_id)) {
                throw new \InvalidArgumentException(__('fixed_asset.error_disposal_account_required'));
            }
        }

        DB::beginTransaction();
        try {
            // the months it was used before disposal still depreciate (a missed
            // or not-yet-run monthly job would otherwise leave them out for good)
            $this->depreciateAsset($asset, $disposed_date, $gl_enabled, auth()->id());

            $journal_entry_id = null;
            if ($gl_enabled) {
                $journal_entry = $this->journalUtil->postEntry(
                    $business_id,
                    $this->disposalLines($asset, (float) $disposed_amount, $disposal_account_id),
                    $disposed_date,
                    'fixed_asset',
                    $asset,
                    __('fixed_asset.disposal_narration', ['name' => $asset->name]),
                    auth()->id(),
                    $asset->location_id
                );
                $journal_entry_id = $journal_entry->id ?? null;
            }

            $asset->status = 'disposed';
            $asset->disposed_date = $disposed_date;
            $asset->disposed_amount = $disposed_amount;
            $asset->disposal_account_id = $disposal_account_id;
            $asset->disposal_journal_entry_id = $journal_entry_id;
            $asset->save();

            DB::commit();
        } catch (\Exception $e) {
            DB::rollBack();

            throw $e;
        }

        return $asset;
    }

    /**
     * The journal lines that take $asset off the books for $proceeds.
     */
    protected function disposalLines(FixedAsset $asset, $proceeds, $disposal_account_id)
    {
        $cost = round((float) $asset->purchase_cost, 4);
        $accumulated = round((float) $asset->accumulated_depreciation, 4);
        $proceeds = round($proceeds, 4);
        $gain = round($proceeds - ($cost - $accumulated), 4);

        $lines = [];
        if ($accumulated > 0) {
            $lines[] = ['chart_of_account_id' => $asset->accumulated_depreciation_account_id_effective, 'debit' => $accumulated, 'credit' => 0];
        }
        if ($proceeds > 0) {
            $lines[] = ['chart_of_account_id' => $disposal_account_id, 'debit' => $proceeds, 'credit' => 0];
        }
        $lines[] = ['chart_of_account_id' => $asset->asset_account_id_effective, 'debit' => 0, 'credit' => $cost];
        if ($gain != 0) {
            $gain_loss_account = $this->journalUtil->getMappedAccount($asset->business_id, 'asset_disposal_gain_loss');
            $lines[] = $gain > 0
                ? ['chart_of_account_id' => $gain_loss_account->id, 'debit' => 0, 'credit' => $gain]
                : ['chart_of_account_id' => $gain_loss_account->id, 'debit' => -$gain, 'credit' => 0];
        }

        return $lines;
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
