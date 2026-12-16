<?php

namespace App\Services\Zoom;

use App\Models\Lecture;
use App\Models\LectureZoomActivity;
use App\Models\LectureZoomAssignment;
use App\Models\User;
use App\Models\ZoomRoom;
use Illuminate\Support\Facades\DB;

class ZoomAssignmentService
{
    public const MAX_MEETINGS_PER_ROOM = 2;
    /**
     * Parse a time string such as "05:30 PM", "09:00 AM", "06:00", "18:00" into minutes since midnight.
     * For MXC times without AM/PM (typically evening 05:00-11:59), normalizes hours 1..11 to PM (13..23)
     * when $assumeEveningIfAmbiguous is true, ensuring consistent overlap comparison.
     */
    public function parseTimeToMinutes(?string $timeStr, bool $assumeEveningIfAmbiguous = true): ?int
    {
        if ($timeStr === null) {
            return null;
        }
        $clean = strtoupper(trim($timeStr));
        if ($clean === '') {
            return null;
        }

        if (! preg_match('/^(\d{1,2}):(\d{2})(?:\s*(AM|PM))?$/', $clean, $m)) {
            return null;
        }

        $hour = (int) $m[1];
        $minute = (int) $m[2];
        $ampm = $m[3] ?? '';

        if ($minute < 0 || $minute > 59 || $hour < 0 || $hour > 23) {
            return null;
        }

        if ($ampm === 'PM' && $hour < 12) {
            $hour += 12;
        } elseif ($ampm === 'AM' && $hour === 12) {
            $hour = 0;
        } elseif ($ampm === '' && $assumeEveningIfAmbiguous && $hour >= 1 && $hour <= 11) {
            // MXC evening lectures often omit PM (e.g. "06:00" to "09:00" means 18:00-21:00)
            $hour += 12;
        }

        return ($hour * 60) + $minute;
    }

    /**
     * Check whether two time ranges overlap. Adjacent intervals (e.g., 06:00-09:00 and 09:00-11:00) do NOT overlap.
     */
    public function timesOverlap(?string $startA, ?string $endA, ?string $startB, ?string $endB): bool
    {
        $sA = $this->parseTimeToMinutes($startA);
        $eA = $this->parseTimeToMinutes($endA);
        $sB = $this->parseTimeToMinutes($startB);
        $eB = $this->parseTimeToMinutes($endB);

        // If either lecture has missing schedule times, treat as potentially conflicting to be safe
        if ($sA === null || $eA === null || $sB === null || $eB === null) {
            return true;
        }

        if ($eA <= $sA) {
            $eA += 24 * 60;
        }
        if ($eB <= $sB) {
            $eB += 24 * 60;
        }

        return $sA < $eB && $sB < $eA;
    }

    /**
     * Normalize an instructor name for reliable Arabic/English joint-session matching.
     */
    public function normalizeInstructorName(?string $name): string
    {
        if ($name === null) {
            return '';
        }
        $clean = mb_strtolower(trim($name), 'UTF-8');
        if ($clean === '') {
            return '';
        }
        $clean = str_replace(['أ', 'إ', 'آ'], 'ا', $clean);
        $clean = str_replace(['ة'], 'ه', $clean);
        $clean = str_replace(['ى'], 'ي', $clean);
        $clean = preg_replace('/\s+/u', ' ', $clean) ?? $clean;

        return trim($clean);
    }

    /**
     * Two lectures form a single combined/joint session slot when they share
     * the exact same instructor AND the exact same start/end time.
     */
    public function isSameInstructorAndTime(
        ?string $instructorA,
        ?string $startA,
        ?string $endA,
        ?string $instructorB,
        ?string $startB,
        ?string $endB
    ): bool {
        $normA = $this->normalizeInstructorName($instructorA);
        $normB = $this->normalizeInstructorName($instructorB);
        if ($normA === '' || $normB === '' || $normA !== $normB) {
            return false;
        }

        $sA = $this->parseTimeToMinutes($startA);
        $eA = $this->parseTimeToMinutes($endA);
        $sB = $this->parseTimeToMinutes($startB);
        $eB = $this->parseTimeToMinutes($endB);

        if ($sA === null || $eA === null || $sB === null || $eB === null) {
            return false;
        }

        return $sA === $sB && $eA === $eB;
    }

    /**
     * Deterministic slot grouping key: courses with the same instructor & exact same time
     * share one slot key and count as a single course/slot in the Zoom room.
     */
    public function slotKeyFor(
        ?string $instructorName,
        ?string $startTime,
        ?string $endTime,
        int $fallbackLectureId
    ): string {
        $normInst = $this->normalizeInstructorName($instructorName);
        $s = $this->parseTimeToMinutes($startTime);
        $e = $this->parseTimeToMinutes($endTime);

        if ($normInst !== '' && $s !== null && $e !== null) {
            return "joint|{$normInst}|{$s}|{$e}";
        }

        return "single|{$fallbackLectureId}";
    }

