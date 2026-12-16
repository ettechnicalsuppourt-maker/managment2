<?php

namespace Tests\Feature;

use App\Models\LectureProduction;
use App\Models\LectureProductionActivity;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ReportDeduplicationAndRollbackTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    /**
     * Tests all 8 Report Deduplication scenarios:
     * 1. Upload a lecture to Vimeo
     * 2. Generate a shift report -> upload appears once
     * 3. Generate the next shift report -> same upload does NOT appear again
     * 4. Lecture is absent from pending/remaining lists
     * 5. New legitimate production activity for the same lecture -> ONLY new activity is reportable
     * 6. Historical saved report remains completely immutable
     */
    public function test_smart_report_deduplication_and_immutable_history(): void
    {
        $nightLead = User::where('username', 'night_lead')->firstOrFail();
        $eveningLead = User::where('username', 'evening_lead')->firstOrFail();

        // Night Shift submits 2 lectures (1 will be uploaded, 1 stays pending)
        $this->actingAs($nightLead, 'sanctum')->postJson('/api/mxc/lectures/import', [
            'operational_date' => '2026-12-15',
            'submit_to_production' => true,
            'lectures' => [
                [
                    'course_name' => 'PMP',
                    'course_identifier' => '595',
                    'lecture_number' => 'محاضرة رقم 4',
                    'instructor_name' => 'عمرو طلعت',
                    'lecture_date' => '2026-12-15',
                ],
                [
                    'course_name' => 'CMRP',
                    'course_identifier' => '81',
                    'lecture_number' => 'محاضرة رقم 7',
                    'instructor_name' => 'د. ياسر شعبان',
                    'lecture_date' => '2026-12-15',
                ],
            ],
        ])->assertCreated();

        $productions = LectureProduction::orderBy('id')->get();
        $pmpProd = $productions[0];

        // 1. Evening Shift claims and uploads PMP 595 to Vimeo
        $this->actingAs($eveningLead, 'sanctum')
            ->postJson('/api/production/claim', ['production_ids' => [$pmpProd->id]])
            ->assertOk();

        $this->actingAs($eveningLead, 'sanctum')
            ->postJson("/api/production/{$pmpProd->id}/vimeo", [
                'vimeo_url' => 'https://vimeo.com/777000111',
            ])
            ->assertOk();

        // 2 & 3. Generate first Evening Shift report -> upload appears ONCE and PMP 595 is NOT in remaining list
        $report1Res = $this->actingAs($eveningLead, 'sanctum')
            ->postJson('/api/reports', [
                'report_date' => '2026-12-15',
                'include_pending' => false,
                'channel' => 'saved',
            ])
            ->assertCreated();

        $report1Id = $report1Res->json('report.id');
        $report1Text = (string) $report1Res->json('report.report_content');

        $this->assertStringContainsString('المحاضرات التي تم رفعها على Vimeo:', $report1Text);
        $this->assertStringContainsString('https://vimeo.com/777000111', $report1Text);
        // CMRP 81 is still pending, PMP 595 must NOT appear in remaining section
        $remainingPart1 = explode('المحاضرات المتبقية للشيفت التالي:', $report1Text)[1] ?? '';
        $this->assertStringContainsString('CMRP 81', $remainingPart1);
        $this->assertStringNotContainsString('PMP 595', $remainingPart1);

        // 4 & 5. Even after Admin unlocks the shift and a second report is generated, same upload MUST NOT appear again!
        $admin = User::where('username', 'admin')->firstOrFail();
        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/admin/shifts/{$eveningLead->assigned_shift_id}/unlock", [
                'operational_date' => '2026-12-15',
            ])
            ->assertOk();

        $report2Res = $this->actingAs($eveningLead, 'sanctum')
            ->postJson('/api/reports', [
                'report_date' => '2026-12-15',
                'include_pending' => false,
                'channel' => 'saved',
            ])
            ->assertCreated();

        $report2Text = (string) $report2Res->json('report.report_content');
        $this->assertStringNotContainsString('https://vimeo.com/777000111', $report2Text);
        $this->assertStringNotContainsString('PMP 595', $report2Text);

        // 6. Night Shift report also excludes uploaded PMP 595 from remaining work
        $nightReportRes = $this->actingAs($nightLead, 'sanctum')
            ->postJson('/api/reports', [
                'report_date' => '2026-12-16',
                'include_pending' => false,
                'channel' => 'saved',
            ])
            ->assertCreated();
        $nightText = (string) $nightReportRes->json('report.report_content');
        $this->assertStringContainsString('CMRP 81', $nightText);
        $this->assertStringNotContainsString('PMP 595', $nightText);

        // 7 & 8. New legitimate Vimeo upload activity on today's operational day -> ONLY the new activity is reportable
        $todayDate = now()->toDateString();
        $this->actingAs($eveningLead, 'sanctum')
            ->postJson("/api/production/{$pmpProd->id}/vimeo", [
                'vimeo_url' => 'https://vimeo.com/777000222',
                'production_notes' => 'تم رفع نسخة محدثة بصوت محسّن',
                'operational_date' => $todayDate,
            ])
            ->assertOk();

        $report3Res = $this->actingAs($eveningLead, 'sanctum')
            ->postJson('/api/reports', [
                'report_date' => $todayDate,
                'include_pending' => false,
                'channel' => 'saved',
            ])
            ->assertCreated();

        $report3Text = (string) $report3Res->json('report.report_content');
        $this->assertStringContainsString('https://vimeo.com/777000222', $report3Text);
        $this->assertStringNotContainsString('https://vimeo.com/777000111', $report3Text);

        // First historical report remains 100% immutable
        $reopened1 = $this->actingAs($eveningLead, 'sanctum')
            ->getJson("/api/reports/{$report1Id}")
            ->assertOk();
        $this->assertSame($report1Text, $reopened1->json('report.report_content'));
    }

    /**
     * Tests all 8 Undo / Rollback scenarios:
     * 1. Claim and undo claim
     * 2. Change status and undo change
     * 3. Enter incorrect Vimeo URL and undo (restores previous state & reintroduces into queue)
     * 4. Mark completed and undo completion
     * 5. Unauthorized rollback blocked (403) + Admin allowed
     * 6. Dependent later actions block earlier rollback (409)
     * 7. Original audit history preserved intact + rollback event appended
     * 8. Previously saved shift reports remain completely unchanged
     */
    public function test_undo_rollback_rules_permissions_dependent_checks_and_audit_integrity(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        $nightLead = User::where('username', 'night_lead')->firstOrFail();
        $eveningLead = User::where('username', 'evening_lead')->firstOrFail();

        $this->actingAs($nightLead, 'sanctum')->postJson('/api/mxc/lectures/import', [
            'operational_date' => '2026-12-15',
            'submit_to_production' => true,
            'lectures' => [[
                'course_name' => 'SIGMA',
                'course_identifier' => '66',
                'lecture_number' => 'آخر محاضرة',
                'instructor_name' => 'م محمد أبو نوارج',
                'lecture_date' => '2026-12-15',
            ]],
        ])->assertCreated();

        $prod = LectureProduction::firstOrFail();

        // 1. Claim a lecture and undo the claim
        $this->actingAs($eveningLead, 'sanctum')
            ->postJson('/api/production/claim', ['production_ids' => [$prod->id]])
            ->assertOk();

        $claimAct = LectureProductionActivity::where('lecture_production_id', $prod->id)
            ->where('action', LectureProductionActivity::ACTION_STARTED)
            ->latest('id')
            ->firstOrFail();

        // 5a. Unauthorized user (nightLead) cannot undo eveningLead's action
        $this->actingAs($nightLead, 'sanctum')
            ->postJson("/api/production/{$prod->id}/activity/{$claimAct->id}/undo", [
                'reason' => 'unauthorized attempt',
            ])
            ->assertStatus(403);

        // Evening lead undoes their own accidental claim
        $this->actingAs($eveningLead, 'sanctum')
            ->postJson("/api/production/{$prod->id}/activity/{$claimAct->id}/undo", [
                'reason' => 'تم اختيار المحاضرة بالخطأ',
            ])
            ->assertOk()
            ->assertJsonPath('item.status', LectureProduction::STATUS_PENDING)
            ->assertJsonPath('item.assigned_to_user_id', null);

        // Original claim activity is STILL in DB (never deleted!) and marked reversed
        $claimAct->refresh();
        $this->assertNotNull($claimAct->reversed_at);
        $this->assertSame($eveningLead->id, $claimAct->reversed_by_user_id);

        // 2. Claim again, change status to needs_attention, and undo status change
        $this->actingAs($eveningLead, 'sanctum')
            ->postJson('/api/production/claim', ['production_ids' => [$prod->id]])
            ->assertOk();

        $claim2Act = LectureProductionActivity::where('lecture_production_id', $prod->id)
            ->where('action', LectureProductionActivity::ACTION_STARTED)
            ->latest('id')
            ->firstOrFail();

        $this->actingAs($eveningLead, 'sanctum')
            ->patchJson("/api/production/{$prod->id}/status", [
                'status' => LectureProduction::STATUS_NEEDS_ATTENTION,
                'production_notes' => 'اختبار متابعة بالخطأ',
            ])
            ->assertOk();

        // 6. Dependent check: cannot undo claim2Act while later status_changed action exists (409)
        $this->actingAs($eveningLead, 'sanctum')
            ->postJson("/api/production/{$prod->id}/activity/{$claim2Act->id}/undo")
            ->assertStatus(409);

        // Undo the latest status_changed action -> restores in_progress
        $statusAct = LectureProductionActivity::where('lecture_production_id', $prod->id)
            ->where('action', LectureProductionActivity::ACTION_STATUS_CHANGED)
            ->latest('id')
            ->firstOrFail();

        $this->actingAs($eveningLead, 'sanctum')
            ->postJson("/api/production/{$prod->id}/activity/{$statusAct->id}/undo")
            ->assertOk()
            ->assertJsonPath('item.status', LectureProduction::STATUS_IN_PROGRESS);

        // 3. Enter an incorrect Vimeo URL, save a shift report, then undo the incorrect Vimeo upload
        $this->actingAs($eveningLead, 'sanctum')
            ->postJson("/api/production/{$prod->id}/vimeo", [
                'vimeo_url' => 'https://vimeo.com/111111111',
            ])
            ->assertOk();

        $savedReportRes = $this->actingAs($eveningLead, 'sanctum')
            ->postJson('/api/reports', [
                'report_date' => '2026-12-15',
                'include_pending' => false,
                'channel' => 'saved',
            ])
            ->assertCreated();
        $savedReportId = $savedReportRes->json('report.id');
        $savedReportContent = $savedReportRes->json('report.report_content');

        $wrongVimeoAct = LectureProductionActivity::where('lecture_production_id', $prod->id)
            ->where('action', LectureProductionActivity::ACTION_UPLOADED_VIMEO)
            ->latest('id')
            ->firstOrFail();

        // Shift is locked after saving report -> direct undo by employee is blocked (423) until Admin unlocks
        $this->actingAs($eveningLead, 'sanctum')
            ->postJson("/api/production/{$prod->id}/activity/{$wrongVimeoAct->id}/undo", [
                'reason' => 'رابط Vimeo خاطئ',
            ])
            ->assertStatus(423);

        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/admin/shifts/{$eveningLead->assigned_shift_id}/unlock", [
                'operational_date' => '2026-12-15',
            ])
            ->assertOk();

        $this->actingAs($eveningLead, 'sanctum')
            ->postJson("/api/production/{$prod->id}/activity/{$wrongVimeoAct->id}/undo", [
                'reason' => 'رابط Vimeo خاطئ',
            ])
            ->assertOk()
            ->assertJsonPath('item.status', LectureProduction::STATUS_IN_PROGRESS)
            ->assertJsonPath('item.vimeo_url', '');

        // 8. Previous saved report remains 100% unchanged after rollback!
        $this->actingAs($eveningLead, 'sanctum')
            ->getJson("/api/reports/{$savedReportId}")
            ->assertOk()
            ->assertJsonPath('report.report_content', $savedReportContent);

        // 4. Upload correct Vimeo URL, mark completed, and undo completion (Admin or completing employee)
        $this->actingAs($eveningLead, 'sanctum')
            ->postJson("/api/production/{$prod->id}/vimeo", [
                'vimeo_url' => 'https://vimeo.com/222222222',
            ])
            ->assertOk();

        $this->actingAs($eveningLead, 'sanctum')
            ->patchJson("/api/production/{$prod->id}/status", [
                'status' => LectureProduction::STATUS_COMPLETED,
            ])
            ->assertOk();

        $completedAct = LectureProductionActivity::where('lecture_production_id', $prod->id)
            ->where('action', LectureProductionActivity::ACTION_COMPLETED)
            ->latest('id')
            ->firstOrFail();

        // Admin can undo completion cleanly
        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/production/{$prod->id}/activity/{$completedAct->id}/undo", [
                'reason' => 'مراجعة إضافية مطلوبة من المدير',
            ])
            ->assertOk()
            ->assertJsonPath('item.status', LectureProduction::STATUS_UPLOADED_TO_VIMEO);

        // 7. Complete audit history preserved intact with all rollback events recorded
        $historyRes = $this->actingAs($admin, 'sanctum')
            ->getJson("/api/production/{$prod->id}/activity")
            ->assertOk();

        $rollbackEvents = collect($historyRes->json('activities'))->where('action', 'rollback')->count();
        $this->assertSame(4, $rollbackEvents);
    }
}
