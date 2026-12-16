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

class ShiftLockAndAutoHandoverTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    public function test_saving_report_locks_shift_blocks_all_edits_and_auto_sends_handover_to_next_shift(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        $morningLead = User::where('username', 'morning_lead')->firstOrFail();
        $eveningLead = User::where('username', 'evening_lead')->firstOrFail();
        $nightLead = User::where('username', 'night_lead')->firstOrFail();

        $morningShift = Shift::where('code', 'morning')->firstOrFail();
        $eveningShift = Shift::where('code', 'evening')->firstOrFail();
        $nightShift = Shift::where('code', 'night')->firstOrFail();

        $date = '2026-12-17';

        // ---------------------------------------------------------------------
        // 1. NIGHT SHIFT imports a lecture, assigns Zoom, and saves its report
        // ---------------------------------------------------------------------
        $this->actingAs($nightLead, 'sanctum')
            ->postJson('/api/mxc/lectures/import', [
                'operational_date' => $date,
                'submit_to_production' => true,
                'lectures' => [[
                    'course_name' => 'PMP',
                    'course_identifier' => '900',
                    'lecture_number' => 'محاضرة رقم 1',
                    'instructor_name' => 'م. عمرو',
                    'lecture_date' => $date,
                    'start_time' => '06:00 PM',
                    'end_time' => '09:00 PM',
                ]],
            ])
            ->assertCreated();

        $lecture = Lecture::firstOrFail();
        $production = LectureProduction::firstOrFail();

        $zoomAssignRes = $this->actingAs($nightLead, 'sanctum')
            ->postJson("/api/zoom/lectures/{$lecture->id}/assign", [
                'zoom_room_number' => 1,
                'meeting_url' => 'https://us06web.zoom.us/j/999000111',
            ])
            ->assertCreated();
        $zoomAssignmentId = $zoomAssignRes->json('assignment.id');

        $nightReportRes = $this->actingAs($nightLead, 'sanctum')
            ->postJson('/api/reports', [
                'report_date' => $date,
                'additional_notes' => 'تم تجهيز محاضرات اليوم وروابط Zoom جاهزة.',
                'channel' => 'saved',
            ])
            ->assertCreated()
            ->assertJsonPath('shift_lock.is_locked', true)
            ->assertJsonPath('shift_lock.handed_over_to_shift_name', $morningShift->name)
            ->assertJsonPath('handover.shift_code', 'night')
            ->assertJsonPath('handover.summary_snapshot.target_shift_code', 'morning');

        // Night Shift is now LOCKED for $date -> every mutation returns 423 SHIFT_LOCKED
        $this->actingAs($nightLead, 'sanctum')
            ->postJson('/api/mxc/lectures/import', [
                'operational_date' => $date,
                'submit_to_production' => true,
                'lectures' => [[
                    'course_name' => 'Blocked Course',
                    'lecture_date' => $date,
                ]],
            ])
            ->assertStatus(423)
            ->assertJsonPath('code', 'SHIFT_LOCKED');

        $this->actingAs($nightLead, 'sanctum')
            ->deleteJson("/api/mxc/lectures/{$lecture->id}")
            ->assertStatus(423)
            ->assertJsonPath('code', 'SHIFT_LOCKED');

        $this->actingAs($nightLead, 'sanctum')
            ->postJson("/api/zoom/assignments/{$zoomAssignmentId}/mark-sent")
            ->assertStatus(423)
            ->assertJsonPath('code', 'SHIFT_LOCKED');

        $this->actingAs($nightLead, 'sanctum')
            ->postJson('/api/reports', [
                'report_date' => $date,
                'channel' => 'saved',
            ])
            ->assertStatus(423)
            ->assertJsonPath('code', 'SHIFT_LOCKED');

        // Morning Shift (next shift) IMMEDIATELY receives Night Shift's auto-handover on dashboard
        $this->actingAs($morningLead, 'sanctum')
            ->getJson("/api/dashboard?date={$date}")
            ->assertOk()
            ->assertJsonPath('shift_lock.is_locked', false)
            ->assertJsonPath('incoming_handover.shift_code', 'night')
            ->assertJsonPath('incoming_handover.notes', 'تم تجهيز محاضرات اليوم وروابط Zoom جاهزة.')
            ->assertJsonPath('incoming_handover.summary_snapshot.new_mxc_imports_count', 1);

        // ---------------------------------------------------------------------
        // 2. MORNING SHIFT completes a task + adds activity + saves report
        // ---------------------------------------------------------------------
        $morningTask = $morningShift->activeTasks()->firstOrFail();
        $this->actingAs($morningLead, 'sanctum')
            ->postJson("/api/tasks/{$morningTask->id}/toggle", [
                'is_completed' => true,
                'completion_date' => $date,
            ])
            ->assertOk();

        $morningActRes = $this->actingAs($morningLead, 'sanctum')
            ->postJson('/api/shift-activities', [
                'activity_date' => $date,
                'description' => 'تم مراجعة روابط Zoom وتجهيز كشوفات المتدربين',
                'status' => 'completed',
            ])
            ->assertCreated();
        $morningActId = $morningActRes->json('activity.id');

        $this->actingAs($morningLead, 'sanctum')
            ->postJson('/api/reports', [
                'report_date' => $date,
                'additional_notes' => 'تم تسليم الشيفت الصباحي للشيفت المسائي.',
                'channel' => 'saved',
            ])
            ->assertCreated()
            ->assertJsonPath('shift_lock.is_locked', true)
            ->assertJsonPath('handover.summary_snapshot.target_shift_code', 'evening');

        // Morning Shift CANNOT toggle tasks, edit notes, or add/edit/delete activities anymore
        $this->actingAs($morningLead, 'sanctum')
            ->postJson("/api/tasks/{$morningTask->id}/toggle", [
                'is_completed' => false,
                'completion_date' => $date,
            ])
            ->assertStatus(423)
            ->assertJsonPath('code', 'SHIFT_LOCKED');

        $this->actingAs($morningLead, 'sanctum')
            ->patchJson("/api/tasks/{$morningTask->id}/notes", [
                'completion_date' => $date,
                'notes' => 'محاولة تعديل بعد الحفظ',
            ])
            ->assertStatus(423);

        $this->actingAs($morningLead, 'sanctum')
            ->postJson('/api/shift-activities', [
                'activity_date' => $date,
                'description' => 'نشاط محظور بعد الحفظ',
            ])
            ->assertStatus(423);

        $this->actingAs($morningLead, 'sanctum')
            ->putJson("/api/shift-activities/{$morningActId}", ['description' => 'تعديل محظور'])
            ->assertStatus(423);

        $this->actingAs($morningLead, 'sanctum')
            ->deleteJson("/api/shift-activities/{$morningActId}")
            ->assertStatus(423);

        // ---------------------------------------------------------------------
        // 3. EVENING SHIFT receives Morning handover, edits lecture, saves report -> LOCKED
        // ---------------------------------------------------------------------
        $this->actingAs($eveningLead, 'sanctum')
            ->getJson("/api/dashboard?date={$date}")
            ->assertOk()
            ->assertJsonPath('shift_lock.is_locked', false)
            ->assertJsonPath('incoming_handover.shift_code', 'morning')
            ->assertJsonPath('incoming_handover.notes', 'تم تسليم الشيفت الصباحي للشيفت المسائي.')
            ->assertJsonPath('incoming_handover.summary_snapshot.shift_activities.0.description', 'تم مراجعة روابط Zoom وتجهيز كشوفات المتدربين');

        $this->actingAs($eveningLead, 'sanctum')
            ->patchJson("/api/production/{$production->id}/status", [
                'status' => LectureProduction::STATUS_EDITING,
                'operational_date' => $date,
            ])
            ->assertOk();

        $this->actingAs($eveningLead, 'sanctum')
            ->postJson('/api/reports', [
                'report_date' => $date,
                'additional_notes' => 'تم بدء مونتاج PMP 900 لاستكمال الرفع في الشيفت الليلي.',
                'channel' => 'saved',
            ])
            ->assertCreated()
            ->assertJsonPath('shift_lock.is_locked', true)
            ->assertJsonPath('handover.summary_snapshot.target_shift_code', 'night');

        // Evening Shift is now LOCKED -> cannot mutate production or upload Vimeo
        $this->actingAs($eveningLead, 'sanctum')
            ->postJson("/api/production/{$production->id}/vimeo", [
                'vimeo_url' => 'https://vimeo.com/123456789',
                'operational_date' => $date,
            ])
            ->assertStatus(423)
            ->assertJsonPath('code', 'SHIFT_LOCKED');

        $this->actingAs($eveningLead, 'sanctum')
            ->patchJson("/api/production/{$production->id}/status", [
                'status' => LectureProduction::STATUS_COMPLETED,
                'operational_date' => $date,
            ])
            ->assertStatus(423)
            ->assertJsonPath('code', 'SHIFT_LOCKED');

        // Night Shift sees Evening Shift's auto-handover on the next day's dashboard
        $this->actingAs($nightLead, 'sanctum')
            ->getJson('/api/dashboard?date=2026-12-18')
            ->assertOk()
            ->assertJsonPath('incoming_handover.shift_code', 'evening')
            ->assertJsonPath('incoming_handover.notes', 'تم بدء مونتاج PMP 900 لاستكمال الرفع في الشيفت الليلي.');

        // ---------------------------------------------------------------------
        // 4. ADMIN sees locked shift in Analytics & Reports and can unlock it so Team Leader edits normally
        // ---------------------------------------------------------------------
        $analyticsLocked = $this->actingAs($admin, 'sanctum')
            ->getJson("/api/admin/analytics?date={$date}")
            ->assertOk()
            ->json('shift_performance');
        $eveningPerfLocked = collect($analyticsLocked)->firstWhere('code', 'evening');
        $this->assertTrue($eveningPerfLocked['is_locked']);

        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/admin/shifts/{$eveningShift->id}/unlock", [
                'operational_date' => $date,
            ])
            ->assertOk()
            ->assertJsonPath('unlocked_count', 1);

        $analyticsUnlocked = $this->actingAs($admin, 'sanctum')
            ->getJson("/api/admin/analytics?date={$date}")
            ->assertOk()
            ->json('shift_performance');
        $eveningPerfUnlocked = collect($analyticsUnlocked)->firstWhere('code', 'evening');
        $this->assertFalse($eveningPerfUnlocked['is_locked']);

        $this->actingAs($eveningLead, 'sanctum')
            ->postJson("/api/production/{$production->id}/vimeo", [
                'vimeo_url' => 'https://vimeo.com/123456789',
                'operational_date' => $date,
            ])
            ->assertOk();
    }

    public function test_shift_resets_completely_on_every_new_operational_date(): void
    {
        $eveningLead = User::where('username', 'evening_lead')->firstOrFail();
        $eveningShift = Shift::where('code', 'evening')->firstOrFail();
        $firstTask = $eveningShift->activeTasks()->firstOrFail();

        // Day 1 (2026-12-17): complete task, add activity, save & lock shift
        $this->actingAs($eveningLead, 'sanctum')
            ->postJson("/api/tasks/{$firstTask->id}/toggle", [
                'is_completed' => true,
                'completion_date' => '2026-12-17',
            ])
            ->assertOk();

        $this->actingAs($eveningLead, 'sanctum')
            ->postJson('/api/shift-activities', [
                'activity_date' => '2026-12-17',
                'description' => 'إنجاز يوم 17',
                'status' => 'completed',
            ])
            ->assertCreated();

        $this->actingAs($eveningLead, 'sanctum')
            ->postJson('/api/reports', [
                'report_date' => '2026-12-17',
                'additional_notes' => 'ملاحظة يوم 17',
                'channel' => 'saved',
            ])
            ->assertCreated()
            ->assertJsonPath('shift_lock.is_locked', true);

        // Day 2 (2026-12-18): shift resets cleanly — 0 completed tasks, 0 activities, unlocked, no stale handover
        $day2 = $this->actingAs($eveningLead, 'sanctum')
            ->getJson('/api/dashboard?date=2026-12-18')
            ->assertOk()
            ->assertJsonPath('operational_date', '2026-12-18')
            ->assertJsonPath('shift_lock.is_locked', false)
            ->assertJsonPath('summary.completed_tasks', 0)
            ->assertJsonPath('summary.reports_generated_today', 0)
            ->assertJsonCount(0, 'shift_activities')
            ->assertJsonPath('incoming_handover', null);

        $this->assertFalse($day2->json('tasks.0.is_completed'));

        // Evening Lead can work normally on Day 2 while Day 1 stays locked
        $this->actingAs($eveningLead, 'sanctum')
            ->postJson("/api/tasks/{$firstTask->id}/toggle", [
                'is_completed' => true,
                'completion_date' => '2026-12-18',
            ])
            ->assertOk();

        $this->actingAs($eveningLead, 'sanctum')
            ->postJson("/api/tasks/{$firstTask->id}/toggle", [
                'is_completed' => false,
                'completion_date' => '2026-12-17',
            ])
            ->assertStatus(423);
    }
}
