<?php

namespace App\Services\Mxc;

use App\Models\Lecture;
use Carbon\Carbon;

class MxcLecturePostProcessor
{
    /**
     * Normalize, score confidence, flag uncertain fields, and detect duplicates
     * across an extraction batch and against already-imported DB lectures.
     *
     * @param  array<int, array<string, mixed>>  $rawCards
     * @param  array<string, bool>  $seenBatchFingerprints
     * @param  array<string, bool>  $existingDbFingerprints
     * @return array<int, array<string, mixed>>
     */
    public function processCards(
        array $rawCards,
        ?string $pageLevelDate,
        string $fallbackOperationalDate,
        string $sourceImageName,
        ?int $screenshotUploadId,
        array &$seenBatchFingerprints,
        array $existingDbFingerprints
    ): array {
        $normalizedPageDate = $this->normalizeDate($pageLevelDate);
        $processed = [];

        foreach ($rawCards as $index => $raw) {
            $courseName = $this->cleanText($raw['course_name'] ?? '');
            $courseIdentifier = $this->cleanText($raw['course_identifier'] ?? '');

            // If course_identifier is empty but course_name ends with a trailing code like "PMP 595" or "OSHA 45 98",
            // keep course_name exact as displayed and extract trailing identifier cleanly only if missing.
            if ($courseIdentifier === '' && $courseName !== '' && preg_match('/^(.+?)\s+(\d{1,5})$/u', $courseName, $m)) {
                $courseName = trim($m[1]);
                $courseIdentifier = trim($m[2]);
            }

            $badgeNumber = null;
            if (isset($raw['badge_number']) && $raw['badge_number'] !== '' && $raw['badge_number'] !== null) {
                if (is_numeric($raw['badge_number'])) {
                    $badgeNumber = (int) $raw['badge_number'];
                } elseif (preg_match('/\d+/', (string) $raw['badge_number'], $bm)) {
                    $badgeNumber = (int) $bm[0];
                }
            }

            $lectureNumber = $this->cleanText($raw['lecture_number'] ?? '');
            $instructorName = $this->cleanText($raw['instructor_name'] ?? '');
            $deliveryMode = $this->cleanText($raw['delivery_mode'] ?? '');
            $startTime = $this->normalizeTime($raw['start_time'] ?? '');
            $endTime = $this->normalizeTime($raw['end_time'] ?? '');
            $sessionStatus = $this->cleanText($raw['session_status'] ?? '');

            // Associate page-level date with all cards unless card explicitly has another valid date
            $cardDate = $this->normalizeDate($raw['lecture_date'] ?? null);
            $usedFallbackDate = false;
            if ($cardDate === null) {
                if ($normalizedPageDate !== null) {
                    $cardDate = $normalizedPageDate;
                } else {
                    $cardDate = $this->normalizeDate($fallbackOperationalDate) ?? $fallbackOperationalDate;
                    $usedFallbackDate = true;
                }
            }

            // Collect uncertain fields from model + rule-based validation
            $uncertainFields = is_array($raw['uncertain_fields'] ?? null)
                ? array_values(array_unique(array_filter(array_map('strval', $raw['uncertain_fields']))))
                : [];

            if ($courseName === '') {
                $uncertainFields[] = 'course_name';
            }
            if ($instructorName === '') {
                $uncertainFields[] = 'instructor_name';
            }
            if ($lectureNumber === '') {
                $uncertainFields[] = 'lecture_number';
            }
            if ($startTime === '') {
                $uncertainFields[] = 'start_time';
            }
            if ($endTime === '') {
                $uncertainFields[] = 'end_time';
            }
            if ($usedFallbackDate) {
                $uncertainFields[] = 'lecture_date';
            }

            // Guard against badge_number vs lecture_number mismatch (e.g., numeric mismatch)
            if ($badgeNumber !== null && $lectureNumber !== '') {
                if (preg_match('/(?:محاضرة\s*رقم|lecture\s*#?)\s*(\d+)/iu', $lectureNumber, $lm)) {
                    if ((int) $lm[1] !== $badgeNumber) {
                        $uncertainFields[] = 'badge_number';
                        $uncertainFields[] = 'lecture_number';
                    }
                } elseif (preg_match('/أول\s*محاضرة/u', $lectureNumber) && $badgeNumber !== 1) {
                    $uncertainFields[] = 'badge_number';
                }
            }

            $uncertainFields = array_values(array_unique($uncertainFields));

            // Compute confidence score (0-100)
            $modelConfidence = isset($raw['confidence_score']) && is_numeric($raw['confidence_score'])
                ? (float) $raw['confidence_score']
                : 92.0;
            if ($modelConfidence <= 1.0 && $modelConfidence > 0) {
                $modelConfidence *= 100.0;
            }
            $penalty = count($uncertainFields) * 12.0;
            $confidence = round(max(10.0, min(100.0, min($modelConfidence, 100.0 - $penalty))), 1);

            $needsReview = count($uncertainFields) > 0 || $confidence < 80.0;

            $record = [
                'course_name' => $courseName,
                'course_identifier' => $courseIdentifier,
                'badge_number' => $badgeNumber,
                'lecture_number' => $lectureNumber,
                'instructor_name' => $instructorName,
                'delivery_mode' => $deliveryMode,
                'start_time' => $startTime,
                'end_time' => $endTime,
                'session_status' => $sessionStatus,
                'lecture_date' => $cardDate,
                'source_image' => $sourceImageName,
            ];

            $fingerprint = Lecture::computeFingerprint($record);

            $isDuplicate = false;
            $duplicateReason = null;
            if (isset($existingDbFingerprints[$fingerprint])) {
                $isDuplicate = true;
                $duplicateReason = 'already_imported';
            } elseif (isset($seenBatchFingerprints[$fingerprint])) {
                $isDuplicate = true;
                $duplicateReason = 'duplicate_in_batch';
            } else {
                $seenBatchFingerprints[$fingerprint] = true;
            }

            $processed[] = array_merge($record, [
                'temp_id' => 'card_'.($screenshotUploadId ?? 0).'_'.($index + 1).'_'.substr($fingerprint, 0, 8),
                'screenshot_upload_id' => $screenshotUploadId,
                'confidence_score' => $confidence,
                'uncertain_fields' => $uncertainFields,
                'needs_review' => $needsReview,
                'is_duplicate' => $isDuplicate,
                'duplicate_reason' => $duplicateReason,
                'fingerprint' => $fingerprint,
                'card_bbox' => $raw['card_bbox'] ?? null,
            ]);
        }

        return $processed;
    }

