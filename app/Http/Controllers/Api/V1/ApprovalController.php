<?php

namespace App\Http\Controllers\Api\V1;

use App\ApprovalRequest;
use App\LeaveRequest;
use App\Utils\ApprovalUtil;
use Illuminate\Http\Request;

/** The requests waiting for this user's decision, as the portal's "My approvals". */
class ApprovalController extends ApiController
{
    public function index(ApprovalUtil $approvalUtil)
    {
        $pending = $approvalUtil->getPendingApprovalsForUser(auth()->user(), $this->businessId());
        $pending->load(['actions.user', 'workflow.steps']);

        return response()->json(['data' => $pending->map(fn ($r) => $this->data($r))->values(), 'count' => $pending->count()]);
    }

    /** Why this user may not approve it, as ApprovalUtil will say (they may still turn it down). */
    private function blocked(ApprovalRequest $r): ?string
    {
        if ($r->requested_by == auth()->id()) {
            return __('approval.cannot_approve_own_request');
        }
        $approved = $r->actions->contains(fn ($a) => $a->user_id == auth()->id() && $a->action == 'approved');

        return $approved ? __('approval.already_approved_a_step') : null;
    }

    private function data(ApprovalRequest $r): array
    {
        $record = $r->approvable;
        $title = '#'.$r->approvable_id;
        $details = [];
        if ($record instanceof LeaveRequest) {
            $title = trim($record->employee->full_name ?? '') ?: $title;
            $details = [
                ['label' => __('hr.leave_type'), 'value' => $record->leave_type->name ?? ''],
                ['label' => __('hr.start_date'), 'date' => $record->start_date->toDateString()],
                ['label' => __('hr.end_date'), 'date' => $record->end_date->toDateString()],
                ['label' => __('hr.days_requested'), 'value' => (string) (float) $record->days_requested],
                ['label' => __('hr.reason'), 'value' => (string) $record->reason],
            ];
        } elseif (! empty($record)) {
            $title = $record->name ?? $record->ref_no ?? $record->title ?? $title;
        }

        return [
            'id' => $r->id,
            'module' => $r->workflow->module ?? null,
            'workflow' => $r->workflow->name ?? '',
            'title' => $title,
            'details' => array_values(array_filter($details, fn ($d) => ($d['date'] ?? $d['value'] ?? '') !== '')),
            'requested_by' => $r->requested_by_user->user_full_name ?? '',
            'requested_at' => (string) $r->requested_at,
            'step' => (int) ($r->current_step->step_order ?? 1),
            'steps' => $r->workflow ? $r->workflow->steps->count() : 1,
            'can_approve' => $this->blocked($r) === null,
            'blocked' => $this->blocked($r),
            'history' => $r->actions->map(fn ($a) => [
                'by' => $a->user->user_full_name ?? '',
                'action' => $a->action,
                'action_label' => in_array($a->action, ['approved', 'rejected']) ? __('approval.status_'.$a->action) : $a->action,
                'comment' => $a->comment,
                'at' => (string) $a->acted_at,
            ])->values(),
        ];
    }

    public function decide(Request $request, $id)
    {
        $request->validate(['action' => 'required|in:approved,rejected', 'comment' => 'nullable|string|max:1000']);
        ApprovalRequest::where('business_id', $this->businessId())->findOrFail($id);
        $result = $this->portal($request, '/my-approvals/'.$id.'/decide', $request->only(['action', 'comment']),
            fn ($sub) => app(\App\Http\Controllers\ApprovalController::class)->decide($sub, $id), true);

        return $result['success'] ? response()->json(['message' => $result['msg']]) : $this->refused($result);
    }
}
