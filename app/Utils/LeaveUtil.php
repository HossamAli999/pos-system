<?php

namespace App\Utils;

use App\EmployeeLeaveBalance;
use App\LeaveRequest;
use App\LeaveType;

class LeaveUtil extends Util
{
    protected $approvalUtil;

    public function __construct(ApprovalUtil $approvalUtil)
    {
        $this->approvalUtil = $approvalUtil;
    }

    public function getOrCreateBalance($employee_id, $leave_type_id, $year)
    {
        $balance = EmployeeLeaveBalance::where('employee_id', $employee_id)
            ->where('leave_type_id', $leave_type_id)
            ->where('year', $year)
            ->first();

        if (empty($balance)) {
            $balance = $this->newBalance($employee_id, LeaveType::findOrFail($leave_type_id), $year);
            $balance->save();
        }

        return $balance;
    }

    private function newBalance($employee_id, LeaveType $leave_type, $year)
    {
        return new EmployeeLeaveBalance([
            'employee_id' => $employee_id,
            'leave_type_id' => $leave_type->id,
            'year' => $year,
            'allocated_days' => $leave_type->days_allowed_per_year,
            'used_days' => 0,
            'carried_forward_days' => $this->carriedForwardDays($employee_id, $leave_type, $year),
        ]);
    }

    /**
     * An employee's days of each leave type for a year, to show them: what
     * they were given, used, are waiting on and have left ('left' is null for
     * a type with no yearly limit). Nothing is saved.
     */
    public function balancesFor($employee_id, $business_id, $year)
    {
        $saved = EmployeeLeaveBalance::where('employee_id', $employee_id)->where('year', $year)->get()->keyBy('leave_type_id');

        return LeaveType::where('business_id', $business_id)->orderBy('name')->get()->map(function ($type) use ($saved, $employee_id, $year) {
            $balance = $saved[$type->id] ?? $this->newBalance($employee_id, $type, $year);
            $pending = $this->pendingDays($employee_id, $type->id, $year);
            $total = $balance->allocated_days + $balance->carried_forward_days;

            return [
                'leave_type_id' => $type->id,
                'name' => $type->name,
                'is_paid' => (bool) $type->is_paid,
                'total' => (float) $total,
                'used' => (float) $balance->used_days,
                'pending' => (float) $pending,
                'left' => empty((float) $type->days_allowed_per_year) ? null : max(0, (float) ($total - $balance->used_days - $pending)),
            ];
        });
    }

    /** Days of this type the employee has asked for in the year that are still waiting for a decision. */
    private function pendingDays($employee_id, $leave_type_id, $year, $except_request_id = null)
    {
        return LeaveRequest::where('employee_id', $employee_id)->where('leave_type_id', $leave_type_id)
            ->where('status', 'pending')
            ->when($except_request_id, fn ($q) => $q->where('id', '!=', $except_request_id))
            ->whereYear('start_date', '<=', $year)->whereYear('end_date', '>=', $year)
            ->get()
            ->sum(fn ($r) => $this->daysByYear($r->start_date, $r->end_date)[$year] ?? 0);
    }

    /**
     * Creates a leave request and, if the business has an active approval workflow
     * configured for the 'leave_request' module, routes it through App\Utils\ApprovalUtil
     * — otherwise the request stays 'pending' until a leave_request.approve user decides
     * on it directly via decide().
     */
    public function requestLeave($business_id, $employee_id, $leave_type_id, $start_date, $end_date, $reason, $user_id)
    {
        $this->assertBelongsToBusiness($business_id, [
            'employees' => $employee_id,
            'leave_types' => $leave_type_id,
        ]);

        try {
            $start = \Carbon::parse($start_date)->startOfDay();
            $end = \Carbon::parse($end_date)->startOfDay();
        } catch (\Throwable $e) {
            throw new \InvalidArgumentException(__('hr.error_leave_dates'));
        }
        if ($end->lt($start)) {
            throw new \InvalidArgumentException(__('hr.error_leave_dates'));
        }
        $start_date = $start->toDateString();
        $end_date = $end->toDateString();
        $days_requested = (int) $start->diffInDays($end, true) + 1;

        // one leave at a time: no overlap with a pending or approved request
        $overlap = LeaveRequest::where('business_id', $business_id)->where('employee_id', $employee_id)
            ->whereIn('status', ['pending', 'approved'])
            ->where('start_date', '<=', $end_date)->where('end_date', '>=', $start_date)
            ->exists();
        if ($overlap) {
            throw new \InvalidArgumentException(__('hr.error_leave_overlap'));
        }

        $this->checkBalance($employee_id, $leave_type_id, $start, $end);

        $leave_request = LeaveRequest::create([
            'business_id' => $business_id,
            'employee_id' => $employee_id,
            'leave_type_id' => $leave_type_id,
            'start_date' => $start_date,
            'end_date' => $end_date,
            'days_requested' => $days_requested,
            'reason' => $reason,
            'status' => 'pending',
            'created_by' => $user_id,
        ]);

        $approval_request = $this->approvalUtil->startApproval('leave_request', $leave_request, $user_id, $days_requested);

        if (! empty($approval_request)) {
            $leave_request->approval_request_id = $approval_request->id;
            $leave_request->save();
        }

        return $leave_request;
    }

