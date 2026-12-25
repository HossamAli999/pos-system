<?php

namespace App\Api\Records;

use App\Account;
use App\AttendanceLog;
use App\AttendanceShift;
use App\Employee;
use App\Holiday;
use App\HrDepartment;
use App\HrDesignation;
use App\Http\Controllers\Hr\AttendanceController;
use App\Http\Controllers\Hr\DepartmentController;
use App\Http\Controllers\Hr\DesignationController;
use App\Http\Controllers\Hr\EmployeeController;
use App\Http\Controllers\Hr\LeaveTypeController;
use App\Http\Controllers\Hr\PayrollComponentController;
use App\Http\Controllers\Hr\PayrollRunController;
use App\LeaveType;
use App\PayrollComponent;
use App\PayrollRun;
use App\Payslip;

/** Employees, attendance set-up, leave types and payroll. */
class Hr extends Area
{
    public function modules(): array
    {
        return array_map(fn ($m) => $m + ['needs' => 'hr'], [
            'employees' => $this->employees(),
            'departments' => $this->departments(),
            'designations' => $this->designations(),
            'attendance-log' => $this->attendance(),
            'shifts' => $this->shifts(),
            'holidays' => $this->holidays(),
            'leave-types' => $this->leaveTypes(),
            'payroll-components' => $this->components(),
            'payroll-runs' => $this->runs(),
            'payslips' => $this->payslips(),
        ]);
    }

    /** @return array{store: array, update: array, destroy: array} */
    private function through(string $controller): array
    {
        return ['store' => [$controller, 'store'], 'update' => [$controller, 'update'], 'destroy' => [$controller, 'destroy']];
    }

    private function staff(bool $active = false)
    {
        return Employee::forDropdown($this->b(), $active);
    }

    private function employeeStatus($e): array
    {
        return $this->status($e->status, __('hr.status_'.$e->status), ['active' => 'success', 'on_leave' => 'warning', 'terminated' => 'danger'][$e->status] ?? 'muted');
    }

    private function employees(): array
    {
        return [
            'title' => __('hr.employees'), 'add_title' => __('hr.add_employee'), 'icon' => 'badge', 'path' => '/hr/employees', 'create_path' => '/hr/employees/create',
            'view' => 'employee.view', 'create' => 'employee.create', 'edit' => 'employee.update', 'delete' => 'employee.delete', 'ajax' => false,
            'query' => fn () => Employee::where('employees.business_id', $this->b())->with(['department', 'designation'])->orderBy('first_name')->orderBy('last_name'),
            'search' => ['first_name', 'last_name', 'employee_code', 'phone'],
            'filters' => fn () => [
                $this->select('status', __('hr.status'), collect(['active', 'on_leave', 'terminated', 'resigned'])->mapWithKeys(fn ($s) => [$s => __('hr.status_'.$s)]), ['column' => 'status']),
                $this->select('department_id', __('hr.department'), $this->names(HrDepartment::class), ['column' => 'department_id']),
            ],
            'row' => fn ($e) => ['title' => $e->full_name, 'subtitle' => implode(' · ', array_filter([$e->employee_code, $e->designation->name ?? null, $e->department->name ?? null])), 'status' => $this->employeeStatus($e)],
            'detail' => fn ($e) => $this->employee($e),
            'fields' => fn ($e) => [
                $this->text('first_name', __('hr.first_name'), ['required' => true]), $this->text('last_name', __('hr.last_name')),
                $this->text('employee_code', __('hr.employee_code'), ['help' => $e ? null : __('hr.employee_code_help')]),
                $this->select('department_id', __('hr.department'), $this->names(HrDepartment::class)),
                $this->select('designation_id', __('hr.designation'), $this->names(HrDesignation::class)),
                $this->location(['required' => false]),
                $this->select('reporting_to', __('hr.reporting_to'), $this->staff()->except($e ? [$e->id] : [])),
                $this->select('attendance_shift_id', __('hr.shift'), $this->names(AttendanceShift::class), ['help' => __('hr.shift_help'), 'value' => $e?->currentShift()?->id]),
                $this->date('date_of_joining', __('hr.date_of_joining')), $this->date('date_of_birth', __('hr.date_of_birth')),
                $this->text('phone', __('hr.phone'), ['keyboard' => 'phone']), $this->text('personal_email', __('hr.personal_email'), ['keyboard' => 'email']),
                $this->text('national_id_number', __('hr.national_id_number')),
                $this->text('bank_name', __('hr.bank_name')), $this->text('bank_account_number', __('hr.bank_account_number')), $this->text('bank_ifsc', __('hr.bank_ifsc')),
            ],
            'actions' => fn ($e) => $this->can('employee.update') ? [$this->salaryAction($e), in_array($e->status, ['active', 'on_leave']) ? [
                'key' => 'terminate', 'label' => __('hr.terminate_employee'), 'icon' => 'reject', 'style' => 'danger',
                'fields' => [
                    $this->select('status', __('hr.status'), ['terminated' => __('hr.status_terminated'), 'resigned' => __('hr.status_resigned')], ['required' => true, 'value' => 'terminated']),
                    $this->date('termination_date', __('hr.termination_date'), ['required' => true, 'value' => now()]), $this->note('termination_reason', __('hr.termination_reason')),
                ],
                'call' => fn ($request) => app(EmployeeController::class)->terminate($request, $e->id),
            ] : null] : [],
        ] + $this->through(EmployeeController::class);
    }

