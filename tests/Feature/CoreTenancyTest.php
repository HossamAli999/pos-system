<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\UsesDemoBusiness;
use Tests\TestCase;

/**
 * Settings and records of the core modules that another business's id must
 * not reach (found by tests/tools/tenancy_probe.php), and actions that a plain
 * link must not carry out.
 */
class CoreTenancyTest extends TestCase
{
    use UsesDemoBusiness;

    private array $ajax = ['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json'];

    private int $other = 2;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpDemoBusiness();
    }

    private function row(string $table, $id): string
    {
        return json_encode(DB::table($table)->find($id));
    }

    public function test_another_business_invoice_scheme_is_not_changed()
    {
        $id = DB::table('invoice_schemes')->where('business_id', $this->other)->value('id');
        DB::table('invoice_schemes')->where('id', $id)->update(['is_default' => 0]);
        $before = $this->row('invoice_schemes', $id);

        $this->put("/invoice-schemes/$id", ['name' => 'Taken', 'scheme_type' => 'blank', 'prefix' => 'X', 'start_number' => 1,
            'total_digits' => 4, 'number_type' => 'sequential'], $this->ajax);
        $this->get("/invoice-schemes/set_default/$id", $this->ajax);
        $this->delete("/invoice-schemes/$id", [], $this->ajax);

        $this->assertSame($before, $this->row('invoice_schemes', $id));
    }

    public function test_barcode_settings_of_another_business_or_shared_presets_are_not_changed()
    {
        $base = ['description' => 'x', 'width' => 3, 'height' => 2, 'paper_width' => 8, 'paper_height' => 11, 'top_margin' => 0.1,
            'left_margin' => 0.1, 'row_distance' => 0, 'col_distance' => 0, 'stickers_in_one_row' => 2, 'stickers_in_one_sheet' => 20,
            'is_default' => 0, 'is_continuous' => 0, 'created_at' => now(), 'updated_at' => now()];
        $theirs = DB::table('barcodes')->insertGetId($base + ['name' => 'Theirs', 'business_id' => $this->other]);
        $preset = DB::table('barcodes')->insertGetId($base + ['name' => 'Preset', 'business_id' => null]);

        foreach ([$theirs, $preset] as $id) {
            $before = $this->row('barcodes', $id);
            $this->put("/barcodes/$id", ['name' => 'Taken'] + $base);
            $this->get("/barcodes/set_default/$id", $this->ajax);
            $this->delete("/barcodes/$id", [], $this->ajax);
            $this->assertSame($before, $this->row('barcodes', $id));
        }

        // its own setting it still edits
        $own = DB::table('barcodes')->insertGetId($base + ['name' => 'Own', 'business_id' => $this->business_id]);
        $this->put("/barcodes/$own", ['name' => 'Renamed'] + $base);
        $this->assertSame('Renamed', DB::table('barcodes')->where('id', $own)->value('name'));
    }

    public function test_another_business_stock_adjustment_is_not_deleted()
    {
        $id = DB::table('transactions')->insertGetId(['business_id' => $this->other, 'location_id' => 1, 'type' => 'stock_adjustment',
            'status' => 'received', 'ref_no' => 'THEIRS', 'transaction_date' => now(), 'created_by' => 1, 'created_at' => now(), 'updated_at' => now()]);

        $this->delete("/stock-adjustments/$id", [], $this->ajax);

        $this->assertNotNull(DB::table('transactions')->find($id));
    }

    public function test_another_business_account_transaction_is_not_read_or_changed()
    {
        $account = DB::table('accounts')->insertGetId(['business_id' => $this->other, 'name' => 'Their bank', 'account_number' => 'SECRET-1',
            'created_by' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $id = DB::table('account_transactions')->insertGetId(['account_id' => $account, 'type' => 'credit', 'sub_type' => 'deposit',
            'amount' => 50, 'operation_date' => now(), 'note' => 'their note', 'created_by' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $before = $this->row('account_transactions', $id);

        $this->get("/account/edit-account-transaction/$id", $this->ajax)->assertNotFound();
        $this->post("/account/update-account-transaction/$id", ['amount' => 1, 'note' => 'x', 'operation_date' => $this->formDate(),
            'account_id' => $account], $this->ajax)->assertJson(['success' => false]);
        $this->get("/account/delete-account-transaction/$id", $this->ajax);

        $this->assertSame($before, $this->row('account_transactions', $id));
    }

    public function test_another_business_commission_agent_is_not_shown()
    {
        $id = DB::table('users')->where('business_id', $this->other)->value('id');

        $this->get("/sales-commission-agents/$id/edit", $this->ajax)->assertNotFound();
    }

    public function test_a_plain_link_does_not_change_data()
    {
        $location = DB::table('business_locations')->where('business_id', $this->business_id)->first();

        $this->get("/business-location/activate-deactivate/{$location->id}")->assertStatus(405);
        $this->assertSame($location->is_active, DB::table('business_locations')->where('id', $location->id)->value('is_active'));

        $this->get('/revert-sale-import/some-batch')->assertStatus(405);
    }

    public function test_reverting_an_import_with_no_sales_says_so()
    {
        $this->post('/revert-sale-import/no-such-batch')->assertRedirect();
        $this->assertSame(['success' => 0, 'msg' => __('lang_v1.error_import_batch_not_found')], session('status'));
    }

    public function test_pages_cannot_be_framed_by_another_site()
    {
        $this->get('/home')->assertHeader('X-Frame-Options', 'SAMEORIGIN')->assertHeader('X-Content-Type-Options', 'nosniff');
    }
}
