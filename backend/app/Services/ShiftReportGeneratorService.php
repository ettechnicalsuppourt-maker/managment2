<?php

namespace App\Services;

use App\Models\Shift;
use App\Models\ShiftActivity;
use App\Models\User;
use Carbon\Carbon;

class ShiftReportGeneratorService
{
    public const RELIGIOUS_INTRO = 'اللَّهُــمَّ صـَلِّ وَسَـــلِّمْ وبارك علـى سيدنا مُحمَّد♥️';

    /**
     * Build the reference-based Arabic WhatsApp shift report from verified DB snapshots:
     * - Checked checklist tasks (never unchecked tasks unless includePending = true)
     * - Dynamic employee operational activities (smartly classified into sections)
     * - Confirmed MXC imported lectures & Cross-Shift Lecture Production records
     * - Notes, follow-ups, and involved shift employees
     */
    public function formatReport(
        Shift $shift,
        User $user,
        string $reportDate,
        array $completedTasks,
        array $pendingTasks,
        bool $includePending = false,
        ?string $additionalNotes = null,
        array $importedLectures = [],
        array $productionReportData = [],
        array $shiftActivities = [],
        array $involvedEmployees = [],
        array $zoomReportData = []
    ): string {
        $formattedDate = Carbon::parse($reportDate)->format('d/m/Y');

        $lines = [
            self::RELIGIOUS_INTRO,
            '',
            '*تقرير العمل اليومي – Engineering Tracks*',
            "📅 التاريخ: {$formattedDate}",
            "⏰ الشيفت: {$shift->name} ({$shift->display_hours})",
            "اسم المسؤول: {$user->name}",
        ];

        // Partition dynamic shift activities by smart category and status
        $grouped = [
            ShiftActivity::CAT_COMPLETED_TASKS => [],
            ShiftActivity::CAT_ZOOM_LECTURES => [],
            ShiftActivity::CAT_VIMEO_UPLOADS => [],
            ShiftActivity::CAT_EDITED_LECTURES => [],
            ShiftActivity::CAT_COURSE_MANAGEMENT => [],
            ShiftActivity::CAT_TRAINEE_ACCOUNTS => [],
            ShiftActivity::CAT_INTERNATIONAL_EXAMS => [],
            ShiftActivity::CAT_INSTRUCTOR_COORDINATION => [],
            ShiftActivity::CAT_WEBSITE_UPDATES => [],
            ShiftActivity::CAT_NOTES_PENDING => [],
        ];

        foreach ($shiftActivities as $act) {
            $status = (string) ($act['status'] ?? ShiftActivity::STATUS_COMPLETED);
            $category = (string) ($act['category'] ?? ShiftActivity::CAT_COMPLETED_TASKS);

            // Pending / follow-up issues always go under Notes & Follow-ups (never described as completed)
            if (in_array($status, [ShiftActivity::STATUS_PENDING, ShiftActivity::STATUS_FOLLOW_UP], true)) {
                $grouped[ShiftActivity::CAT_NOTES_PENDING][] = $act;
                continue;
            }

            if (array_key_exists($category, $grouped)) {
                $grouped[$category][] = $act;
            } else {
                $grouped[ShiftActivity::CAT_COMPLETED_TASKS][] = $act;
            }
        }

        // 1. Completed Tasks (Checked checklist tasks + general completed dynamic activities)
        $lines[] = '';
        $lines[] = '*المهام التي تم تنفيذها:*';
        $lines[] = '';

        $completedBulletCount = 0;
        foreach (array_values($completedTasks) as $index => $task) {
            $completedBulletCount++;
            $line = "{$completedBulletCount}. {$task['title']}";
            if (! empty($task['notes'])) {
                $line .= " (ملاحظة: {$task['notes']})";
            }
            $lines[] = $line;
        }
        foreach ($grouped[ShiftActivity::CAT_COMPLETED_TASKS] as $act) {
            $completedBulletCount++;
            $lines[] = "{$completedBulletCount}. ".$this->formatActivityLine($act);
        }

        if ($completedBulletCount === 0) {
            $lines[] = '- لا توجد مهام مكتملة مسجّلة حتى الآن.';
        }

        // 2. Zoom Section: ZOOM (room) 👉 Course - Lecture
        if (count($grouped[ShiftActivity::CAT_ZOOM_LECTURES]) > 0) {
            $lines[] = '';
            $lines[] = '*محاضرات Zoom:*';
            $lines[] = '';
            foreach ($grouped[ShiftActivity::CAT_ZOOM_LECTURES] as $act) {
                $lines[] = $this->formatZoomLine($act);
            }
        }

        // 3. Vimeo Section (from dynamic vimeo activities — verified uploads only)
        if (count($grouped[ShiftActivity::CAT_VIMEO_UPLOADS]) > 0) {
            $lines[] = '';
            $lines[] = '*الرفع على Vimeo:*';
            $lines[] = '';
            foreach ($grouped[ShiftActivity::CAT_VIMEO_UPLOADS] as $act) {
                $lines[] = $this->formatVimeoActivityLine($act);
            }
        }

        // 4. Editing Section (edited lectures NOT yet uploaded to Vimeo)
        if (count($grouped[ShiftActivity::CAT_EDITED_LECTURES]) > 0) {
            $lines[] = '';
            $lines[] = '*المونتاج:*';
            $lines[] = '';
            foreach ($grouped[ShiftActivity::CAT_EDITED_LECTURES] as $act) {
                $lines[] = $this->formatEditingActivityLine($act);
            }
        }

        // 5. Courses & Platform Updates (Course Management + Trainee Accounts + Website Updates + Instructor Coordination)
        $platformActivities = array_merge(
            $grouped[ShiftActivity::CAT_COURSE_MANAGEMENT],
            $grouped[ShiftActivity::CAT_TRAINEE_ACCOUNTS],
            $grouped[ShiftActivity::CAT_WEBSITE_UPDATES],
            $grouped[ShiftActivity::CAT_INSTRUCTOR_COORDINATION]
        );
        if (count($platformActivities) > 0) {
            $lines[] = '';
            $lines[] = '*تحديثات الكورسات والمنصة:*';
            $lines[] = '';
            foreach ($platformActivities as $act) {
                $lines[] = '- '.$this->formatActivityLine($act);
            }
        }

        // 6. International Exams Section
        if (count($grouped[ShiftActivity::CAT_INTERNATIONAL_EXAMS]) > 0) {
            $lines[] = '';
            $lines[] = '*الاختبارات الدولية:*';
            $lines[] = '';
            foreach ($grouped[ShiftActivity::CAT_INTERNATIONAL_EXAMS] as $act) {
                $lines[] = '- '.$this->formatActivityLine($act);
            }
        }

        // 7. Pending Checklist Tasks (only if explicitly requested)
        if ($includePending && count($pendingTasks) > 0) {
            $lines[] = '';
            $lines[] = '*المهام غير المكتملة:*';
            $lines[] = '';
            foreach ($pendingTasks as $task) {
                $line = "- {$task['title']}";
                if (! empty($task['notes'])) {
                    $line .= " (ملاحظة: {$task['notes']})";
                }
                $lines[] = $line;
            }
        }

        // 8. MXC Server Confirmed Imported Lectures (Night Shift)
        if (count($importedLectures) > 0) {
            $lines[] = '';
            $lines[] = 'المحاضرات التي تمت إضافتها من MXC Server:';
            $lines[] = '';
            foreach ($importedLectures as $lecture) {
                $courseTitle = trim((string) ($lecture['display_course_title'] ?? ''));
                if ($courseTitle === '') {
                    $name = trim((string) ($lecture['course_name'] ?? ''));
                    $cid = trim((string) ($lecture['course_identifier'] ?? ''));
                    $courseTitle = ($cid !== '' && ! str_ends_with(mb_strtolower($name), mb_strtolower($cid)))
                        ? "{$name} {$cid}"
                        : $name;
                }
                $lectureNum = trim((string) ($lecture['lecture_number'] ?? ''));
                $instructor = trim((string) ($lecture['instructor_name'] ?? ''));
                $parts = array_values(array_filter([$courseTitle, $lectureNum, $instructor], fn ($p) => $p !== ''));
                $lines[] = '- '.implode(' – ', $parts);
            }
            $lines[] = '';
            $lines[] = 'إجمالي المحاضرات التي تمت إضافتها بنجاح: '.count($importedLectures);
        }

        // Night Shift Confirmed Zoom Links, Sent Links, Unsent Links & Pending Zoom Links
        $confirmedZoom = $zoomReportData['confirmed_links'] ?? [];
        if (count($confirmedZoom) > 0) {
            $lines[] = '';
            $lines[] = '*ZOOM LINKS*';
            $lines[] = '';
            foreach ($confirmedZoom as $z) {
                $room = $z['zoom_room_number'];
                $course = trim((string) ($z['course_title'] ?? ''));
                $lec = trim((string) ($z['lecture_number'] ?? ''));
                $label = $lec !== '' ? "{$course} - {$lec}" : $course;
                $lines[] = "ZOOM ({$room}) 👉 {$label}";
            }
        }

        $sentZoom = $zoomReportData['sent_links'] ?? [];
        if (count($sentZoom) > 0) {
            $lines[] = '';
            $lines[] = '*روابط Zoom التي تم إرسالها للمحاضرين:*';
            $lines[] = '';
            foreach ($sentZoom as $z) {
                $room = $z['zoom_room_number'];
                $course = trim((string) ($z['course_title'] ?? ''));
                $lec = trim((string) ($z['lecture_number'] ?? ''));
                $inst = trim((string) ($z['instructor_name'] ?? ''));
                $label = implode(' – ', array_values(array_filter([$course, $lec, $inst])));
                $lines[] = "- ZOOM ({$room}) – {$label}";
            }
        }

        $unsentZoom = $zoomReportData['unsent_links'] ?? [];
        if (count($unsentZoom) > 0) {
            $lines[] = '';
            $lines[] = '*روابط Zoom التي لم يتم إرسالها بعد:*';
            $lines[] = '';
            foreach ($unsentZoom as $z) {
                $room = $z['zoom_room_number'];
                $course = trim((string) ($z['course_title'] ?? ''));
                $lec = trim((string) ($z['lecture_number'] ?? ''));
                $label = $lec !== '' ? "{$course} - {$lec}" : $course;
                $lines[] = "- ZOOM ({$room}) – {$label}";
            }
        }

        $pendingZoom = $zoomReportData['pending_links'] ?? [];
        if (count($pendingZoom) > 0) {
            $lines[] = '';
            $lines[] = '*محاضرات لم يتم إنشاء Zoom Links لها:*';
            $lines[] = '';
            foreach ($pendingZoom as $z) {
                $course = trim((string) ($z['course_title'] ?? ''));
                $lec = trim((string) ($z['lecture_number'] ?? ''));
                $label = $lec !== '' ? "{$course} - {$lec}" : $course;
                $lines[] = "- {$label}";
            }
        }

        // 9. Cross-Shift Lecture Production Tracker sections (DB-verified)
        $prodType = $productionReportData['shift_type'] ?? null;

        if ($prodType === 'night') {
            $submitted = $productionReportData['submitted_to_production'] ?? [];
            if (count($submitted) > 0) {
                $lines[] = '';
                $lines[] = 'المحاضرات التي تم رفعها على قائمة الإنتاج من MXC Server:';
                $lines[] = '';
                foreach ($submitted as $item) {
                    $parts = array_values(array_filter([
                        trim((string) ($item['course_title'] ?? '')),
                        trim((string) ($item['lecture_number'] ?? '')),
                        trim((string) ($item['instructor_name'] ?? '')),
                    ], fn ($p) => $p !== ''));
                    $lines[] = '- '.implode(' – ', $parts);
                }
            }

            $nightWorkedOn = $productionReportData['worked_on'] ?? [];
            if (count($nightWorkedOn) > 0) {
                $lines[] = '';
                $lines[] = 'المحاضرات التي تم العمل عليها:';
                $lines[] = '';
                foreach ($nightWorkedOn as $item) {
                    $stageTag = match ($item['status'] ?? '') {
                        'editing' => '(مونتاج)',
                        'processing' => '(معالجة)',
                        default => '',
                    };
                    $parts = array_values(array_filter([
                        trim((string) ($item['course_title'] ?? '')),
                        trim((string) ($item['lecture_number'] ?? '')),
                        $stageTag,
                    ], fn ($p) => $p !== ''));
                    $lines[] = '- '.implode(' – ', $parts);
                }
            }

            $completedUploads = $productionReportData['completed_uploads'] ?? [];
            if (count($completedUploads) > 0) {
                $lines[] = '';
                $lines[] = 'المحاضرات التي تم رفعها على Vimeo:';
                $lines[] = '';
                foreach ($completedUploads as $item) {
                    $vimeoDetail = trim((string) ($item['vimeo_url'] ?? '')) !== ''
                        ? trim((string) $item['vimeo_url'])
                        : 'تم الرفع على Vimeo';
                    $parts = array_values(array_filter([
                        trim((string) ($item['course_title'] ?? '')),
                        trim((string) ($item['lecture_number'] ?? '')),
                        $vimeoDetail,
                    ], fn ($p) => $p !== ''));
                    $lines[] = '- '.implode(' – ', $parts);
                }
            }

            $remaining = $productionReportData['remaining_from_previous'] ?? [];
            if (count($remaining) > 0) {
                $lines[] = '';
                $lines[] = 'المحاضرات المتبقية من الشيفت السابق:';
                $lines[] = '';
                foreach ($remaining as $item) {
                    $parts = array_values(array_filter([
                        trim((string) ($item['course_title'] ?? '')),
                        trim((string) ($item['lecture_number'] ?? '')),
                        trim((string) ($item['status_label'] ?? $item['status'] ?? '')),
                    ], fn ($p) => $p !== ''));
                    $lines[] = '- '.implode(' – ', $parts);
                }
            }
        } elseif ($prodType === 'evening') {
            $workedOn = $productionReportData['worked_on'] ?? [];
            if (count($workedOn) > 0) {
                $lines[] = '';
                $lines[] = 'المحاضرات التي تم العمل عليها:';
                $lines[] = '';
                foreach ($workedOn as $item) {
                    $stageTag = match ($item['status'] ?? '') {
                        'editing' => '(مونتاج)',
                        'processing' => '(معالجة)',
                        default => '',
                    };
                    $parts = array_values(array_filter([
                        trim((string) ($item['course_title'] ?? '')),
                        trim((string) ($item['lecture_number'] ?? '')),
                        $stageTag,
                        trim((string) ($item['employee_name'] ?? '')),
                    ], fn ($p) => $p !== ''));
                    $lines[] = '- '.implode(' – ', $parts);
                }
            }

            $uploadedVimeo = $productionReportData['uploaded_to_vimeo'] ?? [];
            if (count($uploadedVimeo) > 0) {
                $lines[] = '';
                $lines[] = 'المحاضرات التي تم رفعها على Vimeo:';
                $lines[] = '';
                foreach ($uploadedVimeo as $item) {
                    $vimeoDetail = trim((string) ($item['vimeo_url'] ?? '')) !== ''
                        ? trim((string) $item['vimeo_url'])
                        : 'تم الرفع على Vimeo';
                    $parts = array_values(array_filter([
                        trim((string) ($item['course_title'] ?? '')),
                        trim((string) ($item['lecture_number'] ?? '')),
                        $vimeoDetail,
                    ], fn ($p) => $p !== ''));
                    $lines[] = '- '.implode(' – ', $parts);
                }
            }

            $remainingNext = $productionReportData['remaining_for_next_shift'] ?? [];
            if (count($remainingNext) > 0) {
                $lines[] = '';
                $lines[] = 'المحاضرات المتبقية للشيفت التالي:';
                $lines[] = '';
                foreach ($remainingNext as $item) {
                    $parts = array_values(array_filter([
                        trim((string) ($item['course_title'] ?? '')),
                        trim((string) ($item['lecture_number'] ?? '')),
                        trim((string) ($item['status_label'] ?? $item['status'] ?? '')),
                    ], fn ($p) => $p !== ''));
                    $lines[] = '- '.implode(' – ', $parts);
                }
            }
        }

        // 10. Notes & Follow-ups (pending issues + additional notes preserved verbatim)
        $pendingNotes = $grouped[ShiftActivity::CAT_NOTES_PENDING];
        $trimmedNotes = $additionalNotes !== null ? trim($additionalNotes) : '';
        if (count($pendingNotes) > 0 || $trimmedNotes !== '') {
            $lines[] = '';
            $lines[] = '*ملاحظات ومتابعات:*';
            $lines[] = '';
            foreach ($pendingNotes as $act) {
                $lines[] = '- '.$this->formatActivityLine($act);
            }
            if ($trimmedNotes !== '') {
                $lines[] = $trimmedNotes;
            }
        }

        // 11. Employees involved in the shift (never fabricated)
        $cleanEmployees = array_values(array_unique(array_filter(array_map(
            fn ($e) => trim((string) $e),
            array_merge([$user->name], $involvedEmployees)
        ))));
        if (count($cleanEmployees) > 0) {
            $lines[] = '';
            $lines[] = '*فريق الشيفت:* '.implode(' – ', $cleanEmployees);
        }

        return implode("\n", $lines);
    }