    private function employee($e): array
    {
        $pay = $e->currentSalaryStructure();
        $year = (int) now()->year;

        return [
            self::facts(null, [
                [__('hr.location'), $e->location->name ?? null], [__('hr.reporting_to'), $e->reporting_to_employee->full_name ?? null], [__('hr.shift'), $e->currentShift()->name ?? null],
                [__('hr.date_of_joining'), $e->date_of_joining, 'date'], [__('hr.date_of_birth'), $e->date_of_birth, 'date'],
                [__('hr.phone'), $e->phone], [__('hr.personal_email'), $e->personal_email], [__('hr.national_id_number'), $e->national_id_number],
                [__('hr.termination_date'), $e->termination_date, 'date'], [__('hr.termination_reason'), $e->termination_reason],
            ]),
            self::facts(__('hr.bank_details'), [[__('hr.bank_name'), $e->bank_name], [__('hr.bank_account_number'), $e->bank_account_number], [__('hr.bank_ifsc'), $e->bank_ifsc]]),
            $pay ? self::facts(__('hr.salary_structure'), array_merge([
                [__('hr.effective_from'), $pay->effective_from, 'date'], [__('hr.pay_frequency'), __('hr.'.$pay->pay_frequency)], [__('hr.basic_salary'), $pay->basic_salary, 'money'],
            ], collect($pay->resolvedComponents())->map(fn ($c) => [$c['name'].' ('.__('hr.'.$c['type']).')', $c['amount'], 'money'])->all())) : null,
            $this->table(__('hr.salary_structure_history'), $e->salary_structures->skip(1)->map(fn ($s) => ['title' => $this->api->day($s->effective_from), 'subtitle' => __('hr.'.$s->pay_frequency), 'value' => (float) $s->basic_salary])),
            $this->table(__('hr.leave_balances').' ('.$year.')', $e->leave_balances()->where('year', $year)->with('leave_type')->get()->map(fn ($l) => [
                'title' => $l->leave_type->name ?? '', 'subtitle' => __('hr.allocated_days').': '.$this->qty($l->allocated_days).' · '.__('hr.used_days').': '.$this->qty($l->used_days),
                'value' => (float) $l->remaining_days, 'type' => 'number',
            ])),
        ];
    }

