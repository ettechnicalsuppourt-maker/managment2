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
                'instructor_name' => "محاضر {$id}",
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

        // 2. Assign Zoom 0 to L3 as the 2nd slot -> succeeds! (Max 2 slots per Zoom room)
        $this->actingAs($nightLead, 'sanctum')
            ->postJson("/api/zoom/lectures/{$l3->id}/assign", [
                'zoom_room_number' => 0,
                'meeting_url' => 'https://us06web.zoom.us/j/3333333333',
            ])
            ->assertCreated()
            ->assertJsonPath('assignment.zoom_room_number', 0);

        // 3. Capacity limit: assigning a 3rd distinct slot (L2) to Zoom 0 MUST be blocked with 409 + suggested rooms
        $conflictRes = $this->actingAs($nightLead, 'sanctum')
            ->postJson("/api/zoom/lectures/{$l2->id}/assign", [
                'zoom_room_number' => 0,
                'meeting_url' => 'https://us06web.zoom.us/j/2222222222',
            ])
            ->assertStatus(409)
            ->assertJsonPath('conflict.reason', 'room_capacity_reached');

        $availableNums = collect($conflictRes->json('available_rooms'))->pluck('room_number')->all();
        $this->assertNotContains(0, $availableNums);
        $this->assertContains(11, $availableNums);

        // 4. Assign Zoom 11 to L2 -> succeeds
        $this->actingAs($nightLead, 'sanctum')
            ->postJson("/api/zoom/lectures/{$l2->id}/assign", [
                'zoom_room_number' => 11,
                'meeting_url' => 'https://us06web.zoom.us/j/2222222222',
            ])
            ->assertCreated()
            ->assertJsonPath('assignment.zoom_room_number', 11);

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

    public function test_same_instructor_and_time_courses_merge_into_one_zoom_slot_with_max_two_slots_per_room(): void
    {
        $nightLead = User::where('username', 'night_lead')->firstOrFail();

        $this->actingAs($nightLead, 'sanctum')
            ->postJson('/api/mxc/lectures/import', [
                'operational_date' => '2026-12-17',
                'submit_to_production' => false,
                'lectures' => [
                    [
                        'course_name' => 'CMRP',
                        'course_identifier' => '81',
                        'lecture_number' => 'Lecture 5',
                        'instructor_name' => 'أحمد علي',
                        'lecture_date' => '2026-12-17',
                        'start_time' => '06:00 PM',
                        'end_time' => '09:00 PM',
                        'review_status' => 'confirmed',
                    ],
                    [
                        'course_name' => 'CMRP',
                        'course_identifier' => '82',
                        'lecture_number' => 'Lecture 5',
                        'instructor_name' => 'احمد علي',
                        'lecture_date' => '2026-12-17',
                        'start_time' => '06:00 PM',
                        'end_time' => '09:00 PM',
                        'review_status' => 'confirmed',
                    ],
                    [
                        'course_name' => 'PMP',
                        'course_identifier' => '600',
                        'lecture_number' => 'Lecture 2',
                        'instructor_name' => 'محمود حسن',
                        'lecture_date' => '2026-12-17',
                        'start_time' => '09:00 PM',
                        'end_time' => '11:00 PM',
                        'review_status' => 'confirmed',
                    ],
                    [
                        'course_name' => 'SIGMA',
                        'course_identifier' => '70',
                        'lecture_number' => 'Lecture 1',
                        'instructor_name' => 'سارة عادل',
                        'lecture_date' => '2026-12-17',
                        'start_time' => '01:00 PM',
                        'end_time' => '03:00 PM',
                        'review_status' => 'confirmed',
                    ],
                ],
            ])
            ->assertCreated();

        [$c1, $c2, $c3, $c4] = Lecture::whereDate('operational_date', '2026-12-17')->orderBy('id')->get();

        // Assign c1 & c2 (same instructor + same time) to Zoom 0 -> BOTH succeed & merge into 1 slot!
        $this->actingAs($nightLead, 'sanctum')
            ->postJson("/api/zoom/lectures/{$c1->id}/assign", ['zoom_room_number' => 0])
            ->assertCreated();

        $this->actingAs($nightLead, 'sanctum')
            ->postJson("/api/zoom/lectures/{$c2->id}/assign", ['zoom_room_number' => 0])
            ->assertCreated();

        // Dashboard shows Zoom 0 has ONLY 1 occupied slot (merged 2 courses)
        $dash1 = $this->actingAs($nightLead, 'sanctum')
            ->getJson('/api/zoom/dashboard?date=2026-12-17')
            ->assertOk()
            ->json('rooms.0');

        $this->assertSame(1, $dash1['assignments_count']);
        $this->assertTrue($dash1['assignments'][0]['is_merged']);
        $this->assertSame(2, $dash1['assignments'][0]['merged_count']);
        $this->assertSame('CMRP 81 + CMRP 82', $dash1['assignments'][0]['course_title']);

        // Assign c3 (different time) to Zoom 0 -> succeeds as slot #2!
        $this->actingAs($nightLead, 'sanctum')
            ->postJson("/api/zoom/lectures/{$c3->id}/assign", ['zoom_room_number' => 0])
            ->assertCreated();

        // Assign c4 (3rd distinct slot) to Zoom 0 -> REJECTED (409 room_capacity_reached)!
        $this->actingAs($nightLead, 'sanctum')
            ->postJson("/api/zoom/lectures/{$c4->id}/assign", ['zoom_room_number' => 0])
            ->assertStatus(409)
            ->assertJsonPath('conflict.reason', 'room_capacity_reached');

        // Night Shift WhatsApp report merges c1 + c2 on ONE single line
        $reportText = (string) $this->actingAs($nightLead, 'sanctum')
            ->postJson('/api/reports', [
                'report_date' => '2026-12-17',
                'include_pending' => false,
                'channel' => 'saved',
            ])
            ->assertCreated()
            ->json('report.report_content');

        $this->assertStringContainsString('ZOOM (0) 👉 CMRP 81 + CMRP 82 - Lecture 5', $reportText);
        $this->assertStringContainsString('ZOOM (0) 👉 PMP 600 - Lecture 2', $reportText);
    }
}
