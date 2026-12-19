<?php

namespace Tests\Feature;

use App\Product;
use App\Utils\ProductUtil;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\UsesDemoBusiness;
use Tests\TestCase;

/**
 * Variation names are data: quotes in them neither break nor change the
 * query, and a product only uses its own business's templates.
 */
class ProductVariationNameTest extends TestCase
{
    use UsesDemoBusiness;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpDemoBusiness();
    }

    private function product(): Product
    {
        return Product::create([
            'name' => 'Pizza '.uniqid(), 'business_id' => $this->business_id, 'type' => 'variable', 'sku' => 'PZ'.uniqid(),
            'unit_id' => DB::table('units')->where('business_id', $this->business_id)->value('id'),
            'tax_type' => 'exclusive', 'enable_stock' => 0, 'barcode_type' => 'C128', 'created_by' => $this->user->id,
        ]);
    }

    private function line(string $value): array
    {
        return ['value' => $value, 'default_purchase_price' => 5, 'dpp_inc_tax' => 5, 'profit_percent' => 0, 'default_sell_price' => 8, 'sell_price_inc_tax' => 8];
    }

    public function test_variation_names_with_quotes_are_saved_and_found_again()
    {
        $util = app(ProductUtil::class);
        $template = 'Size "'.uniqid().'"';

        // twice: the second product finds the template and value made by the first
        foreach ([1, 2] as $i) {
            $util->createVariableProductVariations($this->product(), [['name' => $template, 'variations' => [$this->line('12" round')]]], $this->business_id);
        }

        $template_id = DB::table('variation_templates')->where('business_id', $this->business_id)->where('name', $template)->value('id');
        $this->assertNotNull($template_id);
        $this->assertSame(1, DB::table('variation_templates')->where('business_id', $this->business_id)->where('name', $template)->count());
        $this->assertSame(1, DB::table('variation_value_templates')->where('variation_template_id', $template_id)->where('name', '12" round')->count());
    }

    public function test_a_product_cannot_use_another_business_template()
    {
        $other = DB::table('variation_templates')->insertGetId(['business_id' => DB::table('business')->where('id', '!=', $this->business_id)->value('id'), 'name' => 'Other', 'created_at' => now(), 'updated_at' => now()]);

        $this->expectException(\Illuminate\Database\Eloquent\ModelNotFoundException::class);
        app(ProductUtil::class)->createVariableProductVariations($this->product(), [['variation_template_id' => $other, 'variations' => [$this->line('A')]]], $this->business_id);
    }
}
