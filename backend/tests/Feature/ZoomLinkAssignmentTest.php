<?php

namespace Tests\Feature;

use App\Models\Lecture;
use App\Models\LectureZoomActivity;
use App\Models\LectureZoomAssignment;
use App\Models\Shift;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ZoomLinkAssignmentTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    /**
     * Covers all 12 required Zoom Link Assignment Tracker test scenarios.
     */
    public function test_complete_zoom_link_assignment_conflict_detection_permissions_and_reporting(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        $nightLead = User::where('username', 'night_lead')->firstOrFail();
        $eveningLead = User::where('username', 'evening_lead')->firstOrFail();
        $morningLead = User::where('username', 'morning_lead')->firstOrFail();
        $nightShift = Shift::where('code', 'night')->firstOrFail();

        // Create 4 lectures on 2026-12-15:
        // L1: CMRP 81 (06:00 PM - 09:00 PM)
        // L2: Cash Flow 1010 (06:00 PM - 09:00 PM) -> overlaps L1
        // L3: PMP 595 (09:00 PM - 11:00 PM) -> non-overlapping with L1 (can reuse Zoom 0!)
        // L4: SIGMA 66 (07:00 PM - 10:00 PM) -> remains pending (no Zoom link)
        $makeLecture = function (string $name, string $id, string $lecNum, string $start, string $end) use ($nightLead, $nightShift): Lecture {
            return Lecture::create([
                'course_name' => $name,
                'course_identifier' => $id,
                'lecture_number' => $lecNum,
                'instructor_name' => 'محاضر',
                'lecture_date' => '2026-12-15',
                'operational_date' => '2026-12-15',
                'start_time' => $start,
                'end_time' => $end,
                'imported_by_user_id' => $nightLead->id,
                'shift_id' => $nightShift->id,
                'imported_at' => now(),
                'review_status' => Lecture::REVIEW_CONFIRMED,
                'fingerprint' => hash('sha256', "{$name}-{$id}-{$lecNum}-{$start}"),
            ]);
        };

        $l1 = $makeLecture('CMRP', '81', 'Lecture 7', '06:00 PM', '09:00 PM');
        $l2 = $makeLecture('Cash Flow', '1010', 'Lecture 2', '06:00 PM', '09:00 PM');
        $l3 = $makeLecture('PMP', '595', 'Lecture 4', '09:00 PM', '11:00 PM');
        $l4 = $makeLecture('SIGMA', '66', 'آخر محاضرة', '07:00 PM', '10:00 PM');

        // 1. Assign Zoom 0 to L1
        $this->actingAs($nightLead, 'sanctum')
            ->postJson("/api/zoom/lectures/{$l1->id}/assign", [
                'zoom_room_number' => 0,
                'meeting_url' => 'https://us06web.zoom.us/j/1111111111',
            ])
            ->assertCreated()
            ->assertJsonPath('assignment.zoom_room_number', 0)
            ->assertJsonPath('assignment.status', LectureZoomAssignment::STATUS_CREATED);

        // 3. Overlapping conflict: assigning Zoom 0 to L2 (same 06:00 PM - 09:00 PM) MUST be blocked with 409 + suggested rooms
        $conflictRes = $this->actingAs($nightLead, 'sanctum')
            ->postJson("/api/zoom/lectures/{$l2->id}/assign", [
                'zoom_room_number' => 0,
                'meeting_url' => 'https://us06web.zoom.us/j/2222222222',
            ])
            ->assertStatus(409)
            ->assertJsonPath('conflict.lecture_id', $l1->id);

        $availableNums = collect($conflictRes->json('available_rooms'))->pluck('room_number')->all();
        $this->assertNotContains(0, $availableNums);
        $this->assertContains(11, $availableNums);

        // 2. Assign Zoom 11 to L2 -> succeeds
        $this->actingAs($nightLead, 'sanctum')
            ->postJson("/api/zoom/lectures/{$l2->id}/assign", [
                'zoom_room_number' => 11,
                'meeting_url' => 'https://us06web.zoom.us/j/2222222222',
            ])
            ->assertCreated()
            ->assertJsonPath('assignment.zoom_room_number', 11);

        // 4. Reuse Zoom 0 for non-overlapping L3 (09:00 PM - 11:00 PM) -> succeeds!
        $this->actingAs($nightLead, 'sanctum')
            ->postJson("/api/zoom/lectures/{$l3->id}/assign", [
                'zoom_room_number' => 0,
                'meeting_url' => 'https://us06web.zoom.us/j/3333333333',
            ])
            ->assertCreated()
            ->assertJsonPath('assignment.zoom_room_number', 0);

        // 5. Edit Zoom assignment on L2 (update URL & room to Zoom 1)
        $this->actingAs($nightLead, 'sanctum')
            ->postJson("/api/zoom/lectures/{$l2->id}/assign", [
                'zoom_room_number' => 1,
                'meeting_url' => 'https://us06web.zoom.us/j/2222229999',
            ])
            ->assertOk()
            ->assertJsonPath('assignment.zoom_room_number', 1);

        // 6 & 7. Cancel L3's Zoom assignment and restore it
        $l3Assign = LectureZoomAssignment::where('lecture_id', $l3->id)->firstOrFail();
        $this->actingAs($nightLead, 'sanctum')
            ->postJson("/api/zoom/assignments/{$l3Assign->id}/cancel", ['notes' => 'تأجيل مؤقت'])
            ->assertOk()
            ->assertJsonPath('assignment.status', LectureZoomAssignment::STATUS_CANCELLED);

        $this->actingAs($nightLead, 'sanctum')
            ->postJson("/api/zoom/assignments/{$l3Assign->id}/restore")
            ->assertOk()
            ->assertJsonPath('assignment.status', LectureZoomAssignment::STATUS_CREATED);

        // 8. Verify permissions: Evening & Morning can view (can_manage = false) but CANNOT assign/cancel (403)
        $this->actingAs($eveningLead, 'sanctum')
            ->getJson('/api/zoom/dashboard?date=2026-12-15')
            ->assertOk()
            ->assertJsonPath('can_manage', false)
            ->assertJsonPath('summary.created', 3)
            ->assertJsonPath('summary.pending', 1);

        $this->actingAs($morningLead, 'sanctum')
            ->getJson('/api/zoom/dashboard?date=2026-12-15')
            ->assertOk()
            ->assertJsonPath('can_manage', false);

        $this->actingAs($eveningLead, 'sanctum')
            ->postJson("/api/zoom/lectures/{$l4->id}/assign", [
                'zoom_room_number' => 2,
                'meeting_url' => 'https://us06web.zoom.us/j/4444444444',
            ])
            ->assertStatus(403);

        // 10 & 11. Night Shift WhatsApp report includes *ZOOM LINKS* and separate *محاضرات لم يتم إنشاء Zoom Links لها:*
        $reportRes = $this->actingAs($nightLead, 'sanctum')
            ->postJson('/api/reports', [
                'report_date' => '2026-12-15',
                'include_pending' => false,
                'channel' => 'saved',
            ])
            ->assertCreated();

        $reportText = (string) $reportRes->json('report.report_content');
        $this->assertStringContainsString('*ZOOM LINKS*', $reportText);
        $this->assertStringContainsString('ZOOM (0) 👉 CMRP 81 - Lecture 7', $reportText);
        $this->assertStringContainsString('ZOOM (0) 👉 PMP 595 - Lecture 4', $reportText);
        $this->assertStringContainsString('ZOOM (1) 👉 Cash Flow 1010 - Lecture 2', $reportText);
        $this->assertStringContainsString('*محاضرات لم يتم إنشاء Zoom Links لها:*', $reportText);
        $this->assertStringContainsString('- SIGMA 66 - آخر محاضرة', $reportText);

        // 9 & 12. Admin can configure rooms, view dashboard, and undo an eligible action while preserving audit log
        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/admin/zoom-rooms')
            ->assertOk()
            ->assertJsonCount(12, 'rooms');

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/admin/zoom-rooms', [
                'room_number' => 12,
                'name' => 'Zoom 12',
            ])
            ->assertCreated();

        $latestAct = LectureZoomActivity::where('lecture_zoom_assignment_id', $l3Assign->id)
            ->latest('id')
            ->firstOrFail();

        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/zoom/assignments/{$l3Assign->id}/activity/{$latestAct->id}/undo", [
                'reason' => 'تراجع من المدير',
            ])
            ->assertOk()
            ->assertJsonPath('assignment.status', LectureZoomAssignment::STATUS_CANCELLED);

        // Audit history intact (original action reversed, new rollback entry added)
        $this->assertNotNull($latestAct->fresh()->reversed_at);
        $this->assertDatabaseHas('lecture_zoom_activity', [
            'lecture_zoom_assignment_id' => $l3Assign->id,
            'action' => LectureZoomActivity::ACTION_ROLLBACK,
            'reversed_activity_id' => $latestAct->id,
        ]);
    }
}
