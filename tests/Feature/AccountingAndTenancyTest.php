<?php

namespace Tests\Feature;

use App\Exceptions\CrossBusinessReferenceException;
use App\Utils\ApprovalUtil;
use App\Utils\JournalUtil;
use App\Utils\Util;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\UsesDemoBusiness;
use Tests\TestCase;

/**
 * Double-entry journal rules, and the cross-business checks added after the
 * tenancy review (see tests/tools/tenancy_probe.php for the route sweep).
 */
class AccountingAndTenancyTest extends TestCase
{
    use UsesDemoBusiness;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpDemoBusiness();
    }

    private function account($business_id, $category = 'asset')
    {
        return DB::table('chart_of_accounts')->insertGetId([
            'business_id' => $business_id, 'name' => 'Test '.$category, 'account_category' => $category,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function otherBusinessId()
    {
        return DB::table('business')->where('id', '!=', $this->business_id)->value('id');
    }

    public function test_a_balanced_entry_is_posted_with_its_lines()
    {
        $cash = $this->account($this->business_id, 'asset');
        $sales = $this->account($this->business_id, 'income');

        $entry = app(JournalUtil::class)->postEntry($this->business_id, [
            ['chart_of_account_id' => $cash, 'debit' => 150, 'credit' => 0],
            ['chart_of_account_id' => $sales, 'debit' => 0, 'credit' => 150],
        ], now()->toDateString(), 'manual', null, 'test', $this->user->id);

        $lines = DB::table('journal_lines')->where('journal_entry_id', $entry->id);
        $this->assertSame(2, $lines->count());
        $this->assertEqualsWithDelta((float) $lines->sum('debit'), (float) $lines->sum('credit'), 0.0001);
    }

    public function test_an_unbalanced_entry_is_refused()
    {
        $cash = $this->account($this->business_id, 'asset');
        $sales = $this->account($this->business_id, 'income');
        $count = DB::table('journal_entries')->count();

        try {
            app(JournalUtil::class)->postEntry($this->business_id, [
                ['chart_of_account_id' => $cash, 'debit' => 150, 'credit' => 0],
                ['chart_of_account_id' => $sales, 'debit' => 0, 'credit' => 149],
            ], now()->toDateString(), 'manual');
            $this->fail('An unbalanced entry was posted.');
        } catch (\Exception $e) {
            $this->assertNotInstanceOf(CrossBusinessReferenceException::class, $e);
        }
        $this->assertSame($count, DB::table('journal_entries')->count());
    }

    public function test_an_entry_cannot_use_another_business_account()
    {
        $foreign = $this->account($this->otherBusinessId(), 'asset');
        $own = $this->account($this->business_id, 'income');

        $this->expectException(CrossBusinessReferenceException::class);
        app(JournalUtil::class)->postEntry($this->business_id, [
            ['chart_of_account_id' => $foreign, 'debit' => 10, 'credit' => 0],
            ['chart_of_account_id' => $own, 'debit' => 0, 'credit' => 10],
        ], now()->toDateString(), 'manual');
    }

    public function test_assert_belongs_to_business_accepts_own_ids_and_rejects_others()
    {
        $util = app(Util::class);
        $own = DB::table('contacts')->where('business_id', $this->business_id)->value('id');
        $foreign = DB::table('contacts')->where('business_id', '!=', $this->business_id)->value('id');

        $util->assertBelongsToBusiness($this->business_id, ['contacts' => [$own, null, ''], 'users' => $this->user->id]);

        $this->expectException(CrossBusinessReferenceException::class);
        $util->assertBelongsToBusiness($this->business_id, ['contacts' => [$own, $foreign]]);
    }

    public function test_a_user_cannot_decide_another_business_approval_request()
    {
        $other = $this->otherBusinessId();
        $workflow = DB::table('approval_workflows')->insertGetId(['business_id' => $other, 'module' => 'purchase', 'name' => 'W', 'created_at' => now(), 'updated_at' => now()]);
        // "anyone holding permission X" is not tied to a business by itself
        $step = DB::table('approval_steps')->insertGetId(['approval_workflow_id' => $workflow, 'step_order' => 1, 'approver_type' => 'permission', 'permission_name' => 'purchase.view', 'is_final' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $request = DB::table('approval_requests')->insertGetId([
            'business_id' => $other, 'approval_workflow_id' => $workflow, 'approvable_type' => 'App\\Transaction', 'approvable_id' => 1,
            'current_step_id' => $step, 'status' => 'pending', 'requested_by' => 1, 'requested_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        try {
            app(ApprovalUtil::class)->recordDecision($request, $this->user->id, 'approved');
        } catch (\Exception $e) {
            // expected
        }

        $this->assertSame('pending', DB::table('approval_requests')->where('id', $request)->value('status'));
    }

    public function test_a_project_task_of_another_business_cannot_be_moved_or_deleted()
    {
        $project = DB::table('projects')->insertGetId(['business_id' => $this->otherBusinessId(), 'name' => 'P', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $task = DB::table('project_tasks')->insertGetId(['project_id' => $project, 'title' => 'T', 'status' => 'todo', 'created_at' => now(), 'updated_at' => now()]);
        $ajax = ['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json'];

        $this->post("/project-tasks/$task/move-status", ['status' => 'done'], $ajax);
        $this->delete("/project-tasks/$task", [], $ajax);

        $this->assertSame('todo', DB::table('project_tasks')->where('id', $task)->value('status'));
    }

    public function test_invoice_pdf_downloads_only_for_the_own_business()
    {
        $own = DB::table('transactions')->where('business_id', $this->business_id)
            ->where('type', 'sell')->where('status', 'final')->value('id');
        $foreign = DB::table('transactions')->where('business_id', '!=', $this->business_id)
            ->where('type', 'sell')->value('id');

        $response = $this->get('/download-sells/'.$own.'/pdf');
        $response->assertOk();
        $this->assertStringContainsString('application/pdf', $response->headers->get('content-type'));

        if ($foreign) {
            $this->get('/download-sells/'.$foreign.'/pdf')->assertNotFound();
            $this->get('/download-quotation/'.$foreign.'/pdf')->assertNotFound();
            $this->get('/download-packing-list/'.$foreign.'/pdf')->assertNotFound();
        }
    }
}
