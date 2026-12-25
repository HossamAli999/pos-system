<?php

namespace Tests\Feature\Api;

use App\Api\Records\Registry;
use App\User;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Api\Concerns\UsesRecords;
use Tests\TestCase;

/** The app's general screens: what each module answers, saves and refuses. */
class MobileRecordsTest extends TestCase
{
    use UsesRecords;

    public function test_every_module_lists_shows_and_offers_its_form()
    {
        $this->api('GET', '/me')->assertOk();
        $keys = array_keys(Registry::all());
        $this->assertNotEmpty($keys);
        foreach ($keys as $key) {
            $list = $this->api('GET', "/records/$key?q=a")->assertOk();
            $list = $this->api('GET', "/records/$key")->assertOk();
            $info = $list->json('module');
            $this->assertNotEmpty($info['title'], $key);
            if ($info['can_create']) {
                $this->assertNotEmpty($this->fields("/records/$key/new"), $key);
            }
            foreach ($info['filters'] as $f) {
                if (! empty($f['options'])) {
                    $this->api('GET', "/records/$key?{$f['key']}=".urlencode($f['options'][0]['id']))->assertOk();
                }
                $this->api('GET', "/records/$key?{$f['key']}=nothing-like-this")->assertStatus(422);
            }
            if ($row = $list->json('data.0')) {
                $shown = $this->api('GET', "/records/$key/{$row['id']}")->assertOk()->json('data');
                if ($shown['can_edit']) {
                    $this->fields("/records/$key/{$row['id']}/edit");
                }
            }
        }
    }

    public function test_nothing_opens_without_permission()
    {
        $user = User::create_user(['surname' => '', 'first_name' => 'No', 'username' => 'nothing'.uniqid(), 'password' => '123456',
            'business_id' => 1, 'allow_login' => 1, 'language' => 'en']);
        $user->forceFill(['business_id' => 1, 'allow_login' => 1])->save();
        $user->givePermissionTo('location.1');
        $this->token = $user->createToken('test')->accessToken;
        foreach (array_keys(Registry::all()) as $key) {
            // as in the portal, these two need their module and nothing else
            $open = in_array($key, ['kitchen', 'orders']);
            $this->assertSame($open ? 200 : 403, $this->api('GET', "/records/$key")->status(), $key);
            $this->api('POST', "/records/$key")->assertForbidden();
        }
    }

    public function test_master_data_is_added_changed_and_deleted()
    {
        $cases = [
            'brands' => [['name' => 'Nile'], ['name' => 'Nile 2', 'description' => 'x'], 'brands', 'name'],
            'units' => [['actual_name' => 'Box of six', 'short_name' => 'B6', 'define_base_unit' => true, 'base_unit_multiplier' => 6, 'base_unit_id' => DB::table('units')->where('business_id', 1)->whereNull('base_unit_id')->value('id')],
                ['short_name' => 'Bx6'], 'units', 'short_name'],
            'categories' => [['name' => 'Tea', 'parent_id' => DB::table('categories')->where('business_id', 1)->where('category_type', 'product')->where('parent_id', 0)->value('id')], ['name' => 'Green tea'], 'categories', 'name'],
            'warranties' => [['name' => 'One year', 'duration' => 1, 'duration_type' => 'years'], ['duration' => 2], 'warranties', 'duration'],
            'variations' => [['name' => 'Shade', 'values' => ['Light', 'Dark']], ['name' => 'Shades'], 'variation_templates', 'name'],
            'price-groups' => [['name' => 'Wholesale X'], ['name' => 'Wholesale Y'], 'selling_price_groups', 'name'],
            'customer-groups' => [['name' => 'Gold', 'price_calculation_type' => 'percentage', 'amount' => -10], ['amount' => -12.5], 'customer_groups', 'amount'],
            'tax-rates' => [['name' => 'Fourteen', 'amount' => 14], ['amount' => 15], 'tax_rates', 'amount'],
            'expense-categories' => [['name' => 'Fuel', 'code' => 'F1'], ['name' => 'Fuel 2'], 'expense_categories', 'name'],
            'commission-agents' => [['first_name' => 'Samir', 'cmmsn_percent' => 2.5], ['cmmsn_percent' => 3], 'users', 'cmmsn_percent'],
            'discounts' => [['name' => 'Eid', 'location_id' => 1, 'discount_type' => 'percentage', 'discount_amount' => 10], ['discount_amount' => 15], 'discounts', 'discount_amount'],
            'service-types' => [['name' => 'Delivery', 'packing_charge' => 5], ['packing_charge' => 7], 'types_of_services', 'packing_charge'],
            'tables' => [['name' => 'T-9', 'location_id' => 1], ['name' => 'T-10'], 'res_tables', 'name'],
            'modifiers' => [['name' => 'Extras', 'rows' => [['name' => 'Cheese', 'price' => 5]]], ['name' => 'Extra'], 'products', 'name'],
        ];
        foreach ($cases as $key => [$add, $change, $table, $column]) {
            $new = $this->fields("/records/$key/new");
            $required = collect($new)->first(fn ($f) => $f['required'] && empty($f['when']));
            $this->api('POST', "/records/$key", [$required['key'] => null] + $this->filled($new, $add))->assertStatus(422);
            $this->api('POST', "/records/$key", $this->filled($new, $add))->assertCreated();
            $id = $this->newest($key);
            $this->assertEquals(1, DB::table($table)->where('id', $id)->value('business_id'), $key);
            foreach ($add as $k => $v) {
                $k === $column && $this->assertEquals($v, DB::table($table)->where('id', $id)->value($k), $key);
            }
            $this->api('PUT', "/records/$key/$id", $this->filled($this->fields("/records/$key/$id/edit"), $change))->assertOk();
            $this->assertEquals($change[$column], DB::table($table)->where('id', $id)->value($column), $key);
            if ($this->api('GET', "/records/$key/$id")->assertOk()->json('data.can_delete')) {
                $this->api('DELETE', "/records/$key/$id")->assertOk();
                $this->api('GET', "/records/$key/$id")->assertNotFound();
            }
        }
        $unit = DB::table('units')->where('short_name', 'Bx6')->first();
        $this->assertEquals(6, $unit->base_unit_multiplier);
    }