    /**
     * Find any overlapping active Zoom assignment in the same room on the same date.
     * Courses with the same instructor and exact same time are treated as one joint slot (NOT a conflict).
     */
    public function findConflict(
        int $roomNumber,
        string $lectureDate,
        ?string $startTime,
        ?string $endTime,
        ?int $excludeLectureId = null,
        ?string $instructorName = null
    ): ?LectureZoomAssignment {
        $query = LectureZoomAssignment::with('lecture')
            ->where('zoom_room_number', $roomNumber)
            ->whereDate('lecture_date', $lectureDate)
            ->whereIn('status', LectureZoomAssignment::ACTIVE_OCCUPYING_STATUSES);

        if ($excludeLectureId !== null) {
            $query->where('lecture_id', '!=', $excludeLectureId);
        }

        $candidates = $query->lockForUpdate()->get();

        foreach ($candidates as $existing) {
            $existingInstructor = $existing->instructor_name ?: ($existing->lecture?->instructor_name ?? '');
            if ($this->isSameInstructorAndTime($instructorName, $startTime, $endTime, $existingInstructor, $existing->start_time, $existing->end_time)) {
                continue;
            }
            if ($this->timesOverlap($startTime, $endTime, $existing->start_time, $existing->end_time)) {
                return $existing;
            }
        }

        return null;
    }

    /**
     * Compute all active Zoom room numbers that have available capacity (< 2 distinct slots
     * or can merge into an existing same-instructor+same-time slot) and NO non-joint overlap.
     *
     * @return array<int, array{room_number: int, name: string}>
     */
    public function suggestAvailableRooms(
        string $lectureDate,
        ?string $startTime,
        ?string $endTime,
        ?int $excludeLectureId = null,
        ?string $instructorName = null
    ): array {
        ZoomRoom::ensureDefaultRooms();

        $rooms = ZoomRoom::where('is_active', true)->orderBy('sort_order')->orderBy('room_number')->get();
        $occupied = LectureZoomAssignment::with('lecture')
            ->whereDate('lecture_date', $lectureDate)
            ->whereIn('status', LectureZoomAssignment::ACTIVE_OCCUPYING_STATUSES)
            ->when($excludeLectureId !== null, fn ($q) => $q->where('lecture_id', '!=', $excludeLectureId))
            ->get()
            ->groupBy('zoom_room_number');

        $incomingSlotKey = $this->slotKeyFor($instructorName, $startTime, $endTime, $excludeLectureId ?? 0);

        $available = [];
        foreach ($rooms as $room) {
            $roomAssignments = $occupied->get($room->room_number, collect());

            $distinctSlots = $roomAssignments
                ->map(fn (LectureZoomAssignment $a) => $this->slotKeyFor(
                    $a->instructor_name ?: ($a->lecture?->instructor_name ?? ''),
                    $a->start_time,
                    $a->end_time,
                    $a->lecture_id
                ))
                ->unique();

            $mergesIntoExisting = $distinctSlots->contains($incomingSlotKey);

            // Room capacity cap: maximum 2 distinct slots per Zoom room per day
            if (! $mergesIntoExisting && $distinctSlots->count() >= self::MAX_MEETINGS_PER_ROOM) {
                continue;
            }

            $hasOverlap = false;
            foreach ($roomAssignments as $existing) {
                $existingInstructor = $existing->instructor_name ?: ($existing->lecture?->instructor_name ?? '');
                if ($this->isSameInstructorAndTime($instructorName, $startTime, $endTime, $existingInstructor, $existing->start_time, $existing->end_time)) {
                    continue;
                }
                if ($this->timesOverlap($startTime, $endTime, $existing->start_time, $existing->end_time)) {
                    $hasOverlap = true;
                    break;
                }
            }
            if (! $hasOverlap) {
                $available[] = [
                    'room_number' => $room->room_number,
                    'name' => $room->name,
                ];
            }
        }

        return $available;
    }

    public function captureSnapshot(LectureZoomAssignment $assignment): array
    {
        return [
            'zoom_room_number' => $assignment->zoom_room_number,
            'meeting_url' => $assignment->meeting_url,
            'instructor_name' => $assignment->instructor_name,
            'instructor_contact' => $assignment->instructor_contact,
            'link_sent_to_instructor' => (bool) $assignment->link_sent_to_instructor,
            'link_sent_at' => $assignment->link_sent_at?->toDateTimeString(),
            'link_sent_by_user_id' => $assignment->link_sent_by_user_id,
            'status' => $assignment->status,
            'start_time' => $assignment->start_time,
            'end_time' => $assignment->end_time,
            'notes' => $assignment->notes,
            'cancelled_at' => $assignment->cancelled_at?->toDateTimeString(),
        ];
    }

