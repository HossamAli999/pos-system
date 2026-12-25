<?php

namespace Tests\Feature\Api;

use Illuminate\Support\Facades\DB;
use Tests\Feature\Api\Concerns\UsesRecords;
use Tests\TestCase;

/** HR and payroll, manufacturing, assets, van sales, the ledger, the restaurant, CRM set-up and users in the app's general screens. */
class MobileOperationsRecordsTest extends TestCase
{
    use UsesRecords;

    /** Adds a record with the form's own defaults and $values on top; its id. */
    private function add(string $module, array $values): int
    {
        $this->api('POST', "/records/$module", $this->filled($this->fields("/records/$module/new"), $values))->assertCreated();

        return $this->newest($module);
    }

    private function change(string $module, int $id, array $values)
    {
        return $this->api('PUT', "/records/$module/$id", $this->filled($this->fields("/records/$module/$id/edit"), $values))->assertOk();
    }

    private function act(string $module, int $id, string $key, array $values = [])
    {
        $action = collect($this->api('GET', "/records/$module/$id")->assertOk()->json('data.actions'))->firstWhere('key', $key);
        $this->assertNotNull($action, "$module has no $key");

        return $this->api('POST', "/records/$module/$id/$key", $this->filled($action['fields'], $values));
    }

    private function keys(string $module, int $id): array
    {
        return collect($this->api('GET', "/records/$module/$id")->assertOk()->json('data.actions'))->pluck('key')->all();
    }

    public function test_every_module_opens_in_both_languages()
    {
        foreach (['en', 'ar'] as $lang) {
            DB::table('users')->where('id', 1)->update(['language' => $lang]);
            foreach (array_keys(\App\Api\Records\Registry::all()) as $key) {
                $list = $this->api('GET', "/records/$key");
                $this->assertSame(200, $list->status(), "$key: ".$list->getContent());
                $this->assertStringNotContainsString('lang_v1.', $list->getContent(), $key);
                if ($list->json('module.can_create')) {
                    $form = $this->api('GET', "/records/$key/new");
                    $this->assertSame(200, $form->status(), "$key: ".$form->getContent());
                    $this->assertNotEmpty($form->json('data.fields'), $key);
                }
            }
        }
    }

    public function test_an_employee_is_hired_paid_and_leaves()
    {
        $dept = $this->add('departments', ['name' => 'App dept']);
        $job = $this->add('designations', ['name' => 'App job', 'department_id' => $dept]);
        $shift = $this->add('shifts', ['name' => 'App shift', 'start_time' => '09:00', 'end_time' => '17:00', 'grace_minutes' => 10]);
        $id = $this->add('employees', ['first_name' => 'Mona', 'last_name' => 'Ali', 'department_id' => $dept, 'designation_id' => $job, 'attendance_shift_id' => $shift, 'date_of_joining' => '2020-01-01']);
        $this->change('employees', $id, ['phone' => '0100']);
        $e = \App\Employee::find($id);
        $this->assertEquals(['0100', $dept, $job, $shift, '2020-01-01'], [$e->phone, $e->department_id, $e->designation_id, $e->currentShift()->id, $e->date_of_joining->toDateString()]);

        $bonus = $this->add('payroll-components', ['name' => 'App bonus', 'type' => 'earning']);
        $cut = $this->add('payroll-components', ['name' => 'App cut', 'type' => 'deduction']);
        $this->act('employees', $id, 'salary', ['effective_from' => '2020-01-01', 'basic_salary' => 1000.5, 'components' => [
            ['payroll_component_id' => $bonus, 'calc_type' => 'fixed', 'amount' => 100], ['payroll_component_id' => $cut, 'calc_type' => 'percentage_of_basic', 'percentage' => 10],
        ]])->assertOk();
        $this->assertEquals(1000.5, (float) $e->currentSalaryStructure()->basic_salary);
        $this->assertCount(2, $e->currentSalaryStructure()->components);

        $run = $this->add('payroll-runs', ['pay_period_start' => '2024-02-01', 'pay_period_end' => '2024-02-29', 'pay_date' => '2024-02-29']);
        $slip = DB::table('payslips')->where('payroll_run_id', $run)->where('employee_id', $id)->first();
        $this->assertNotNull($slip);
        $this->assertEqualsWithDelta(1100.5, (float) $slip->gross_earnings, 0.01);
        $this->api('GET', "/records/payslips/{$slip->id}")->assertOk()->assertJsonPath('data.amount', (float) $slip->net_pay);
        $this->assertSame(['approve', 'cancel'], $this->keys('payroll-runs', $run));
        $this->act('payroll-runs', $run, 'approve')->assertOk();
        $this->assertSame(['post', 'cancel'], $this->keys('payroll-runs', $run));
        $account = \App\Account::create(['business_id' => 1, 'name' => 'App bank', 'account_number' => '1', 'created_by' => 1])->id;
        $this->act('payroll-runs', $run, 'post', ['account_id' => $account])->assertOk();
        $this->assertSame('paid', DB::table('payroll_runs')->find($run)->status);

        $log = $this->add('attendance-log', ['employee_id' => $id, 'attendance_date' => '2024-02-05', 'clock_in' => '09:00', 'clock_out' => '17:30', 'status' => 'present']);
        $this->assertEquals(8.5, (float) DB::table('attendance_logs')->find($log)->total_hours);
        $this->change('attendance-log', $log, ['clock_out' => '18:00']);
        $this->assertEquals(9, (float) DB::table('attendance_logs')->find($log)->total_hours);

        $this->act('employees', $id, 'terminate', ['status' => 'resigned', 'termination_date' => '2024-03-01'])->assertOk();
        $this->assertSame('resigned', $e->fresh()->status);
        $this->assertNotContains('terminate', $this->keys('employees', $id));

        $leave = $this->add('leave-types', ['name' => 'App leave', 'days_allowed_per_year' => 21, 'is_paid' => true]);
        $this->assertEquals([21, 1, 0], array_values((array) DB::table('leave_types')->where('id', $leave)->first(['days_allowed_per_year', 'is_paid', 'carry_forward'])));
        $day = $this->add('holidays', ['name' => 'App day', 'date' => '2027-01-07']);
        $this->api('DELETE', "/records/holidays/$day")->assertOk();
        $this->api('DELETE', "/records/leave-types/$leave")->assertOk();
    }