    /**
     * Parse DD/MM/YYYY, YYYY-MM-DD, or DD-MM-YYYY into ISO YYYY-MM-DD.
     */
    public function normalizeDate(?string $rawDate): ?string
    {
        if ($rawDate === null) {
            return null;
        }

        // Convert Arabic-Indic digits if present
        $str = $this->normalizeDigits(trim($rawDate));
        if ($str === '') {
            return null;
        }

        // YYYY-MM-DD
        if (preg_match('/\b(\d{4})[-\/](\d{1,2})[-\/](\d{1,2})\b/', $str, $m)) {
            if (checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
                return sprintf('%04d-%02d-%02d', (int) $m[1], (int) $m[2], (int) $m[3]);
            }
        }

        // DD/MM/YYYY or DD-MM-YYYY (MXC dashboard format: 15/12/2026)
        if (preg_match('/\b(\d{1,2})[-\/](\d{1,2})[-\/](\d{4})\b/', $str, $m)) {
            $day = (int) $m[1];
            $month = (int) $m[2];
            $year = (int) $m[3];
            if (checkdate($month, $day, $year)) {
                return sprintf('%04d-%02d-%02d', $year, $month, $day);
            }
        }

        try {
            return Carbon::parse($str)->format('Y-m-d');
        } catch (\Throwable) {
            return null;
        }
    }

    private function normalizeTime(mixed $raw): string
    {
        $str = $this->normalizeDigits($this->cleanText($raw));
        if ($str === '') {
            return '';
        }

        // Normalize spacing around AM/PM
        if (preg_match('/(\d{1,2}:\d{2})\s*(AM|PM)?/i', $str, $m)) {
            $time = $m[1];
            $parts = explode(':', $time);
            $hh = str_pad($parts[0], 2, '0', STR_PAD_LEFT);
            $mm = str_pad($parts[1], 2, '0', STR_PAD_LEFT);
            $ampm = isset($m[2]) && $m[2] !== '' ? ' '.strtoupper($m[2]) : '';

            return "{$hh}:{$mm}{$ampm}";
        }

        return $str;
    }

    private function cleanText(mixed $val): string
    {
        if ($val === null || is_array($val) || is_object($val)) {
            return '';
        }
        $str = trim((string) $val);
        $str = preg_replace('/\s+/u', ' ', $str) ?? $str;

        return $str;
    }

    private function normalizeDigits(string $str): string
    {
        $arabic = ['٠', '١', '٢', '٣', '٤', '٥', '٦', '٧', '٨', '٩'];
        $latin = ['0', '1', '2', '3', '4', '5', '6', '7', '8', '9'];

        return str_replace($arabic, $latin, $str);
    }
}
