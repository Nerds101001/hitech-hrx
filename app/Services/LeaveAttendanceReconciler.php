<?php

namespace App\Services;

use App\Models\Attendance;
use App\Models\LeaveBalance;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * A day cannot be both worked and paid leave.
 *
 * When someone turns up on a day their approved PAID leave already covers, the
 * company pays twice: once as salary for the attendance, once as a leave day
 * off the balance. This returns that day to the All Purpose Leave pool.
 *
 * Rules, as specified by HR:
 *   - Per DAY, not per request. A 5-day leave with one day attended returns
 *     one day; the other four stand.
 *   - Any attendance counts — half day or full day.
 *   - Only PAID leave is reversed. An unpaid day cost the employee nothing to
 *     begin with, so the day simply shows as present and nothing is credited.
 *   - When every covered day turns out to be attended, the request itself is
 *     cancelled rather than left approved with nothing behind it.
 *
 * Idempotent: each reversal stamps the attendance row, and a stamped row is
 * never counted again, so the command is safe to re-run or schedule daily.
 */
class LeaveAttendanceReconciler
{
    /** Written to attendance.admin_reason; also the guard against double credit. */
    public const MARK = 'Present - this day attendance log found';

    /**
     * Only leave from this date forward is reconciled.
     *
     * Balances were reset on 2026-08-01 and re-opened with the Accounts
     * department's verified figure as at 31-Jul-2026. Any June or July clash is
     * already inside that figure, so crediting it again would add days on top
     * of a baseline the accounts team signed off. This rule governs new leave
     * only.
     */
    public const APPLIES_FROM = '2026-08-01';

    /**
     * Total refunded to a request can never exceed the days it actually paid
     * for.
     *
     * SECURITY (2026-11-11 audit fix): this used to be a raw calendar-day
     * span (diffInDays + 1), but LeaveRequest::processApproval() only ever
     * deducts WORKING days (LeavePolicyService::calculateWorkingDays()). A
     * Fri-Mon leave spans 4 calendar days but only deducted 2 (Fri, Mon) if
     * the weekend was off; capping at the calendar-day figure let a Sunday
     * punch be refunded as if it had been deducted in the first place, on
     * top of the Sunday-working comp-off Attendance::saved() already credits
     * into the same pool. Mirrors the exact calculation processApproval()
     * and its own cancel-refund path already use.
     */
    private static function paidDaysOf(LeaveRequest $leave): float
    {
        $total = \App\Services\LeavePolicyService::calculateWorkingDays(
            $leave->user,
            $leave->leave_type_id,
            $leave->from_date->toDateString(),
            $leave->to_date->toDateString(),
            (bool) $leave->is_half_day
        );

        return max(0.0, $total - (float) ($leave->lwp_days ?? 0));
    }

