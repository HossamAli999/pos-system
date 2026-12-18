<?php

namespace Tests\Feature;

use App\Exceptions\PayrollException;
use App\Utils\PayrollUtil;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\UsesDemoBusiness;
use Tests\TestCase;

/**
 * Payroll runs: who is paid for a period, for how many days, and that no
 * one is paid twice for the same days. A 30-day period at 3,000 a month
 * makes a day worth exactly 100.
 */
class PayrollTest extends TestCase
{
    use UsesDemoBusiness;

    private const START = '2026-06-01';

    private const END = '2026-06-30';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpDemoBusiness();
        // only the employees each test makes are in its runs
        DB::table('employees')->where('business_id', $this->business_id)->update(['status' => 'terminated', 'termination_date' => '2020-01-01']);
    }

    private function employee(array $values = []): int
    {
        $id = DB::table('employees')->insertGetId($values + [
            'business_id' => $this->business_id, 'employee_code' => 'PT-'.uniqid(), 'first_name' => 'Pay', 'last_name' => 'Test',
            'status' => 'active', 'date_of_joining' => '2025-01-01', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('employee_salary_structures')->insert([
            'employee_id' => $id, 'effective_from' => '2025-01-01', 'basic_salary' => 3000, 'pay_frequency' => 'monthly',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    private function generate($start = self::START, $end = self::END)
    {
        return app(PayrollUtil::class)->generatePayrollRun($this->business_id, null, $start, $end, $end, $this->user->id);
    }

    private function payslip($run, $employee_id)
    {
        return $run->payslips->firstWhere('employee_id', $employee_id);
    }

    private function unpaidLeave($employee_id, $start, $end)
    {
        $type = DB::table('leave_types')->insertGetId([
            'business_id' => $this->business_id, 'name' => 'Unpaid '.uniqid(), 'days_allowed_per_year' => 30, 'is_paid' => 0,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('leave_requests')->insert([
            'business_id' => $this->business_id, 'employee_id' => $employee_id, 'leave_type_id' => $type,
            'start_date' => $start, 'end_date' => $end, 'days_requested' => 1, 'status' => 'approved',
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function absent($employee_id, $date)
    {
        DB::table('attendance_logs')->insert([
            'business_id' => $this->business_id, 'employee_id' => $employee_id, 'attendance_date' => $date,
            'source' => 'manual', 'status' => 'absent', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_an_absence_on_a_day_of_unpaid_leave_is_one_unpaid_day()
    {
        $id = $this->employee();
        $this->unpaidLeave($id, '2026-06-10', '2026-06-12');
        $this->absent($id, '2026-06-11'); // inside the leave
        $this->absent($id, '2026-06-20');

        $slip = $this->payslip($this->generate(), $id);

        $this->assertSame(4, (int) $slip->unpaid_days);
        $this->assertEquals(2600, (float) $slip->net_pay);
    }

    public function test_staff_who_join_or_leave_during_the_period_are_paid_for_their_days()
    {
        $joined = $this->employee(['date_of_joining' => '2026-06-21']);          // 10 days
        $left = $this->employee(['status' => 'resigned', 'termination_date' => '2026-06-05']); // 5 days
        $on_leave = $this->employee(['status' => 'on_leave']);                    // the whole month
        $not_yet = $this->employee(['date_of_joining' => '2026-07-01']);
        $long_gone = $this->employee(['status' => 'terminated', 'termination_date' => '2026-05-31']);

        $run = $this->generate();

        $this->assertEquals(1000, (float) $this->payslip($run, $joined)->net_pay);
        $this->assertEquals(500, (float) $this->payslip($run, $left)->net_pay);
        $this->assertEquals(3000, (float) $this->payslip($run, $on_leave)->net_pay);
        $this->assertNull($this->payslip($run, $not_yet));
        $this->assertNull($this->payslip($run, $long_gone));
        $this->assertEquals(4500, (float) $run->total_net_pay);
    }

    public function test_unpaid_days_never_take_the_pay_below_zero()
    {
        $id = $this->employee(['date_of_joining' => '2026-06-21']);
        $this->unpaidLeave($id, '2026-06-01', '2026-06-30');

        $slip = $this->payslip($this->generate(), $id);

        // only the 10 days employed count as unpaid
        $this->assertSame(10, (int) $slip->unpaid_days);
        $this->assertEquals(0, (float) $slip->net_pay);
    }

    public function test_the_same_days_cannot_be_paid_twice()
    {
        $id = $this->employee();
        $first = $this->generate();

        try {
            $this->generate('2026-06-15', '2026-07-14');
            $this->fail('an overlapping payroll run was generated');
        } catch (PayrollException $e) {
            $this->assertStringContainsString('Pay Test', $e->getMessage());
        }

        // once the first run is cancelled the period is free again
        app(PayrollUtil::class)->cancelPayrollRun($first->id, $this->business_id);
        $this->assertNotNull($this->payslip($this->generate(), $id));
    }

    public function test_the_form_refuses_a_period_that_ends_before_it_starts()
    {
        $this->employee();
        $before = DB::table('payroll_runs')->where('business_id', $this->business_id)->count();

        $this->from('/hr/payroll-runs/create')->post('/hr/payroll-runs', [
            'pay_period_start' => '2026-06-30', 'pay_period_end' => '2026-06-01', 'pay_date' => '2026-06-30',
        ])->assertRedirect('/hr/payroll-runs/create')->assertSessionHas('status.msg', __('hr.payroll_invalid_period'));

        $this->from('/hr/payroll-runs/create')->post('/hr/payroll-runs', [
            'pay_period_start' => 'next month', 'pay_period_end' => '2026-06-30', 'pay_date' => '2026-06-30',
        ])->assertSessionHas('status.msg', __('hr.payroll_invalid_dates'));

        $this->assertSame($before, DB::table('payroll_runs')->where('business_id', $this->business_id)->count());
    }
}
