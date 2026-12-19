<?php

namespace App\Utils;

use App\AttendanceLog;
use App\Employee;
use App\LeaveRequest;
use Excel;

class AttendanceUtil extends Util
{
    public function clockIn($employee_id, $business_id, $location_id = null)
    {
        $today = \Carbon::now()->toDateString();

        $log = AttendanceLog::where('employee_id', $employee_id)
            ->where('attendance_date', $today)
            ->first();

        if (! empty($log) && ! empty($log->clock_in)) {
            throw new \InvalidArgumentException(__('hr.already_clocked_in'));
        }

        if (empty($log)) {
            $log = new AttendanceLog([
                'business_id' => $business_id,
                'employee_id' => $employee_id,
                'attendance_date' => $today,
            ]);
        }

        $log->location_id = $location_id;
        $log->clock_in = \Carbon::now();
        $log->source = 'web';
        $log->status = $this->isLate($employee_id, $log->clock_in) ? 'late' : 'present';
        $log->save();

        return $log;
    }

    /**
     * Late = clocked in after the start of the employee's shift plus its grace
     * minutes. Employees without a shift are never late.
     */
    public function isLate($employee_id, $clock_in)
    {
        $clock_in = \Carbon::parse($clock_in);
        $employee = \App\Employee::find($employee_id);
        $shift = ! empty($employee) ? $employee->currentShift($clock_in->toDateString()) : null;
        if (empty($shift)) {
            return false;
        }

        $latest_on_time = \Carbon::parse($clock_in->toDateString().' '.$shift->start_time)
            ->addMinutes((int) $shift->grace_minutes);

        return $clock_in->gt($latest_on_time);
    }

    public function clockOut($employee_id)
    {
        $today = \Carbon::now()->toDateString();

        // the open log: today's, or yesterday's for a shift that ran past midnight
        $log = AttendanceLog::where('employee_id', $employee_id)
            ->whereIn('attendance_date', [$today, \Carbon::now()->subDay()->toDateString()])
            ->whereNotNull('clock_in')->whereNull('clock_out')
            ->orderByDesc('attendance_date')
            ->first();

        if (empty($log)) {
            $closed = AttendanceLog::where('employee_id', $employee_id)->where('attendance_date', $today)->whereNotNull('clock_out')->exists();
            throw new \InvalidArgumentException(__($closed ? 'hr.already_clocked_out' : 'hr.not_clocked_in'));
        }

        $log->clock_out = \Carbon::now();
        $log->total_hours = $this->hoursBetween($log->clock_in, $log->clock_out);
        $log->save();

        return $log;
    }

    public const STATUSES = ['present', 'late', 'half_day', 'absent'];

    /**
     * Hours worked between two times; a clock-out earlier than the clock-in
     * is on the next day (a night shift).
     */
    public function hoursBetween($clock_in, $clock_out)
    {
        if (empty($clock_in) || empty($clock_out)) {
            return null;
        }
        $in = \Carbon::parse($clock_in);
        $out = \Carbon::parse($clock_out);
        if ($out->lt($in)) {
            $out->addDay();
        }

        return round((int) $in->diffInMinutes($out, true) / 60, 2);
    }

    /** A status as written in a form or file, or null when it is not one we keep. */
    public function normalizeStatus($status)
    {
        $status = str_replace([' ', '-'], '_', strtolower(trim((string) $status)));

        return in_array($status, self::STATUSES) ? $status : null;
    }

    /**
     * Counts unpaid days for an employee within a date range — attendance logs
     * explicitly marked 'absent', plus approved leave requests against an unpaid
     * leave type that overlap the range. Used by PayrollUtil to pro-rate pay.
     *
     * Simplification: a day covered by both an 'absent' log and an unpaid leave
     * request is counted twice; in practice these shouldn't overlap since an
     * approved leave request is the reason an employee wouldn't be marked absent.
     */
    public function getUnpaidDaysInPeriod($employee_id, $start_date, $end_date)
    {
        return count($this->getUnpaidDatesInPeriod($employee_id, $start_date, $end_date));
    }