    private function formatZoomLine(array $act): string
    {
        $room = trim((string) ($act['zoom_room'] ?? ''));
        $course = trim((string) ($act['related_course'] ?? ''));
        $lecture = trim((string) ($act['related_lecture'] ?? ''));
        $desc = trim((string) ($act['description'] ?? ''));
        $notes = trim((string) ($act['notes'] ?? ''));

        if ($room !== '' && $course !== '') {
            $target = $lecture !== '' ? "{$course} - {$lecture}" : $course;
            $line = "ZOOM ({$room}) 👉 {$target}";
        } elseif ($course !== '') {
            $target = $lecture !== '' ? "{$course} - {$lecture}" : $course;
            $line = "ZOOM 👉 {$target}";
        } else {
            $line = $desc;
        }

        if ($notes !== '') {
            $line .= " ({$notes})";
        }

        return $line;
    }

    private function formatVimeoActivityLine(array $act): string
    {
        $course = trim((string) ($act['related_course'] ?? ''));
        $lecture = trim((string) ($act['related_lecture'] ?? ''));
        $url = trim((string) ($act['vimeo_url'] ?? ''));
        $desc = trim((string) ($act['description'] ?? ''));
        $notes = trim((string) ($act['notes'] ?? ''));

        if ($course !== '') {
            $core = $lecture !== '' ? "{$course} - {$lecture} Vimeo" : "{$course} Vimeo";
            $line = $url !== '' ? "{$core} ({$url})" : $core;
        } else {
            $line = $desc;
            if ($url !== '' && ! str_contains($line, $url)) {
                $line .= " ({$url})";
            }
        }

        if ($notes !== '') {
            $line .= " – {$notes}";
        }

        return $line;
    }

