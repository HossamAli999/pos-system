<?php

namespace Tests\Feature\Api;

use App\Employee;
use App\User;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;
use Tests\Feature\Api\Concerns\UsesMobileApi;
use Tests\TestCase;

/** Attendance, leave, approvals, CRM and projects in the app. */
class MobileModulesTest extends TestCase
{
    use UsesMobileApi;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpMobileApi();
    }

    private function cashierWith(array $permissions): User
    {
        $cashier = User::where('business_id', 1)->where('username', 'cashier')->first();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $cashier->givePermissionTo($permissions);

        return $cashier;
    }

    /** Runs the calls as the cashier, then goes back to the admin. */
    private function as(User $user, callable $calls): void
    {
        $admin = $this->token;
        $this->token = $user->createToken('test')->accessToken;
        $calls();
        $this->token = $admin;
    }

    private function leaveType(int $days = 10): int
    {
        return DB::table('leave_types')->insertGetId(['business_id' => 1, 'name' => 'Annual '.uniqid(), 'days_allowed_per_year' => $days,
            'is_paid' => 1, 'carry_forward' => 0, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_an_employee_clocks_in_and_out_and_sees_only_their_own_log()
    {
        // not an employee: nothing to clock
        $this->api('GET', '/hr/me')->assertOk()->assertJsonPath('data.employee', null);
        $this->api('POST', '/hr/clock-in')->assertStatus(422)->assertJsonPath('message', __('hr.no_linked_employee_record'));

        $cashier = $this->cashierWith([]);
        $mine = Employee::create(['business_id' => 1, 'user_id' => $cashier->id, 'first_name' => 'Mona', 'last_name' => 'Ali', 'employee_code' => 'M-'.uniqid()]);
        $other = Employee::create(['business_id' => 1, 'first_name' => 'Other', 'employee_code' => 'O-'.uniqid()]);
        DB::table('attendance_logs')->insert(['business_id' => 1, 'employee_id' => $other->id, 'attendance_date' => now()->toDateString(),
            'clock_in' => now(), 'source' => 'manual', 'status' => 'late', 'created_at' => now(), 'updated_at' => now()]);

        $this->as($cashier, function () use ($mine) {
            $this->api('POST', '/hr/clock-out')->assertStatus(422);
            $this->api('POST', '/hr/clock-in')->assertOk()->assertJsonPath('data.status', 'present');
            $this->api('POST', '/hr/clock-in')->assertStatus(422)->assertJsonPath('message', __('hr.already_clocked_in'));
            $log = $this->api('POST', '/hr/clock-out')->assertOk()->json('data');
            $this->assertNotNull($log['clock_out']);
            $me = $this->api('GET', '/hr/me')->assertOk();
            $me->assertJsonPath('data.employee.id', $mine->id)->assertJsonPath('data.month.days', 1)->assertJsonPath('data.log.id', $log['id']);
            // no attendance.view: only their own rows, whatever is asked for
            $rows = $this->api('GET', '/hr/attendance')->assertOk()->json('data');
            $this->assertSame([$log['id']], array_column($rows, 'id'));
        });

        $this->api('GET', '/hr/attendance', ['q' => 'Other'])->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.employee', 'Other');
    }

    public function test_an_open_night_shift_is_what_the_clock_closes()
    {
        $emp = Employee::create(['business_id' => 1, 'user_id' => $this->user->id, 'first_name' => 'Night', 'employee_code' => 'N-'.uniqid()]);
        $id = DB::table('attendance_logs')->insertGetId(['business_id' => 1, 'employee_id' => $emp->id, 'attendance_date' => now()->subDay()->toDateString(),
            'clock_in' => now()->subHours(9), 'source' => 'web', 'status' => 'present', 'created_at' => now(), 'updated_at' => now()]);
        $this->api('GET', '/hr/me')->assertJsonPath('data.log.id', $id)->assertJsonPath('data.log.clock_out', null);
        $this->api('POST', '/hr/clock-out')->assertOk()->assertJsonPath('data.total_hours', 9);
    }

    public function test_leave_is_asked_for_decided_and_cancelled()
    {
        $type = $this->leaveType(5);
        $year = now()->year + 1;
        $cashier = $this->cashierWith(['leave_request.view_own']);
        Employee::create(['business_id' => 1, 'user_id' => $cashier->id, 'first_name' => 'Mona', 'employee_code' => 'M-'.uniqid()]);
        $other = Employee::create(['business_id' => 1, 'first_name' => 'Other', 'employee_code' => 'O-'.uniqid()]);

        $ids = [];
        $this->as($cashier, function () use ($type, $year, $other, &$ids) {
            $form = $this->api('GET', '/hr/leave-form')->assertOk()->json('data');
            $this->assertSame([], $form['employees']);
            $this->assertContains($type, array_column($form['leave_types'], 'id'));
            // looking at the balances saves nothing
            $balance = collect($this->api('GET', '/hr/me')->json('data.balances'))->firstWhere('leave_type_id', $type);
            $this->assertEquals(5, $balance['left']);
            $this->assertSame(0, DB::table('employee_leave_balances')->where('leave_type_id', $type)->count());

            // asking for someone else files it for themselves
            $ids[] = $this->api('POST', '/hr/leave-requests', ['leave_type_id' => $type, 'employee_id' => $other->id,
                'start_date' => $year.'-03-01', 'end_date' => $year.'-03-03', 'reason' => 'Trip'])
                ->assertCreated()->assertJsonPath('data.employee', 'Mona')->assertJsonPath('data.days', 3)->assertJsonPath('data.can_decide', false)->json('data.id');
            $this->api('POST', '/hr/leave-requests', ['leave_type_id' => $type, 'start_date' => $year.'-05-01', 'end_date' => $year.'-05-03'])
                ->assertStatus(422); // over the balance
            $ids[] = $this->api('POST', '/hr/leave-requests', ['leave_type_id' => $type, 'start_date' => $year.'-06-01', 'end_date' => $year.'-06-01'])->assertCreated()->json('data.id');
            $this->api('POST', '/hr/leave-requests/'.$ids[0].'/decide', ['action' => 'approved'])->assertForbidden();
            $this->api('POST', '/hr/leave-requests/'.$ids[1].'/cancel')->assertOk()->assertJsonPath('data.status', 'cancelled');
        });

        $row = collect($this->api('GET', '/hr/leave-requests', ['status' => 'pending'])->assertOk()->json('data'))->firstWhere('id', $ids[0]);
        $this->assertTrue($row['can_decide']);
        $this->api('POST', '/hr/leave-requests/'.$ids[0].'/decide', ['action' => 'approved'])->assertOk()->assertJsonPath('data.status', 'approved');
        $this->api('POST', '/hr/leave-requests/'.$ids[0].'/decide', ['action' => 'rejected'])->assertStatus(422);
        $this->assertEquals(3, DB::table('employee_leave_balances')->where('leave_type_id', $type)->where('year', $year)->value('used_days'));

        // another business's request does not exist here
        $foreign = Employee::create(['business_id' => 2, 'first_name' => 'F', 'employee_code' => 'F-'.uniqid()]);
        $id = DB::table('leave_requests')->insertGetId(['business_id' => 2, 'employee_id' => $foreign->id, 'leave_type_id' => $type,
            'start_date' => '2030-01-01', 'end_date' => '2030-01-01', 'days_requested' => 1, 'status' => 'pending', 'created_by' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $this->api('POST', '/hr/leave-requests/'.$id.'/decide', ['action' => 'approved'])->assertNotFound();
        $this->api('POST', '/hr/leave-requests/'.$id.'/cancel')->assertNotFound();
    }

    public function test_the_approvals_inbox_shows_the_request_and_takes_a_decision()
    {
        DB::table('approval_workflows')->where('business_id', 1)->where('module', 'leave_request')->update(['is_active' => 0]);
        $workflow = DB::table('approval_workflows')->insertGetId(['business_id' => 1, 'module' => 'leave_request', 'name' => 'Leave', 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('approval_steps')->insert(['approval_workflow_id' => $workflow, 'step_order' => 1, 'approver_type' => 'user',
            'approver_id' => $this->user->id, 'is_final' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $type = $this->leaveType();
        $cashier = $this->cashierWith([]);
        Employee::create(['business_id' => 1, 'user_id' => $cashier->id, 'first_name' => 'Mona', 'employee_code' => 'M-'.uniqid()]);
        $this->as($cashier, function () use ($type) {
            $this->api('POST', '/hr/leave-requests', ['leave_type_id' => $type, 'start_date' => '2027-05-01', 'end_date' => '2027-05-02', 'reason' => 'Trip'])->assertCreated();
            $this->api('GET', '/approvals')->assertOk()->assertJsonPath('count', 0);
        });

        $item = collect($this->api('GET', '/approvals')->assertOk()->json('data'))->firstWhere('title', 'Mona');
        $this->assertTrue($item['can_approve']);
        $this->assertContains('Trip', array_column($item['details'], 'value'));
        $this->as($cashier, fn () => $this->api('POST', '/approvals/'.$item['id'].'/decide', ['action' => 'approved'])->assertStatus(422));
        $this->api('POST', '/approvals/'.$item['id'].'/decide', ['action' => 'approved', 'comment' => 'Enjoy'])->assertOk();
        $this->assertSame('approved', DB::table('leave_requests')->where('leave_type_id', $type)->value('status'));
        $this->assertSame('Enjoy', DB::table('approval_actions')->where('approval_request_id', $item['id'])->value('comment'));
        $this->api('POST', '/approvals/'.$item['id'].'/decide', ['action' => 'approved'])->assertStatus(422);
    }

    public function test_a_lead_from_first_call_to_quotation()
    {
        DB::table('crm_pipelines')->where('business_id', 1)->update(['is_default' => 0]);
        $pipeline = DB::table('crm_pipelines')->insertGetId(['business_id' => 1, 'name' => 'Test', 'is_default' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $stage = fn ($name, $order, $won = 0) => DB::table('crm_pipeline_stages')->insertGetId(['crm_pipeline_id' => $pipeline, 'name' => $name,
            'stage_order' => $order, 'is_won' => $won, 'created_at' => now(), 'updated_at' => now()]);
        $new = $stage('New', 1);
        $won = $stage('Won', 2, 1);
        $variation = DB::table('variations as v')->join('products as p', 'p.id', '=', 'v.product_id')->where('p.business_id', 1)->where('p.type', 'single')->value('v.id');

        $lead = $this->api('POST', '/crm/leads', ['name' => 'Karim', 'company_name' => 'Nile Co', 'phone' => '0100', 'expected_value' => 1500.5,
            'expected_close_date' => '2027-02-01', 'products' => [['variation_id' => $variation, 'quantity' => 2, 'unit_price' => 750.25]]])
            ->assertCreated()->assertJsonPath('data.stage_id', $new)->assertJsonPath('data.expected_value', 1500.5)->json('data.id');
        $board = $this->api('GET', '/crm/board')->assertOk();
        $this->assertSame($pipeline, $board->json('data.default_pipeline_id'));
        $stages = collect($board->json('data.pipelines'))->firstWhere('id', $pipeline)['stages'];
        $this->assertSame(1, $stages[0]['leads']);
        $this->assertEquals(1500.5, $stages[0]['value']);

        $this->api('POST', '/crm/activities', ['crm_lead_id' => $lead, 'type' => 'call', 'subject' => 'Call back', 'due_date' => now()->subHour()->format('Y-m-d H:i')])->assertCreated();
        $task = collect($this->api('GET', '/crm/my-tasks')->assertOk()->json('data'))->firstWhere('lead_id', $lead);
        $this->assertTrue($task['overdue']);
        $this->api('POST', '/crm/activities/'.$task['id'].'/complete')->assertOk();
        $this->assertNull(collect($this->api('GET', '/crm/my-tasks')->json('data'))->firstWhere('lead_id', $lead));

        $this->api('PUT', '/crm/leads/'.$lead, ['name' => 'Karim A', 'company_name' => 'Nile Co', 'expected_value' => 1600])->assertOk()->assertJsonPath('data.name', 'Karim A');
        $this->api('POST', '/crm/leads/'.$lead.'/stage', ['stage_id' => $won])->assertOk()->assertJsonPath('data.status', 'won');
        $customer = $this->api('POST', '/crm/leads/'.$lead.'/convert-to-customer')->assertOk()->json('data.contact_id');
        $this->assertSame('Nile Co', DB::table('contacts')->where('id', $customer)->value('name'));
        $sale = $this->api('POST', '/crm/leads/'.$lead.'/convert-to-quotation', ['location_id' => 1])->assertOk()->json('data.sale_id');
        $this->assertEquals(1500.5, DB::table('transactions')->where('id', $sale)->value('final_total'));

        $detail = $this->api('GET', '/crm/leads/'.$lead)->assertOk()->json('data');
        $this->assertCount(1, $detail['products']);
        $this->assertTrue($detail['activities'][0]['is_done']);
        $this->assertSame('Won', $detail['history'][0]['stage']);
        $this->api('GET', '/crm/leads', ['q' => 'nile', 'stage_id' => $won])->assertOk()->assertJsonPath('data.0.id', $lead);

        // someone who sees only their own leads cannot reach this one by its id
        $this->as($this->cashierWith(['crm_lead.view_own', 'crm_lead.update', 'crm_activity.manage']), function () use ($lead, $new) {
            $this->api('GET', '/crm/leads', ['q' => 'nile'])->assertOk()->assertJsonPath('meta.total', 0);
            $this->api('GET', '/crm/leads/'.$lead)->assertNotFound();
            $this->api('PUT', '/crm/leads/'.$lead, ['name' => 'x'])->assertNotFound();
            $this->api('POST', '/crm/leads/'.$lead.'/stage', ['stage_id' => $new])->assertNotFound();
            $this->api('POST', '/crm/activities', ['crm_lead_id' => $lead, 'type' => 'note', 'subject' => 'x'])->assertNotFound();
            $this->api('POST', '/crm/leads', ['name' => 'x'])->assertForbidden();
        });
    }

    public function test_a_project_its_tasks_comments_and_time()
    {
        $contact = DB::table('contacts')->where('business_id', 1)->where('type', 'customer')->value('id');
        $id = $this->api('POST', '/projects', ['name' => 'Fit-out', 'contact_id' => $contact, 'start_date' => '2027-01-01', 'end_date' => '2027-02-01'])->assertCreated()->json('data.id');
        $this->api('POST', '/projects', ['name' => 'x', 'contact_id' => DB::table('contacts')->where('business_id', 2)->value('id')])->assertStatus(422);
        $cashier = $this->cashierWith(['project.view_own']);

        $project = $this->api('POST', '/projects/'.$id.'/tasks', ['title' => 'Paint', 'assigned_to' => $cashier->id, 'due_date' => now()->subDay()->toDateString()])
            ->assertCreated()->assertJsonPath('data.tasks.0.late', true)->json('data');
        $task = $project['tasks'][0]['id'];

        // the cashier works on it: sees the project, writes and logs time, does not move it
        $this->as($cashier, function () use ($id, $task) {
            $this->api('GET', '/projects')->assertOk()->assertJsonPath('data.0.id', $id);
            $this->api('POST', '/project-tasks/'.$task.'/comments', ['comment' => 'First coat done'])->assertOk()->assertJsonPath('data.tasks.0.comments.0.comment', 'First coat done');
            $this->api('POST', '/project-tasks/'.$task.'/time', ['log_date' => now()->toDateString(), 'hours' => 2.5])->assertOk()->assertJsonPath('data.hours', 2.5);
            $this->api('POST', '/project-tasks/'.$task.'/time', ['log_date' => now()->toDateString(), 'hours' => 30])->assertStatus(422);
            $this->api('POST', '/project-tasks/'.$task.'/status', ['status' => 'done'])->assertForbidden();
        });

        $this->api('POST', '/project-tasks/'.$task.'/status', ['status' => 'done'])->assertOk()->assertJsonPath('data.done_count', 1);
        $this->api('PUT', '/projects/'.$id, ['name' => 'Fit-out', 'status' => 'completed'])->assertOk()->assertJsonPath('data.status', 'completed');
        $this->api('GET', '/projects', ['status' => 'completed', 'q' => 'fit'])->assertJsonPath('data.0.done_count', 1);
        $this->api('DELETE', '/project-tasks/'.$task)->assertOk()->assertJsonPath('data.tasks', []);
        $this->as($cashier, fn () => $this->api('GET', '/projects/'.$id)->assertNotFound());
    }

    public function test_the_app_gets_the_coming_days_prayer_times()
    {
        DB::table('business')->where('id', 1)->update(['time_zone' => 'Africa/Cairo', 'common_settings' => json_encode(['prayer' => ['city' => 'cairo']])]);

        $res = $this->api('GET', '/prayer-times', [], 'ar')->assertOk()->assertJsonPath('data.enabled', true)->assertJsonPath('data.city', 'القاهرة')
            ->assertJsonCount(10, 'data.days')->assertJsonPath('data.days.0.times.0.name', 'الفجر');
        $first = $res->json('data.days.0.times.0');
        $this->assertSame($first['time'], \Carbon\Carbon::createFromTimestamp($first['at'], 'Africa/Cairo')->format('H:i'));
    }
}