    /**
     * Assign or update a Zoom room & meeting URL for a lecture with transactional overlap & capacity detection.
     *
     * @return array{ok: bool, status: int, message: string, assignment?: LectureZoomAssignment, conflict?: array, available_rooms?: array}
     */
    public function assignOrUpdate(
        Lecture $lecture,
        User $actor,
        int $roomNumber,
        ?string $meetingUrl = null,
        string $status = LectureZoomAssignment::STATUS_CREATED,
        ?string $notes = null,
        ?string $instructorName = null,
        ?string $instructorContact = null
    ): array {
        ZoomRoom::ensureDefaultRooms();

        $room = ZoomRoom::where('room_number', $roomNumber)->where('is_active', true)->first();
        if (! $room) {
            return [
                'ok' => false,
                'status' => 422,
                'message' => "روم Zoom {$roomNumber} غير مفعل أو غير موجود.",
            ];
        }

        $cleanUrl = $meetingUrl !== null ? trim($meetingUrl) : '';
        if ($cleanUrl !== '' && ! LectureZoomAssignment::isValidZoomUrl($cleanUrl)) {
            return [
                'ok' => false,
                'status' => 422,
                'message' => 'يرجى إدخال رابط اجتماع Zoom صحيح (مثل https://us06web.zoom.us/j/123456789) أو ترك الحقل فارغاً.',
            ];
        }
        $storedUrl = $cleanUrl !== '' ? $cleanUrl : null;

        $lectureDate = $lecture->lecture_date?->format('Y-m-d')
            ?? $lecture->operational_date?->format('Y-m-d')
            ?? now()->toDateString();
        $operationalDate = $lecture->operational_date?->format('Y-m-d') ?? $lectureDate;
        $startTime = $lecture->start_time;
        $endTime = $lecture->end_time;

        return DB::transaction(function () use (
            $lecture,
            $actor,
            $roomNumber,
            $storedUrl,
            $status,
            $notes,
            $instructorName,
            $instructorContact,
            $lectureDate,
            $operationalDate,
            $startTime,
            $endTime
        ) {
            // Check capacity (max 2 distinct slots per Zoom room; same instructor + same time merges into 1 slot)
            // AND time overlap inside transaction with lockForUpdate
            $effectiveInstructor = ($instructorName !== null && trim($instructorName) !== '')
                ? trim($instructorName)
                : ($lecture->instructor_name ?? '');

            if (in_array($status, LectureZoomAssignment::ACTIVE_OCCUPYING_STATUSES, true)) {
                $roomActiveAssignments = LectureZoomAssignment::with('lecture')
                    ->where('zoom_room_number', $roomNumber)
                    ->whereDate('lecture_date', $lectureDate)
                    ->whereIn('status', LectureZoomAssignment::ACTIVE_OCCUPYING_STATUSES)
                    ->where('lecture_id', '!=', $lecture->id)
                    ->lockForUpdate()
                    ->get();

                $incomingSlotKey = $this->slotKeyFor($effectiveInstructor, $startTime, $endTime, $lecture->id);
                $existingSlotKeys = $roomActiveAssignments
                    ->map(fn (LectureZoomAssignment $a) => $this->slotKeyFor(
                        $a->instructor_name ?: ($a->lecture?->instructor_name ?? ''),
                        $a->start_time,
                        $a->end_time,
                        $a->lecture_id
                    ))
                    ->unique();

                $mergesIntoExistingSlot = $existingSlotKeys->contains($incomingSlotKey);

                if (! $mergesIntoExistingSlot && $existingSlotKeys->count() >= self::MAX_MEETINGS_PER_ROOM) {
                    $suggested = $this->suggestAvailableRooms($lectureDate, $startTime, $endTime, $lecture->id, $effectiveInstructor);

                    return [
                        'ok' => false,
                        'status' => 409,
                        'message' => "روم Zoom {$roomNumber} وصل للحد الأقصى (خانتان / كورسان كحد أقصى لكل روم). يرجى اختيار روم آخر متاح.",
                        'conflict' => [
                            'reason' => 'room_capacity_reached',
                            'zoom_room_number' => $roomNumber,
                            'max_capacity' => self::MAX_MEETINGS_PER_ROOM,
                            'current_count' => $existingSlotKeys->count(),
                        ],
                        'available_rooms' => $suggested,
                    ];
                }

                $conflict = $this->findConflict($roomNumber, $lectureDate, $startTime, $endTime, $lecture->id, $effectiveInstructor);
                if ($conflict !== null) {
                    $suggested = $this->suggestAvailableRooms($lectureDate, $startTime, $endTime, $lecture->id, $effectiveInstructor);
                    $conflictTitle = $conflict->lecture?->displayCourseTitle() ?? "Lecture #{$conflict->lecture_id}";
                    $conflictTime = trim(($conflict->start_time ?? '').' - '.($conflict->end_time ?? ''), ' -');

                    return [
                        'ok' => false,
                        'status' => 409,
                        'message' => "تعارض في روم Zoom {$roomNumber}: الروم محجوز حالياً لمحاضرة «{$conflictTitle}» ({$conflictTime}).",
                        'conflict' => [
                            'assignment_id' => $conflict->id,
                            'lecture_id' => $conflict->lecture_id,
                            'course_title' => $conflictTitle,
                            'lecture_number' => $conflict->lecture?->lecture_number ?? '',
                            'lecture_date' => $conflict->lecture_date?->format('Y-m-d') ?? $lectureDate,
                            'start_time' => $conflict->start_time ?? '',
                            'end_time' => $conflict->end_time ?? '',
                            'zoom_room_number' => $conflict->zoom_room_number,
                        ],
                        'available_rooms' => $suggested,
                    ];
                }
            }

            $existing = LectureZoomAssignment::where('lecture_id', $lecture->id)->lockForUpdate()->first();
            $isNew = $existing === null;
            $beforeSnapshot = $existing ? $this->captureSnapshot($existing) : [
                'zoom_room_number' => null,
                'meeting_url' => null,
                'status' => LectureZoomAssignment::STATUS_PENDING,
                'start_time' => $startTime,
                'end_time' => $endTime,
                'notes' => null,
                'cancelled_at' => null,
            ];
            $fromStatus = $existing ? $existing->status : LectureZoomAssignment::STATUS_PENDING;

            if ($isNew) {
                $assignment = LectureZoomAssignment::create([
                    'lecture_id' => $lecture->id,
                    'zoom_room_number' => $roomNumber,
                    'meeting_url' => $storedUrl,
                    'instructor_name' => $instructorName !== null && trim($instructorName) !== ''
                        ? trim($instructorName)
                        : ($lecture->instructor_name ?: null),
                    'instructor_contact' => $instructorContact !== null && trim($instructorContact) !== ''
                        ? trim($instructorContact)
                        : null,
                    'link_sent_to_instructor' => false,
                    'status' => $status,
                    'operational_date' => $operationalDate,
                    'lecture_date' => $lectureDate,
                    'start_time' => $startTime,
                    'end_time' => $endTime,
                    'notes' => $notes !== null && trim($notes) !== '' ? trim($notes) : null,
                    'created_by_user_id' => $actor->id,
                    'updated_by_user_id' => $actor->id,
                    'cancelled_at' => null,
                ]);
                $action = LectureZoomActivity::ACTION_ASSIGNED;
            } else {
                $roomChanged = $existing->zoom_room_number !== null && (int) $existing->zoom_room_number !== $roomNumber;
                $wasCancelled = $existing->status === LectureZoomAssignment::STATUS_CANCELLED;

                $existing->zoom_room_number = $roomNumber;
                $existing->meeting_url = $storedUrl;
                if ($instructorName !== null) {
                    $existing->instructor_name = trim($instructorName) !== '' ? trim($instructorName) : $existing->instructor_name;
                }
                if ($instructorContact !== null) {
                    $existing->instructor_contact = trim($instructorContact) !== '' ? trim($instructorContact) : null;
                }
                $existing->status = $status;
                $existing->lecture_date = $lectureDate;
                $existing->start_time = $startTime;
                $existing->end_time = $endTime;
                $existing->notes = $notes !== null && trim($notes) !== '' ? trim($notes) : $existing->notes;
                $existing->updated_by_user_id = $actor->id;
                $existing->cancelled_at = null;
                $existing->save();
                $assignment = $existing;

                $action = $wasCancelled
                    ? LectureZoomActivity::ACTION_RESTORED
                    : ($roomChanged ? LectureZoomActivity::ACTION_ROOM_CHANGED : LectureZoomActivity::ACTION_EDITED);
            }

            $afterSnapshot = $this->captureSnapshot($assignment);

            LectureZoomActivity::create([
                'lecture_zoom_assignment_id' => $assignment->id,
                'lecture_id' => $lecture->id,
                'user_id' => $actor->id,
                'action' => $action,
                'from_status' => $fromStatus,
                'to_status' => $assignment->status,
                'previous_values' => $beforeSnapshot,
                'new_values' => $afterSnapshot,
                'notes' => $notes !== null && trim($notes) !== ''
                    ? trim($notes)
                    : ($assignment->meeting_url ? "Zoom {$roomNumber} – {$assignment->meeting_url}" : "Zoom {$roomNumber}"),
                'created_at' => now(),
            ]);

            $assignment->load(['lecture', 'createdBy:id,name', 'updatedBy:id,name']);

            return [
                'ok' => true,
                'status' => $isNew ? 201 : 200,
                'message' => $isNew
                    ? "تم تعيين Zoom {$roomNumber} بنجاح."
                    : "تم تحديث تعيين Zoom {$roomNumber} بنجاح.",
                'assignment' => $assignment,
            ];
        });
    }