    /**
     * The days in the period the employee is not paid for: logged absences and
     * days of approved unpaid leave. A set of dates, so an absence logged on a
     * day of unpaid leave is one unpaid day, not two.
     *
     * @return array ['Y-m-d' => true]
     */
    public function getUnpaidDatesInPeriod($employee_id, $start_date, $end_date)
    {
        $period_start = \Carbon::parse($start_date)->startOfDay();
        $period_end = \Carbon::parse($end_date)->startOfDay();

        $dates = [];
        AttendanceLog::where('employee_id', $employee_id)
            ->where('status', 'absent')
            ->whereBetween('attendance_date', [$period_start->toDateString(), $period_end->toDateString()])
            ->pluck('attendance_date')
            ->each(function ($date) use (&$dates) {
                $dates[\Carbon::parse($date)->toDateString()] = true;
            });

        $leaves = LeaveRequest::where('employee_id', $employee_id)
            ->where('status', 'approved')
            ->whereHas('leave_type', function ($q) {
                $q->where('is_paid', 0);
            })
            ->where('start_date', '<=', $period_end->toDateString())
            ->where('end_date', '>=', $period_start->toDateString())
            ->get();

        foreach ($leaves as $leave) {
            $day = $leave->start_date->copy()->startOfDay()->max($period_start);
            $last = $leave->end_date->copy()->startOfDay()->min($period_end);
            for (; $day->lte($last); $day->addDay()) {
                $dates[$day->toDateString()] = true;
            }
        }

        return $dates;
    }

    /**
     * Imports attendance from a CSV/Excel file with columns:
     * employee_code, date (YYYY-MM-DD), clock_in (HH:MM, optional),
     * clock_out (HH:MM, optional), status (optional, defaults to 'present').
     */
    public function bulkImportAttendance($file, $business_id)
    {
        $parsed_array = Excel::toArray([], $file);
        $rows = array_splice($parsed_array[0], 1);

        $imported = 0;
        $errors = [];

        foreach ($rows as $key => $row) {
            $row_no = $key + 2;

            if (empty($row[0])) {
                continue;
            }

            $employee = Employee::where('business_id', $business_id)->where('employee_code', $row[0])->first();
            if (empty($employee)) {
                $errors[] = __('hr.import_row_employee_not_found', ['row' => $row_no]);

                continue;
            }

            if (empty($row[1])) {
                $errors[] = __('hr.import_row_date_required', ['row' => $row_no]);

                continue;
            }

            try {
                $date = \Carbon::parse($row[1])->toDateString();
            } catch (\Exception $e) {
                $errors[] = __('hr.import_row_invalid_date', ['row' => $row_no]);

                continue;
            }

            try {
                $clock_in = ! empty($row[2]) ? \Carbon::parse($date.' '.$row[2]) : null;
                $clock_out = ! empty($row[3]) ? \Carbon::parse($date.' '.$row[3]) : null;
            } catch (\Exception $e) {
                $errors[] = __('hr.import_row_invalid_time', ['row' => $row_no]);

                continue;
            }
            if (! empty($clock_in) && ! empty($clock_out) && $clock_out->lt($clock_in)) {
                $clock_out->addDay();   // a night shift ends the next day
            }
            $total_hours = $this->hoursBetween($clock_in, $clock_out);

            $status = ! empty($row[4]) ? $this->normalizeStatus($row[4]) : 'present';
            if (empty($status)) {
                $errors[] = __('hr.import_row_invalid_status', ['row' => $row_no]);

                continue;
            }

            AttendanceLog::updateOrCreate(
                ['employee_id' => $employee->id, 'attendance_date' => $date],
                [
                    'business_id' => $business_id,
                    'location_id' => $employee->location_id,
                    'clock_in' => $clock_in,
                    'clock_out' => $clock_out,
                    'total_hours' => $total_hours,
                    'source' => 'import',
                    'status' => $status,
                ]
            );
            $imported++;
        }

        return ['imported' => $imported, 'errors' => $errors];
    }
}
