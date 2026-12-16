<?php

namespace App\Services;

use App\Models\Shift;
use App\Models\ShiftAdminOverride;
use App\Models\ShiftHandover;
use App\Models\ShiftReport;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;

class ShiftLockService
{
    public const LOCK_CODE = 'SHIFT_LOCKED';

    /**
     * Find the active (not unlocked) saved report that locks this shift on the given operational date.
     */
    public function getActiveLock(Shift|int|null $shift, ?string $operationalDate): ?ShiftReport
    {
        $shiftId = $shift instanceof Shift ? $shift->id : $shift;
        if (! $shiftId || ! $operationalDate) {
            return null;
        }

        return ShiftReport::with(['user:id,name,username', 'shift:id,name,code'])
            ->where('shift_id', $shiftId)
            ->whereDate('report_date', $operationalDate)
            ->whereNull('unlocked_at')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * Check whether a user is blocked from mutating data for the given shift and operational date.
     * System Admins are always allowed to override.
     */
    public function lockErrorResponse(User $user, Shift|int|null $shift, ?string $operationalDate): ?JsonResponse
    {
        if ($user->isAdmin()) {
            return null;
        }

        $lock = $this->getActiveLock($shift, $operationalDate);
        if (! $lock) {
            return null;
        }

        $shiftModel = $shift instanceof Shift ? $shift : $lock->shift;
        $nextShift = $shiftModel ? $this->resolveNextShift($shiftModel) : null;
        $nextName = $nextShift ? " ({$nextShift->name})" : '';

        return response()->json([
            'message' => "تم حفظ تقرير الشيفت وإغلاقه لهذا اليوم ولا يمكن إجراء أي تعديلات بعد حفظ التقرير. تم إرسال كافة التعديلات والتسليم تلقائياً للشيفت التالي{$nextName}.",
            'code' => self::LOCK_CODE,
            'lock' => [
                'is_locked' => true,
                'report_id' => $lock->id,
                'locked_at' => $lock->created_at?->toIso8601String(),
                'locked_by_name' => $lock->user?->name ?? '',
                'operational_date' => $operationalDate,
            ],
        ], 423);
    }

    /**
     * Unlock a shift for a specific operational date (Admin only).
     */
    public function unlockShift(int $shiftId, string $operationalDate, User $admin): int
    {
        return ShiftReport::where('shift_id', $shiftId)
            ->whereDate('report_date', $operationalDate)
            ->whereNull('unlocked_at')
            ->update([
                'unlocked_at' => now(),
                'unlocked_by_user_id' => $admin->id,
            ]);
    }

    /**
     * Admin: Open a brand new / editable shift session for a shift (or specific employee) on the target date.
     * - Unlocks any saved-report locks on both the target date AND the previous date (so carried-over lectures never block)
     * - Records a ShiftAdminOverride allowing MXC imports for the new operational date even if prior-day closure is pending
     *
     * @return array{unlocked_reports: int, override: ShiftAdminOverride}
     */
    public function openNewShift(
        Shift $shift,
        string $operationalDate,
        User $admin,
        ?User $targetUser = null,
        ?string $reason = null,
        bool $allowNewDayImport = true
    ): array {
        $prevDate = Carbon::parse($operationalDate)->subDay()->toDateString();

        $unlockedToday = $this->unlockShift($shift->id, $operationalDate, $admin);
        $unlockedPrev = $this->unlockShift($shift->id, $prevDate, $admin);

        $override = ShiftAdminOverride::create([
            'shift_id' => $shift->id,
            'user_id' => $targetUser?->id,
            'operational_date' => $operationalDate,
            'opened_by_user_id' => $admin->id,
            'allow_new_day_import' => $allowNewDayImport,
            'reason' => $reason !== null && trim($reason) !== '' ? trim($reason) : null,
            'opened_at' => now(),
        ]);

        return [
            'unlocked_reports' => $unlockedToday + $unlockedPrev,
            'override' => $override,
        ];
    }

    /**
     * Determine the next shift in the daily rotation:
     * morning -> evening -> night -> morning (or next active shift by sort_order).
     */
    public function resolveNextShift(?Shift $shift): ?Shift
    {
        if (! $shift) {
            return null;
        }

        $nextCode = match ($shift->code) {
            'morning' => 'evening',
            'evening' => 'night',
            'night' => 'morning',
            default => null,
        };

        if ($nextCode !== null) {
            $next = Shift::where('code', $nextCode)->where('is_active', true)->first();
            if ($next) {
                return $next;
            }
        }

        $activeShifts = Shift::where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        if ($activeShifts->count() <= 1) {
            return null;
        }

        $idx = $activeShifts->search(fn (Shift $s) => (int) $s->id === (int) $shift->id);
        if ($idx === false) {
            return $activeShifts->first();
        }

        return $activeShifts->get(($idx + 1) % $activeShifts->count());
    }

    /**
     * Determine the immediately preceding shift in the rotation:
     * morning <- night, evening <- morning, night <- evening.
     */
    public function resolvePreviousShift(?Shift $shift): ?Shift
    {
        if (! $shift) {
            return null;
        }

        $prevCode = match ($shift->code) {
            'morning' => 'night',
            'evening' => 'morning',
            'night' => 'evening',
            default => null,
        };

        if ($prevCode !== null) {
            $prev = Shift::where('code', $prevCode)->where('is_active', true)->first();
            if ($prev) {
                return $prev;
            }
        }

        $activeShifts = Shift::where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        if ($activeShifts->count() <= 1) {
            return null;
        }

        $idx = $activeShifts->search(fn (Shift $s) => (int) $s->id === (int) $shift->id);
        if ($idx === false) {
            return $activeShifts->last();
        }

        return $activeShifts->get(($idx - 1 + $activeShifts->count()) % $activeShifts->count());
    }

    /**
     * Fetch the latest incoming handover sent to this shift from the immediately preceding shift
     * within the active operational day window (so a fresh new date never inherits stale old handovers).
     */
    public function getIncomingHandoverForShift(Shift $shift, string $operationalDate): ?ShiftHandover
    {
        $prevShift = $this->resolvePreviousShift($shift);
        $prevDate = Carbon::parse($operationalDate)->subDay()->toDateString();

        // Evening Shift receives Morning Shift's handover from the SAME operational date.
        // Night Shift receives Evening Shift's handover from today or yesterday (across midnight).
        // Morning Shift receives Night Shift's handover from today or yesterday (overnight shift).
        $earliestDate = $shift->code === 'evening' ? $operationalDate : $prevDate;

        // 1. Prefer the immediately preceding shift's latest handover within the active window
        if ($prevShift) {
            $direct = ShiftHandover::with(['shift:id,name,code', 'user:id,name'])
                ->where('shift_id', $prevShift->id)
                ->whereDate('operational_date', '>=', $earliestDate)
                ->whereDate('operational_date', '<=', $operationalDate)
                ->orderByDesc('operational_date')
                ->orderByDesc('handed_over_at')
                ->orderByDesc('id')
                ->first();

            if ($direct) {
                return $direct;
            }
        }

        // 2. Fallback: latest handover from any other shift within the same active window
        return ShiftHandover::with(['shift:id,name,code', 'user:id,name'])
            ->where('shift_id', '!=', $shift->id)
            ->whereDate('operational_date', '>=', $earliestDate)
            ->whereDate('operational_date', '<=', $operationalDate)
            ->orderByDesc('operational_date')
            ->orderByDesc('handed_over_at')
            ->orderByDesc('id')
            ->first();
    }
}
