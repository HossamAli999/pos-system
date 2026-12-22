<?php

namespace Tests\Feature;

use App\User;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\Feature\Concerns\UsesDemoBusiness;
use Tests\TestCase;

/**
 * An accountant limited to one location: reports, payments, journal entries
 * and fixed assets of the business's other locations stay out of view.
 */
class AccountantTest extends TestCase
{
    use UsesDemoBusiness;

    private array $ajax = ['X-Requested-With' => 'XMLHttpRequest'];

    private int $other_location;

    private User $accountant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpDemoBusiness();

        $role = Role::create(['name' => 'Accountant#'.$this->business_id, 'business_id' => $this->business_id, 'guard_name' => 'web']);
        $role->givePermissionTo(['account.access', 'gl.view_reports', 'journal_entry.view', 'journal_entry.create', 'fixed_asset.view',
            'fixed_asset.manage', 'profit_loss_report.view', 'expense_report.view', 'contacts_report.view', 'purchase_n_sell_report.view',
            'sell.payments', 'purchase.payments', 'customer.view', 'supplier.view']);
        $this->accountant = User::create(['surname' => '', 'first_name' => 'Branch', 'last_name' => 'Accountant', 'username' => 'branch_accountant_test',
            'email' => 'branch_accountant@example.invalid', 'password' => bcrypt('x'), 'business_id' => $this->business_id, 'language' => 'en',
            'allow_login' => 1, 'status' => 'active', 'user_type' => 'user']);
        $this->accountant->assignRole($role->name);
        $this->accountant->givePermissionTo(Permission::findOrCreate('location.'.$this->location_id, 'web'));
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();

        $this->other_location = DB::table('business_locations')->insertGetId([
            'business_id' => $this->business_id, 'name' => 'Second branch', 'country' => 'EG', 'state' => 'C', 'city' => 'C',
            'zip_code' => '1', 'invoice_scheme_id' => 1, 'invoice_layout_id' => 1, 'sale_invoice_layout_id' => 1,
            'is_active' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);

        // a sale, a purchase and an expense of 987,654.32 at the other location, paid
        $contact = DB::table('contacts')->where('business_id', $this->business_id)->where('type', 'customer')->value('id');
        foreach (['sell' => 'final', 'purchase' => 'received', 'expense' => 'final'] as $type => $status) {
            $id = DB::table('transactions')->insertGetId(['business_id' => $this->business_id, 'location_id' => $this->other_location,
                'type' => $type, 'status' => $status, 'payment_status' => 'paid', 'contact_id' => $contact, 'invoice_no' => 'B2-'.$type,
                'ref_no' => 'B2-'.$type, 'transaction_date' => now(), 'total_before_tax' => 987654.32, 'tax_amount' => 0,
                'final_total' => 987654.32, 'created_by' => 1, 'created_at' => now(), 'updated_at' => now()]);
            DB::table('transaction_payments')->insert(['business_id' => $this->business_id, 'transaction_id' => $id, 'amount' => 987654.32,
                'method' => 'cash', 'paid_on' => now(), 'created_by' => 1, 'payment_for' => $contact, 'payment_ref_no' => 'B2PAY-'.$type,
                'created_at' => now(), 'updated_at' => now()]);
        }
    }

    private function shows(string $url, User $user): bool
    {
        $period = '&start_date='.now()->subYear()->toDateString().'&end_date='.now()->addDay()->toDateString();
        $this->actingAs($user);
        $body = '';
        foreach (['', '&location_id='.$this->other_location] as $location) {
            $response = $this->get($url.'?x=1'.$location.$period, $this->ajax);
            $response->assertOk();
            $body .= $response->getContent();
        }

        return str_contains($body, '987,654') || str_contains($body, '987654');
    }

    public function test_reports_leave_out_the_other_locations()
    {
        $admin = User::findOrFail(1);
        foreach (['/reports/profit-loss', '/reports/expense-report', '/reports/customer-supplier', '/reports/sell-payment-report',
            '/reports/purchase-payment-report', '/account/payment-account-report', '/home/get-totals'] as $url) {
            // the admin's figures include the other location, so the check would see a leak
            $this->assertTrue($this->shows($url, $admin), "$url as admin");
            $this->assertFalse($this->shows($url, $this->accountant), "$url as the branch accountant");
        }
    }