    private function salaryAction($e): array
    {
        $now = $e->currentSalaryStructure();
        $parts = PayrollComponent::where('business_id', $this->b())->orderBy('name')->get()->mapWithKeys(fn ($c) => [$c->id => $c->name.' ('.__('hr.'.$c->type).')']);

        return [
            'key' => 'salary', 'label' => __('hr.add_salary_structure'), 'icon' => 'payroll',
            'fields' => [
                $this->date('effective_from', __('hr.effective_from'), ['required' => true, 'value' => now()]),
                $this->number('basic_salary', __('hr.basic_salary'), ['required' => true, 'value' => $now->basic_salary ?? null]),
                $this->select('pay_frequency', __('hr.pay_frequency'), ['monthly' => __('hr.monthly'), 'biweekly' => __('hr.biweekly'), 'weekly' => __('hr.weekly')], ['required' => true, 'value' => $now->pay_frequency ?? 'monthly']),
                $this->field('lines', 'components', __('hr.components'), [
                    'columns' => [
                        $this->select('payroll_component_id', __('hr.component'), $parts, ['required' => true]),
                        $this->select('calc_type', __('hr.calc_type'), ['fixed' => __('hr.fixed'), 'percentage_of_basic' => __('hr.percentage_of_basic')], ['required' => true, 'value' => 'fixed']),
                        $this->number('amount', __('hr.amount'), ['required' => true, 'as' => 'money', 'when' => ['calc_type', ['fixed']]]),
                        $this->number('percentage', __('hr.percentage'), ['required' => true, 'when' => ['calc_type', ['percentage_of_basic']]]),
                    ],
                    'value' => $now ? $now->components->map(fn ($c) => ['line_id' => null, 'payroll_component_id' => $c->payroll_component_id, 'calc_type' => $c->calc_type,
                        'amount' => $c->amount === null ? null : (float) $c->amount, 'percentage' => $c->percentage === null ? null : (float) $c->percentage])->all() : [],
                ]),
            ],
            'call' => fn ($request) => app(EmployeeController::class)->storeSalaryStructure($request, $e->id),
        ];
    }

    private function departments(): array
    {
        return [
            'title' => __('hr.departments'), 'add_title' => __('hr.add_department'), 'icon' => 'department', 'path' => '/hr/departments',
            'view' => ['employee.create', 'employee.update', 'employee.view'], 'create' => 'employee.create', 'edit' => 'employee.update', 'delete' => 'employee.delete',
            'query' => fn () => HrDepartment::where('business_id', $this->b())->with(['parent', 'manager'])->orderBy('name'), 'search' => ['name'],
            'row' => fn ($d) => ['title' => $d->name, 'subtitle' => implode(' · ', array_filter([$d->parent->name ?? null, $d->manager->user_full_name ?? null]))],
            'fields' => fn ($d) => [
                $this->name(__('hr.department_name')),
                $this->select('parent_id', __('hr.parent_department'), $this->names(HrDepartment::class, 'name', fn ($q) => $q->when($d, fn ($x) => $x->where('id', '!=', $d->id)))),
                $this->select('manager_id', __('hr.manager'), $this->users()),
            ],
        ] + $this->through(DepartmentController::class);
    }

    private function designations(): array
    {
        return [
            'title' => __('hr.designations'), 'add_title' => __('hr.add_designation'), 'icon' => 'badge', 'path' => '/hr/designations',
            'view' => ['employee.create', 'employee.update', 'employee.view'], 'create' => 'employee.create', 'edit' => 'employee.update', 'delete' => 'employee.delete',
            'query' => fn () => HrDesignation::where('hr_designations.business_id', $this->b())->leftJoin('hr_departments as d', 'd.id', '=', 'hr_designations.department_id')
                ->select('hr_designations.*', 'd.name as department_name')->orderBy('hr_designations.name'),
            'search' => ['hr_designations.name', 'd.name'],
            'row' => fn ($d) => ['title' => $d->name, 'subtitle' => $d->department_name],
            'fields' => fn () => [$this->name(__('hr.designation_name')), $this->select('department_id', __('hr.department'), $this->names(HrDepartment::class))],
        ] + $this->through(DesignationController::class);
    }