    /**
     * Cancel an existing Zoom assignment (frees the room while preserving audit history).
     */
    public function cancel(LectureZoomAssignment $assignment, User $actor, ?string $notes = null): array
    {
        return DB::transaction(function () use ($assignment, $actor, $notes) {
            $locked = LectureZoomAssignment::whereKey($assignment->id)->lockForUpdate()->firstOrFail();
            $before = $this->captureSnapshot($locked);
            $fromStatus = $locked->status;

            $locked->status = LectureZoomAssignment::STATUS_CANCELLED;
            $locked->cancelled_at = now();
            $locked->updated_by_user_id = $actor->id;
            if ($notes !== null && trim($notes) !== '') {
                $locked->notes = trim($notes);
            }
            $locked->save();

            LectureZoomActivity::create([
                'lecture_zoom_assignment_id' => $locked->id,
                'lecture_id' => $locked->lecture_id,
                'user_id' => $actor->id,
                'action' => LectureZoomActivity::ACTION_CANCELLED,
                'from_status' => $fromStatus,
                'to_status' => LectureZoomAssignment::STATUS_CANCELLED,
                'previous_values' => $before,
                'new_values' => $this->captureSnapshot($locked),
                'notes' => $notes !== null && trim($notes) !== '' ? trim($notes) : 'تم إلغاء اجتماع Zoom.',
                'created_at' => now(),
            ]);

            $locked->load(['lecture', 'createdBy:id,name', 'updatedBy:id,name']);

            return [
                'ok' => true,
                'status' => 200,
                'message' => 'تم إلغاء تعيين Zoom بنجاح وإتاحة الروم لمحاضرات أخرى.',
                'assignment' => $locked,
            ];
        });
    }