    public function test_a_product_is_made_from_its_materials()
    {
        [$raw, $made] = $this->stocked(2);
        $bom = $this->add('boms', ['product' => [['variation_id' => $made->id]], 'output_quantity' => 1, 'items' => [['variation_id' => $raw->id, 'quantity' => 2, 'wastage_percent' => 0]]]);
        $this->change('boms', $bom, ['is_active' => true]);
        $this->assertEquals([2, 1, 2.0], [(int) DB::table('bill_of_materials')->find($bom)->version, DB::table('bom_items')->where('bill_of_material_id', $bom)->count(), (float) DB::table('bom_items')->where('bill_of_material_id', $bom)->value('quantity_required')]);
        $start = [$this->qty($raw->id, 1), $this->qty($made->id, 1)];
        $order = $this->add('work-orders', ['bill_of_material_id' => $bom, 'location_id' => 1, 'planned_quantity' => 2]);
        $this->act('work-orders', $order, 'start')->assertOk();
        $this->act('work-orders', $order, 'complete', ['produced_quantity' => 1])->assertOk();
        $this->assertSame([$start[0] - 2, $start[1] + 1], [$this->qty($raw->id, 1), $this->qty($made->id, 1)]);
        $this->assertSame([], $this->keys('work-orders', $order));
        $this->api('GET', "/records/boms/$bom")->assertJsonPath('data.can_delete', false);
        $other = $this->add('work-orders', ['bill_of_material_id' => $bom, 'location_id' => 1, 'planned_quantity' => 1]);
        $this->act('work-orders', $other, 'cancel')->assertOk();
        $this->assertSame('cancelled', DB::table('work_orders')->find($other)->status);
    }

    public function test_an_asset_is_bought_and_disposed_of()
    {
        $kind = $this->add('asset-categories', ['name' => 'App machines']);
        $id = $this->add('assets', ['name' => 'Oven', 'fixed_asset_category_id' => $kind, 'purchase_date' => '2026-01-01', 'purchase_cost' => 1200.75, 'salvage_value' => 0, 'useful_life_months' => 12]);
        $this->assertEquals([1200.75, 12], [(float) DB::table('fixed_assets')->find($id)->purchase_cost, DB::table('fixed_assets')->find($id)->useful_life_months]);
        $this->change('assets', $id, ['name' => 'Big oven']);
        $this->act('assets', $id, 'dispose', ['disposed_date' => '2026-02-01', 'disposed_amount' => 0])->assertOk();
        $this->api('GET', "/records/assets/$id")->assertJsonPath('data.can_edit', false)->assertJsonPath('data.title', 'Big oven')->assertJsonPath('data.status.key', 'disposed');
    }

