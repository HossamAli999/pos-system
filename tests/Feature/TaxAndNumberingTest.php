<?php

namespace Tests\Feature;

use App\Utils\TransactionUtil;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\UsesDemoBusiness;
use Tests\TestCase;

/**
 * Tax groups take only this business's single taxes, and invoice numbering
 * keeps to this business's schemes.
 */
class TaxAndNumberingTest extends TestCase
{
    use UsesDemoBusiness;

    private array $ajax = ['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpDemoBusiness();
    }

    private function tax(int $business_id, float $amount, int $group = 0): int
    {
        return DB::table('tax_rates')->insertGetId([
            'business_id' => $business_id, 'name' => 'T'.uniqid(), 'amount' => $amount,
            'is_tax_group' => $group, 'created_by' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_a_tax_group_keeps_to_this_businesss_single_taxes()
    {
        $other = DB::table('business')->where('id', '!=', $this->business_id)->value('id');
        $mine = $this->tax($this->business_id, 5);
        $foreign = $this->tax($other, 50);
        $group = $this->tax($this->business_id, 20, 1);

        $this->post('/group-taxes', ['name' => 'G1', 'taxes' => [$mine, $foreign, $group]], $this->ajax)
            ->assertJson(['success' => true]);
        $id = DB::table('tax_rates')->where('business_id', $this->business_id)->where('name', 'G1')->value('id');
        $this->assertEquals(5, (float) DB::table('tax_rates')->where('id', $id)->value('amount'));
        $this->assertEquals([$mine], DB::table('group_sub_taxes')->where('group_tax_id', $id)->pluck('tax_id')->all());

        $this->post('/group-taxes', ['name' => 'G2', 'taxes' => [$foreign]], $this->ajax)->assertJson(['success' => false]);
        $this->assertFalse(DB::table('tax_rates')->where('name', 'G2')->exists());

        $this->put('/group-taxes/'.$id, ['name' => 'G1', 'taxes' => [$foreign]], $this->ajax)->assertJson(['success' => false]);
        $this->assertEquals([$mine], DB::table('group_sub_taxes')->where('group_tax_id', $id)->pluck('tax_id')->all());
    }

    public function test_invoice_numbers_use_this_businesss_scheme()
    {
        $util = app(TransactionUtil::class);
        $other = DB::table('business')->where('id', '!=', $this->business_id)->value('id');
        $foreign_scheme = DB::table('invoice_schemes')->where('business_id', $other)->first();
        $default = DB::table('invoice_schemes')->where('business_id', $this->business_id)->where('is_default', 1)->first();
        $this->assertNotNull($default);

        // another business's scheme id falls back to this location's own scheme
        $before = (int) $default->invoice_count;
        $location_scheme = DB::table('business_locations')->where('id', $this->location_id)->value('invoice_scheme_id');
        $no1 = $util->getInvoiceNumber($this->business_id, 'final', $this->location_id, $foreign_scheme->id ?? 999999);
        $no2 = $util->getInvoiceNumber($this->business_id, 'final', $this->location_id);
        $this->assertNotEquals($no1, $no2);
        if ($foreign_scheme) {
            $this->assertEquals($foreign_scheme->invoice_count, DB::table('invoice_schemes')->where('id', $foreign_scheme->id)->value('invoice_count'));
        }
        if (empty($location_scheme) || $location_scheme == $default->id) {
            $this->assertEquals($before + 2, DB::table('invoice_schemes')->where('id', $default->id)->value('invoice_count'));
        }
    }
}
