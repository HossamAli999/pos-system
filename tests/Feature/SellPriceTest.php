<?php

namespace Tests\Feature;

use App\User;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\Feature\Concerns\UsesDemoBusiness;
use Tests\TestCase;

/**
 * A user who may not change prices or discounts on the POS screen cannot
 * do so with a request built by hand either.
 */
class SellPriceTest extends TestCase
{
    use UsesDemoBusiness;

    private array $ajax = ['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpDemoBusiness();
    }

    private function cashier(array $extra = []): User
    {
        $permissions = array_merge(['sell.create', 'sell.view', 'location.'.$this->location_id], $extra);
        $role = Role::create(['name' => 'PriceTest#'.$this->business_id.'#'.uniqid(), 'guard_name' => 'web', 'business_id' => $this->business_id, 'is_default' => 0]);
        foreach ($permissions as $p) {
            Permission::findOrCreate($p, 'web');
        }
        $role->givePermissionTo($permissions);
        $username = 'price_test_'.uniqid();
        $user = User::create(['surname' => '', 'first_name' => 'P', 'last_name' => 'T', 'username' => $username,
            'email' => $username.'@example.invalid', 'password' => bcrypt('x'), 'business_id' => $this->business_id,
            'language' => 'en', 'allow_login' => 1, 'status' => 'active', 'user_type' => 'user', ]);
        $user->assignRole($role->name);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        DB::table('cash_registers')->insert(['business_id' => $this->business_id, 'location_id' => $this->location_id,
            'user_id' => $user->id, 'status' => 'open', 'created_at' => now(), 'updated_at' => now(), ]);
        $this->actingAs($user);

        return $user;
    }

    private function sell(object $v, float $unit_price, float $inc_tax, float $discount = 0, array $order_discount = ['percentage', 0])
    {
        $total = $inc_tax;

        return $this->post('/pos', [
            'location_id' => $this->location_id,
            'contact_id' => DB::table('contacts')->where('business_id', $this->business_id)->where('is_default', 1)->value('id'),
            'price_group' => 0, 'sell_price_tax' => 'includes', 'transaction_date' => $this->formDate(), 'status' => 'final',
            'products' => [1 => [
                'product_type' => 'single', 'product_id' => $v->product_id, 'variation_id' => $v->variation_id,
                'enable_stock' => 1, 'quantity' => 1, 'unit_price' => $unit_price, 'unit_price_inc_tax' => $inc_tax,
                'line_discount_type' => 'fixed', 'line_discount_amount' => $discount, 'item_tax' => 0, 'tax_id' => '',
                'product_unit_id' => $v->unit_id, 'sub_unit_id' => $v->unit_id, 'base_unit_multiplier' => 1,
            ]],
            'discount_type' => $order_discount[0], 'discount_amount' => $order_discount[1], 'rp_redeemed' => 0, 'rp_redeemed_amount' => 0,
            'tax_rate_id' => '', 'tax_calculation_amount' => 0, 'shipping_details' => '', 'shipping_charges' => 0,
            'advance_balance' => 0, 'sale_note' => '', 'staff_note' => '', 'final_total' => $total,
            'payment' => [['amount' => $total, 'method' => 'cash'], 'change_return' => ['method' => 'cash']],
        ], $this->ajax);
    }

    /** A product without tax or discount rule, so its list price is its default sell price. */
    private function plainVariation(): object
    {
        $v = DB::table('variations as v')->join('products as p', 'p.id', '=', 'v.product_id')
            ->join('variation_location_details as vld', function ($j) {
                $j->on('vld.variation_id', '=', 'v.id')->where('vld.location_id', $this->location_id);
            })
            ->where('p.business_id', $this->business_id)->where('p.type', 'single')->where('p.enable_stock', 1)
            ->whereNull('p.tax')->where('vld.qty_available', '>=', 3)->where('v.default_sell_price', '>', 5)
            ->select('v.id as variation_id', 'v.product_id', 'p.unit_id', 'v.default_sell_price')->first();
        if (! $v) {
            $this->markTestSkipped('No untaxed stocked product in the demo data.');
        }
        DB::table('discounts')->where('business_id', $this->business_id)->update(['is_active' => 0]);

        return $v;
    }

    public function test_a_cashier_sells_at_the_list_price_but_not_below_it()
    {
        $v = $this->plainVariation();
        $price = (float) $v->default_sell_price;
        $this->cashier();
        $before = DB::table('transactions')->where('business_id', $this->business_id)->where('type', 'sell')->count();

        $this->sell($v, $price, $price)->assertJson(['success' => 1]);
        $this->sell($v, $price - 5, $price - 5)->assertJson(['success' => 0]);
        // list price, but a lower price with tax (which is what the total adds up)
        $this->sell($v, $price, 1)->assertJson(['success' => 0]);
        // a discount the cashier may not give
        $this->sell($v, $price, $price - 5, 5)->assertJson(['success' => 0]);
        // a higher price is fine
        $this->sell($v, $price + 3, $price + 3)->assertJson(['success' => 1]);

        $this->assertSame($before + 2, DB::table('transactions')->where('business_id', $this->business_id)->where('type', 'sell')->count());
    }

    public function test_with_the_permissions_a_user_may_change_price_and_discount()
    {
        $v = $this->plainVariation();
        $price = (float) $v->default_sell_price;
        $this->cashier(['edit_product_price_from_pos_screen', 'edit_product_discount_from_pos_screen']);

        $this->sell($v, $price - 5, $price - 5)->assertJson(['success' => 1]);
        $this->sell($v, $price, $price - 2, 2)->assertJson(['success' => 1]);
        $this->sell($v, -1, -1)->assertJson(['success' => 0]);
    }

    public function test_the_order_discount_follows_the_screen_rights_and_the_users_maximum()
    {
        $v = $this->plainVariation();
        $price = (float) $v->default_sell_price;
        DB::table('business')->where('id', $this->business_id)->update(['default_sales_discount' => 5]);

        $user = $this->cashier();
        $this->sell($v, $price, $price, 0, ['percentage', 5])->assertJson(['success' => 1]);   // the default
        $this->sell($v, $price, $price, 0, ['percentage', 0])->assertJson(['success' => 1]);   // none
        $this->sell($v, $price, $price, 0, ['percentage', 30])->assertJson(['success' => 0]);
        $this->sell($v, $price, $price, 0, ['fixed', 3])->assertJson(['success' => 0]);

        // with the right, up to the user's maximum
        $user->givePermissionTo(Permission::findOrCreate('edit_product_discount_from_pos_screen', 'web'));
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $user->max_sales_discount_percent = 10;
        $user->save();
        $this->sell($v, $price, $price, 0, ['percentage', 10])->assertJson(['success' => 1]);
        $this->sell($v, $price, $price, 0, ['percentage', 15])->assertJson(['success' => 0]);
        $this->sell($v, $price, $price, 0, ['percentage', -5])->assertJson(['success' => 0]);
    }
}
