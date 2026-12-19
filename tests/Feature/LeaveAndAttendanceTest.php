<?php

namespace Tests\Feature;

use App\Employee;
use App\Utils\AttendanceUtil;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\UsesDemoBusiness;
use Tests\TestCase;

/**
 * Leave requests against the yearly balance, and attendance hours across
 * midnight, from the forms and the import.
 */
class LeaveAndAttendanceTest extends TestCase
{
    use UsesDemoBusiness;

    private array $ajax = ['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpDemoBusiness();
        // decisions go straight to the request here, not through a workflow
        DB::table('approval_workflows')->where('business_id', $this->business_id)->where('module', 'leave_request')->update(['is_active' => 0]);
    }

    private function employee(array $extra = []): Employee
    {
        return Employee::create(array_merge(['business_id' => $this->business_id, 'first_name' => 'T', 'employee_code' => 'T-'.uniqid()], $extra));
    }

    private function type(int $days): int
    {
        return DB::table('leave_types')->insertGetId([
            'business_id' => $this->business_id, 'name' => 'Annual '.uniqid(), 'days_allowed_per_year' => $days,
            'is_paid' => 1, 'carry_forward' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function request(Employee $e, int $type, string $from, string $to): bool
    {
        $this->post('/hr/leave-requests', [
            'employee_id' => $e->id, 'leave_type_id' => $type, 'start_date' => $from, 'end_date' => $to, 'reason' => 'x',
        ])->assertRedirect();

        return (bool) session('status')['success'];
    }

    private function used(Employee $e, int $type, int $year): float
    {
        return (float) DB::table('employee_leave_balances')->where('employee_id', $e->id)->where('leave_type_id', $type)->where('year', $year)->value('used_days');
    }

    public function test_leave_keeps_to_the_balance_and_never_overlaps()
    {
        $e = $this->employee();
        $type = $this->type(10);

        $this->assertFalse($this->request($e, $type, '2027-03-10', '2027-03-05'));   // ends before it starts
        $this->assertTrue($this->request($e, $type, '2027-03-01', '2027-03-06'));    // 6 days
        $this->assertFalse($this->request($e, $type, '2027-03-05', '2027-03-07'));   // overlaps
        $this->assertFalse($this->request($e, $type, '2027-04-01', '2027-04-05'));   // 6 waiting + 5 > 10
        $this->assertTrue($this->request($e, $type, '2027-04-01', '2027-04-04'));    // 6 + 4 = 10

        $first = DB::table('leave_requests')->where('employee_id', $e->id)->orderBy('id')->value('id');
        $this->post('/hr/leave-requests/'.$first.'/decide', ['action' => 'approved'], $this->ajax)->assertJson(['success' => true]);
        $this->post('/hr/leave-requests/'.$first.'/decide', ['action' => 'approved'], $this->ajax)->assertJson(['success' => false]);
        $this->assertEquals(6, $this->used($e, $type, 2027));

        // an approved leave cannot be cancelled as if it were waiting
        $this->post('/hr/leave-requests/'.$first.'/cancel', [], $this->ajax)->assertJson(['success' => false]);
        $this->assertSame('approved', DB::table('leave_requests')->where('id', $first)->value('status'));
    }

    public function test_a_leave_over_new_year_counts_in_each_year()
    {
        $e = $this->employee();
        $type = $this->type(10);

        $this->assertTrue($this->request($e, $type, '2027-12-30', '2028-01-02'));
        $id = DB::table('leave_requests')->where('employee_id', $e->id)->value('id');
        $this->post('/hr/leave-requests/'.$id.'/decide', ['action' => 'approved'], $this->ajax)->assertJson(['success' => true]);

        $this->assertEquals(2, $this->used($e, $type, 2027));
        $this->assertEquals(2, $this->used($e, $type, 2028));
    }

    public function test_hours_across_midnight()
    {
        $util = app(AttendanceUtil::class);
        $this->assertEquals(8, $util->hoursBetween('2026-05-01 22:00', '2026-05-01 06:00'));
        $this->assertEquals(8, $util->hoursBetween('2026-05-01 09:00', '2026-05-01 17:00'));

        // a night shift clocked in yesterday is clocked out today
        $e = $this->employee(['user_id' => $this->user->id]);
        DB::table('employees')->where('user_id', $this->user->id)->where('id', '!=', $e->id)->update(['user_id' => null]);
        $yesterday = now()->subDay();
        DB::table('attendance_logs')->insert([
            'business_id' => $this->business_id, 'employee_id' => $e->id, 'attendance_date' => $yesterday->toDateString(),
            'clock_in' => $yesterday->copy()->setTime(22, 0), 'status' => 'present', 'source' => 'web',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->post('/hr/attendance/clock-out', [], $this->ajax)->assertJson(['success' => true]);
        $this->assertNotNull(DB::table('attendance_logs')->where('employee_id', $e->id)->value('clock_out'));

        // the manual form: out before in is the next morning
        $this->post('/hr/attendance', ['employee_id' => $e->id, 'attendance_date' => '2026-05-03', 'clock_in' => '22:00', 'clock_out' => '06:30', 'status' => 'present'])->assertRedirect();
        $this->assertEquals(8.5, (float) DB::table('attendance_logs')->where('employee_id', $e->id)->where('attendance_date', '2026-05-03')->value('total_hours'));
    }

    public function test_the_import_checks_times_and_statuses()
    {
        $e = $this->employee();
        $file = tempnam(sys_get_temp_dir(), 'att').'.csv';
        file_put_contents($file, "employee_code,date,clock_in,clock_out,status\n"
            .$e->employee_code.",2026-05-04,22:00,06:00,Absent\n"
            .$e->employee_code.",2026-05-05,09:00,17:00,sick\n");

        $result = app(AttendanceUtil::class)->bulkImportAttendance($file, $this->business_id);
        unlink($file);

        $this->assertEquals(1, $result['imported']);
        $this->assertCount(1, $result['errors']);
        $row = DB::table('attendance_logs')->where('employee_id', $e->id)->where('attendance_date', '2026-05-04')->first();
        $this->assertSame('absent', $row->status);
        $this->assertEquals(8, (float) $row->total_hours);
    }
}