    /**
     * Confirm that a created Zoom link was actually sent to the instructor.
     */
    public function markSentToInstructor(
        LectureZoomAssignment $assignment,
        User $actor,
        ?string $instructorName = null,
        ?string $instructorContact = null,
        ?string $notes = null
    ): array {
        return DB::transaction(function () use ($assignment, $actor, $instructorName, $instructorContact, $notes) {
            $locked = LectureZoomAssignment::whereKey($assignment->id)->lockForUpdate()->with('lecture')->firstOrFail();

            if (! in_array($locked->status, LectureZoomAssignment::ACTIVE_OCCUPYING_STATUSES, true) || $locked->zoom_room_number === null) {
                return [
                    'ok' => false,
                    'status' => 422,
                    'message' => 'يجب تعيين روم Zoom أولاً قبل تأكيد إرساله للمحاضر.',
                ];
            }

            $before = $this->captureSnapshot($locked);
            $locked->link_sent_to_instructor = true;
            $locked->link_sent_at = now();
            $locked->link_sent_by_user_id = $actor->id;
            if ($instructorName !== null && trim($instructorName) !== '') {
                $locked->instructor_name = trim($instructorName);
            } elseif (empty($locked->instructor_name) && $locked->lecture?->instructor_name) {
                $locked->instructor_name = $locked->lecture->instructor_name;
            }
            if ($instructorContact !== null && trim($instructorContact) !== '') {
                $locked->instructor_contact = trim($instructorContact);
            }
            $locked->updated_by_user_id = $actor->id;
            $locked->save();

            LectureZoomActivity::create([
                'lecture_zoom_assignment_id' => $locked->id,
                'lecture_id' => $locked->lecture_id,
                'user_id' => $actor->id,
                'action' => LectureZoomActivity::ACTION_LINK_SENT,
                'from_status' => $locked->status,
                'to_status' => $locked->status,
                'previous_values' => $before,
                'new_values' => $this->captureSnapshot($locked),
                'notes' => $notes !== null && trim($notes) !== ''
                    ? trim($notes)
                    : 'تم تأكيد إرسال رابط Zoom للمحاضر: '.($locked->instructor_name ?: '—'),
                'created_at' => now(),
            ]);

            $locked->load(['lecture', 'createdBy:id,name', 'updatedBy:id,name', 'linkSentBy:id,name']);

            return [
                'ok' => true,
                'status' => 200,
                'message' => 'تم تأكيد إرسال رابط Zoom للمحاضر بنجاح.',
                'assignment' => $locked,
            ];
        });
    }

