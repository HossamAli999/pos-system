<?php

namespace Tests\Feature;

use App\Variation;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\UsesDemoBusiness;
use Tests\TestCase;

/**
 * No price of a product is below zero, whichever way it is saved: a negative
 * selling price was taken and put on invoices as is.
 */
class ProductPriceTest extends TestCase
{
    use UsesDemoBusiness;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpDemoBusiness();
    }

    private function addProduct(array $overrides): ?object
    {
        $name = 'Price probe '.uniqid();
        $this->post('/products', $overrides + [
            'name' => $name, 'type' => 'single', 'unit_id' => DB::table('units')->where('business_id', $this->business_id)->value('id'),
            'barcode_type' => 'C128', 'tax_type' => 'exclusive', 'tax' => '', 'sku' => '', 'alert_quantity' => '5',
            'product_locations' => [$this->location_id], 'enable_stock' => 1,
            'single_dpp' => '10', 'single_dpp_inc_tax' => '10', 'profit_percent' => '50', 'single_dsp' => '15', 'single_dsp_inc_tax' => '15',
            'submit_type' => 'submit',
        ]);

        return DB::table('products')->where('business_id', $this->business_id)->where('name', $name)->first();
    }

    public function test_the_form_refuses_a_negative_price_and_keeps_what_was_typed()
    {
        $this->assertNotNull($this->addProduct([]), 'a normal product saves');

        $this->from('/products/create');
        $this->assertNull($this->addProduct(['single_dsp' => '-15', 'single_dsp_inc_tax' => '-15']), 'a negative selling price');
        $this->assertNull($this->addProduct(['single_dpp' => '-10', 'single_dpp_inc_tax' => '-10']), 'a negative purchase price');
        $this->assertNull($this->addProduct(['alert_quantity' => '-5']), 'a negative alert quantity');

        $r = $this->post('/products', ['name' => 'Kept', 'type' => 'single', 'single_dsp' => '-1', 'single_dsp_inc_tax' => '-1',
            'unit_id' => DB::table('units')->where('business_id', $this->business_id)->value('id'), 'product_locations' => [$this->location_id]]);
        $r->assertRedirect('/products/create');
        $this->assertSame('Kept', session()->getOldInput('name'));
    }

    public function test_no_way_of_saving_takes_a_negative_price()
    {
        $v = Variation::join('products as p', 'p.id', '=', 'variations.product_id')->where('p.business_id', $this->business_id)
            ->select('variations.*')->first();
        $this->expectException(\InvalidArgumentException::class);
        $v->update(['sell_price_inc_tax' => -1]);
    }
}