    /**
     * @return array{scanned:int,conflicts:int,credited:float,cancelled:int,rows:array}
     */
    public static function run(bool $dry = true, ?int $userId = null): array
    {
        $alp = LeaveType::where('code', 'ALP')->first();
        if (!$alp) {
            return ['scanned' => 0, 'conflicts' => 0, 'credited' => 0.0, 'cancelled' => 0, 'converted' => 0,
                    'rows' => [['error' => 'All Purpose Leave type not found']]];
        }

        $requests = LeaveRequest::with(['leaveType', 'user'])
            ->where('status', 'approved')
            ->whereNull('deleted_at')
            ->whereDate('from_date', '>=', self::APPLIES_FROM)
            ->when($userId, fn($q) => $q->where('user_id', $userId))
            ->get();

        $scanned = 0; $conflicts = 0; $credited = 0.0; $cancelled = 0; $converted = 0; $rows = [];

        foreach ($requests as $leave) {
            $scanned++;
            $type = $leave->leaveType;
            if (!$type) {
                continue;
            }

            // Maternity and paternity keep their own pool and are never
            // auto-reversed.
            if (in_array($type->code, ['ML', 'MAT', 'PL_PAT', 'PAT'], true)) {
                continue;
            }

            // Short leave and half day are PART-worked days by definition, so
            // the mere existence of attendance proves nothing — it is expected.
            // They are only given back when the employee turned out to work a
            // FULL day, which means the partial leave was not taken after all.
            // A full-day leave is reverted on any attendance, half or full.
            $needsFullDay = (bool) ($leave->is_short_leave || $leave->is_half_day)
                || in_array($type->code, ['SHL', 'HDL'], true);

            // Unpaid leave never took anything off a balance, so there is
            // nothing to give back — the day just reads as present.
            $isPaid = (bool) $type->is_paid && !$leave->is_lwp;

            // WFH is paid but, like unpaid leave, never took anything off a
            // balance either — it's paid directly via PayrollService, not by
            // deducting ALP. Crediting ALP here would invent days that were
            // never spent.
            $isWfh = strtoupper($type->code) === 'WFH';

            // Mirror LeaveRequest::processApproval()'s own pooling rule: most
            // paid types deduct from the shared ALP pool, but Short Leave (and
            // Maternity/Paternity, already skipped above) keep their own
            // separate balance. This used to always refund ALP regardless of
            // where the day actually came from, so a Short Leave conflict
            // cancelled the request but left the Short Leave balance drained
            // while crediting a day the employee never lost from ALP in the
            // first place.
            $excludedPoolCodes = ['ML', 'MAT', 'PL_PAT', 'PAT', 'SHL', 'WFH'];
            $poolTypeId = ($alp && !in_array($type->code, $excludedPoolCodes, true))
                ? $alp->id
                : $leave->leave_type_id;

            $perDay   = $leave->is_half_day ? 0.5 : 1.0;
            $refundCap = self::paidDaysOf($leave);
            $refunded  = 0.0;

            $covered = 0; $attended = 0; $halfAttendedCount = 0;
            $cursor = Carbon::parse($leave->from_date);
            $end    = Carbon::parse($leave->to_date);

            while ($cursor->lte($end)) {
                $date = $cursor->toDateString();

                // SECURITY (2026-11-11 audit fix): only working days were ever
                // deducted by processApproval() (see paidDaysOf() above) — a
                // Sunday/holiday/weekly-off inside the leave's date range was
                // never paid for by this leave in the first place, so it must
                // never be counted toward $covered/$attended or credited here.
                // Previously every calendar day was scanned, so a Sunday punch
                // inside a leave span got refunded as a "conflict" on top of
                // the Sunday-working comp-off Attendance::saved() already
                // credits into the same pool — a double credit.
                if (!\App\Services\LeavePolicyService::isWorkingDay($leave->user, $cursor)) {
                    $cursor->addDay();
                    continue;
                }

                $covered++;

                // Approving a leave CREATES attendance rows for the covered days,
                // so "a row exists" proves nothing. Only a row that is not the
                // leave's own, and that records actual presence, means the
                // employee turned up. Without this the reconciler treats every
                // approved leave as fully attended.
                $att = Attendance::where('user_id', $leave->user_id)
                    ->whereDate('check_in_time', $date)
                    ->whereNotNull('check_in_time')
                    ->whereNotNull('check_out_time')
                    ->where(function ($q) use ($leave) {
                        $q->whereNull('leave_request_id')
                          ->orWhere('leave_request_id', '!=', $leave->id);
                    })
                    ->whereNotIn(DB::raw('LOWER(status)'), [
                        'leave', 'paid_leave', 'unpaid_leave', 'on_leave', 'absent', 'holiday', 'weekly_off',
                    ])
                    ->first();

                // A short/half-day leave only counts as clashing when the day
                // was worked in FULL. 465 minutes is the full-day threshold
                // payroll already uses.
                if ($att && $needsFullDay) {
                    $mins = ($att->check_in_time && $att->check_out_time)
                        ? \App\Services\AttendanceDayStatus::workedMinutes(Carbon::parse($att->check_in_time), Carbon::parse($att->check_out_time))
                        : 0;
                    if ($mins < 465) {
                        $att = null;   // part-day attendance is exactly what this leave expects
                    }
                }

                // For a full-day leave: if the employee worked a partial day
                // (<465 min but >0) credit only 0.5 days back — the leave
                // effectively converts to half-day for that date.
                $creditAmount   = $perDay;
                $isHalfDayPunch = false;
                if ($att && !$needsFullDay && !$leave->is_half_day && $att->check_out_time) {
                    $punchMins = \App\Services\AttendanceDayStatus::workedMinutes(
                        Carbon::parse($att->check_in_time),
                        Carbon::parse($att->check_out_time)
                    );
                    if ($punchMins > 0 && $punchMins < 465) {
                        $creditAmount   = 0.5;
                        $isHalfDayPunch = true;
                    }
                }

                if ($att) {
                    $attended++;
                    if ($isHalfDayPunch) {
                        $halfAttendedCount++;
                    }
                    $already = $att->admin_reason && str_contains($att->admin_reason, self::MARK);

                    if (!$already && $isPaid && !$isWfh && ($refunded + $creditAmount) <= $refundCap + 0.001) {
                        $conflicts++;
                        $refunded += $creditAmount;

                        $rows[] = [
                            'user'    => optional($leave->user)->getFullName(),
                            'leave'   => $leave->id,
                            'type'    => $isHalfDayPunch ? $type->name . ' (partial attendance → 0.5d)' : $type->name,
                            'date'    => $date,
                            'days'    => $creditAmount,
                        ];

                        if (!$dry) {
                            self::credit($leave, $poolTypeId, $creditAmount, $date);
                            $att->admin_reason = trim(($att->admin_reason ? $att->admin_reason . ' | ' : '')
                                . self::MARK);
                            $att->save();
                        }
                    } elseif (!$already && !$isPaid) {
                        // Nothing to credit; record it so the day is explained.
                        $rows[] = [
                            'user'  => optional($leave->user)->getFullName(),
                            'leave' => $leave->id,
                            'type'  => $type->name . ' (unpaid - no credit)',
                            'date'  => $date,
                            'days'  => 0,
                        ];
                    } elseif (!$already && $isWfh) {
                        // Still counts toward $attended below (so the request
                        // still auto-cancels once fully attended) — just
                        // nothing to hand back to a pool that was never
                        // touched. Stamped so it isn't re-flagged tomorrow.
                        $rows[] = [
                            'user'  => optional($leave->user)->getFullName(),
                            'leave' => $leave->id,
                            'type'  => $type->name . ' (WFH - no pool to credit)',
                            'date'  => $date,
                            'days'  => 0,
                        ];
                        if (!$dry) {
                            $att->admin_reason = trim(($att->admin_reason ? $att->admin_reason . ' | ' : '')
                                . self::MARK);
                            $att->save();
                        }
                    }
                }

                $cursor->addDay();
            }

            $credited += $refunded;

            // Every covered day was worked — the request has nothing left.
            // Unpaid leave is never cancelled: it cost nothing, so the day just
            // reads as present and the record stands.
            if ($isPaid && $covered > 0 && $attended === $covered) {
                // A single-day full-day leave where the employee only worked a
                // partial day gets converted to half-day rather than cancelled:
                // 0.5 was already credited back via credit() above; here we just
                // flip is_half_day so the leave history reflects what actually
                // happened and the placeholder row becomes half-Day for payroll.
                $isSingleDay    = $leave->from_date->isSameDay($leave->to_date);
                $convertHalfDay = $isSingleDay && $halfAttendedCount === 1
                                  && !$leave->is_half_day && !$leave->is_short_leave;

                if ($convertHalfDay) {
                    $converted++;
                    if (!$dry) {
                        $leave->is_half_day = true;
                        $leave->saveQuietly();
                        // The placeholder row was created as full-day; flip it to
                        // half-Day so payroll counts it as 0.5, not 1.0.
                        Attendance::where('user_id', $leave->user_id)
                            ->whereBetween('check_in_time', [
                                $leave->from_date->copy()->startOfDay(),
                                $leave->to_date->copy()->endOfDay(),
                            ])
                            ->where(function ($q) use ($leave) {
                                $q->whereIn('status', ['leave', 'paid_leave', 'unpaid_leave', 'on_leave'])
                                  ->orWhere('leave_request_id', $leave->id);
                            })
                            ->update(['status' => 'half-Day']);
                    }
                } else {
                    $cancelled++;
                    if (!$dry) {
                        $leave->status        = 'cancelled';
                        $leave->cancel_reason = self::MARK;
                        $leave->cancelled_at  = now();
                        $leave->saveQuietly();   // balance already settled above via
                                                  // self::credit(); saveQuietly() skips
                                                  // LeaveRequest::booted()'s own reversal
                                                  // so it cannot refund the same days twice.

                        // But that reversal is also the ONLY place that deletes the
                        // placeholder attendance row the approval auto-created (WFH,
                        // half-day, or full-day leave alike) — skipped here for the
                        // same reason, its absence left that row behind next to the
                        // real, actually-worked punch. Two rows for one date then fed
                        // PayrollService's calculateAttendanceStats() twice — 0.5 (the
                        // stale leave placeholder) plus 1.0 (the real punch) instead of
                        // the correct 1.0, silently overpaying every day this reconciler
                        // reverted. Delete it explicitly instead of via the event hook.
                        Attendance::where('user_id', $leave->user_id)
                            ->whereBetween('check_in_time', [
                                $leave->from_date->copy()->startOfDay(),
                                $leave->to_date->copy()->endOfDay(),
                            ])
                            ->where(function ($q) use ($leave) {
                                $q->whereIn('status', ['leave', 'paid_leave', 'unpaid_leave', 'on_leave', 'half-Day', 'work_from_home'])
                                  ->orWhere('leave_request_id', $leave->id);
                            })
                            ->delete();
                    }
                }
            }
        }

        return compact('scanned', 'conflicts', 'credited', 'cancelled', 'converted', 'rows');
    }