    public function test_an_id_of_another_business_is_refused()
    {
        $brand = DB::table('brands')->where('business_id', 2)->value('id') ?? DB::table('brands')->insertGetId(['business_id' => 2, 'name' => 'Theirs', 'created_by' => 1]);
        $this->api('GET', "/records/brands/$brand")->assertNotFound();
        $this->api('PUT', "/records/brands/$brand", ['name' => 'Mine'])->assertNotFound();
        $this->api('DELETE', "/records/brands/$brand")->assertNotFound();
        $unit = DB::table('units')->where('business_id', 2)->value('id');
        $this->api('POST', '/records/units', ['actual_name' => 'x', 'short_name' => 'x', 'define_base_unit' => true, 'base_unit_multiplier' => 2, 'base_unit_id' => $unit])->assertStatus(422);
        $variation = DB::table('variations')->join('products', 'products.id', '=', 'variations.product_id')->where('business_id', 2)->value('variations.id');
        $form = $this->filled($this->fields('/records/stock-transfers/new'), ['location_id' => 1, 'transfer_location_id' => $this->otherLocation()]);
        $this->api('POST', '/records/stock-transfers', ['products' => [['variation_id' => $variation, 'quantity' => 1]]] + $form)->assertStatus(422);
        $contact = DB::table('contacts')->where('business_id', 2)->value('id');
        $this->api('POST', '/records/expenses', $this->filled($this->fields('/records/expenses/new'), ['final_total' => 5, 'contact_id' => $contact]))->assertStatus(422);
    }