    public function test_a_van_trip_goes_out_and_comes_back()
    {
        [$a] = $this->stocked();
        $start = $this->qty($a->id, 1);
        DB::table('cash_registers')->where('user_id', 1)->update(['status' => 'close']);
        $van = $this->add('vehicles', ['name' => 'App van', 'plate_number' => 'A 1', 'notes' => 'x']);
        $this->change('vehicles', $van, ['notes' => 'y']);
        $this->assertEquals([1, 'y'], [DB::table('van_sales_vehicles')->find($van)->is_active, DB::table('van_sales_vehicles')->find($van)->notes]);
        $trip = $this->add('van-trips', ['van_sales_vehicle_id' => $van, 'rep_id' => 1, 'source_location_id' => 1, 'opening_cash' => 50, 'products' => [['variation_id' => $a->id, 'quantity' => 3]]]);
        $this->assertSame($start - 3, $this->qty($a->id, 1));
        // the van is loaded with a stock transfer worth what is on it
        $load = DB::table('transactions')->where('type', 'sell_transfer')->where('business_id', 1)->orderByDesc('id')->first();
        $worth = DB::table('transaction_sell_lines')->where('transaction_id', $load->id)->sum(DB::raw('quantity * unit_price'));
        $this->assertGreaterThan(0, $worth);
        $this->assertEqualsWithDelta((float) $worth, (float) $load->final_total, 0.01);
        $this->api('GET', "/records/stock-transfers/{$load->id}")->assertOk()->assertJsonPath('data.status.label', __('restaurant.completed'));
        $this->act('van-trips', $trip, 'submit', ['counted_cash' => 50])->assertOk();
        $this->assertSame(['approve', 'reject'], $this->keys('van-trips', $trip));
        $this->act('van-trips', $trip, 'reject', ['manager_note' => 'count again'])->assertOk();
        $this->act('van-trips', $trip, 'submit', ['counted_cash' => 50])->assertOk();
        $this->act('van-trips', $trip, 'approve')->assertOk();
        $this->assertSame($start, $this->qty($a->id, 1));
        $this->api('GET', "/records/van-trips/$trip")->assertJsonPath('data.status.key', 'closed')->assertJsonPath('data.actions', []);
    }

    public function test_the_ledger_a_budget_and_an_exchange_rate()
    {
        $cash = $this->add('chart-of-accounts', ['code' => '9100', 'name' => 'App cash', 'account_category' => 'asset', 'opening_balance' => -5]);
        $cost = $this->add('chart-of-accounts', ['code' => '9500', 'name' => 'App cost', 'account_category' => 'expense']);
        $this->assertEquals([-5, 1], [(float) DB::table('chart_of_accounts')->find($cash)->opening_balance, DB::table('chart_of_accounts')->find($cash)->is_active]);
        $lines = fn ($debit, $credit) => [['chart_of_account_id' => $cost, 'debit' => $debit], ['chart_of_account_id' => $cash, 'credit' => $credit]];
        $this->api('POST', '/records/journal-entries', $this->filled($this->fields('/records/journal-entries/new'), ['lines' => $lines(100, 90)]))->assertStatus(422);
        $entry = $this->add('journal-entries', ['entry_date' => now()->format('Y').'-03-05', 'narration' => 'App entry', 'lines' => $lines(100.25, 100.25)]);
        $this->api('GET', "/records/chart-of-accounts/$cash")->assertJsonPath('data.can_delete', false);

        $budget = $this->add('budgets', ['name' => 'App budget', 'lines' => [['chart_of_account_id' => $cost, 'period_month' => 3, 'budgeted_amount' => 80]]]);
        $this->api('GET', "/records/budgets/$budget")->assertJsonPath('data.sections.0.lines.0.value', 100.25);
        $this->change('budgets', $budget, ['name' => 'App budget 2']);
        $this->assertEquals([1, 80], [DB::table('budget_lines')->where('budget_id', $budget)->count(), (float) DB::table('budget_lines')->where('budget_id', $budget)->value('budgeted_amount')]);

        $this->act('journal-entries', $entry, 'reverse')->assertOk();
        $this->assertSame([], $this->keys('journal-entries', $entry));
        $this->api('DELETE', "/records/budgets/$budget")->assertOk();

        $currency = DB::table('currencies')->where('id', '!=', DB::table('business')->where('id', 1)->value('currency_id'))->value('id');
        $rate = $this->add('currency-rates', ['currency_id' => $currency, 'rate' => 48.75, 'effective_date' => '2026-12-01']);
        $this->assertEquals(48.75, (float) DB::table('currency_exchange_rates')->find($rate)->rate);
        $this->api('DELETE', "/records/currency-rates/$rate")->assertOk();
        $type = $this->add('account-types', ['name' => 'App type']);
        $this->add('account-types', ['name' => 'App sub', 'parent_account_type_id' => $type]);
        $this->assertSame($type, DB::table('account_types')->where('name', 'App sub')->value('parent_account_type_id'));

        // the portal's own form refuses another business's type as the parent
        $foreign = DB::table('account_types')->insertGetId(['name' => 'Theirs', 'business_id' => DB::table('business')->where('id', '!=', 1)->value('id')]);
        $request = \Illuminate\Http\Request::create('/account-types', 'POST', ['name' => 'App stolen', 'parent_account_type_id' => $foreign]);
        $request->setLaravelSession(session()->driver());
        app(\App\Http\Controllers\AccountTypeController::class)->store($request);
        $this->assertFalse(DB::table('account_types')->where('name', 'App stolen')->exists());
    }