    /** Return one day to whichever balance the leave actually drew from, with a ledger line. */
    private static function credit(LeaveRequest $leave, int $poolTypeId, float $days, string $date): void
    {
        DB::transaction(function () use ($leave, $poolTypeId, $days, $date) {
            // SECURITY (2026-11-11 audit fix): lockForUpdate() for the
            // duration of this read-modify-write, so this nightly job can't
            // race a concurrent approval/cancellation on the same balance.
            $balance = LeaveBalance::where(['user_id' => $leave->user_id, 'leave_type_id' => $poolTypeId])
                ->lockForUpdate()
                ->first();
            if (!$balance) {
                $balance = LeaveBalance::create(
                    ['user_id' => $leave->user_id, 'leave_type_id' => $poolTypeId,
                     'tenant_id' => $leave->tenant_id, 'balance' => 0, 'used' => 0, 'accrued_this_year' => 0]
                );
            }

            // Give the day back by reducing what was consumed, never by inflating
            // the entitlement — used can never go below zero.
            $before = (float) $balance->used;
            $balance->used = max(0, $before - $days);

            LeaveBalance::$auditReason = self::MARK . ' (' . Carbon::parse($date)->format('d M Y') . ')';
            $balance->save();

            Log::info("Leave day returned to ALP: user {$leave->user_id}, leave {$leave->id}, {$date}, {$days}d");
        });
    }
}