    /**
     * Restore a cancelled Zoom assignment after re-verifying room availability.
     */
    public function restore(LectureZoomAssignment $assignment, User $actor, ?string $notes = null): array
    {
        return DB::transaction(function () use ($assignment, $actor, $notes) {
            $locked = LectureZoomAssignment::whereKey($assignment->id)->lockForUpdate()->with('lecture')->firstOrFail();

            if ($locked->status !== LectureZoomAssignment::STATUS_CANCELLED) {
                return [
                    'ok' => false,
                    'status' => 422,
                    'message' => 'هذا التعيين غير ملغي حالياً.',
                ];
            }

            $lectureDate = $locked->lecture_date?->format('Y-m-d')
                ?? $locked->operational_date?->format('Y-m-d')
                ?? now()->toDateString();

            if ($locked->zoom_room_number !== null) {
                $restoreInstructor = $locked->instructor_name ?: ($locked->lecture?->instructor_name ?? '');
                $conflict = $this->findConflict(
                    (int) $locked->zoom_room_number,
                    $lectureDate,
                    $locked->start_time,
                    $locked->end_time,
                    $locked->lecture_id,
                    $restoreInstructor
                );
                if ($conflict !== null) {
                    $suggested = $this->suggestAvailableRooms($lectureDate, $locked->start_time, $locked->end_time, $locked->lecture_id, $restoreInstructor);
                    $conflictTitle = $conflict->lecture?->displayCourseTitle() ?? "Lecture #{$conflict->lecture_id}";

                    return [
                        'ok' => false,
                        'status' => 409,
                        'message' => "لا يمكن الاستعادة لأن روم Zoom {$locked->zoom_room_number} أصبح محجوزاً لمحاضرة «{$conflictTitle}».",
                        'available_rooms' => $suggested,
                    ];
                }
            }

            $before = $this->captureSnapshot($locked);
            $locked->status = $locked->zoom_room_number !== null
                ? LectureZoomAssignment::STATUS_CREATED
                : LectureZoomAssignment::STATUS_PENDING;
            $locked->cancelled_at = null;
            $locked->updated_by_user_id = $actor->id;
            $locked->save();

            LectureZoomActivity::create([
                'lecture_zoom_assignment_id' => $locked->id,
                'lecture_id' => $locked->lecture_id,
                'user_id' => $actor->id,
                'action' => LectureZoomActivity::ACTION_RESTORED,
                'from_status' => LectureZoomAssignment::STATUS_CANCELLED,
                'to_status' => $locked->status,
                'previous_values' => $before,
                'new_values' => $this->captureSnapshot($locked),
                'notes' => $notes !== null && trim($notes) !== '' ? trim($notes) : 'تمت استعادة تعيين Zoom.',
                'created_at' => now(),
            ]);

            $locked->load(['lecture', 'createdBy:id,name', 'updatedBy:id,name']);

            return [
                'ok' => true,
                'status' => 200,
                'message' => 'تمت استعادة تعيين Zoom بنجاح.',
                'assignment' => $locked,
            ];
        });
    }

    public function evaluateUndoEligibility(
        LectureZoomAssignment $assignment,
        LectureZoomActivity $activity,
        User $actor
    ): array {
        if ((int) $activity->lecture_zoom_assignment_id !== (int) $assignment->id) {
            return ['can_undo' => false, 'reason' => 'الإجراء غير مرتبط بهذا التعيين.', 'http_status' => 404];
        }
        if ($activity->reversed_at !== null) {
            return ['can_undo' => false, 'reason' => 'تم التراجع عن هذا الإجراء مسبقاً.', 'http_status' => 409];
        }
        if ($activity->action === LectureZoomActivity::ACTION_ROLLBACK || empty($activity->previous_values)) {
            return ['can_undo' => false, 'reason' => 'لا يمكن التراجع عن هذا السجل.', 'http_status' => 422];
        }

        $hasLater = LectureZoomActivity::where('lecture_zoom_assignment_id', $assignment->id)
            ->where('id', '>', $activity->id)
            ->whereNull('reversed_at')
            ->where('action', '!=', LectureZoomActivity::ACTION_ROLLBACK)
            ->exists();

        if ($hasLater) {
            return ['can_undo' => false, 'reason' => 'يوجد إجراء أحدث؛ تراجع عنه أولاً.', 'http_status' => 409];
        }

        if (! $actor->isAdmin() && (int) $activity->user_id !== (int) $actor->id) {
            return ['can_undo' => false, 'reason' => 'غير مصرح لك بالتراجع عن إجراء موظف آخر.', 'http_status' => 403];
        }

        return ['can_undo' => true, 'reason' => null, 'http_status' => 200];
    }

