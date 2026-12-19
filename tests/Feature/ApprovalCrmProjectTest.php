<?php

namespace Tests\Feature;

use App\Employee;
use App\User;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;
use Tests\Feature\Concerns\UsesDemoBusiness;
use Tests\TestCase;

/**
 * Who may decide an approval, lead products and conversion, and what a
 * "view own" user sees of projects and leads.
 */
class ApprovalCrmProjectTest extends TestCase
{
    use UsesDemoBusiness;

    private array $ajax = ['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpDemoBusiness();
    }

    /** A pipeline with one stage, made the business's default; returns [pipeline id, stage id]. */
    private function pipeline(): array
    {
        DB::table('crm_pipelines')->where('business_id', $this->business_id)->update(['is_default' => 0]);
        $pipeline = DB::table('crm_pipelines')->insertGetId(['business_id' => $this->business_id, 'name' => 'Test', 'is_default' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $stage = DB::table('crm_pipeline_stages')->insertGetId(['crm_pipeline_id' => $pipeline, 'name' => 'New', 'stage_order' => 1, 'created_at' => now(), 'updated_at' => now()]);

        return [$pipeline, $stage];
    }

    /** A leave workflow whose steps are all decided by the given users, in order. */
    private function leaveWorkflow(array $approver_ids): int
    {
        DB::table('approval_workflows')->where('business_id', $this->business_id)->where('module', 'leave_request')->update(['is_active' => 0]);
        $id = DB::table('approval_workflows')->insertGetId([
            'business_id' => $this->business_id, 'module' => 'leave_request', 'name' => 'Test '.uniqid(),
            'is_active' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        foreach ($approver_ids as $i => $user_id) {
            DB::table('approval_steps')->insert([
                'approval_workflow_id' => $id, 'step_order' => $i + 1, 'approver_type' => 'user', 'approver_id' => $user_id,
                'is_final' => $i == count($approver_ids) - 1 ? 1 : 0, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        return $id;
    }

    /** A 6-day leave request routed through the active workflow; returns [leave id, approval request id, leave type id]. */
    private function leaveForApproval(int $days_allowed = 10): array
    {
        $employee = Employee::create(['business_id' => $this->business_id, 'first_name' => 'T', 'employee_code' => 'T-'.uniqid()]);
        $type = DB::table('leave_types')->insertGetId([
            'business_id' => $this->business_id, 'name' => 'Annual '.uniqid(), 'days_allowed_per_year' => $days_allowed,
            'is_paid' => 1, 'carry_forward' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->post('/hr/leave-requests', [
            'employee_id' => $employee->id, 'leave_type_id' => $type, 'start_date' => '2027-05-01', 'end_date' => '2027-05-06', 'reason' => 'x',
        ])->assertRedirect();
        $leave = DB::table('leave_requests')->where('employee_id', $employee->id)->first();
        $this->assertNotNull($leave->approval_request_id, 'the leave should go through the workflow');

        return [$leave->id, $leave->approval_request_id, $type];
    }

    private function decide(int $request_id, string $action = 'approved')
    {
        return $this->post('/my-approvals/'.$request_id.'/decide', ['action' => $action], $this->ajax);
    }

    private function asCashierWith(array $permissions): User
    {
        $cashier = User::where('business_id', $this->business_id)->where('username', 'cashier')->first();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $cashier->givePermissionTo($permissions);
        $this->actingAs($cashier);
        session(['user.id' => $cashier->id]);

        return $cashier;
    }

    public function test_no_one_approves_their_own_request_or_two_steps_of_one()
    {
        $this->leaveWorkflow([$this->user->id]);
        [, $own_request] = $this->leaveForApproval();

        // the admin asked for it, so the admin cannot approve it
        $this->decide($own_request)->assertJson(['success' => false, 'msg' => __('approval.cannot_approve_own_request')]);
        $this->assertSame('pending', DB::table('approval_requests')->where('id', $own_request)->value('status'));

        // a two-step workflow where both steps name the same user
        $this->leaveWorkflow([$this->user->id, $this->user->id]);
        [$leave, $request] = $this->leaveForApproval();
        DB::table('approval_requests')->where('id', $request)->update(['requested_by' => DB::table('users')->where('username', 'cashier')->where('business_id', $this->business_id)->value('id')]);

        $this->decide($request)->assertJson(['success' => true]);
        $this->decide($request)->assertJson(['success' => false, 'msg' => __('approval.already_approved_a_step')]);
        $this->assertSame('pending', DB::table('approval_requests')->where('id', $request)->value('status'));
        $this->assertSame('pending', DB::table('leave_requests')->where('id', $leave)->value('status'));
    }

    public function test_an_approval_the_module_cannot_apply_is_not_kept()
    {
        $this->leaveWorkflow([$this->user->id]);
        [$leave, $request, $type] = $this->leaveForApproval();
        DB::table('approval_requests')->where('id', $request)->update(['requested_by' => DB::table('users')->where('username', 'cashier')->where('business_id', $this->business_id)->value('id')]);

        // the balance shrinks below the 6 days asked for before anyone decides
        DB::table('employee_leave_balances')->where('leave_type_id', $type)->update(['allocated_days' => 2]);

        $this->decide($request)->assertJson(['success' => false]);
        $this->assertSame('pending', DB::table('approval_requests')->where('id', $request)->value('status'));
        $this->assertSame(0, DB::table('approval_actions')->where('approval_request_id', $request)->count());
        $this->assertSame('pending', DB::table('leave_requests')->where('id', $leave)->value('status'));
    }

    public function test_lead_products_are_checked_and_a_lead_converts_to_one_customer()
    {
        $this->pipeline();
        $variation = $this->stockedVariation(0);
        $variation->id = $variation->variation_id;
        $other = DB::table('variations as v')->join('products as p', 'p.id', '=', 'v.product_id')
            ->where('p.business_id', $this->business_id)->where('v.product_id', '!=', $variation->product_id)->value('v.id');
        $lead = fn (array $line) => ['name' => 'Lead '.uniqid(), 'products' => [$line + ['product_id' => $variation->product_id, 'variation_id' => $variation->id, 'unit_price' => 10]]];

        $count = DB::table('crm_leads')->count();
        $this->post('/crm/leads', $lead(['quantity' => 0]));
        $this->post('/crm/leads', $lead(['quantity' => 1, 'unit_price' => -5]));
        $this->post('/crm/leads', $lead(['quantity' => 1, 'variation_id' => $other]));
        $this->assertSame($count, DB::table('crm_leads')->count(), 'no lead is saved with a bad product line');

        $this->post('/crm/leads', $lead(['quantity' => 2]))->assertRedirect();
        $lead_id = DB::table('crm_leads')->max('id');
        $this->assertEquals(2, DB::table('crm_lead_products')->where('crm_lead_id', $lead_id)->value('quantity'));

        $customers = DB::table('contacts')->where('business_id', $this->business_id)->count();
        $this->post('/crm/leads/'.$lead_id.'/convert-to-customer', [], $this->ajax)->assertJson(['success' => true]);
        $this->post('/crm/leads/'.$lead_id.'/convert-to-customer', [], $this->ajax)->assertJson(['success' => true]);
        $this->assertSame($customers + 1, DB::table('contacts')->where('business_id', $this->business_id)->count());
    }

    public function test_a_view_own_user_sees_only_their_projects_and_leads()
    {
        $project = DB::table('projects')->insertGetId([
            'business_id' => $this->business_id, 'name' => 'Admin project', 'status' => 'active',
            'created_by' => $this->user->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $task = DB::table('project_tasks')->insertGetId([
            'project_id' => $project, 'title' => 'T', 'status' => 'todo', 'created_by' => $this->user->id, 'created_at' => now(), 'updated_at' => now(),
        ]);

        // the owner: bad status, empty comment and bad hours are refused
        $this->post('/project-tasks/'.$task.'/move-status', ['status' => 'archived'], $this->ajax)->assertJson(['success' => false]);
        $this->assertSame('todo', DB::table('project_tasks')->where('id', $task)->value('status'));
        $this->post('/project-tasks/'.$task.'/comments', ['comment' => '   ']);
        $this->post('/project-tasks/'.$task.'/log-time', ['log_date' => now()->toDateString(), 'hours' => 30]);
        $this->post('/project-tasks/'.$task.'/log-time', ['log_date' => 'yesterday', 'hours' => 2]);
        $this->assertSame(0, DB::table('project_task_comments')->where('project_task_id', $task)->count());
        $this->assertSame(0, DB::table('project_time_logs')->where('project_task_id', $task)->count());
        $this->post('/project-tasks/'.$task.'/log-time', ['log_date' => now()->toDateString(), 'hours' => 2]);
        $this->assertSame(1, DB::table('project_time_logs')->where('project_task_id', $task)->count());

        [$pipeline, $stage] = $this->pipeline();
        $lead = DB::table('crm_leads')->insertGetId([
            'business_id' => $this->business_id, 'lead_number' => 'L-'.uniqid(), 'name' => 'Admin lead', 'status' => 'open',
            'pipeline_id' => $pipeline, 'stage_id' => $stage,
            'created_by' => $this->user->id, 'created_at' => now(), 'updated_at' => now(),
        ]);

        // someone with "view own" only, and nothing of theirs in either
        $cashier = $this->asCashierWith(['project.view_own', 'crm_lead.view_own']);
        $this->get('/projects/'.$project)->assertNotFound();
        $this->post('/project-tasks/'.$task.'/comments', ['comment' => 'peek']);
        $this->assertSame(0, DB::table('project_task_comments')->where('project_task_id', $task)->count());
        $this->get('/crm/leads/'.$lead)->assertNotFound();
        $this->post('/crm/leads/move-stage', ['lead_id' => $lead, 'stage_id' => $stage], $this->ajax)->assertForbidden();

        // once a task of the project is theirs, they see it
        DB::table('project_tasks')->where('id', $task)->update(['assigned_to' => $cashier->id]);
        $this->get('/projects/'.$project)->assertOk();
        DB::table('crm_leads')->where('id', $lead)->update(['assigned_to' => $cashier->id]);
        $this->get('/crm/leads/'.$lead)->assertOk();
    }
}