    public function test_bank_lines_are_matched_only_within_their_import()
    {
        $account = \App\Account::create(['business_id' => 1, 'name' => 'App bank', 'account_number' => '1', 'created_by' => 1])->id;
        $entry = DB::table('account_transactions')->insertGetId(['account_id' => $account, 'type' => 'credit', 'amount' => 75, 'operation_date' => '2026-12-02', 'created_by' => 1]);
        $import = DB::table('bank_statement_imports')->insertGetId(['business_id' => 1, 'account_id' => $account, 'original_filename' => 'a.csv', 'total_lines' => 2, 'matched_lines' => 0, 'imported_by' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $line = fn ($import, $text) => DB::table('bank_statement_lines')->insertGetId(['bank_statement_import_id' => $import, 'transaction_date' => '2026-11-02', 'description' => $text, 'debit' => 0, 'credit' => 75, 'match_status' => 'unmatched']);
        [$a, $b] = [$line($import, 'one'), $line($import, 'two')];
        $this->act('bank-imports', $import, 'match', ['line_id' => $a + 100000, 'account_transaction_id' => $entry])->assertStatus(422);
        $this->act('bank-imports', $import, 'match', ['line_id' => $a, 'account_transaction_id' => $entry])->assertOk();
        $this->act('bank-imports', $import, 'ignore', ['line_id' => $b])->assertOk();
        $this->assertSame(['manual_matched', 'ignored'], DB::table('bank_statement_lines')->whereIn('id', [$a, $b])->orderBy('id')->pluck('match_status')->all());
        $this->assertSame([], $this->keys('bank-imports', $import));
    }

    public function test_a_table_is_booked_and_an_order_is_cooked_and_served()
    {
        $table = DB::table('res_tables')->insertGetId(['business_id' => 1, 'location_id' => 1, 'name' => 'App table', 'created_by' => 1]);
        $customer = DB::table('contacts')->where('business_id', 1)->where('type', 'customer')->whereNull('deleted_at')->value('id');
        $booking = ['contact_id' => $customer, 'location_id' => 1, 'res_table_id' => $table, 'booking_start' => '2031-01-05 18:00', 'booking_end' => '2031-01-05 20:00'];
        $id = $this->add('bookings', $booking);
        $this->assertSame('2031-01-05 18:00:00', DB::table('bookings')->find($id)->booking_start);
        $this->api('POST', '/records/bookings', $this->filled($this->fields('/records/bookings/new'), $booking))->assertStatus(422);
        $this->act('bookings', $id, 'status', ['booking_status' => 'completed'])->assertOk();
        $this->assertSame('completed', DB::table('bookings')->find($id)->booking_status);
        $this->api('DELETE', "/records/bookings/$id")->assertOk();

        [$a, $b] = $this->stocked(2);
        $line = fn ($v) => ['variation_id' => $v, 'quantity' => 1, 'unit_price' => 10, 'line_discount_type' => 'fixed'];
        $sale = $this->add('sells', ['contact_id' => $customer, 'location_id' => 1, 'status' => 'final', 'products' => [$line($a->id), $line($b->id)]]);
        $this->act('kitchen', $sale, 'cooked')->assertOk();
        $this->assertNotContains($sale, collect($this->api('GET', '/records/kitchen?per_page=100')->json('data'))->pluck('id')->all());
        // what an action took off the list still opens
        $this->api('GET', "/records/kitchen/$sale")->assertOk()->assertJsonPath('data.status.key', 'cooked')->assertJsonPath('data.actions', []);
        $row = DB::table('transaction_sell_lines')->where('transaction_id', $sale)->value('id');
        $this->act('orders', $sale, 'line', ['line_id' => $row])->assertOk();
        $this->assertSame('served', DB::table('transaction_sell_lines')->find($row)->res_line_order_status);
        $this->act('orders', $sale, 'served')->assertOk();
        $this->api('GET', "/records/orders/$sale")->assertJsonPath('data.status.key', 'served');
    }

    public function test_the_set_up_of_leads()
    {
        $source = $this->add('lead-sources', ['name' => 'App source']);
        $this->change('lead-sources', $source, ['name' => 'App source 2']);
        $this->api('DELETE', "/records/lead-sources/$source")->assertOk();
        $line = $this->add('pipelines', ['name' => 'App pipeline']);
        $this->act('pipelines', $line, 'stage', ['name' => 'App stage', 'probability_percent' => 40])->assertOk();
        $stage = DB::table('crm_pipeline_stages')->where('crm_pipeline_id', $line)->where('name', 'App stage')->first();
        $this->assertEquals(40, $stage->probability_percent);
        $this->change('pipeline-stages', $stage->id, ['is_won' => true]);
        $this->assertEquals([1, 0], [DB::table('crm_pipeline_stages')->find($stage->id)->is_won, DB::table('crm_pipeline_stages')->find($stage->id)->is_lost]);
        $this->api('DELETE', "/records/pipeline-stages/{$stage->id}")->assertOk();
        $this->api('DELETE', "/records/pipelines/$line")->assertOk();
    }

    public function test_a_user_is_added_changed_and_deleted()
    {
        $role = DB::table('roles')->where('business_id', 1)->where('name', '!=', 'Admin#1')->value('id');
        $values = ['first_name' => 'App', 'email' => 'app-user@example.com', 'username' => 'appuser1', 'password' => 'secret1', 'confirm_password' => 'secret2', 'role' => $role, 'locations' => [1]];
        $this->api('POST', '/records/users', $this->filled($this->fields('/records/users/new'), $values))->assertStatus(422);
        $id = $this->add('users', ['confirm_password' => 'secret1'] + $values);
        $user = \App\User::find($id);
        $this->assertEquals(['active', 1, 'appuser1', [1]], [$user->status, $user->allow_login, $user->username, array_map('intval', $user->permitted_locations(1))]);
        $user->update(['selected_contacts' => 1, 'dob' => '1990-01-01']);
        $contact = DB::table('contacts')->where('business_id', 1)->value('id');
        $user->contactAccess()->sync([$contact]);

        // the form leaves alone what it does not show, and the password
        $this->change('users', $id, ['last_name' => 'User']);
        $after = \App\User::find($id);
        $this->assertEquals(['User', $user->password, 'appuser1', 1, '1990-01-01', 'active'], [$after->last_name, $after->password, $after->username, $after->selected_contacts, substr($after->dob, 0, 10), $after->status]);
        $this->assertSame([$contact], $after->contactAccess()->pluck('contacts.id')->all());
        $this->assertSame([1], array_map('intval', $after->permitted_locations(1)));

        $this->api('GET', '/records/users/1')->assertOk()->assertJsonPath('data.can_delete', false);
        $this->api('DELETE', "/records/users/$id")->assertOk();
        $this->assertNotNull(\App\User::withTrashed()->find($id)->deleted_at);
        // another business's user
        $other = DB::table('users')->where('business_id', '!=', 1)->whereNotNull('business_id')->value('id');
        $this->api('GET', "/records/users/$other")->assertNotFound();
    }
}