    public function test_journal_entries_of_another_location_are_hidden()
    {
        $entry = DB::table('journal_entries')->insertGetId(['business_id' => $this->business_id, 'location_id' => $this->other_location,
            'entry_date' => now()->toDateString(), 'reference_number' => 'JE-BRANCH2', 'entry_type' => 'sell', 'is_posted' => 1,
            'created_by' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($this->accountant);

        $listed = collect($this->get('/accounting/journal-entries?draw=1&start=0&length=500', $this->ajax + ['Accept' => 'application/json'])->json('data'))
            ->pluck('reference_number');
        $this->assertNotContains('JE-BRANCH2', $listed);
        $this->get("/accounting/journal-entries/$entry")->assertNotFound();
        $this->post("/accounting/journal-entries/$entry/reverse");
        $this->assertSame(0, DB::table('journal_entries')->where('reversal_of_id', $entry)->count());
    }

    public function test_fixed_assets_of_another_location_are_out_of_reach()
    {
        $category = DB::table('fixed_asset_categories')->insertGetId(['business_id' => $this->business_id, 'name' => 'Vehicles',
            'created_at' => now(), 'updated_at' => now()]);
        $asset = DB::table('fixed_assets')->insertGetId(['business_id' => $this->business_id, 'location_id' => $this->other_location,
            'fixed_asset_category_id' => $category, 'name' => 'Branch 2 van', 'purchase_date' => now()->toDateString(), 'purchase_cost' => 1000,
            'salvage_value' => 0, 'useful_life_months' => 60, 'depreciation_method' => 'straight_line', 'accumulated_depreciation' => 0,
            'status' => 'active', 'created_by' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($this->accountant);

        $listed = collect($this->get('/fixed-assets/assets?draw=1&start=0&length=500', $this->ajax + ['Accept' => 'application/json'])->json('data'))
            ->pluck('name');
        $this->assertNotContains('Branch 2 van', $listed);
        $this->get("/fixed-assets/assets/$asset")->assertForbidden();
        $this->get("/fixed-assets/assets/$asset/edit")->assertForbidden();
        $this->post("/fixed-assets/assets/$asset/dispose", ['disposed_date' => now()->toDateString()])->assertForbidden();
        $this->assertSame('active', DB::table('fixed_assets')->where('id', $asset)->value('status'));
    }

    /** A balanced entry of $amount between two accounts of its own, at $location_id (null: business-wide). */
    private function ledgerEntry(?int $location_id, float $amount): void
    {
        $entry = DB::table('journal_entries')->insertGetId(['business_id' => $this->business_id, 'location_id' => $location_id,
            'entry_date' => now()->toDateString(), 'reference_number' => 'JE-'.$amount, 'entry_type' => 'manual', 'is_posted' => 1,
            'created_by' => 1, 'created_at' => now(), 'updated_at' => now()]);
        foreach (['debit', 'credit'] as $side) {
            $account = DB::table('chart_of_accounts')->insertGetId(['business_id' => $this->business_id, 'name' => "Test $side $amount",
                'account_category' => $side == 'debit' ? 'expense' : 'income', 'created_at' => now(), 'updated_at' => now()]);
            DB::table('journal_lines')->insert(['journal_entry_id' => $entry, 'chart_of_account_id' => $account,
                'debit' => $side == 'debit' ? $amount : 0, 'credit' => $side == 'credit' ? $amount : 0, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    public function test_ledger_reports_are_split_by_location()
    {
        $this->ledgerEntry($this->location_id, 1111.11);
        $this->ledgerEntry($this->other_location, 2222.22);
        $this->ledgerEntry(null, 3333.33);
        $amounts = ['1,111.11', '2,222.22', '3,333.33'];
        $seen = function (string $url) use ($amounts) {
            $body = $this->get($url)->assertOk()->getContent();

            return array_values(array_filter($amounts, fn ($a) => str_contains($body, $a)));
        };
        $period = 'start_date='.now()->subMonth()->toDateString().'&end_date='.now()->toDateString();

        $this->actingAs(User::findOrFail(1));
        $this->assertSame($amounts, $seen('/accounting/reports/trial-balance'));
        $this->assertSame(['2,222.22'], $seen('/accounting/reports/trial-balance?location_id='.$this->other_location));
        $this->assertSame(['2,222.22'], $seen("/accounting/reports/profit-and-loss?$period&location_id=".$this->other_location));

        // the branch accountant: their own location's entries, without the business-wide ones
        $this->actingAs($this->accountant);
        $this->assertSame(['1,111.11'], $seen('/accounting/reports/trial-balance'));
        $this->assertSame(['1,111.11'], $seen("/accounting/reports/profit-and-loss?$period"));
        $this->get('/accounting/reports/trial-balance?location_id='.$this->other_location)->assertForbidden();
        $this->get('/accounting/reports/balance-sheet?location_id='.$this->other_location)->assertForbidden();
    }

    public function test_a_manual_entry_of_the_branch_accountant_goes_to_their_location()
    {
        $debit = DB::table('chart_of_accounts')->insertGetId(['business_id' => $this->business_id, 'name' => 'Cash test', 'account_category' => 'asset', 'created_at' => now(), 'updated_at' => now()]);
        $credit = DB::table('chart_of_accounts')->insertGetId(['business_id' => $this->business_id, 'name' => 'Income test', 'account_category' => 'income', 'created_at' => now(), 'updated_at' => now()]);
        $lines = [['chart_of_account_id' => $debit, 'debit' => '40'], ['chart_of_account_id' => $credit, 'credit' => '40']];
        $this->actingAs($this->accountant);

        // business-wide, or another location: refused
        $this->post('/accounting/journal-entries', ['entry_date' => now()->toDateString(), 'lines' => $lines])->assertSessionHas('status.success', false);
        $this->post('/accounting/journal-entries', ['entry_date' => now()->toDateString(), 'lines' => $lines, 'location_id' => $this->other_location])
            ->assertSessionHas('status.success', false);

        $this->post('/accounting/journal-entries', ['entry_date' => now()->toDateString(), 'lines' => $lines, 'location_id' => $this->location_id])
            ->assertSessionHas('status.success', true);
        $this->assertSame($this->location_id, (int) DB::table('journal_entries')->where('entry_type', 'manual')->latest('id')->value('location_id'));
    }
}
