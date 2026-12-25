<?php

namespace App\Http\Controllers\Api\V1;

use App\ApprovalRequest;
use App\AttendanceLog;
use App\Employee;
use App\Http\Controllers\Hr\AttendanceController;
use App\Http\Controllers\Hr\LeaveRequestController;
use App\LeaveRequest;
use App\Utils\LeaveUtil;
use Illuminate\Http\Request;

/**
 * Attendance and leave for the app: the employee's own day (clock in and out,
 * leave balances and requests) and, with the portal's permissions, everyone's.
 */
class HrController extends ApiController
{
    private function employee(): ?Employee
    {
        return Employee::where('business_id', $this->businessId())->where('user_id', auth()->id())->first();
    }

    /** The user's own record (null when they are not an employee), today's log, this month and leave balances. */
    public function me(LeaveUtil $leaveUtil)
    {
        $employee = $this->employee();
        if (empty($employee)) {
            return response()->json(['data' => ['employee' => null, 'log' => null, 'month' => null, 'balances' => []]]);
        }

        $month = AttendanceLog::where('employee_id', $employee->id)
            ->whereBetween('attendance_date', [now()->startOfMonth()->toDateString(), now()->toDateString()])->get();

        return response()->json(['data' => [
            'employee' => ['id' => $employee->id, 'name' => trim($employee->full_name), 'code' => $employee->employee_code],
            'log' => $this->currentLog($employee),
            'month' => [
                'days' => $month->whereIn('status', ['present', 'late', 'half_day'])->count(),
                'late' => $month->where('status', 'late')->count(),
                'hours' => round((float) $month->sum('total_hours'), 2),
            ],
            'balances' => $leaveUtil->balancesFor($employee->id, $this->businessId(), now()->year),
            // the clock runs on the business's time, not the phone's
            'now' => now()->toDateTimeString(),
        ]]);
    }

    /** The log the clock button works on: today's, or last night's shift that is still open. */
    private function currentLog(Employee $employee): ?array
    {
        $logs = AttendanceLog::where('employee_id', $employee->id)
            ->whereIn('attendance_date', [now()->toDateString(), now()->subDay()->toDateString()])
            ->orderByDesc('attendance_date')->get();
        $today = $logs->first(fn ($l) => $l->attendance_date->isToday());
        $log = ! empty($today->clock_in) ? $today : ($logs->first(fn ($l) => ! empty($l->clock_in) && empty($l->clock_out)) ?? $today);

        return $log ? $this->logData($log) : null;
    }

    private function logData(AttendanceLog $l): array
    {
        return [
            'id' => $l->id,
            'date' => $l->attendance_date->toDateString(),
            'clock_in' => $l->clock_in ? (string) $l->clock_in : null,
            'clock_out' => $l->clock_out ? (string) $l->clock_out : null,
            'total_hours' => $l->total_hours === null ? null : (float) $l->total_hours,
            'status' => $l->status,
            'status_label' => __('hr.'.$l->status),
            'source' => $l->source,
        ];
    }

    public function clockIn(Request $request)
    {
        return $this->clock($request, 'clockIn');
    }

    public function clockOut(Request $request)
    {
        return $this->clock($request, 'clockOut');
    }

    private function clock(Request $request, string $method)
    {
        $employee = $this->employee();
        if (empty($employee)) {
            return response()->json(['message' => __('hr.no_linked_employee_record')], 422);
        }
        $result = $this->portal($request, '/hr/attendance/'.$method, [], fn ($sub) => app(AttendanceController::class)->$method($sub), true);

        if (! $result['success']) {
            return $this->refused($result);
        }
        // the log just closed may be last night's
        $log = $method == 'clockOut'
            ? $this->logData(AttendanceLog::where('employee_id', $employee->id)->orderByDesc('clock_out')->first())
            : $this->currentLog($employee);

        return response()->json(['message' => $result['msg'], 'data' => $log]);
    }

    /** Everyone's log with attendance.view; otherwise (or with mine=1) the user's own. */
    public function attendance(Request $request)
    {
        $all = auth()->user()->can('attendance.view') && ! $request->boolean('mine');
        $query = AttendanceLog::where('attendance_logs.business_id', $this->businessId())
            ->with('employee')->orderByDesc('attendance_date')->orderByDesc('clock_in');
        if (! $all) {
            $query->where('employee_id', $this->employee()->id ?? 0);
        }
        if ($request->filled('employee_id')) {
            $query->where('employee_id', $request->input('employee_id'));
        }
        if ($request->filled('status')) {
            $query->where('status', $request->input('status'));
        }
        $request->validate(['start_date' => 'nullable|date_format:Y-m-d', 'end_date' => 'nullable|date_format:Y-m-d']);
        $query->when($request->input('start_date'), fn ($q, $d) => $q->whereDate('attendance_date', '>=', $d))
            ->when($request->input('end_date'), fn ($q, $d) => $q->whereDate('attendance_date', '<=', $d));
        $this->searchEmployee($query, $request->input('q'));

        return $this->paginated($query->paginate($this->perPage()), fn ($l) => $this->logData($l) + [
            'employee' => trim($l->employee->full_name ?? ''),
        ]);
    }