    private function attendance(): array
    {
        $statuses = ['present' => __('hr.present'), 'late' => __('hr.late'), 'half_day' => __('hr.half_day'), 'absent' => __('hr.absent')];
        $time = fn ($t) => $t ? substr((string) $t, 11, 5) : null;

        return [
            'title' => __('hr.attendance_log'), 'add_title' => __('hr.add_attendance'), 'icon' => 'clock', 'path' => '/hr/attendance/log', 'create_path' => '/hr/attendance/create',
            'view' => 'attendance.view', 'create' => 'attendance.manage', 'edit' => 'attendance.manage', 'ajax' => false,
            'query' => fn () => AttendanceLog::where('attendance_logs.business_id', $this->b())->join('employees as e', 'e.id', '=', 'attendance_logs.employee_id')
                ->select('attendance_logs.*', 'e.first_name', 'e.last_name')->orderByDesc('attendance_date')->orderByDesc('attendance_logs.id'),
            'search' => ['e.first_name', 'e.last_name', 'e.employee_code'], 'date' => 'attendance_date',
            'filters' => fn () => [
                $this->select('employee_id', __('hr.employee'), $this->staff(), ['column' => 'attendance_logs.employee_id']),
                $this->select('status', __('hr.attendance_status'), $statuses, ['column' => 'attendance_logs.status']),
            ],
            'row' => fn ($l) => ['title' => trim($l->first_name.' '.$l->last_name), 'date' => $l->attendance_date->toDateString(), 'subtitle' => implode(' – ', array_filter([$time($l->clock_in), $time($l->clock_out)])),
                'tag' => (float) $l->total_hours > 0 ? $this->qty($l->total_hours) : null,
                'status' => $this->status($l->status, $statuses[$l->status] ?? $l->status, ['present' => 'success', 'late' => 'warning', 'half_day' => 'info', 'absent' => 'danger'][$l->status] ?? 'muted')],
            'fields' => fn ($l) => [
                $l ? null : $this->select('employee_id', __('hr.employee'), $this->staff(true), ['required' => true]),
                $l ? null : $this->date('attendance_date', __('hr.attendance_date'), ['required' => true, 'default' => now()]),
                $this->field('time', 'clock_in', __('hr.clock_in'), ['value' => $time($l->clock_in ?? null)]), $this->field('time', 'clock_out', __('hr.clock_out'), ['value' => $time($l->clock_out ?? null)]),
                $this->select('status', __('hr.attendance_status'), $statuses, ['required' => true, 'default' => 'present']),
            ],
            'store' => [AttendanceController::class, 'store'], 'update' => [AttendanceController::class, 'update'],
        ];
    }

    private function shifts(): array
    {
        return [
            'title' => __('hr.shifts'), 'add_title' => __('hr.add_shift'), 'icon' => 'clock', 'path' => '/hr/attendance-shifts',
            'view' => 'attendance.manage', 'create' => 'attendance.manage', 'edit' => 'attendance.manage', 'delete' => 'attendance.manage',
            'query' => fn () => AttendanceShift::where('business_id', $this->b())->orderBy('start_time'), 'search' => ['name'],
            'row' => fn ($s) => ['title' => $s->name, 'subtitle' => substr($s->start_time, 0, 5).' – '.substr($s->end_time, 0, 5)],
            'fields' => fn () => [
                $this->name(__('hr.shift_name')), $this->field('time', 'start_time', __('hr.start_time'), ['required' => true]), $this->field('time', 'end_time', __('hr.end_time'), ['required' => true]),
                $this->number('grace_minutes', __('hr.grace_minutes'), ['default' => 0]),
            ],
            'form' => fn ($v) => ['grace_minutes' => (int) ($v['grace_minutes'] ?? 0)] + $v,
            'store' => [AttendanceController::class, 'storeShift'], 'update' => [AttendanceController::class, 'updateShift'], 'destroy' => [AttendanceController::class, 'destroyShift'],
        ];
    }

    private function holidays(): array
    {
        return [
            'title' => __('hr.holidays'), 'add_title' => __('hr.add_holiday'), 'icon' => 'calendar', 'path' => '/hr/holidays',
            'view' => 'attendance.manage', 'create' => 'attendance.manage', 'delete' => 'attendance.manage',
            'query' => fn () => Holiday::where('business_id', $this->b())->with('location')->orderByDesc('date'), 'search' => ['name'], 'date' => 'date',
            'row' => fn ($h) => ['title' => $h->name, 'date' => substr((string) $h->date, 0, 10), 'subtitle' => implode(' · ', array_filter([$h->location->name ?? null, $h->is_recurring_yearly ? __('hr.recurs_yearly') : null]))],
            'fields' => fn () => [
                $this->name(__('hr.holiday_name')), $this->date('date', __('hr.holiday_date'), ['required' => true]), $this->location(['required' => false, 'default' => null]),
                $this->yesNo('is_recurring_yearly', __('hr.recurs_yearly')),
            ],
            'store' => [AttendanceController::class, 'storeHoliday'], 'destroy' => [AttendanceController::class, 'destroyHoliday'],
        ];
    }

