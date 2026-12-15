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
        array $importedLectures = [],
        array $productionReportData = []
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

        // Cross-Shift Lecture Production Tracker sections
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
                    $parts = array_values(array_filter([
                        trim((string) ($item['course_title'] ?? '')),
                        trim((string) ($item['lecture_number'] ?? '')),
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