    private function searchEmployee($query, $q): void
    {
        if (($q = trim((string) $q)) !== '') {
            $query->whereHas('employee', fn ($e) => $e->whereRaw("CONCAT(COALESCE(first_name, ''), ' ', COALESCE(last_name, '')) like ?", ["%{$q}%"])
                ->orWhere('employee_code', 'like', "%{$q}%"));
        }
    }

    public function leaveRequests(Request $request)
    {
        $all = auth()->user()->can('leave_request.view_all') && ! $request->boolean('mine');
        $employee_id = $this->employee()->id ?? 0;
        $query = LeaveRequest::where('leave_requests.business_id', $this->businessId())
            ->with(['employee', 'leave_type', 'decided_by_user', 'approval_request.current_step'])
            // what still waits for a decision comes first
            ->orderByRaw("status = 'pending' desc")->orderByDesc('start_date')->orderByDesc('id');
        if (! $all) {
            $query->where('employee_id', $employee_id);
        }
        if ($request->filled('status')) {
            $query->where('status', $request->input('status'));
        }
        $this->searchEmployee($query, $request->input('q'));

        return $this->paginated($query->paginate($this->perPage()), fn ($r) => $this->leaveData($r, $employee_id));
    }

    private function leaveData(LeaveRequest $r, $employee_id): array
    {
        $user = auth()->user();
        $pending = $r->status == 'pending';
        $own = $r->employee_id == $employee_id;

        return [
            'id' => $r->id,
            'employee' => trim($r->employee->full_name ?? ''),
            'mine' => $own,
            'leave_type' => $r->leave_type->name ?? null,
            'start_date' => $r->start_date->toDateString(),
            'end_date' => $r->end_date->toDateString(),
            'days' => (float) $r->days_requested,
            'reason' => $r->reason,
            'status' => $r->status,
            'status_label' => __('approval.status_'.$r->status),
            'decided_by' => $r->decided_by_user->user_full_name ?? null,
            'can_decide' => $pending && $user->can('leave_request.approve') && $this->isTheirStep($r->approval_request),
            'can_cancel' => $pending && ($own || $user->can('leave_request.view_all') || $user->can('leave_request.approve')),
        ];
    }

    /** A request in an approval workflow is decided by its current step's approver, not by whoever asked for it. */
    private function isTheirStep(?ApprovalRequest $approval): bool
    {
        return empty($approval)
            || (! empty($approval->current_step) && $approval->current_step->canBeActedOnBy(auth()->user()) && $approval->requested_by != auth()->id());
    }

    /** What the new request form offers: leave types, and employees for whoever files for others. */
    public function leaveForm()
    {
        $business_id = $this->businessId();
        $pairs = fn ($rows) => collect($rows)->map(fn ($name, $id) => ['id' => (int) $id, 'name' => trim($name)])->values();

        return response()->json(['data' => [
            'employee_id' => $this->employee()->id ?? null,
            'leave_types' => $pairs(\App\LeaveType::forDropdown($business_id)),
            'employees' => auth()->user()->can('leave_request.view_all') ? $pairs(Employee::forDropdown($business_id)) : [],
        ]]);
    }

    public function storeLeave(Request $request)
    {
        $request->validate([
            'employee_id' => 'nullable|integer',
            'leave_type_id' => 'required|integer',
            'start_date' => 'required|date_format:Y-m-d',
            'end_date' => 'required|date_format:Y-m-d',
            'reason' => 'nullable|string|max:2000',
        ]);
        $before = (int) LeaveRequest::max('id');
        $result = $this->portal($request, '/hr/leave-requests', $request->only(['employee_id', 'leave_type_id', 'start_date', 'end_date', 'reason']),
            fn ($sub) => app(LeaveRequestController::class)->store($sub));
        $leave = LeaveRequest::where('business_id', $this->businessId())->where('created_by', auth()->id())->where('id', '>', $before)->latest('id')->first();
        if (! $result['success'] || empty($leave)) {
            return $this->refused($result);
        }

        return response()->json(['message' => $result['msg'], 'data' => $this->leaveData($leave, $this->employee()->id ?? 0)], 201);
    }

    public function decideLeave(Request $request, $id)
    {
        $request->validate(['action' => 'required|in:approved,rejected']);
        LeaveRequest::where('business_id', $this->businessId())->findOrFail($id);

        return $this->leaveAction($request, $id, 'decide', ['action' => $request->input('action')]);
    }

    public function cancelLeave(Request $request, $id)
    {
        LeaveRequest::where('business_id', $this->businessId())->findOrFail($id);

        return $this->leaveAction($request, $id, 'cancel', []);
    }

    private function leaveAction(Request $request, $id, string $method, array $form)
    {
        $result = $this->portal($request, '/hr/leave-requests/'.$id.'/'.$method, $form,
            fn ($sub) => app(LeaveRequestController::class)->$method($sub, $id), true);

        return $result['success']
            ? response()->json(['message' => $result['msg'], 'data' => $this->leaveData(LeaveRequest::findOrFail($id), $this->employee()->id ?? 0)])
            : $this->refused($result);
    }
}