    private function leaveTypes(): array
    {
        return [
            'title' => __('hr.leave_types'), 'add_title' => __('hr.add_leave_type'), 'icon' => 'leave', 'path' => '/hr/leave-types',
            'view' => 'leave_type.manage', 'create' => 'leave_type.manage', 'edit' => 'leave_type.manage', 'delete' => 'leave_type.manage',
            'query' => fn () => LeaveType::where('business_id', $this->b())->orderBy('name'), 'search' => ['name'],
            'row' => fn ($l) => ['title' => $l->name, 'subtitle' => __('hr.days_allowed_per_year').': '.$this->qty($l->days_allowed_per_year).($l->is_paid ? ' · '.__('hr.is_paid') : '')],
            'fields' => fn () => [
                $this->name(__('hr.leave_type_name')), $this->number('days_allowed_per_year', __('hr.days_allowed_per_year'), ['required' => true, 'default' => 0]),
                $this->yesNo('is_paid', __('hr.is_paid'), ['default' => true]), $this->yesNo('carry_forward', __('hr.carry_forward')),
                $this->number('max_carry_forward_days', __('hr.max_carry_forward_days'), ['when' => ['carry_forward', [1]]]),
            ],
            // these two are saved as they come, not read as the business writes numbers
            'form' => fn ($v) => ['days_allowed_per_year' => (string) $v['days_allowed_per_year'], 'max_carry_forward_days' => (string) ($v['max_carry_forward_days'] ?? 0)] + $v,
        ] + $this->through(LeaveTypeController::class);
    }

    private function components(): array
    {
        return [
            'title' => __('hr.payroll_components'), 'add_title' => __('hr.add_payroll_component'), 'icon' => 'component', 'path' => '/hr/payroll-components',
            'view' => 'payroll.manage', 'create' => 'payroll.manage', 'edit' => 'payroll.manage', 'delete' => 'payroll.manage',
            'query' => fn () => PayrollComponent::where('business_id', $this->b())->orderBy('type', 'desc')->orderBy('name'), 'search' => ['name'],
            'row' => fn ($c) => ['title' => $c->name, 'subtitle' => $c->is_taxable ? __('hr.is_taxable') : null, 'status' => $this->status($c->type, __('hr.'.$c->type), $c->type == 'earning' ? 'success' : 'warning')],
            'fields' => fn () => [
                $this->name(__('hr.component_name')), $this->select('type', __('hr.component_type'), ['earning' => __('hr.earning'), 'deduction' => __('hr.deduction')], ['required' => true, 'default' => 'earning']),
                $this->yesNo('is_taxable', __('hr.is_taxable')),
            ],
        ] + $this->through(PayrollComponentController::class);
    }

