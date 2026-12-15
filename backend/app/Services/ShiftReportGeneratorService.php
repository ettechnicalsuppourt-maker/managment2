<?php

namespace App\Services;

use App\Models\Shift;
use App\Models\User;
use Carbon\Carbon;

class ShiftReportGeneratorService
{
    /**
     * Build the formatted Arabic WhatsApp report text from completed/pending task snapshots
     * and (for Night Shift) any confirmed MXC imported lectures.
     *
     * Strictly includes ONLY completed tasks under "المهام التي تم تنفيذها".
     *
     * @param  array<int, array{id:int, title:string, completed_at:?string, notes:?string}>  $completedTasks
     * @param  array<int, array{id:int, title:string, notes:?string}>  $pendingTasks
     * @param  array<int, array{course_name:string, course_identifier?:?string, display_course_title?:?string, lecture_number?:?string, instructor_name?:?string}>  $importedLectures
     */
    public function formatReport(
        Shift $shift,
        User $user,
        string $reportDate,
        array $completedTasks,
        array $pendingTasks,
        bool $includePending = false,
        ?string $additionalNotes = null,
        array $importedLectures = []
    ): string {
        $formattedDate = Carbon::parse($reportDate)->format('d/m/Y');

        $lines = [
            'تقرير العمل اليومي – Engineering Tracks',
            '',
            "التاريخ: {$formattedDate}",
            '',
            "الشيفت: {$shift->name}",
            "الوقت: {$shift->display_hours}",
            '',
            "اسم المسؤول: {$user->name}",
            '',
            'المهام التي تم تنفيذها:',
            '',
        ];

        if (count($completedTasks) === 0) {
            $lines[] = '- لا توجد مهام مكتملة حتى الآن.';
        } else {
            foreach (array_values($completedTasks) as $index => $task) {
                $num = $index + 1;
                $line = "{$num}. {$task['title']}";
                if (! empty($task['notes'])) {
                    $line .= " (ملاحظة: {$task['notes']})";
                }
                $lines[] = $line;
            }
        }

        if ($includePending && count($pendingTasks) > 0) {
            $lines[] = '';
            $lines[] = 'المهام غير المكتملة:';
            $lines[] = '';
            foreach ($pendingTasks as $task) {
                $line = "- {$task['title']}";
                if (! empty($task['notes'])) {
                    $line .= " (ملاحظة: {$task['notes']})";
                }
                $lines[] = $line;
            }
        }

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

        $trimmedNotes = $additionalNotes !== null ? trim($additionalNotes) : '';
        if ($trimmedNotes !== '') {
            $lines[] = '';
            $lines[] = 'ملاحظات إضافية:';
            $lines[] = $trimmedNotes;
        }

        return implode("\n", $lines);
    }

    public function buildWhatsAppUrl(string $reportContent): string
    {
        return 'https://wa.me/?text='.rawurlencode($reportContent);
    }
}