    public function undoActivity(
        LectureZoomAssignment $assignment,
        LectureZoomActivity $activity,
        User $actor,
        ?string $reason = null
    ): array {
        return DB::transaction(function () use ($assignment, $activity, $actor, $reason) {
            $lockedAssign = LectureZoomAssignment::whereKey($assignment->id)->lockForUpdate()->with('lecture')->firstOrFail();
            $lockedAct = LectureZoomActivity::whereKey($activity->id)->lockForUpdate()->firstOrFail();

            $check = $this->evaluateUndoEligibility($lockedAssign, $lockedAct, $actor);
            if (! $check['can_undo']) {
                return ['ok' => false, 'status' => $check['http_status'], 'message' => (string) $check['reason']];
            }

            $prev = $lockedAct->previous_values;
            $targetStatus = (string) ($prev['status'] ?? LectureZoomAssignment::STATUS_PENDING);
            $targetRoom = $prev['zoom_room_number'] ?? null;

            // If restoring into an active occupying status, ensure room is still free
            if ($targetRoom !== null && in_array($targetStatus, LectureZoomAssignment::ACTIVE_OCCUPYING_STATUSES, true)) {
                $lectureDate = $lockedAssign->lecture_date?->format('Y-m-d')
                    ?? $lockedAssign->operational_date?->format('Y-m-d')
                    ?? now()->toDateString();
                $undoInstructor = $prev['instructor_name'] ?? $lockedAssign->instructor_name ?: ($lockedAssign->lecture?->instructor_name ?? '');
                $conflict = $this->findConflict((int) $targetRoom, $lectureDate, $lockedAssign->start_time, $lockedAssign->end_time, $lockedAssign->lecture_id, $undoInstructor);
                if ($conflict !== null) {
                    return [
                        'ok' => false,
                        'status' => 409,
                        'message' => "لا يمكن التراجع لأن روم Zoom {$targetRoom} أصبح مشغولاً بمحاضرة أخرى.",
                    ];
                }
            }

            $before = $this->captureSnapshot($lockedAssign);

            $lockedAssign->zoom_room_number = $targetRoom;
            $lockedAssign->meeting_url = $prev['meeting_url'] ?? null;
            if (array_key_exists('instructor_name', $prev)) {
                $lockedAssign->instructor_name = $prev['instructor_name'];
            }
            if (array_key_exists('instructor_contact', $prev)) {
                $lockedAssign->instructor_contact = $prev['instructor_contact'];
            }
            if (array_key_exists('link_sent_to_instructor', $prev)) {
                $lockedAssign->link_sent_to_instructor = (bool) $prev['link_sent_to_instructor'];
                $lockedAssign->link_sent_at = $prev['link_sent_at'] ?? null;
                $lockedAssign->link_sent_by_user_id = $prev['link_sent_by_user_id'] ?? null;
            }
            $lockedAssign->status = $targetStatus;
            $lockedAssign->notes = $prev['notes'] ?? null;
            $lockedAssign->cancelled_at = $prev['cancelled_at'] ?? null;
            $lockedAssign->updated_by_user_id = $actor->id;
            $lockedAssign->save();

            $trimmedReason = $reason !== null && trim($reason) !== '' ? trim($reason) : 'تراجع يدوي عن إجراء Zoom.';
            $lockedAct->reversed_at = now();
            $lockedAct->reversed_by_user_id = $actor->id;
            $lockedAct->reversal_reason = $trimmedReason;
            $lockedAct->save();

            LectureZoomActivity::create([
                'lecture_zoom_assignment_id' => $lockedAssign->id,
                'lecture_id' => $lockedAssign->lecture_id,
                'user_id' => $actor->id,
                'action' => LectureZoomActivity::ACTION_ROLLBACK,
                'from_status' => $before['status'],
                'to_status' => $lockedAssign->status,
                'previous_values' => $before,
                'new_values' => $this->captureSnapshot($lockedAssign),
                'notes' => "تراجع عن: ".LectureZoomActivity::arabicActionLabel($lockedAct->action)." – {$trimmedReason}",
                'reversed_activity_id' => $lockedAct->id,
                'created_at' => now(),
            ]);

            $lockedAssign->load(['lecture', 'createdBy:id,name', 'updatedBy:id,name']);

            return [
                'ok' => true,
                'status' => 200,
                'message' => 'تم التراجع عن إجراء Zoom واستعادة الحالة السابقة بنجاح.',
                'assignment' => $lockedAssign,
            ];
        });
    }

    /**
     * Build the 12-room visual availability overview calculated dynamically from real lecture schedules.
     */
    public function buildRoomAvailability(string $date): array
    {
        ZoomRoom::ensureDefaultRooms();

        $rooms = ZoomRoom::where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('room_number')
            ->get();

        $assignments = LectureZoomAssignment::with(['lecture', 'createdBy:id,name'])
            ->where(function ($q) use ($date) {
                $q->whereDate('lecture_date', $date)
                    ->orWhereDate('operational_date', $date);
            })
            ->whereIn('status', LectureZoomAssignment::ACTIVE_OCCUPYING_STATUSES)
            ->orderBy('start_time')
            ->get()
            ->groupBy('zoom_room_number');

        return $rooms->map(function (ZoomRoom $room) use ($assignments) {
            $roomItems = $assignments->get($room->room_number, collect());

            // Group courses with the same instructor & exact same time into ONE single slot
            $groupedSlots = $roomItems
                ->groupBy(fn (LectureZoomAssignment $a) => $this->slotKeyFor(
                    $a->instructor_name ?: ($a->lecture?->instructor_name ?? ''),
                    $a->start_time,
                    $a->end_time,
                    $a->lecture_id
                ))
                ->map(function ($slotGroup) {
                    /** @var LectureZoomAssignment $first */
                    $first = $slotGroup->first();
                    $courseTitles = $slotGroup
                        ->map(fn (LectureZoomAssignment $a) => $a->lecture?->displayCourseTitle() ?? '')
                        ->filter(fn ($t) => $t !== '')
                        ->unique()
                        ->values()
                        ->all();
                    $lectureNumbers = $slotGroup
                        ->map(fn (LectureZoomAssignment $a) => trim((string) ($a->lecture?->lecture_number ?? '')))
                        ->filter(fn ($n) => $n !== '')
                        ->unique()
                        ->values()
                        ->all();

                    return [
                        'assignment_id' => $first->id,
                        'lecture_id' => $first->lecture_id,
                        'course_title' => implode(' + ', $courseTitles),
                        'lecture_number' => implode(' / ', $lectureNumbers),
                        'instructor_name' => $first->instructor_name ?: ($first->lecture?->instructor_name ?? ''),
                        'start_time' => $first->start_time ?? '',
                        'end_time' => $first->end_time ?? '',
                        'meeting_url' => $first->meeting_url ?? '',
                        'status' => $first->status,
                        'created_by_name' => $first->createdBy?->name ?? '',
                        'is_merged' => $slotGroup->count() > 1,
                        'merged_count' => $slotGroup->count(),
                        'merged_courses' => $courseTitles,
                    ];
                })
                ->values()
                ->all();

            return [
                'id' => $room->id,
                'room_number' => $room->room_number,
                'name' => $room->name,
                'account_label' => $room->account_label,
                'is_occupied' => count($groupedSlots) > 0,
                'assignments_count' => count($groupedSlots),
                'assignments' => $groupedSlots,
            ];
        })->values()->all();
    }

