<?php

namespace Tests\Feature;

use App\Models\Lecture;
use App\Models\LectureProduction;
use App\Models\LectureProductionActivity;
use App\Models\MxcCleanupLog;
use App\Models\MxcScreenshotUpload;
use App\Models\Shift;
use App\Models\ShiftReport;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class MxcScreenshotRetentionCleanupTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        Storage::fake('local');
    }

    /**
     * Verifies all 9 required retention & safety scenarios in one comprehensive suite:
     * 1. >7 days + confirmed imported lectures -> DELETE physical file
     * 2. <7 days -> KEEP
     * 3. Incomplete extraction -> KEEP
     * 4. Failed import (no confirmed lectures) -> KEEP
     * 5. Pending review -> KEEP
     * 6. Deleted screenshot DB record + metadata -> KEEP (marked deleted_by_retention_policy)
     * 7. Lecture records -> PRESERVE
     * 8. Shift reports -> PRESERVE
     * 9. Vimeo URLs and production history -> PRESERVE
     */
    public function test_weekly_retention_cleanup_enforces_all_safety_rules_and_preserves_all_data(): void
    {
        config(['mxc.storage.retention_days' => 7]);

        $admin = User::where('username', 'admin')->firstOrFail();
        $nightLead = User::where('username', 'night_lead')->firstOrFail();
        $eveningLead = User::where('username', 'evening_lead')->firstOrFail();
        $nightShift = Shift::where('code', 'night')->firstOrFail();

        $makeUpload = function (string $filename, string $status, int $daysAgo, ?string $error = null) use ($nightLead, $nightShift): MxcScreenshotUpload {
            $path = "mxc-screenshots/2026-12-01/{$filename}";
            $content = str_repeat('X', 2048);
            Storage::disk('local')->put($path, $content);

            $upload = MxcScreenshotUpload::create([
                'user_id' => $nightLead->id,
                'shift_id' => $nightShift->id,
                'operational_date' => now()->subDays($daysAgo)->toDateString(),
                'original_filename' => $filename,
                'stored_path' => $path,
                'disk' => 'local',
                'mime_type' => 'image/png',
                'file_size' => strlen($content),
                'sha256_hash' => hash('sha256', $content.$filename),
                'detected_cards_count' => 1,
                'extraction_provider' => 'gemini:gemini-3.5-flash-lite',
                'extraction_status' => $status,
                'extraction_error' => $error,
                'expires_at' => now()->subDays($daysAgo)->addDays(7),
            ]);
            $upload->created_at = now()->subDays($daysAgo);
            $upload->save();

            return $upload;
        };

        // Scenario 1: Older than 7 days + confirmed lecture + Vimeo URL + production history + shift report -> MUST DELETE FILE ONLY
        $eligibleUpload = $makeUpload('eligible_old.png', MxcScreenshotUpload::STATUS_PROCESSED, 10);
        $eligibleLecture = Lecture::create([
            'course_name' => 'PMP',
            'course_identifier' => '595',
            'badge_number' => 4,
            'lecture_number' => 'محاضرة رقم 4',
            'instructor_name' => 'عمرو طلعت',
            'operational_date' => now()->subDays(10)->toDateString(),
            'imported_by_user_id' => $nightLead->id,
            'shift_id' => $nightShift->id,
            'screenshot_upload_id' => $eligibleUpload->id,
            'source_image' => 'eligible_old.png',
            'imported_at' => now()->subDays(10),
            'review_status' => Lecture::REVIEW_CONFIRMED,
            'fingerprint' => hash('sha256', 'eligible-pmp-595'),
        ]);
        $production = LectureProduction::create([
            'lecture_id' => $eligibleLecture->id,
            'operational_date' => now()->subDays(10)->toDateString(),
            'source_shift_id' => $nightShift->id,
            'status' => LectureProduction::STATUS_UPLOADED_TO_VIMEO,
            'submitted_by_user_id' => $nightLead->id,
            'submitted_at' => now()->subDays(10),
            'assigned_to_user_id' => $eveningLead->id,
            'uploaded_by_user_id' => $eveningLead->id,
            'vimeo_url' => 'https://vimeo.com/987654321',
            'vimeo_video_id' => '987654321',
            'uploaded_at' => now()->subDays(9),
        ]);
        $activity = LectureProductionActivity::create([
            'lecture_production_id' => $production->id,
            'user_id' => $eveningLead->id,
            'action' => 'uploaded_to_vimeo',
            'from_status' => 'in_progress',
            'to_status' => 'uploaded_to_vimeo',
            'vimeo_url' => 'https://vimeo.com/987654321',
            'created_at' => now()->subDays(9),
        ]);
        $report = ShiftReport::create([
            'user_id' => $nightLead->id,
            'shift_id' => $nightShift->id,
            'report_date' => now()->subDays(10)->toDateString(),
            'completed_tasks' => [],
            'pending_tasks' => [],
            'imported_lectures' => [['course_name' => 'PMP', 'course_identifier' => '595']],
            'imported_lectures_count' => 1,
            'report_content' => 'تقرير محفوظ مع PMP 595',
        ]);

        // Scenario 2: Newer than 7 days -> MUST KEEP
        $recentUpload = $makeUpload('recent_3days.png', MxcScreenshotUpload::STATUS_PROCESSED, 3);
        Lecture::create([
            'course_name' => 'CMRP',
            'course_identifier' => '81',
            'operational_date' => now()->subDays(3)->toDateString(),
            'imported_by_user_id' => $nightLead->id,
            'shift_id' => $nightShift->id,
            'screenshot_upload_id' => $recentUpload->id,
            'source_image' => 'recent_3days.png',
            'imported_at' => now()->subDays(3),
            'review_status' => Lecture::REVIEW_CONFIRMED,
            'fingerprint' => hash('sha256', 'recent-cmrp-81'),
        ]);

        // Scenario 3: Incomplete extraction -> MUST KEEP
        $incompleteUpload = $makeUpload('incomplete_old.png', MxcScreenshotUpload::STATUS_PENDING, 12);

        // Scenario 4: Failed extraction / failed import (0 confirmed lectures) -> MUST KEEP
        $failedExtractionUpload = $makeUpload('failed_extract.png', MxcScreenshotUpload::STATUS_FAILED, 12, 'Timeout');
        $unimportedUpload = $makeUpload('unimported_old.png', MxcScreenshotUpload::STATUS_PROCESSED, 12);

        // Scenario 5: Pending manual review -> MUST KEEP
        $pendingReviewUpload = $makeUpload('pending_review.png', MxcScreenshotUpload::STATUS_PROCESSED, 12);
        Lecture::create([
            'course_name' => 'SIGMA',
            'course_identifier' => '66',
            'operational_date' => now()->subDays(12)->toDateString(),
            'imported_by_user_id' => $nightLead->id,
            'shift_id' => $nightShift->id,
            'screenshot_upload_id' => $pendingReviewUpload->id,
            'source_image' => 'pending_review.png',
            'imported_at' => now()->subDays(12),
            'review_status' => 'needs_review',
            'fingerprint' => hash('sha256', 'pending-sigma-66'),
        ]);

        // Non-admin cannot access storage management
        $this->actingAs($nightLead, 'sanctum')
            ->getJson('/api/admin/storage/mxc-screenshots')
            ->assertStatus(403);

        // Admin checks storage stats BEFORE cleanup
        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/admin/storage/mxc-screenshots')
            ->assertOk()
            ->assertJsonPath('storage.retention_days', 7)
            ->assertJsonPath('storage.total_uploaded', 6)
            ->assertJsonPath('storage.scheduled_for_deletion', 1)
            ->assertJsonPath('storage.already_deleted', 0);

        // Run scheduled Artisan cleanup command
        $this->artisan('mxc:prune-screenshots --source=scheduled')
            ->assertExitCode(0);

        // 1. Eligible file deleted from disk
        $this->assertFalse(Storage::disk('local')->exists($eligibleUpload->stored_path));

        // 2, 3, 4, 5. All protected files KEPT on disk
        $this->assertTrue(Storage::disk('local')->exists($recentUpload->stored_path));
        $this->assertTrue(Storage::disk('local')->exists($incompleteUpload->stored_path));
        $this->assertTrue(Storage::disk('local')->exists($failedExtractionUpload->stored_path));
        $this->assertTrue(Storage::disk('local')->exists($unimportedUpload->stored_path));
        $this->assertTrue(Storage::disk('local')->exists($pendingReviewUpload->stored_path));

        // 6. Deleted screenshot DB record KEPT with full audit metadata + deleted_by_retention_policy
        $refreshedUpload = $eligibleUpload->fresh();
        $this->assertNotNull($refreshedUpload);
        $this->assertSame(MxcScreenshotUpload::STATUS_DELETED_BY_RETENTION, $refreshedUpload->extraction_status);
        $this->assertNotNull($refreshedUpload->file_deleted_at);
        $this->assertSame('eligible_old.png', $refreshedUpload->original_filename);
        $this->assertSame($eligibleUpload->sha256_hash, $refreshedUpload->sha256_hash);
        $this->assertSame('gemini:gemini-3.5-flash-lite', $refreshedUpload->extraction_provider);

        // 7. Lecture record PRESERVED
        $this->assertDatabaseHas('lectures', [
            'id' => $eligibleLecture->id,
            'course_name' => 'PMP',
            'screenshot_upload_id' => $eligibleUpload->id,
        ]);

        // 8. Shift report PRESERVED
        $this->assertDatabaseHas('shift_reports', [
            'id' => $report->id,
            'report_content' => 'تقرير محفوظ مع PMP 595',
        ]);

        // 9. Vimeo URL & Production History PRESERVED
        $this->assertDatabaseHas('lecture_production', [
            'id' => $production->id,
            'vimeo_url' => 'https://vimeo.com/987654321',
            'status' => LectureProduction::STATUS_UPLOADED_TO_VIMEO,
        ]);
        $this->assertDatabaseHas('lecture_production_activity', [
            'id' => $activity->id,
            'action' => 'uploaded_to_vimeo',
        ]);

        // Cleanup log recorded with exact metrics & skip reasons
        $log = MxcCleanupLog::latest('id')->firstOrFail();
        $this->assertSame('scheduled', $log->trigger_source);
        $this->assertSame(7, $log->retention_days);
        $this->assertSame(6, $log->files_scanned);
        $this->assertSame(1, $log->files_deleted);
        $this->assertSame(2048, $log->bytes_recovered);
        $this->assertSame(5, $log->files_skipped);
        $this->assertSame(1, $log->skipped_reasons['within_retention_period']);
        $this->assertSame(2, $log->skipped_reasons['incomplete_or_failed_extraction']);
        $this->assertSame(1, $log->skipped_reasons['no_confirmed_lectures_imported']);
        $this->assertSame(1, $log->skipped_reasons['pending_manual_review']);

        // Admin manual "Run Cleanup Now" endpoint works and logs manual execution
        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/admin/storage/mxc-screenshots/cleanup')
            ->assertOk()
            ->assertJsonPath('cleanup_log.trigger_source', 'manual')
            ->assertJsonPath('cleanup_log.files_deleted', 0)
            ->assertJsonPath('storage.already_deleted', 1);
    }
}
