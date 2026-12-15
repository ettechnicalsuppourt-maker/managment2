<?php

namespace App\Services\Mxc;

use App\Models\Lecture;
use App\Models\MxcCleanupLog;
use App\Models\MxcScreenshotUpload;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class MxcScreenshotCleanupService
{
    public const CONFIRMED_REVIEW_STATUSES = [
        Lecture::REVIEW_CONFIRMED,
        Lecture::REVIEW_MANUALLY_EDITED,
        Lecture::REVIEW_MANUALLY_ADDED,
    ];

    public function getRetentionDays(): int
    {
        return max(1, (int) config('mxc.storage.retention_days', 7));
    }

    /**
     * Evaluate all 5 safety rules before deleting an original MXC screenshot file.
     *
     * @return array{eligible: bool, skip_reason: ?string}
     */
    public function evaluateEligibility(MxcScreenshotUpload $upload, ?int $retentionDays = null): array
    {
        $days = $retentionDays ?? $this->getRetentionDays();

        if (in_array($upload->extraction_status, [
            MxcScreenshotUpload::STATUS_DELETED_BY_RETENTION,
            MxcScreenshotUpload::STATUS_PRUNED,
        ], true)) {
            return ['eligible' => false, 'skip_reason' => 'already_deleted'];
        }

        // Safety Rule 1 & 3: Extraction must be completed successfully (not pending or failed)
        if ($upload->extraction_status !== MxcScreenshotUpload::STATUS_PROCESSED || ! empty($upload->extraction_error)) {
            return ['eligible' => false, 'skip_reason' => 'incomplete_or_failed_extraction'];
        }

        // Safety Rule 4: Must be older than the configured retention period (default 7 days)
        $cutoff = now()->subDays($days);
        $uploadedAt = $upload->created_at;
        if (! $uploadedAt || $uploadedAt->gt($cutoff)) {
            return ['eligible' => false, 'skip_reason' => 'within_retention_period'];
        }

        // Safety Rule 2 & 3: All intended lecture records must be imported and confirmed
        $lectures = $upload->relationLoaded('lectures')
            ? $upload->lectures
            : $upload->lectures()->get(['id', 'screenshot_upload_id', 'review_status']);

        if ($lectures->count() === 0) {
            return ['eligible' => false, 'skip_reason' => 'no_confirmed_lectures_imported'];
        }

        // Safety Rule 2: Must not have any lectures still awaiting review
        $hasUnconfirmedReview = $lectures->contains(
            fn (Lecture $l) => ! in_array($l->review_status, self::CONFIRMED_REVIEW_STATUSES, true)
        );
        if ($hasUnconfirmedReview) {
            return ['eligible' => false, 'skip_reason' => 'pending_manual_review'];
        }

        return ['eligible' => true, 'skip_reason' => null];
    }

    /**
     * Execute safe physical screenshot cleanup while preserving all database records.
     */
    public function runCleanup(string $triggerSource = 'scheduled', ?User $triggeredBy = null): MxcCleanupLog
    {
        $retentionDays = $this->getRetentionDays();
        $executedAt = now();

        $candidates = MxcScreenshotUpload::with(['lectures:id,screenshot_upload_id,review_status'])
            ->whereNotIn('extraction_status', [
                MxcScreenshotUpload::STATUS_DELETED_BY_RETENTION,
                MxcScreenshotUpload::STATUS_PRUNED,
            ])
            ->orderBy('id')
            ->get();

        $filesScanned = $candidates->count();
        $filesDeleted = 0;
        $bytesRecovered = 0;
        $filesSkipped = 0;
        $skippedReasons = [];
        $errors = [];

        foreach ($candidates as $upload) {
            $check = $this->evaluateEligibility($upload, $retentionDays);

            if (! $check['eligible']) {
                $filesSkipped++;
                $reason = $check['skip_reason'] ?? 'unknown';
                $skippedReasons[$reason] = ($skippedReasons[$reason] ?? 0) + 1;
                continue;
            }

            try {
                $disk = Storage::disk($upload->disk ?: 'local');
                $recoveredForFile = 0;

                if ($disk->exists($upload->stored_path)) {
                    $recoveredForFile = (int) ($disk->size($upload->stored_path) ?: $upload->file_size);
                    $deleted = $disk->delete($upload->stored_path);

                    if (! $deleted && $disk->exists($upload->stored_path)) {
                        throw new \RuntimeException("Failed to delete file at {$upload->stored_path}");
                    }
                } else {
                    // File already absent on disk; still mark retention status accurately
                    $recoveredForFile = 0;
                }

                // Preserve the database audit record; ONLY update status and deletion timestamp
                $upload->extraction_status = MxcScreenshotUpload::STATUS_DELETED_BY_RETENTION;
                $upload->file_deleted_at = now();
                $upload->save();

                $filesDeleted++;
                $bytesRecovered += $recoveredForFile;
            } catch (\Throwable $e) {
                $filesSkipped++;
                $skippedReasons['deletion_error'] = ($skippedReasons['deletion_error'] ?? 0) + 1;
                $errors[] = [
                    'upload_id' => $upload->id,
                    'filename' => $upload->original_filename,
                    'error' => $e->getMessage(),
                ];
            }
        }

        $cleanupLog = MxcCleanupLog::create([
            'executed_at' => $executedAt,
            'triggered_by_user_id' => $triggeredBy?->id,
            'trigger_source' => $triggerSource,
            'retention_days' => $retentionDays,
            'files_scanned' => $filesScanned,
            'files_deleted' => $filesDeleted,
            'bytes_recovered' => $bytesRecovered,
            'files_skipped' => $filesSkipped,
            'skipped_reasons' => $skippedReasons,
            'errors' => $errors,
        ]);

        Log::info('MXC screenshot retention cleanup executed', [
            'cleanup_log_id' => $cleanupLog->id,
            'trigger_source' => $triggerSource,
            'triggered_by_user_id' => $triggeredBy?->id,
            'retention_days' => $retentionDays,
            'files_scanned' => $filesScanned,
            'files_deleted' => $filesDeleted,
            'bytes_recovered' => $bytesRecovered,
            'files_skipped' => $filesSkipped,
            'skipped_reasons' => $skippedReasons,
            'errors_count' => count($errors),
        ]);

        return $cleanupLog;
    }

    /**
     * Compute storage management metrics for the Admin Dashboard.
     */
    public function getStorageStats(): array
    {
        $retentionDays = $this->getRetentionDays();

        $allUploads = MxcScreenshotUpload::with(['lectures:id,screenshot_upload_id,review_status'])->get();

        $totalUploaded = $allUploads->count();
        $alreadyDeleted = 0;
        $scheduledForDeletion = 0;
        $retainedBySafety = 0;
        $activeStorageBytes = 0;

        foreach ($allUploads as $upload) {
            if (in_array($upload->extraction_status, [
                MxcScreenshotUpload::STATUS_DELETED_BY_RETENTION,
                MxcScreenshotUpload::STATUS_PRUNED,
            ], true)) {
                $alreadyDeleted++;
                continue;
            }

            $activeStorageBytes += (int) $upload->file_size;

            $check = $this->evaluateEligibility($upload, $retentionDays);
            if ($check['eligible']) {
                $scheduledForDeletion++;
            } elseif ($check['skip_reason'] !== 'within_retention_period') {
                $retainedBySafety++;
            }
        }

        $recentLogs = MxcCleanupLog::with('triggeredBy:id,name,username')
            ->orderByDesc('executed_at')
            ->orderByDesc('id')
            ->limit(10)
            ->get()
            ->map(fn (MxcCleanupLog $log) => $this->serializeLog($log))
            ->values()
            ->all();

        $timezone = (string) config('app.timezone', 'UTC');
        $nextScheduled = $this->computeNextSundayAtThreeAm($timezone);

        return [
            'retention_days' => $retentionDays,
            'timezone' => $timezone,
            'schedule_description' => "أسبوعياً كل يوم أحد الساعة 03:00 صباحاً ({$timezone})",
            'total_uploaded' => $totalUploaded,
            'total_storage_bytes' => $activeStorageBytes,
            'scheduled_for_deletion' => $scheduledForDeletion,
            'already_deleted' => $alreadyDeleted,
            'retained_by_safety' => $retainedBySafety,
            'last_cleanup' => $recentLogs[0] ?? null,
            'next_scheduled_cleanup' => $nextScheduled->toIso8601String(),
            'recent_logs' => $recentLogs,
        ];
    }

    public function serializeLog(MxcCleanupLog $log): array
    {
        return [
            'id' => $log->id,
            'executed_at' => $log->executed_at?->toIso8601String(),
            'trigger_source' => $log->trigger_source,
            'triggered_by_name' => $log->triggeredBy?->name ?? ($log->trigger_source === 'scheduled' ? 'المجدول التلقائي' : 'CLI'),
            'retention_days' => $log->retention_days,
            'files_scanned' => $log->files_scanned,
            'files_deleted' => $log->files_deleted,
            'bytes_recovered' => $log->bytes_recovered,
            'files_skipped' => $log->files_skipped,
            'skipped_reasons' => $log->skipped_reasons ?? [],
            'errors' => $log->errors ?? [],
        ];
    }

    private function computeNextSundayAtThreeAm(string $timezone): Carbon
    {
        $now = Carbon::now($timezone);
        $candidate = $now->copy()->setTime(3, 0, 0);

        if ($now->dayOfWeek === Carbon::SUNDAY && $now->lt($candidate)) {
            return $candidate;
        }

        return $now->copy()->next(Carbon::SUNDAY)->setTime(3, 0, 0);
    }
}
