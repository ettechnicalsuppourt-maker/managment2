<?php

namespace Tests\Feature;

use App\Models\Lecture;
use App\Models\LectureProduction;
use App\Models\LectureZoomAssignment;
use App\Models\Shift;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MajorWorkflowRefinementTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    /**
     * Scenarios A & B:
     * - Evening Shift selects ONLY 3 of 17 lectures (2 Editing, 1 Vimeo).
     *   Report must show 1 under Vimeo, 2 under Editing, 0 of the other 14 in work section, 0 duplicates.
     * - Overnight Shift receives the 2 Editing lectures, uploads 1 to Vimeo, leaves 1 in Editing,
     *   imports 5 new MXC lectures, and generates its report without duplicating the previous Vimeo upload.
     */
    public function test_scenarios_a_and_b_activity_based_evening_and_overnight_workflow(): void
    {
        $nightLead = User::where('username', 'night_lead')->firstOrFail();
        $eveningLead = User::where('username', 'evening_lead')->firstOrFail();

        // Seed 17 MXC lectures into the shared production queue
        $seventeen = [];
        for ($i = 1; $i <= 17; $i++) {
            $seventeen[] = [
                'course_name' => "CourseAlpha{$i}",
                'course_identifier' => (string) (200 + $i),
                'lecture_number' => "Lecture {$i}",
                'instructor_name' => "Instructor {$i}",
                'lecture_date' => '2026-12-15',
                'start_time' => '06:00 PM',
                'end_time' => '09:00 PM',
                'review_status' => 'confirmed',
            ];
        }

        $this->actingAs($nightLead, 'sanctum')
            ->postJson('/api/mxc/lectures/import', [
                'operational_date' => '2026-12-15',
                'submit_to_production' => true,
                'lectures' => $seventeen,
            ])
            ->assertCreated();

        $allProds = LectureProduction::orderBy('id')->get();
        $this->assertCount(17, $allProds);

        // =====================================================================
        // SCENARIO A – Evening Shift works on ONLY 3 lectures (2 Editing, 1 Vimeo)
        // =====================================================================
        $p1 = $allProds[0]; // CourseAlpha1 -> Vimeo
        $p2 = $allProds[1]; // CourseAlpha2 -> Editing
        $p3 = $allProds[2]; // CourseAlpha3 -> Editing

        $this->actingAs($eveningLead, 'sanctum')
            ->patchJson("/api/production/{$p1->id}/status", ['status' => LectureProduction::STATUS_EDITING])
            ->assertOk();
        $this->actingAs($eveningLead, 'sanctum')
            ->postJson("/api/production/{$p1->id}/vimeo", ['vimeo_url' => 'https://vimeo.com/555000001'])
            ->assertOk();

        $this->actingAs($eveningLead, 'sanctum')
            ->patchJson("/api/production/{$p2->id}/status", ['status' => LectureProduction::STATUS_EDITING])
            ->assertOk();
        $this->actingAs($eveningLead, 'sanctum')
            ->patchJson("/api/production/{$p3->id}/status", ['status' => LectureProduction::STATUS_EDITING])
            ->assertOk();

        $eveningReport = $this->actingAs($eveningLead, 'sanctum')
            ->postJson('/api/reports', [
                'report_date' => '2026-12-15',
                'include_pending' => false,
                'channel' => 'saved',
            ])
            ->assertCreated()
            ->json('report.report_content');

        // Split Evening report sections to verify ZERO duplication & ZERO untouched pending in work section
        $workedSection = explode('المحاضرات التي تم رفعها على Vimeo:', explode('المحاضرات التي تم العمل عليها:', $eveningReport)[1] ?? '')[0] ?? '';
        $vimeoSection = explode('المحاضرات المتبقية للشيفت التالي:', explode('المحاضرات التي تم رفعها على Vimeo:', $eveningReport)[1] ?? '')[0] ?? '';

        // 2 lectures under Editing (worked on)
        $this->assertStringContainsString('CourseAlpha2 202', $workedSection);
        $this->assertStringContainsString('CourseAlpha3 203', $workedSection);
        $this->assertStringContainsString('(مونتاج)', $workedSection);
        // Uploaded CourseAlpha1 MUST NOT appear under Editing/Worked-on
        $this->assertStringNotContainsString('CourseAlpha1 201', $workedSection);
        // Untouched pending lectures (4..17) MUST NOT appear under Worked-on
        $this->assertStringNotContainsString('CourseAlpha4 204', $workedSection);
        $this->assertStringNotContainsString('CourseAlpha17 217', $workedSection);

        // 1 lecture under Vimeo
        $this->assertStringContainsString('CourseAlpha1 201', $vimeoSection);
        $this->assertStringContainsString('https://vimeo.com/555000001', $vimeoSection);
        $this->assertStringNotContainsString('CourseAlpha2 202', $vimeoSection);

        // =====================================================================
        // SCENARIO B – Overnight Shift continues the 2 Editing lectures + imports 5 new MXC lectures
        // =====================================================================
        // Continue both p2 & p3: upload p2 to Vimeo, keep p3 in Editing
        $this->actingAs($nightLead, 'sanctum')
            ->postJson("/api/production/{$p2->id}/vimeo", ['vimeo_url' => 'https://vimeo.com/555000002'])
            ->assertOk();
        $this->actingAs($nightLead, 'sanctum')
            ->patchJson("/api/production/{$p3->id}/status", ['status' => LectureProduction::STATUS_EDITING])
            ->assertOk();

        // Under Strict Daily Closure, importing for a NEW operational date (2026-12-16)
        // while 2026-12-15 still has unfinished lectures MUST be blocked (409).
        $fiveNew = [];
        for ($j = 1; $j <= 5; $j++) {
            $fiveNew[] = [
                'course_name' => "NewMXC{$j}",
                'course_identifier' => (string) (300 + $j),
                'lecture_number' => "Lecture {$j}",
                'instructor_name' => "NewInst {$j}",
                'lecture_date' => '2026-12-15',
                'start_time' => '06:00 PM',
                'end_time' => '09:00 PM',
                'review_status' => 'confirmed',
            ];
        }
        $this->actingAs($nightLead, 'sanctum')
            ->postJson('/api/mxc/lectures/import', [
                'operational_date' => '2026-12-16',
                'submit_to_production' => true,
                'lectures' => $fiveNew,
            ])
            ->assertStatus(409);

        // Importing additional MXC lectures on the SAME active operational date (2026-12-15) succeeds
        $this->actingAs($nightLead, 'sanctum')
            ->postJson('/api/mxc/lectures/import', [
                'operational_date' => '2026-12-15',
                'submit_to_production' => true,
                'lectures' => $fiveNew,
            ])
            ->assertCreated();

        $overnightReport = $this->actingAs($nightLead, 'sanctum')
            ->postJson('/api/reports', [
                'report_date' => '2026-12-15',
                'include_pending' => false,
                'channel' => 'saved',
            ])
            ->assertCreated()
            ->json('report.report_content');

        // 1 previous lecture uploaded to Vimeo by Overnight Shift
        $this->assertStringContainsString('https://vimeo.com/555000002', $overnightReport);
        // Previous Evening Shift Vimeo upload MUST NOT be duplicated
        $this->assertStringNotContainsString('https://vimeo.com/555000001', $overnightReport);
        // 1 previous lecture still under Editing
        $this->assertStringContainsString('CourseAlpha3 203 – Lecture 3 – (مونتاج)', $overnightReport);
        // 17 original + 5 new MXC imports on 2026-12-15 = 22 total imported
        $this->assertStringContainsString('إجمالي المحاضرات التي تمت إضافتها بنجاح: 22', $overnightReport);
        $this->assertStringContainsString('NewMXC5 305', $overnightReport);
    }

    /**
     * Scenario C – Optional Zoom + Max 2 Meetings Per Room + Instructor Notification Tracking.
     */
    public function test_scenario_c_optional_zoom_max_two_per_room_and_instructor_notification(): void
    {
        $nightLead = User::where('username', 'night_lead')->firstOrFail();
        $nightShift = Shift::where('code', 'night')->firstOrFail();

        $makeLec = function (string $name, string $start, string $end) use ($nightLead, $nightShift): Lecture {
            return Lecture::create([
                'course_name' => $name,
                'course_identifier' => '101',
                'lecture_number' => 'Lecture 1',
                'instructor_name' => "د. {$name}",
                'lecture_date' => '2026-12-15',
                'operational_date' => '2026-12-15',
                'start_time' => $start,
                'end_time' => $end,
                'imported_by_user_id' => $nightLead->id,
                'shift_id' => $nightShift->id,
                'imported_at' => now(),
                'review_status' => Lecture::REVIEW_CONFIRMED,
                'fingerprint' => hash('sha256', "{$name}-{$start}"),
            ]);
        };

        // 3 non-overlapping lectures on the same day
        $l1 = $makeLec('CourseOne', '09:00 AM', '11:00 AM');
        $l2 = $makeLec('CourseTwo', '12:00 PM', '02:00 PM');
        $l3 = $makeLec('CourseThree', '03:00 PM', '05:00 PM');
        $lNoZoom = $makeLec('CourseNoZoom', '06:00 PM', '09:00 PM');

        // Assign 2 non-overlapping meetings to Zoom 1 -> both succeed
        $this->actingAs($nightLead, 'sanctum')
            ->postJson("/api/zoom/lectures/{$l1->id}/assign", [
                'zoom_room_number' => 1,
                'meeting_url' => 'https://us06web.zoom.us/j/100000001',
            ])
            ->assertCreated()
            ->assertJsonPath('assignment.notification_state', 'created_not_sent');

        $this->actingAs($nightLead, 'sanctum')
            ->postJson("/api/zoom/lectures/{$l2->id}/assign", [
                'zoom_room_number' => 1,
                'meeting_url' => 'https://us06web.zoom.us/j/100000002',
            ])
            ->assertCreated();

        // Attempt to assign a 3rd meeting to Zoom 1 (even though non-overlapping!) -> MUST BE REJECTED (409)
        $this->actingAs($nightLead, 'sanctum')
            ->postJson("/api/zoom/lectures/{$l3->id}/assign", [
                'zoom_room_number' => 1,
                'meeting_url' => 'https://us06web.zoom.us/j/100000003',
            ])
            ->assertStatus(409)
            ->assertJsonPath('conflict.reason', 'room_capacity_reached');

        // Lecture WITHOUT any Zoom assignment remains valid and can enter production queue & complete Vimeo upload
        $this->actingAs($nightLead, 'sanctum')
            ->postJson('/api/production/submit', ['lecture_ids' => [$lNoZoom->id]])
            ->assertCreated();
        $prodNoZoom = LectureProduction::where('lecture_id', $lNoZoom->id)->firstOrFail();
        $this->actingAs($nightLead, 'sanctum')
            ->postJson("/api/production/{$prodNoZoom->id}/vimeo", ['vimeo_url' => 'https://vimeo.com/888000111'])
            ->assertOk();

        // Mark ONLY l1's Zoom link as sent to instructor
        $a1 = LectureZoomAssignment::where('lecture_id', $l1->id)->firstOrFail();
        $this->actingAs($nightLead, 'sanctum')
            ->postJson("/api/zoom/assignments/{$a1->id}/mark-sent", [
                'instructor_contact' => 'inst1@engineeringtracks.com',
            ])
            ->assertOk()
            ->assertJsonPath('assignment.notification_state', 'sent_to_instructor')
            ->assertJsonPath('assignment.link_sent_to_instructor', true);

        // Verify Overnight report lists ONLY l1 under sent links and l2 under unsent links
        $reportText = (string) $this->actingAs($nightLead, 'sanctum')
            ->postJson('/api/reports', [
                'report_date' => '2026-12-15',
                'include_pending' => false,
                'channel' => 'saved',
            ])
            ->assertCreated()
            ->json('report.report_content');

        $sentPart = explode('*روابط Zoom التي لم يتم إرسالها بعد:*', explode('*روابط Zoom التي تم إرسالها للمحاضرين:*', $reportText)[1] ?? '')[0] ?? '';
        $unsentPart = explode('*محاضرات لم يتم إنشاء Zoom Links لها:*', explode('*روابط Zoom التي لم يتم إرسالها بعد:*', $reportText)[1] ?? '')[0] ?? '';

        $this->assertStringContainsString('CourseOne 101', $sentPart);
        $this->assertStringNotContainsString('CourseTwo 101', $sentPart);
        $this->assertStringContainsString('CourseTwo 101', $unsentPart);
        $this->assertStringNotContainsString('CourseOne 101', $unsentPart);
    }

    /**
     * Scenario D – Morning Shift receives Overnight handover & reports ONLY its own work.
     */
    public function test_scenario_d_morning_shift_receives_handover_and_reports_only_own_work(): void
    {
        $nightLead = User::where('username', 'night_lead')->firstOrFail();
        $morningLead = User::where('username', 'morning_lead')->firstOrFail();
        $morningShift = Shift::where('code', 'morning')->firstOrFail();

        // Overnight Shift completes a task and saves a handover
        $nightTask = Shift::where('code', 'night')->firstOrFail()->activeTasks()->firstOrFail();
        $this->actingAs($nightLead, 'sanctum')
            ->postJson("/api/tasks/{$nightTask->id}/toggle", [
                'is_completed' => true,
                'completion_date' => '2026-12-15',
            ])
            ->assertOk();

        $this->actingAs($nightLead, 'sanctum')
            ->postJson('/api/production/handover', [
                'operational_date' => '2026-12-15',
                'notes' => 'تم رفع 5 محاضرات وتجهيز روابط Zoom للمراجعة الصباحية.',
            ])
            ->assertCreated();

        // Morning Shift receives the Overnight handover (read-only 200 OK)
        $this->actingAs($morningLead, 'sanctum')
            ->getJson('/api/production/handover?operational_date=2026-12-15')
            ->assertOk()
            ->assertJsonPath('latest_handover.notes', 'تم رفع 5 محاضرات وتجهيز روابط Zoom للمراجعة الصباحية.');

        // Morning Shift performs its own standard task + manual activity
        $morningTask = $morningShift->activeTasks()->firstOrFail();
        $this->actingAs($morningLead, 'sanctum')
            ->postJson("/api/tasks/{$morningTask->id}/toggle", [
                'is_completed' => true,
                'completion_date' => '2026-12-15',
            ])
            ->assertOk();

        $this->actingAs($morningLead, 'sanctum')
            ->postJson('/api/shift-activities', [
                'activity_date' => '2026-12-15',
                'description' => 'تم إنشاء لينك Google Drive لكورس PMP 595 ومتابعة جروب Launch مع م. حاتم',
                'category' => 'auto',
                'status' => 'completed',
            ])
            ->assertCreated();

        // Morning Shift report contains ONLY Morning Shift's own work (never duplicates Overnight task!)
        $morningReport = (string) $this->actingAs($morningLead, 'sanctum')
            ->postJson('/api/reports', [
                'report_date' => '2026-12-15',
                'include_pending' => false,
                'channel' => 'saved',
            ])
            ->assertCreated()
            ->json('report.report_content');

        $this->assertStringContainsString($morningTask->title, $morningReport);
        $this->assertStringContainsString('Google Drive', $morningReport);
        $this->assertStringNotContainsString($nightTask->title, $morningReport);
    }
}
