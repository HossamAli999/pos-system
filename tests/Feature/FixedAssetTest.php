<?php

namespace Tests\Feature;

use App\FixedAsset;
use App\Utils\FixedAssetUtil;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\UsesDemoBusiness;
use Tests\TestCase;

/**
 * Straight-line depreciation: one entry per month of use that has ended,
 * caught up after missed runs, never twice, and closed exactly at the end of
 * the useful life; plus the checks on the asset and disposal forms.
 */
class FixedAssetTest extends TestCase
{
    use UsesDemoBusiness;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpDemoBusiness();
    }

    private function util(): FixedAssetUtil
    {
        return app(FixedAssetUtil::class);
    }

    private function asset(array $values = []): FixedAsset
    {
        return $this->util()->createAsset($values + [
            'name' => 'Test van', 'purchase_date' => '2026-03-15', 'purchase_cost' => 1200,
            'salvage_value' => 0, 'useful_life_months' => 12, 'location_id' => $this->location_id,
        ], $this->business_id, $this->user->id);
    }

    private function account($category)
    {
        return DB::table('chart_of_accounts')->insertGetId([
            'business_id' => $this->business_id, 'name' => 'FA '.$category, 'account_category' => $category,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_each_ended_month_is_posted_once_and_missed_months_catch_up()
    {
        $asset = $this->asset();

        // eight months ended between 15 March and 1 December
        $this->util()->runMonthlyDepreciation($this->business_id, '2026-12-01');
        $asset->refresh();
        $this->assertEquals(800, (float) $asset->accumulated_depreciation);
        $this->assertSame(['2026-04-15', '2026-11-15'], [
            $asset->depreciation_entries->first()->depreciation_date->toDateString(),
            $asset->depreciation_entries->last()->depreciation_date->toDateString(),
        ]);

        // a second run in the same month posts nothing
        $this->util()->runMonthlyDepreciation($this->business_id, '2026-12-10');
        $this->assertSame(8, $asset->depreciation_entries()->count());

        $this->util()->runMonthlyDepreciation($this->business_id, '2026-12-20');
        $this->assertSame(9, $asset->depreciation_entries()->count());
    }

    public function test_nothing_is_posted_before_a_month_has_ended()
    {
        $asset = $this->asset(['purchase_date' => '2026-11-20']);

        $this->util()->runMonthlyDepreciation($this->business_id, '2026-12-01');

        $this->assertSame(0, $asset->depreciation_entries()->count());
        $this->assertEquals(0, (float) $asset->fresh()->accumulated_depreciation);
    }

    public function test_the_useful_life_ends_at_exactly_cost_less_salvage()
    {
        // 1000 over 3 months doesn't divide evenly
        $asset = $this->asset(['purchase_cost' => 1100, 'salvage_value' => 100, 'useful_life_months' => 3, 'purchase_date' => '2025-01-31']);

        $this->util()->runMonthlyDepreciation($this->business_id, '2026-12-01');
        $asset->refresh();

        $this->assertSame(3, $asset->depreciation_entries()->count());
        $this->assertEquals(1000, (float) $asset->accumulated_depreciation);
        $this->assertEquals(100, (float) $asset->net_book_value);
        // month-end purchase: the next months end on their last day, not in March
        $this->assertSame('2025-02-28', $asset->depreciation_entries->first()->depreciation_date->toDateString());
    }

    public function test_journal_entries_match_the_depreciation_when_the_ledger_is_on()
    {
        $business = \App\Business::find($this->business_id);
        $business->accounting_settings = ['enable_double_entry_accounting' => 1];
        $business->save();

        $asset = $this->asset([
            'depreciation_account_id' => $this->account('expense'),
            'accumulated_depreciation_account_id' => $this->account('asset'),
        ]);
        $this->util()->runMonthlyDepreciation($this->business_id, '2026-06-15');

        $entries = DB::table('journal_entries')->where('source_type', FixedAsset::class)->where('source_id', $asset->id)->get();
        $this->assertCount(3, $entries);
        $this->assertEquals($this->location_id, $entries->first()->location_id);
        $lines = DB::table('journal_lines')->whereIn('journal_entry_id', $entries->pluck('id'));
        $this->assertEquals(300, (float) (clone $lines)->sum('debit'));
        $this->assertEquals(300, (float) (clone $lines)->sum('credit'));
    }

    public function test_disposal_posts_the_months_used_and_checks_its_date()
    {
        $asset = $this->asset(['purchase_date' => now()->subMonths(5)->subDays(3)->toDateString()]);

        try {
            $this->util()->disposeAsset($asset->id, $this->business_id, now()->subMonths(6)->toDateString(), 0);
            $this->fail('a disposal before the purchase date was accepted');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame(__('fixed_asset.error_disposed_date'), $e->getMessage());
        }

        $this->util()->disposeAsset($asset->id, $this->business_id, now()->toDateString(), 300);
        $asset->refresh();

        $this->assertSame('disposed', $asset->status);
        $this->assertSame(5, $asset->depreciation_entries()->count());
        $this->assertEquals(500, (float) $asset->accumulated_depreciation);

        // a disposed asset is not depreciated again
        $this->util()->runMonthlyDepreciation($this->business_id, now()->addYear()->toDateString());
        $this->assertSame(5, $asset->depreciation_entries()->count());
    }

    /**
     * Ledger on, an asset with all three accounts, and a cash account. The
     * asset was bought five months and a few days ago: 1200 over 12 months.
     */
    private function ledgerAsset(bool $map_gain_loss = true): array
    {
        $business = \App\Business::find($this->business_id);
        $business->accounting_settings = ['enable_double_entry_accounting' => 1];
        $business->save();

        $accounts = [
            'asset' => $this->account('asset'), 'depr' => $this->account('expense'),
            'accum' => $this->account('asset'), 'cash' => $this->account('asset'), 'gain' => $this->account('income'),
        ];
        DB::table('chart_of_account_mappings')->where('business_id', $this->business_id)->where('mapping_key', 'asset_disposal_gain_loss')->delete();
        if ($map_gain_loss) {
            DB::table('chart_of_account_mappings')->insert([
                'business_id' => $this->business_id, 'mapping_key' => 'asset_disposal_gain_loss',
                'chart_of_account_id' => $accounts['gain'], 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        $asset = $this->asset([
            'purchase_date' => now()->subMonths(5)->subDays(3)->toDateString(),
            'asset_account_id' => $accounts['asset'], 'depreciation_account_id' => $accounts['depr'],
            'accumulated_depreciation_account_id' => $accounts['accum'],
        ]);

        return [$asset, $accounts];
    }

    /** debit minus credit per account on the disposal entry */
    private function disposalBalances(FixedAsset $asset): array
    {
        return DB::table('journal_lines')->where('journal_entry_id', $asset->disposal_journal_entry_id)
            ->get()->groupBy('chart_of_account_id')
            ->map(fn ($l) => round($l->sum('debit') - $l->sum('credit'), 2))->all();
    }

    public function test_a_sale_above_book_value_posts_the_gain()
    {
        [$asset, $a] = $this->ledgerAsset();

        // book value after 5 months: 1200 - 500 = 700; sold for 900
        $this->util()->disposeAsset($asset->id, $this->business_id, now()->toDateString(), 900, $a['cash']);
        $asset->refresh();

        $this->assertNotNull($asset->disposal_journal_entry_id);
        $this->assertSame($a['cash'], $asset->disposal_account_id);
        $this->assertEquals([
            $a['accum'] => 500.0, $a['cash'] => 900.0, $a['asset'] => -1200.0, $a['gain'] => -200.0,
        ], $this->disposalBalances($asset));
        $this->assertSame('fixed_asset', DB::table('journal_entries')->find($asset->disposal_journal_entry_id)->entry_type);
    }

    public function test_a_write_off_posts_the_book_value_as_a_loss()
    {
        [$asset, $a] = $this->ledgerAsset();

        $this->util()->disposeAsset($asset->id, $this->business_id, now()->toDateString(), 0);
        $asset->refresh();

        $this->assertEquals([
            $a['accum'] => 500.0, $a['asset'] => -1200.0, $a['gain'] => 700.0,
        ], $this->disposalBalances($asset));
    }

    public function test_a_disposal_the_ledger_cannot_post_changes_nothing()
    {
        // proceeds with no account to receive them
        [$asset, $a] = $this->ledgerAsset();
        try {
            $this->util()->disposeAsset($asset->id, $this->business_id, now()->toDateString(), 900);
            $this->fail('proceeds without an account were accepted');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame(__('fixed_asset.error_disposal_account_required'), $e->getMessage());
        }

        // no gain/loss account mapped: the catch-up depreciation rolls back too
        [$asset, $a] = $this->ledgerAsset(false);
        try {
            $this->util()->disposeAsset($asset->id, $this->business_id, now()->toDateString(), 900, $a['cash']);
            $this->fail('a disposal without a gain/loss account was posted');
        } catch (\Exception $e) {
            $this->assertStringContainsString(__('gl.mapping_asset_disposal_gain_loss'), $e->getMessage());
        }
        $asset->refresh();
        $this->assertSame('active', $asset->status);
        $this->assertSame(0, $asset->depreciation_entries()->count());
        $this->assertEquals(0, (float) $asset->accumulated_depreciation);
    }

    public function test_the_form_rejects_values_depreciation_cannot_use()
    {
        foreach ([
            ['salvage_value' => '1500', 'error' => 'error_salvage_value'],
            ['purchase_cost' => '0', 'error' => 'error_purchase_cost'],
            ['useful_life_months' => '0', 'error' => 'error_useful_life'],
            ['name' => ' ', 'error' => 'error_name_required'],
        ] as $case) {
            $error = $case['error'];
            unset($case['error']);
            $this->from('/fixed-assets/assets/create')->post('/fixed-assets/assets', $case + [
                'name' => 'Rejected asset', 'purchase_date' => '2026-01-10', 'purchase_cost' => '1000',
                'salvage_value' => '0', 'useful_life_months' => '12',
            ])->assertRedirect('/fixed-assets/assets/create')
                ->assertSessionHas('status', ['success' => false, 'msg' => __('fixed_asset.'.$error)]);
        }
        $this->assertSame(0, FixedAsset::where('name', 'Rejected asset')->count());

        $asset = $this->asset();
        $this->util()->runMonthlyDepreciation($this->business_id, '2026-09-01');
        $this->from('/fixed-assets/assets/'.$asset->id.'/edit')->put('/fixed-assets/assets/'.$asset->id, [
            'name' => 'Test van', 'salvage_value' => '0', 'useful_life_months' => '3',
        ])->assertSessionHas('status', ['success' => false, 'msg' => __('fixed_asset.error_useful_life_posted')]);
        $this->assertSame(12, $asset->fresh()->useful_life_months);
    }
}