    private function formatEditingActivityLine(array $act): string
    {
        $course = trim((string) ($act['related_course'] ?? ''));
        $lecture = trim((string) ($act['related_lecture'] ?? ''));
        $desc = trim((string) ($act['description'] ?? ''));
        $notes = trim((string) ($act['notes'] ?? ''));

        if ($course !== '') {
            $line = $lecture !== '' ? "{$course} - {$lecture} مونتاج" : "{$course} مونتاج";
        } else {
            $line = str_contains($desc, 'مونتاج') ? $desc : "{$desc} (مونتاج)";
        }

        if ($notes !== '') {
            $line .= " – {$notes}";
        }

        return $line;
    }

    private function formatActivityLine(array $act): string
    {
        $desc = trim((string) ($act['description'] ?? ''));
        $course = trim((string) ($act['related_course'] ?? ''));
        $lecture = trim((string) ($act['related_lecture'] ?? ''));
        $notes = trim((string) ($act['notes'] ?? ''));

        $line = $desc;
        if ($course !== '' && ! str_contains(mb_strtolower($line), mb_strtolower($course))) {
            $suffix = $lecture !== '' ? "{$course} - {$lecture}" : $course;
            $line .= " ({$suffix})";
        } elseif ($lecture !== '' && ! str_contains(mb_strtolower($line), mb_strtolower($lecture))) {
            $line .= " ({$lecture})";
        }

        if ($notes !== '') {
            $line .= " – {$notes}";
        }

        return $line;
    }

    public function buildWhatsAppUrl(string $reportContent): string
    {
        return 'https://wa.me/?text='.rawurlencode($reportContent);
    }
}
