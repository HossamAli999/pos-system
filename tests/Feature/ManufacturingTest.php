<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\UsesDemoBusiness;
use Tests\TestCase;

/**
 * The built-in manufacturing module: a product that is a raw material of a
 * bill of materials must not be deletable, or the BOM would silently lose it
 * (bom_items cascades on product delete).
 */
class ManufacturingTest extends TestCase
{
    use UsesDemoBusiness;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpDemoBusiness();
    }

    public function test_a_raw_material_of_a_bill_of_materials_cannot_be_deleted()
    {
        //a product with no purchase/opening stock lines, so nothing else blocks the delete
        $raw = DB::table('products')
            ->where('business_id', $this->business_id)
            ->whereNotIn('id', DB::table('purchase_lines')->select('product_id'))
            ->first();
        if (empty($raw)) {
            $this->markTestSkipped('No product without stock lines in the demo data.');
        }
        $output = DB::table('products')->where('business_id', $this->business_id)->where('id', '!=', $raw->id)->first();

        $bom_id = DB::table('bill_of_materials')->insertGetId([
            'business_id' => $this->business_id,
            'product_id' => $output->id,
            'variation_id' => DB::table('variations')->where('product_id', $output->id)->value('id'),
            'output_quantity' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('bom_items')->insert([
            'bill_of_material_id' => $bom_id,
            'raw_material_product_id' => $raw->id,
            'raw_material_variation_id' => DB::table('variations')->where('product_id', $raw->id)->value('id'),
            'quantity_required' => 2,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->delete('/products/'.$raw->id, [], ['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json'])
            ->assertOk()
            ->assertJson(['success' => false, 'msg' => __('manufacturing.used_as_raw_material')]);

        $this->assertDatabaseHas('products', ['id' => $raw->id]);
        $this->assertDatabaseHas('bom_items', ['bill_of_material_id' => $bom_id, 'raw_material_product_id' => $raw->id]);
    }
}
