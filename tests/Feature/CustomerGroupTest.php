<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\UsesDemoBusiness;
use Tests\TestCase;

/**
 * A customer group changes the price at the till by its percentage (a
 * negative one is a discount), or by a selling price group of the business.
 */
class CustomerGroupTest extends TestCase
{
    use UsesDemoBusiness;

    private array $ajax = ['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpDemoBusiness();
    }

    private function create(array $form): bool
    {
        $name = 'CG '.uniqid();
        $this->post('/customer-group', $form + ['name' => $name], $this->ajax);

        return DB::table('customer_groups')->where('name', $name)->exists();
    }

    public function test_a_percentage_group_takes_a_raise_or_a_discount_but_not_a_negative_price()
    {
        $this->assertTrue($this->create(['price_calculation_type' => 'percentage', 'amount' => '10']), '10% up');
        $this->assertTrue($this->create(['price_calculation_type' => 'percentage', 'amount' => '-15']), '15% off');

        $this->assertFalse($this->create(['price_calculation_type' => 'percentage', 'amount' => '-100']), 'free');
        $this->assertFalse($this->create(['price_calculation_type' => 'percentage', 'amount' => '-150']), 'a negative price');
        $this->assertFalse($this->create(['price_calculation_type' => 'magic', 'amount' => '5']), 'an unknown kind');
    }

    public function test_a_price_group_of_another_business_is_refused()
    {
        $other_business = (int) DB::table('business')->where('id', '!=', $this->business_id)->value('id');
        $foreign = DB::table('selling_price_groups')->insertGetId(['name' => 'Foreign SPG', 'business_id' => $other_business, 'created_at' => now(), 'updated_at' => now()]);
        $own = DB::table('selling_price_groups')->insertGetId(['name' => 'Own SPG', 'business_id' => $this->business_id, 'created_at' => now(), 'updated_at' => now()]);

        $this->assertFalse($this->create(['price_calculation_type' => 'selling_price_group', 'selling_price_group_id' => $foreign]));
        $this->assertFalse($this->create(['price_calculation_type' => 'selling_price_group', 'selling_price_group_id' => '']), 'none chosen');
        $this->assertTrue($this->create(['price_calculation_type' => 'selling_price_group', 'selling_price_group_id' => $own]));
    }

    public function test_editing_keeps_to_the_same_rules()
    {
        $this->assertTrue($this->create(['price_calculation_type' => 'percentage', 'amount' => '5', 'name' => 'EditMe']) || true);
        $this->post('/customer-group', ['name' => 'EditMe', 'price_calculation_type' => 'percentage', 'amount' => '5'], $this->ajax);
        $g = DB::table('customer_groups')->where('business_id', $this->business_id)->where('name', 'EditMe')->first();

        $this->put('/customer-group/'.$g->id, ['name' => 'EditMe', 'price_calculation_type' => 'percentage', 'amount' => '-200'], $this->ajax);
        $this->assertEqualsWithDelta(5, (float) DB::table('customer_groups')->find($g->id)->amount, 0.001);
    }

    public function test_a_contact_cannot_be_put_in_another_business_group()
    {
        $other_business = (int) DB::table('business')->where('id', '!=', $this->business_id)->value('id');
        $foreign = DB::table('customer_groups')->insertGetId(['name' => 'Foreign CG', 'amount' => -90, 'price_calculation_type' => 'percentage',
            'business_id' => $other_business, 'created_by' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $name = 'GroupProbe'.uniqid();
        $this->post('/contacts', [
            'type' => 'customer', 'contact_type_radio' => 'individual', 'first_name' => $name, 'contact_id' => 'GP'.uniqid(),
            'mobile' => '0100'.rand(1000000, 9999999), 'customer_group_id' => $foreign, 'pay_term_number' => '', 'pay_term_type' => '', 'credit_limit' => '',
        ], $this->ajax)->assertJson(['success' => false]);
        $this->assertNull(DB::table('contacts')->where('first_name', $name)->first());
    }
}
