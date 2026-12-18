<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\UsesDemoBusiness;
use Tests\TestCase;

/**
 * Workflow actions outside the plain create/edit forms: suspended sales,
 * approval workflows, payroll runs and holidays.
 */
class ModuleActionsTest extends TestCase
{
    use UsesDemoBusiness;

    private $ajax = ['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpDemoBusiness();
    }

    public function test_suspended_sales_list_opens_and_links_to_the_pos_edit_page()
    {
        $now = now();
        $id = DB::table('transactions')->insertGetId([
            'business_id' => $this->business_id, 'location_id' => $this->location_id, 'type' => 'sell', 'status' => 'final',
            'is_suspend' => 1, 'contact_id' => DB::table('contacts')->where('business_id', $this->business_id)->where('type', 'customer')->value('id'),
            'invoice_no' => 'SUSP-TEST', 'transaction_date' => $now, 'final_total' => 10, 'created_by' => $this->user->id,
            'payment_status' => 'due', 'created_at' => $now, 'updated_at' => $now,
        ]);

        $response = $this->get('/sells?suspended=1', $this->ajax);

        $response->assertOk();
        $response->assertSee(route('pos.edit', [$id]), false);
    }

    public function test_approval_workflow_without_amount_limits_applies_to_every_request()
    {
        $role_id = DB::table('roles')->where('business_id', $this->business_id)->value('id');

        $this->post('/approval-workflows', [
            'name' => 'Leave approval test', 'module' => 'leave_request', 'is_active' => 1,
            'min_amount' => '', 'max_amount' => '',
            'steps' => [['approver_type' => 'role', 'approver_role_id' => $role_id]],
        ])->assertRedirect();

        $workflow = DB::table('approval_workflows')->where('name', 'Leave approval test')->first();
        $this->assertNull($workflow->min_amount);
        $this->assertNull($workflow->max_amount);
        $this->assertNotNull(\App\ApprovalWorkflow::findForModule($this->business_id, 'leave_request', 3));
    }

    public function test_approval_workflow_rejects_an_unknown_module()
    {
        $this->post('/approval-workflows', ['name' => 'Bad', 'module' => 'anything', 'steps' => []])
            ->assertSessionHasErrors('module');
    }

    public function test_payroll_run_with_no_salaried_employee_is_refused_with_a_reason()
    {
        DB::table('employee_salary_structures')->whereIn('employee_id', DB::table('employees')->where('business_id', $this->business_id)->pluck('id'))->delete();
        $before = DB::table('payroll_runs')->where('business_id', $this->business_id)->count();

        $this->from('/hr/payroll-runs/create')->post('/hr/payroll-runs', [
            'location_id' => $this->location_id, 'pay_period_start' => '2026-11-01', 'pay_period_end' => '2026-11-30', 'pay_date' => '2026-11-30',
        ])->assertRedirect('/hr/payroll-runs/create')->assertSessionHas('status.msg', __('hr.payroll_run_no_payslips'));

        $this->assertSame($before, DB::table('payroll_runs')->where('business_id', $this->business_id)->count());
    }

    public function test_holiday_with_an_invalid_date_returns_a_clear_message()
    {
        $result = $this->post('/hr/holidays', ['name' => 'Bad day', 'date' => 'not a date'], $this->ajax)->json();

        $this->assertFalse($result['success']);
        $this->assertNotSame(__('messages.something_went_wrong'), $result['msg']);
    }
}
