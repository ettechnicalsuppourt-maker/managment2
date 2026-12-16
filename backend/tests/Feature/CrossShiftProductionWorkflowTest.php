<?php

namespace Tests\Feature;

use App\Models\Lecture;
use App\Models\LectureProduction;
use App\Models\Shift;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CrossShiftProductionWorkflowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    /**
     * Full Three-Shift Workflow Test: Scenarios A, B, C, and D across operational days.
     */
    public function test_full_three_shift_production_workflow_scenarios_a_to_d(): void
    {
        $nightLead = User::where('username', 'night_lead')->firstOrFail();
        $eveningLead = User::where('username', 'evening_lead')->firstOrFail();

        // Build all 17 realistic MXC lectures
        $seventeenLectures = [];
        for ($i = 1; $i <= 17; $i++) {
            $seventeenLectures[] = [
                'course_name' => "Course {$i}",
                'course_identifier' => (string) (100 + $i),
                'badge_number' => ($i % 10) + 1,
                'lecture_number' => "محاضرة رقم {$i}",
                'instructor_name' => "محاضر {$i}",
                'delivery_mode' => 'Online',
                'start_time' => '06:00 PM',
                'end_time' => '09:00 PM',
                'session_status' => 'مباشرة',
                'lecture_date' => '2026-12-15',
                'source_image' => 'mxc_17_cards.png',
                'confidence_score' => 98,
                'uncertain_fields' => [],
                'review_status' => 'confirmed',
            ];
        }

        // =========================================================================
        // SCENARIO A: Night Shift imports & submits all 17 confirmed lectures
        // =========================================================================
        $importRes = $this->actingAs($nightLead, 'sanctum')
            ->postJson('/api/mxc/lectures/import', [
                'operational_date' => '2026-12-15',
                'total_detected_cards' => 17,
                'failed_extractions' => 0,
                'submit_to_production' => true,
                'lectures' => $seventeenLectures,
            ]);

        $importRes->assertCreated()
            ->assertJsonPath('summary.successfully_imported', 17)
            ->assertJsonPath('summary.submitted_to_production', 17);

        $this->assertDatabaseCount('lectures', 17);
        $this->assertDatabaseCount('lecture_production', 17);

        // Verify duplicate submission is prevented
        $allLectureIds = Lecture::pluck('id')->all();
        $dupSubmitRes = $this->actingAs($nightLead, 'sanctum')
            ->postJson('/api/production/submit', [
                'lecture_ids' => $allLectureIds,
            ]);
        $dupSubmitRes->assertCreated()
            ->assertJsonPath('submitted_count', 0)
            ->assertJsonPath('duplicate_count', 17);

        // Evening Shift logs in and sees all 17 pending lectures
        $eveningQueueRes = $this->actingAs($eveningLead, 'sanctum')
            ->getJson('/api/production/queue')
            ->assertOk()
            ->assertJsonPath('counts.total', 17)
            ->assertJsonPath('counts.pending', 17);

        $productionIds = collect($eveningQueueRes->json('items'))->pluck('id')->all();
        $this->assertCount(17, $productionIds);

        // =========================================================================
        // SCENARIO B: Evening Shift claims 7, uploads 5 to Vimeo, leaves 2 in_progress & 10 pending
        // =========================================================================
        $sevenIds = array_slice($productionIds, 0, 7);
        $this->actingAs($eveningLead, 'sanctum')
            ->postJson('/api/production/claim', [
                'production_ids' => $sevenIds,
            ])
            ->assertOk()
            ->assertJsonCount(7, 'claimed');

        // Upload 5 of the 7 to Vimeo
        $fiveVimeoIds = array_slice($sevenIds, 0, 5);
        foreach ($fiveVimeoIds as $idx => $prodId) {
            $videoId = 90000100 + $idx;
            $this->actingAs($eveningLead, 'sanctum')
                ->postJson("/api/production/{$prodId}/vimeo", [
                    'vimeo_url' => "https://vimeo.com/{$videoId}",
                    'production_notes' => 'تم المونتاج والرفع بنجاح',
                ])
                ->assertOk()
                ->assertJsonPath('item.status', LectureProduction::STATUS_UPLOADED_TO_VIMEO)
                ->assertJsonPath('item.vimeo_video_id', (string) $videoId);
        }

        // Save Evening Shift handover
        $this->actingAs($eveningLead, 'sanctum')
            ->postJson('/api/production/handover', [
                'operational_date' => '2026-12-15',
                'notes' => 'تم رفع 5 محاضرات وتبقى 2 جاري العمل عليهما و10 قيد الانتظار.',
            ])
            ->assertCreated()
            ->assertJsonPath('handover.summary_snapshot.total_uploaded_to_vimeo', 5)
            ->assertJsonPath('handover.summary_snapshot.total_in_progress', 2)
            ->assertJsonPath('handover.summary_snapshot.total_pending', 10);

        // Generate Evening Shift WhatsApp report and verify all 3 production sections
        $eveningReportRes = $this->actingAs($eveningLead, 'sanctum')
            ->postJson('/api/reports', [
                'report_date' => '2026-12-15',
                'include_pending' => false,
                'channel' => 'saved',
            ])
            ->assertCreated();

        $eveningReportContent = (string) $eveningReportRes->json('report.report_content');
        $this->assertStringContainsString('المحاضرات التي تم العمل عليها:', $eveningReportContent);
        $this->assertStringContainsString('المحاضرات التي تم رفعها على Vimeo:', $eveningReportContent);
        $this->assertStringContainsString('https://vimeo.com/90000100', $eveningReportContent);
        $this->assertStringContainsString('المحاضرات المتبقية للشيفت التالي:', $eveningReportContent);

        // =========================================================================
        // SCENARIO C: Next Night Shift logs in (next operational date 2026-12-16)
        // =========================================================================
        $nextNightQueue = $this->actingAs($nightLead, 'sanctum')
            ->getJson('/api/production/queue')
            ->assertOk()
            ->assertJsonPath('counts.total', 17)
            ->assertJsonPath('counts.pending', 10)
            ->assertJsonPath('counts.in_progress', 2)
            ->assertJsonPath('counts.uploaded_to_vimeo', 5)
            ->assertJsonPath('counts.unfinished', 12);

        // Previous Evening Shift handover is visible to incoming Night Shift
        $this->assertSame(
            'تم رفع 5 محاضرات وتبقى 2 جاري العمل عليهما و10 قيد الانتظار.',
            $nextNightQueue->json('previous_handover.notes')
        );

        // =========================================================================
        // SCENARIO D: Next Night Shift continues & completes 4 more lectures (2 in_progress + 2 pending)
        // =========================================================================
        $twoInProgressIds = array_slice($sevenIds, 5, 2);
        $twoPendingIds = array_slice($productionIds, 7, 2);
        $fourToFinish = array_merge($twoInProgressIds, $twoPendingIds);

        // Night Shift claims & continues the 4 unfinished lectures (including the 2 Evening Shift in_progress ones!)
        $this->actingAs($nightLead, 'sanctum')
            ->postJson('/api/production/claim', [
                'production_ids' => $fourToFinish,
            ])
            ->assertOk()
            ->assertJsonCount(4, 'claimed');

        foreach ($fourToFinish as $idx => $prodId) {
            $videoId = 90000200 + $idx;
            $this->actingAs($nightLead, 'sanctum')
                ->postJson("/api/production/{$prodId}/vimeo", [
                    'vimeo_url' => "https://vimeo.com/{$videoId}",
                ])
                ->assertOk();

            $this->actingAs($nightLead, 'sanctum')
                ->patchJson("/api/production/{$prodId}/status", [
                    'status' => LectureProduction::STATUS_COMPLETED,
                ])
                ->assertOk()
                ->assertJsonPath('item.status', LectureProduction::STATUS_COMPLETED);
        }

        // Verify queue state: 4 completed, 5 uploaded_to_vimeo, 8 pending, 0 in_progress
        $this->actingAs($nightLead, 'sanctum')
            ->getJson('/api/production/queue')
            ->assertOk()
            ->assertJsonPath('counts.completed', 4)
            ->assertJsonPath('counts.uploaded_to_vimeo', 5)
            ->assertJsonPath('counts.pending', 8)
            ->assertJsonPath('counts.in_progress', 0)
            ->assertJsonPath('counts.unfinished', 8);

        // Next Night Shift generates its report on today's date (matching uploaded_at/completed_at)
        $todayDate = now()->toDateString();
        $nextNightReportRes = $this->actingAs($nightLead, 'sanctum')
            ->postJson('/api/reports', [
                'report_date' => $todayDate,
                'include_pending' => false,
                'channel' => 'saved',
            ])
            ->assertCreated();

        $nextNightContent = (string) $nextNightReportRes->json('report.report_content');
        $this->assertStringContainsString('المحاضرات التي تم رفعها على Vimeo:', $nextNightContent);
        $this->assertStringContainsString('https://vimeo.com/90000200', $nextNightContent);
        $this->assertStringContainsString('المحاضرات المتبقية من الشيفت السابق:', $nextNightContent);

        // Verify audit activity trail recorded every transition on a completed lecture
        $activityRes = $this->actingAs($nightLead, 'sanctum')
            ->getJson("/api/production/{$fourToFinish[0]}/activity")
            ->assertOk();

        $actions = collect($activityRes->json('activities'))->pluck('action')->all();
        $this->assertContains('submitted', $actions);
        $this->assertContains('started_production', $actions);
        $this->assertContains('continued_by_next_shift', $actions);
        $this->assertContains('uploaded_to_vimeo', $actions);
        $this->assertContains('completed', $actions);
    }

    public function test_permissions_assignment_conflicts_vimeo_validation_and_admin_reassignment(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        $morningLead = User::where('username', 'morning_lead')->firstOrFail();
        $eveningLead = User::where('username', 'evening_lead')->firstOrFail();
        $nightLead = User::where('username', 'night_lead')->firstOrFail();
        $eveningShift = Shift::where('code', 'evening')->firstOrFail();

        // Morning Shift cannot access Lecture Production Queue
        $this->actingAs($morningLead, 'sanctum')
            ->getJson('/api/production/queue')
            ->assertStatus(403);

        // Create a second Evening Shift employee to test same-shift assignment conflict
        $eveningPeer = User::create([
            'name' => 'Evening Editor 2',
            'username' => 'evening_editor_2',
            'email' => 'evening2@engineeringtracks.com',
            'password' => bcrypt('Shift@123'),
            'role' => 'team_leader',
            'assigned_shift_id' => $eveningShift->id,
            'is_active' => true,
        ]);

        // Night Shift imports and submits 1 lecture
        $this->actingAs($nightLead, 'sanctum')
            ->postJson('/api/mxc/lectures/import', [
                'operational_date' => '2026-12-15',
                'submit_to_production' => true,
                'lectures' => [[
                    'course_name' => 'PMP',
                    'course_identifier' => '595',
                    'lecture_number' => 'محاضرة رقم 4',
                    'instructor_name' => 'عمرو طلعت',
                    'lecture_date' => '2026-12-15',
                ]],
            ])->assertCreated();

        $production = LectureProduction::firstOrFail();

        // Evening Lead claims it
        $this->actingAs($eveningLead, 'sanctum')
            ->postJson('/api/production/claim', ['production_ids' => [$production->id]])
            ->assertOk();

        // Same-shift peer MUST be blocked with 409 Conflict
        $this->actingAs($eveningPeer, 'sanctum')
            ->postJson('/api/production/claim', ['production_ids' => [$production->id]])
            ->assertStatus(409)
            ->assertJsonPath('conflicts.0.assigned_to_name', $eveningLead->name);

        // Invalid (non-Vimeo) URL MUST be rejected with 422 when a URL is supplied
        $this->actingAs($eveningLead, 'sanctum')
            ->postJson("/api/production/{$production->id}/vimeo", [
                'vimeo_url' => 'https://youtube.com/watch?v=dQw4w9WgXcQ',
            ])
            ->assertStatus(422);

        // Marking as uploaded to Vimeo WITHOUT any URL or Vimeo ID MUST succeed
        $this->actingAs($eveningLead, 'sanctum')
            ->postJson("/api/production/{$production->id}/vimeo", [
                'production_notes' => 'اترفعت على Vimeo',
            ])
            ->assertOk()
            ->assertJsonPath('item.status', LectureProduction::STATUS_UPLOADED_TO_VIMEO)
            ->assertJsonPath('item.vimeo_url', '')
            ->assertJsonPath('item.vimeo_video_id', '');

        // Admin can explicitly reassign to eveningPeer and export CSV
        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/admin/production/{$production->id}/reassign", [
                'assigned_to_user_id' => $eveningPeer->id,
                'status' => LectureProduction::STATUS_NEEDS_ATTENTION,
                'production_notes' => 'تم التحويل للمونتير الثاني بسبب ضغط العمل',
            ])
            ->assertOk()
            ->assertJsonPath('item.assigned_to_user_id', $eveningPeer->id)
            ->assertJsonPath('item.status', LectureProduction::STATUS_NEEDS_ATTENTION);

        $this->actingAs($admin, 'sanctum')
            ->get('/api/admin/production/export')
            ->assertOk();
    }

    public function test_evening_shift_sees_lectures_by_lecture_date_auto_syncs_unsubmitted_and_reports_other_unfinished_dates(): void
    {
        $nightLead = User::where('username', 'night_lead')->firstOrFail();
        $eveningLead = User::where('username', 'evening_lead')->firstOrFail();

        // 1. Night Shift imports a lecture on operational_date 2026-12-15 WITHOUT submit_to_production,
        //    but its actual lecture_date is 2026-12-16 (today's Evening Shift).
        //    Plus another lecture strictly for 2026-12-15.
        $this->actingAs($nightLead, 'sanctum')
            ->postJson('/api/mxc/lectures/import', [
                'operational_date' => '2026-12-15',
                'submit_to_production' => false,
                'lectures' => [
                    [
                        'course_name' => 'HVAC NextDay',
                        'course_identifier' => '401',
                        'lecture_number' => 'محاضرة رقم 1',
                        'instructor_name' => 'م. أحمد',
                        'lecture_date' => '2026-12-16',
                    ],
                    [
                        'course_name' => 'BIM Yesterday',
                        'course_identifier' => '402',
                        'lecture_number' => 'محاضرة رقم 2',
                        'instructor_name' => 'م. كريم',
                        'lecture_date' => '2026-12-15',
                    ],
                ],
            ])
            ->assertCreated();

        $this->assertDatabaseCount('lecture_production', 0);

        // 2. Evening Shift opens the production queue on 2026-12-16:
        //    - "HVAC NextDay" (lecture_date=2026-12-16) is auto-synced and visible immediately!
        //    - "BIM Yesterday" (2026-12-15) does NOT leak into 2026-12-16's list,
        //      and is reported via other_dates_unfinished_count = 1.
        $res = $this->actingAs($eveningLead, 'sanctum')
            ->getJson('/api/production/queue?operational_date=2026-12-16')
            ->assertOk()
            ->assertJsonPath('counts.total', 1)
            ->assertJsonPath('counts.pending', 1)
            ->assertJsonPath('items.0.course_name', 'HVAC NextDay')
            ->assertJsonPath('other_dates_unfinished_count', 1)
            ->assertJsonPath('other_unfinished_dates.0', '2026-12-15');

        $prodId = $res->json('items.0.id');

        // 3. Evening Shift can immediately mark it as editing and generate its 2026-12-16 report
        $this->actingAs($eveningLead, 'sanctum')
            ->patchJson("/api/production/{$prodId}/status", [
                'status' => LectureProduction::STATUS_EDITING,
            ])
            ->assertOk();

        $reportContent = (string) $this->actingAs($eveningLead, 'sanctum')
            ->postJson('/api/reports', [
                'report_date' => '2026-12-16',
                'include_pending' => false,
                'channel' => 'saved',
            ])
            ->assertCreated()
            ->json('report.report_content');

        $this->assertStringContainsString('HVAC NextDay 401', $reportContent);
        $this->assertStringNotContainsString('BIM Yesterday 402', $reportContent);
    }
}
