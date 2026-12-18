<?php

namespace Tests\Feature;

use App\Contact;
use App\User;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\Feature\Concerns\UsesDemoBusiness;
use Tests\TestCase;

/**
 * Who may change a contact, and what a contact's balance and opening
 * balance do.
 */
class ContactTest extends TestCase
{
    use UsesDemoBusiness;

    private array $ajax = ['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpDemoBusiness();
    }

    private function userWith(array $permissions): User
    {
        $role = Role::create(['name' => 'ContactTest#'.$this->business_id.'#'.uniqid(), 'guard_name' => 'web', 'business_id' => $this->business_id, 'is_default' => 0]);
        foreach ($permissions as $p) {
            Permission::findOrCreate($p, 'web');
        }
        $role->givePermissionTo($permissions);
        $username = 'contact_test_'.uniqid();
        $user = User::create(['surname' => '', 'first_name' => 'C', 'last_name' => 'T', 'username' => $username,
            'email' => $username.'@example.invalid', 'password' => bcrypt('x'), 'business_id' => $this->business_id,
            'language' => 'en', 'allow_login' => 1, 'status' => 'active', 'user_type' => 'user', ]);
        $user->assignRole($role->name);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->actingAs($user);

        return $user;
    }

    private function contact(string $type, $created_by): Contact
    {
        return Contact::create([
            'business_id' => $this->business_id, 'type' => $type, 'name' => 'Test '.$type, 'first_name' => 'Test',
            'contact_id' => 'CT'.uniqid(), 'created_by' => $created_by,
        ]);
    }

    private function update(Contact $contact, string $first_name)
    {
        return $this->put('/contacts/'.$contact->id, ['type' => $contact->type, 'first_name' => $first_name, 'contact_id' => $contact->contact_id], $this->ajax);
    }

    public function test_a_view_own_user_changes_only_their_own_contacts()
    {
        $others_customer = $this->contact('customer', $this->user->id);
        $others_supplier = $this->contact('supplier', $this->user->id);
        $user = $this->userWith(['customer.view_own']);
        $own = $this->contact('customer', $user->id);

        $this->update($others_customer, 'Changed')->assertForbidden();
        $this->update($others_supplier, 'Changed')->assertForbidden();
        $this->delete('/contacts/'.$others_customer->id, [], $this->ajax)->assertForbidden();
        $this->assertSame('Test', $others_customer->fresh()->first_name);
        $this->assertNotNull(Contact::find($others_customer->id));

        $this->update($own, 'Mine')->assertJson(['success' => true]);
        $this->assertSame('Mine', $own->fresh()->first_name);
    }

    public function test_customer_rights_do_not_reach_suppliers()
    {
        $supplier = $this->contact('supplier', $this->user->id);
        $customer = $this->contact('customer', $this->user->id);
        $this->userWith(['customer.update', 'customer.delete']);

        $this->update($supplier, 'Changed')->assertForbidden();
        $this->delete('/contacts/'.$supplier->id, [], $this->ajax)->assertForbidden();
        $this->assertSame('Test', $supplier->fresh()->first_name);

        $this->update($customer, 'Changed')->assertJson(['success' => true]);
    }

    private function creditSale(int $contact_id, float $paid): object
    {
        $this->openCashRegister();
        $v = $this->stockedVariation(2);
        $price = (float) $v->sell_price_inc_tax;
        $this->post('/pos', [
            'location_id' => $this->location_id, 'contact_id' => $contact_id, 'price_group' => 0,
            'sell_price_tax' => 'includes', 'transaction_date' => $this->formDate(), 'status' => 'final',
            'products' => [1 => [
                'product_type' => 'single', 'product_id' => $v->product_id, 'variation_id' => $v->variation_id,
                'enable_stock' => 1, 'quantity' => 1, 'unit_price' => $price, 'unit_price_inc_tax' => $price,
                'line_discount_type' => 'fixed', 'line_discount_amount' => 0, 'item_tax' => 0, 'tax_id' => '',
                'product_unit_id' => $v->unit_id, 'sub_unit_id' => $v->unit_id, 'base_unit_multiplier' => 1,
            ]],
            'discount_type' => 'percentage', 'discount_amount' => 0, 'rp_redeemed' => 0, 'rp_redeemed_amount' => 0,
            'tax_rate_id' => '', 'tax_calculation_amount' => 0, 'shipping_details' => '', 'shipping_charges' => 0,
            'advance_balance' => 0, 'sale_note' => '', 'staff_note' => '', 'final_total' => $price,
            'payment' => [['amount' => $paid, 'method' => 'cash'], 'change_return' => ['method' => 'cash']],
        ], $this->ajax)->assertOk();

        return $this->latestTransaction('sell');
    }

    private function newCustomer(float $opening_balance): Contact
    {
        $this->post('/contacts', [
            'type' => 'customer', 'contact_type_radio' => 'individual', 'first_name' => 'Balance', 'last_name' => 'Test',
            'contact_id' => 'BT'.uniqid(), 'mobile' => '0100'.rand(1000000, 9999999), 'opening_balance' => $opening_balance,
            'pay_term_number' => '', 'pay_term_type' => '', 'credit_limit' => '',
        ], $this->ajax)->assertJson(['success' => true]);

        return Contact::where('business_id', $this->business_id)->where('first_name', 'Balance')->latest('id')->first();
    }

    private function payDue(Contact $contact, float $amount, array $extra = []): bool
    {
        $this->post('/payments/pay-contact-due', array_merge([
            'contact_id' => $contact->id, 'amount' => $amount, 'method' => 'cash', 'paid_on' => $this->formDate(),
            'due_payment_type' => 'sell',
        ], $extra))->assertRedirect();

        return (bool) (session('status')['success'] ?? false);
    }