    private function runs(): array
    {
        $period = fn ($r) => $this->api->day($r->pay_period_start).' – '.$this->api->day($r->pay_period_end);

        return [
            'title' => __('hr.payroll_runs'), 'add_title' => __('hr.generate_payroll_run'), 'icon' => 'payroll', 'path' => '/hr/payroll-runs', 'create_path' => '/hr/payroll-runs/create',
            'view' => 'payroll.view', 'create' => 'payroll.manage', 'ajax' => false, 'related' => ['payroll-components'],
            'query' => fn () => PayrollRun::where('business_id', $this->b())->with('location')->orderByDesc('pay_period_start')->orderByDesc('id'), 'date' => 'pay_date',
            'filters' => fn () => [$this->select('status', __('hr.status'), collect(['draft', 'approved', 'paid', 'cancelled'])->mapWithKeys(fn ($s) => [$s => __('hr.payroll_status_'.$s)]), ['column' => 'status'])],
            'row' => fn ($r) => ['title' => $period($r), 'subtitle' => $r->location->name ?? null, 'amount' => (float) $r->total_net_pay,
                'status' => $this->status($r->status, __('hr.payroll_status_'.$r->status), ['draft' => 'warning', 'approved' => 'info', 'paid' => 'success', 'cancelled' => 'danger'][$r->status] ?? 'muted')],
            'detail' => fn ($r) => [
                self::facts(null, [[__('hr.pay_date'), $r->pay_date, 'date'], [__('hr.total_earnings'), $r->total_earnings, 'money'], [__('hr.total_deductions'), $r->total_deductions, 'money'], [__('hr.total_net_pay'), $r->total_net_pay, 'money']]),
                $this->table(__('hr.payslips'), $r->payslips()->with('employee')->get()->map(fn ($p) => ['title' => $p->employee->full_name ?? '',
                    'subtitle' => __('hr.gross_earnings').': '.$this->qty($p->gross_earnings).' · '.__('hr.total_deductions').': '.$this->qty($p->total_deductions), 'value' => (float) $p->net_pay, 'route' => '/records/payslips/'.$p->id])),
            ],
            'fields' => fn () => [
                $this->date('pay_period_start', __('hr.pay_period_start'), ['required' => true, 'default' => now()->startOfMonth()]), $this->date('pay_period_end', __('hr.pay_period_end'), ['required' => true, 'default' => now()->endOfMonth()]),
                $this->date('pay_date', __('hr.pay_date'), ['required' => true, 'default' => now()->endOfMonth()]), $this->location(['required' => false, 'default' => null]),
            ],
            'store' => [PayrollRunController::class, 'store'],
            'actions' => fn ($r) => [
                $r->status == 'draft' && $this->can('payroll.approve') ? ['key' => 'approve', 'label' => __('hr.approve_run'), 'icon' => 'approve', 'style' => 'primary',
                    'call' => fn ($request) => app(PayrollRunController::class)->approve($request, $r->id)] : null,
                $r->status == 'approved' && $this->can('payroll.post_to_ledger') ? ['key' => 'post', 'label' => __('hr.post_to_ledger'), 'icon' => 'payment', 'style' => 'primary',
                    'fields' => [$this->select('account_id', __('hr.select_payment_account'), Account::forDropdown($this->b(), false), ['required' => true])],
                    'call' => fn ($request) => app(PayrollRunController::class)->postToLedger($request, $r->id)] : null,
                in_array($r->status, ['draft', 'approved']) && $this->can('payroll.manage') ? ['key' => 'cancel', 'label' => __('hr.cancel_payroll_run'), 'icon' => 'reject', 'style' => 'danger', 'confirm' => __('hr.confirm_cancel_payroll_run'),
                    'call' => fn ($request) => app(PayrollRunController::class)->cancel($request, $r->id)] : null,
            ],
        ];
    }

    private function payslips(): array
    {
        return [
            'title' => __('hr.payslips'), 'icon' => 'payroll', 'path' => null, 'view' => 'payroll.view',
            'query' => fn () => Payslip::whereHas('payroll_run', fn ($q) => $q->where('business_id', $this->b()))->with(['employee', 'payroll_run'])->orderByDesc('payslips.id'),
            'row' => fn ($p) => ['title' => $p->employee->full_name ?? '', 'subtitle' => $this->api->day($p->payroll_run->pay_period_start).' – '.$this->api->day($p->payroll_run->pay_period_end), 'amount' => (float) $p->net_pay,
                'status' => $this->status($p->payment_status, __('hr.'.$p->payment_status), $p->payment_status == 'paid' ? 'success' : 'warning')],
            'detail' => fn ($p) => [
                self::facts(null, [[__('hr.employee_code'), $p->employee->employee_code ?? null], [__('hr.pay_date'), $p->payroll_run->pay_date, 'date'], [__('hr.basic_salary'), $p->basic_salary, 'money'],
                    (float) $p->unpaid_days ? [__('hr.unpaid_days'), $p->unpaid_days, 'number'] : null]),
                $this->table(__('hr.earning'), $p->lines->where('type', 'earning')->map(fn ($l) => ['title' => $l->component_name, 'value' => (float) $l->amount])),
                $this->table(__('hr.deduction'), $p->lines->where('type', 'deduction')->map(fn ($l) => ['title' => $l->component_name, 'value' => (float) $l->amount])),
                self::facts(null, [[__('hr.gross_earnings'), $p->gross_earnings, 'money'], [__('hr.total_deductions'), $p->total_deductions, 'money'], [__('hr.net_pay'), $p->net_pay, 'money']]),
            ],
        ];
    }
}
