<?php

namespace Tests\Feature;

use App\AttendanceShift;
use App\Employee;
use App\Utils\AttendanceUtil;
use App\Utils\HrUtil;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\UsesDemoBusiness;
use Tests\TestCase;

/**
 * Shifts: an employee is put on a shift from the employee form, and a
 * clock-in after the shift start plus its grace minutes counts as late.
 */
class AttendanceShiftTest extends TestCase
{
    use UsesDemoBusiness;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpDemoBusiness();
    }

    private function shift($business_id, $start = '09:00:00', $grace = 15)
    {
        return AttendanceShift::create([
            'business_id' => $business_id, 'name' => 'Morning', 'start_time' => $start,
            'end_time' => '17:00:00', 'grace_minutes' => $grace,
        ]);
    }

    public function test_the_employee_form_puts_the_employee_on_a_shift()
    {
        $shift = $this->shift($this->business_id);

        $this->post('/hr/employees', [
            'first_name' => 'Shift', 'last_name' => 'Tester', 'attendance_shift_id' => $shift->id,
        ])->assertRedirect();

        $employee = Employee::where('business_id', $this->business_id)->where('first_name', 'Shift')->firstOrFail();
        $this->assertSame($shift->id, optional($employee->currentShift())->id);

        //clearing the field takes the employee off shifts
        $this->put('/hr/employees/'.$employee->id, ['first_name' => 'Shift', 'attendance_shift_id' => ''])->assertRedirect();
        $this->assertNull($employee->fresh()->currentShift());
    }

    public function test_a_clock_in_after_start_plus_grace_is_late()
    {
        $employee = Employee::create(['business_id' => $this->business_id, 'first_name' => 'Late', 'employee_code' => 'T-LATE']);
        $util = app(AttendanceUtil::class);
        $today = \Carbon::now()->toDateString();

        //no shift: never late
        $this->assertFalse($util->isLate($employee->id, $today.' 23:00:00'));

        app(HrUtil::class)->assignShift($employee, $this->shift($this->business_id)->id, $this->business_id);

        $this->assertFalse($util->isLate($employee->id, $today.' 09:15:00'));
        $this->assertTrue($util->isLate($employee->id, $today.' 09:16:00'));
    }

    public function test_a_shift_of_another_business_is_refused()
    {
        $other_business = DB::table('business')->where('id', '!=', $this->business_id)->value('id');
        if (empty($other_business)) {
            $this->markTestSkipped('Needs a second business.');
        }
        $employee = Employee::create(['business_id' => $this->business_id, 'first_name' => 'Cross', 'employee_code' => 'T-CROSS']);

        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        app(HrUtil::class)->assignShift($employee, $this->shift($other_business)->id, $this->business_id);
    }

    public function test_unused_leave_carries_into_the_next_year_up_to_the_cap()
    {
        $employee = Employee::create(['business_id' => $this->business_id, 'first_name' => 'Leave', 'employee_code' => 'T-LEAVE']);
        $type = \App\LeaveType::create([
            'business_id' => $this->business_id, 'name' => 'Annual', 'days_allowed_per_year' => 21,
            'carry_forward' => 1, 'max_carry_forward_days' => 5,
        ]);
        \App\EmployeeLeaveBalance::create([
            'employee_id' => $employee->id, 'leave_type_id' => $type->id, 'year' => 2025,
            'allocated_days' => 21, 'used_days' => 18, 'carried_forward_days' => 0,
        ]);

        //3 days left in 2025, under the cap of 5
        $balance = app(\App\Utils\LeaveUtil::class)->getOrCreateBalance($employee->id, $type->id, 2026);
        $this->assertEquals(3, (float) $balance->carried_forward_days);
        $this->assertEquals(21, (float) $balance->allocated_days);
    }
}