    public function test_a_transfer_is_changed_sent_completed_and_deleted()
    {
        [$a, $b] = $this->stocked(2);
        $to = $this->otherLocation();
        $start = [$this->qty($a->id, 1), $this->qty($a->id, $to)];
        $form = $this->filled($this->fields('/records/stock-transfers/new'), ['location_id' => 1, 'transfer_location_id' => $to, 'status' => 'pending',
            'products' => [['variation_id' => $a->id, 'quantity' => 2], ['variation_id' => $b->id, 'quantity' => 1]], 'shipping_charges' => 5]);
        $this->api('POST', '/records/stock-transfers', $form)->assertCreated();
        $id = $this->newest('stock-transfers');
        $this->assertSame($start[0], $this->qty($a->id, 1));

        $edit = $this->fields("/records/stock-transfers/$id/edit");
        $lines = collect($edit)->firstWhere('key', 'products')['value'];
        $this->assertCount(2, $lines);
        // the second line goes, the first becomes 3; the locations cannot change
        $line = collect($lines)->firstWhere('variation_id', $a->id);
        $this->api('PUT', "/records/stock-transfers/$id", ['products' => [['quantity' => 3] + $line], 'location_id' => $to] + $this->filled($edit))->assertOk();
        $t = DB::table('transactions')->find($id);
        $this->assertEquals(1, $t->location_id);
        $this->assertEquals([3], DB::table('transaction_sell_lines')->where('transaction_id', $id)->pluck('quantity')->map(fn ($q) => (float) $q)->all());
        $this->assertEqualsWithDelta(3 * $line['price'] + 5, (float) $t->final_total, 0.01);

        $shown = $this->api('GET', "/records/stock-transfers/$id")->assertOk()->assertJsonPath('data.actions.0.key', 'status')->json('data');
        $this->assertSame('pending', $shown['status']['key']);
        $this->api('POST', "/records/stock-transfers/$id/status", ['status' => 'completed'])->assertOk();
        $this->assertSame([$start[0] - 3, $start[1] + 3], [$this->qty($a->id, 1), $this->qty($a->id, $to)]);
        $this->api('GET', "/records/stock-transfers/$id")->assertJsonPath('data.can_edit', false)->assertJsonPath('data.actions', []);
        $this->api('PUT', "/records/stock-transfers/$id", $form)->assertForbidden();
        $this->api('DELETE', "/records/stock-transfers/$id")->assertOk();
        $this->assertSame($start, [$this->qty($a->id, 1), $this->qty($a->id, $to)]);
    }

    public function test_an_adjustment_is_taken_back()
    {
        [$a] = $this->stocked();
        $start = $this->qty($a->id, 1);
        $this->api('POST', '/records/stock-adjustments', $this->filled($this->fields('/records/stock-adjustments/new'), ['location_id' => 1,
            'products' => [['variation_id' => $a->id, 'quantity' => 2]], 'additional_notes' => 'Broken']))->assertCreated();
        $this->assertSame($start - 2, $this->qty($a->id, 1));
        $id = $this->newest('stock-adjustments');
        $this->api('GET', "/records/stock-adjustments/$id")->assertOk()->assertJsonPath('data.can_edit', false);
        $this->api('DELETE', "/records/stock-adjustments/$id")->assertOk();
        $this->assertSame($start, $this->qty($a->id, 1));
    }

    public function test_an_expense_is_changed_paid_and_deleted()
    {
        $this->api('POST', '/records/expenses', $this->filled($this->fields('/records/expenses/new'), ['location_id' => 1, 'final_total' => 120.5, 'paid_amount' => 20.5,
            'additional_notes' => 'Rent', 'is_recurring' => true, 'recur_interval' => 1, 'recur_interval_type' => 'months']))->assertCreated();
        $id = $this->newest('expenses');
        $form = $this->filled($this->fields("/records/expenses/$id/edit"));
        $this->assertTrue($form['is_recurring']);
        $this->api('PUT', "/records/expenses/$id", ['final_total' => 100] + $form)->assertOk();
        $t = DB::table('transactions')->find($id);
        $this->assertEquals([100, 1, 'partial', 'months'], [(float) $t->final_total, $t->is_recurring, $t->payment_status, $t->recur_interval_type]);
        // not below what was paid
        $this->api('PUT', "/records/expenses/$id", ['final_total' => 10] + $form)->assertStatus(422);

        $pay = $this->api('GET', "/records/expenses/$id")->assertOk()->json('data.actions.0');
        $values = $this->filled($pay['fields']);
        $this->assertEquals(79.5, $values['amount']);
        $this->api('POST', "/records/expenses/$id/pay", $values)->assertOk();
        $this->assertSame('paid', DB::table('transactions')->where('id', $id)->value('payment_status'));
        $this->api('GET', "/records/expenses/$id")->assertJsonPath('data.actions', []);
        $this->api('DELETE', "/records/expenses/$id")->assertOk();
        $this->assertDatabaseMissing('transactions', ['id' => $id]);
    }

    public function test_the_menu_opens_these_in_the_app()
    {
        $flat = function ($items) use (&$flat) {
            return collect($items)->flatMap(fn ($i) => [[$i['path'], $i['route'] ?? null], ...$flat($i['children'])])->all();
        };
        $routes = collect($flat($this->api('GET', '/me')->assertOk()->json('menu')))->filter(fn ($r) => $r[1])->mapWithKeys(fn ($r) => [$r[0] => $r[1]]);
        $this->assertSame('/records/brands', $routes['/brands']);
        $this->assertSame('/records/expenses/new', $routes['/expenses/create']);
        $this->assertSame('/records/categories', $routes['/taxonomies?type=product']);
    }
}