    private function due(Contact $contact): float
    {
        return round((float) app(\App\Utils\Util::class)->getContactDue($contact->id, $this->business_id), 2);
    }

    public function test_opening_balance_and_a_credit_sale_are_due_and_payment_clears_them_oldest_first()
    {
        $contact = $this->newCustomer(100);
        $this->assertSame(100.0, $this->due($contact));

        $sale = $this->creditSale($contact->id, 0);
        $total = (float) $sale->final_total;
        $this->assertSame(round(100 + $total, 2), $this->due($contact));

        // Part payment: pays the opening balance first, then part of the sale.
        $this->assertTrue($this->payDue($contact, 100 + $total / 2));
        $this->assertSame(round($total / 2, 2), $this->due($contact));
        $ob = DB::table('transactions')->where('contact_id', $contact->id)->where('type', 'opening_balance')->first();
        $this->assertSame('paid', $ob->payment_status);
        $this->assertSame('partial', DB::table('transactions')->find($sale->id)->payment_status);

        // Paying more than is due leaves the rest as an advance.
        $this->assertTrue($this->payDue($contact, $total / 2 + 30));
        $this->assertSame(0.0, $this->due($contact));
        $this->assertSame('paid', DB::table('transactions')->find($sale->id)->payment_status);
        $this->assertSame(30.0, round((float) $contact->fresh()->balance, 2));
    }

    public function test_a_zero_or_negative_payment_is_refused()
    {
        $contact = $this->newCustomer(100);
        $this->assertFalse($this->payDue($contact, 0));
        $this->assertFalse($this->payDue($contact, -50));
        $this->assertSame(100.0, $this->due($contact));
        $this->assertSame(0.0, round((float) $contact->fresh()->balance, 2));
        $this->assertSame(0, DB::table('transaction_payments')->where('payment_for', $contact->id)->count());
    }

    public function test_paying_back_an_advance_reduces_the_balance()
    {
        $contact = $this->newCustomer(0);
        $this->assertTrue($this->payDue($contact, 80));
        $this->assertSame(80.0, round((float) $contact->fresh()->balance, 2));

        $this->assertTrue($this->payDue($contact, 30, ['is_reverse' => 1]));
        $this->assertSame(50.0, round((float) $contact->fresh()->balance, 2));

        // Paying back more than the advance is refused.
        $this->assertFalse($this->payDue($contact, 60, ['is_reverse' => 1]));
        $this->assertSame(50.0, round((float) $contact->fresh()->balance, 2));
    }

    public function test_the_ledger_ends_on_the_contact_due()
    {
        $contact = $this->newCustomer(100);
        $sale = $this->creditSale($contact->id, 0);
        $this->assertTrue($this->payDue($contact, 40));

        $start = now()->subYear()->format('Y-m-d');
        $end = now()->addDay()->format('Y-m-d');
        $ledger = app(\App\Utils\TransactionUtil::class)->getLedgerDetails($contact->id, $start, $end);
        $this->assertEqualsWithDelta(100 + (float) $sale->final_total - 40, (float) $ledger['balance_due'], 0.01);
    }

    public function test_a_payment_of_another_business_cannot_be_seen_changed_or_deleted()
    {
        $foreign = DB::table('transaction_payments')->where('business_id', '!=', $this->business_id)
            ->whereNotNull('transaction_id')->first();
        if (! $foreign) {
            $this->markTestSkipped('No payment of another business in the seed.');
        }

        $this->delete('/payments/'.$foreign->id, [], $this->ajax)->assertNotFound();
        $this->get('/payments/'.$foreign->id.'/edit', $this->ajax)->assertNotFound();
        $this->put('/payments/'.$foreign->id, ['amount' => 1, 'method' => 'cash', 'paid_on' => $this->formDate()], $this->ajax)->assertNotFound();
        $this->get('/payments/view-payment/'.$foreign->id, $this->ajax)->assertNotFound();
        $this->get('/payments/'.$foreign->transaction_id, $this->ajax)->assertNotFound();
        $this->assertEquals($foreign->amount, DB::table('transaction_payments')->find($foreign->id)->amount);
    }

    public function test_deleting_a_due_payment_undoes_it()
    {
        $contact = $this->newCustomer(100);
        $this->assertTrue($this->payDue($contact, 130));
        $this->assertSame(0.0, $this->due($contact));
        $this->assertSame(30.0, round((float) $contact->fresh()->balance, 2));

        $parent = DB::table('transaction_payments')->where('payment_for', $contact->id)->whereNull('parent_id')->first();
        $this->delete('/payments/'.$parent->id, [], $this->ajax)->assertJson(['success' => true]);
        $this->assertSame(100.0, $this->due($contact));
        $this->assertSame(0.0, round((float) $contact->fresh()->balance, 2));

        // Deleting a payment back to the contact gives the advance back.
        $this->assertTrue($this->payDue($contact, 150));
        $this->assertTrue($this->payDue($contact, 20, ['is_reverse' => 1]));
        $this->assertSame(30.0, round((float) $contact->fresh()->balance, 2));
        $reverse = DB::table('transaction_payments')->where('payment_for', $contact->id)->where('is_advance', 0)->whereNull('transaction_id')->latest('id')->first();
        $this->delete('/payments/'.$reverse->id, [], $this->ajax)->assertJson(['success' => true]);
        $this->assertSame(50.0, round((float) $contact->fresh()->balance, 2));
    }
}