    /**
     * Build confirmed, sent, unsent, and pending Zoom link sections for the Overnight Shift WhatsApp report.
     */
    public function buildNightShiftReportZoomData(string $reportDate): array
    {
        $lectures = Lecture::with(['zoomAssignment'])
            ->where(function ($q) use ($reportDate) {
                $q->whereDate('operational_date', $reportDate)
                    ->orWhereDate('lecture_date', $reportDate);
            })
            ->orderBy('id')
            ->get();

        $confirmedBySlot = [];
        $pending = [];

        foreach ($lectures as $lecture) {
            $assign = $lecture->zoomAssignment;
            if ($assign && $assign->status === LectureZoomAssignment::STATUS_CREATED && $assign->zoom_room_number !== null) {
                $roomNum = (int) $assign->zoom_room_number;
                $inst = $assign->instructor_name ?: ($lecture->instructor_name ?? '');
                $groupKey = $roomNum.'|'.$this->slotKeyFor($inst, $assign->start_time, $assign->end_time, $lecture->id);

                if (! isset($confirmedBySlot[$groupKey])) {
                    $confirmedBySlot[$groupKey] = [
                        'lecture_id' => $lecture->id,
                        'zoom_room_number' => $roomNum,
                        'course_titles' => [$lecture->displayCourseTitle()],
                        'lecture_numbers' => $lecture->lecture_number ? [$lecture->lecture_number] : [],
                        'instructor_name' => $inst,
                        'meeting_url' => $assign->meeting_url ?? '',
                        'link_sent_to_instructor' => (bool) $assign->link_sent_to_instructor,
                    ];
                } else {
                    $title = $lecture->displayCourseTitle();
                    if (! in_array($title, $confirmedBySlot[$groupKey]['course_titles'], true)) {
                        $confirmedBySlot[$groupKey]['course_titles'][] = $title;
                    }
                    if ($lecture->lecture_number && ! in_array($lecture->lecture_number, $confirmedBySlot[$groupKey]['lecture_numbers'], true)) {
                        $confirmedBySlot[$groupKey]['lecture_numbers'][] = $lecture->lecture_number;
                    }
                    if ($confirmedBySlot[$groupKey]['meeting_url'] === '' && ! empty($assign->meeting_url)) {
                        $confirmedBySlot[$groupKey]['meeting_url'] = $assign->meeting_url;
                    }
                    // Joint slot is considered sent only if all merged entries or at least confirmed sent
                    $confirmedBySlot[$groupKey]['link_sent_to_instructor'] = $confirmedBySlot[$groupKey]['link_sent_to_instructor'] || (bool) $assign->link_sent_to_instructor;
                }
            } elseif (! $assign || in_array($assign->status, [LectureZoomAssignment::STATUS_PENDING, LectureZoomAssignment::STATUS_NEEDS_UPDATE], true)) {
                $pending[] = [
                    'lecture_id' => $lecture->id,
                    'course_title' => $lecture->displayCourseTitle(),
                    'lecture_number' => $lecture->lecture_number ?? '',
                ];
            }
        }

        $confirmed = [];
        $sentLinks = [];
        $unsentLinks = [];

        foreach ($confirmedBySlot as $slot) {
            $entry = [
                'lecture_id' => $slot['lecture_id'],
                'zoom_room_number' => $slot['zoom_room_number'],
                'course_title' => implode(' + ', $slot['course_titles']),
                'lecture_number' => implode(' / ', $slot['lecture_numbers']),
                'instructor_name' => $slot['instructor_name'],
                'meeting_url' => $slot['meeting_url'],
                'link_sent_to_instructor' => $slot['link_sent_to_instructor'],
            ];
            $confirmed[] = $entry;
            if ($entry['link_sent_to_instructor']) {
                $sentLinks[] = $entry;
            } else {
                $unsentLinks[] = $entry;
            }
        }

        usort($confirmed, fn ($a, $b) => $a['zoom_room_number'] <=> $b['zoom_room_number']);
        usort($sentLinks, fn ($a, $b) => $a['zoom_room_number'] <=> $b['zoom_room_number']);
        usort($unsentLinks, fn ($a, $b) => $a['zoom_room_number'] <=> $b['zoom_room_number']);

        return [
            'confirmed_links' => $confirmed,
            'sent_links' => $sentLinks,
            'unsent_links' => $unsentLinks,
            'pending_links' => $pending,
        ];
    }
}