    /**
     * Records a direct decision on a leave request. If the request was routed through
     * the approval engine, this records the decision on the current approval step
     * (which may or may not finalize the request, depending on how many steps remain)
     * rather than deciding the leave request itself.
     */
    public function decide($leave_request_id, $decision, $user_id, $business_id)
    {
        $status = $decision == 'approved' ? 'approved' : 'rejected';

        return \DB::transaction(function () use ($leave_request_id, $status, $user_id, $business_id) {
            // locked: two managers deciding at once must not both count the days
            $leave_request = LeaveRequest::where('business_id', $business_id)->lockForUpdate()->findOrFail($leave_request_id);

            if ($leave_request->status != 'pending') {
                throw new \InvalidArgumentException(__('approval.request_already_completed'));
            }

            if (! empty($leave_request->approval_request_id)) {
                $this->approvalUtil->recordDecision($leave_request->approval_request_id, $user_id, $status);

                return $leave_request->fresh();
            }

            $this->finalizeDecision($leave_request, $status, $user_id);

            return $leave_request->fresh();
        });
    }

    /**
     * The days of a leave, split by year: a leave over new year counts
     * against each year's balance for its own days.
     *
     * @return array [year => days]
     */
    public function daysByYear($start, $end)
    {
        $start = \Carbon::parse($start)->startOfDay();
        $end = \Carbon::parse($end)->startOfDay();
        $years = [];
        for ($y = $start->year; $y <= $end->year; $y++) {
            $from = $start->copy()->max(\Carbon::create($y, 1, 1));
            $to = $end->copy()->min(\Carbon::create($y, 12, 31));
            $years[$y] = (int) $from->diffInDays($to, true) + 1;
        }

        return $years;
    }

    /**
     * A leave type with a yearly allowance cannot be taken beyond what is
     * left: allocated plus carried forward, less used and less other requests
     * still waiting. A type with no allowance set (0) has no limit.
     */
    public function checkBalance($employee_id, $leave_type_id, $start, $end, $except_request_id = null)
    {
        $leave_type = LeaveType::findOrFail($leave_type_id);
        if (empty((float) $leave_type->days_allowed_per_year)) {
            return;
        }

        foreach ($this->daysByYear($start, $end) as $year => $days) {
            $balance = $this->getOrCreateBalance($employee_id, $leave_type_id, $year);
            $pending = $this->pendingDays($employee_id, $leave_type_id, $year, $except_request_id);

            $left = $balance->allocated_days + $balance->carried_forward_days - $balance->used_days - $pending;
            if ($days > $left + 0.0001) {
                throw new \InvalidArgumentException(__('hr.error_leave_balance', ['days' => max(0, $left), 'year' => $year]));
            }
        }
    }

    /**
     * Applies a final approve/reject decision to the leave request itself and, on
     * approval, deducts the days from the employee's leave balance for that year.
     * Called either directly from decide() (no workflow configured) or by
     * App\Listeners\Approval\LeaveRequestApprovalHandler once a multi-step
     * workflow fully resolves.
     */
    public function finalizeDecision(LeaveRequest $leave_request, $status, $user_id)
    {
        if ($status == 'approved') {
            // the balance may have been used since the request was made
            $this->checkBalance($leave_request->employee_id, $leave_request->leave_type_id, $leave_request->start_date, $leave_request->end_date, $leave_request->id);
        }

        $leave_request->status = $status;
        $leave_request->decided_by = $user_id;
        $leave_request->decided_at = \Carbon::now();
        $leave_request->save();

        if ($status == 'approved') {
            foreach ($this->daysByYear($leave_request->start_date, $leave_request->end_date) as $year => $days) {
                $balance = $this->getOrCreateBalance($leave_request->employee_id, $leave_request->leave_type_id, $year);
                $balance->used_days += $days;
                $balance->save();
            }
        }

        return $leave_request;
    }

    public function cancel($leave_request_id, $business_id)
    {
        $leave_request = LeaveRequest::where('business_id', $business_id)->findOrFail($leave_request_id);

        if ($leave_request->status != 'pending') {
            throw new \InvalidArgumentException(__('approval.request_already_completed'));
        }

        $leave_request->status = 'cancelled';
        $leave_request->save();

        if (! empty($leave_request->approval_request_id)) {
            $this->approvalUtil->cancel($leave_request->approval_request_id);
        }

        return $leave_request;
    }

    /**
     * Unused days of the previous year that move into $year, for leave types
     * with carry_forward on, capped at max_carry_forward_days when set.
     */
    private function carriedForwardDays($employee_id, LeaveType $leave_type, $year)
    {
        if (! $leave_type->carry_forward) {
            return 0;
        }

        $prev = EmployeeLeaveBalance::where('employee_id', $employee_id)
            ->where('leave_type_id', $leave_type->id)
            ->where('year', $year - 1)
            ->first();
        if (empty($prev)) {
            return 0;
        }

        $carried = max(0, $prev->allocated_days + $prev->carried_forward_days - $prev->used_days);
        if (! empty($leave_type->max_carry_forward_days)) {
            $carried = min($carried, $leave_type->max_carry_forward_days);
        }

        return $carried;
    }
}
