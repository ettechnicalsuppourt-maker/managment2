<?php

namespace Tests\Feature;

use App\Models\Lecture;
use App\Models\LectureProduction;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class StrictDailyClosureTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    /**
     * Helper: import N lectures on a given operational date and return their LectureProduction records.
     */
    private function seedOperationalDayLectures(User $nightLead, string $date, int $count, bool $submitToProduction = true): array
    {
        $lectures = [];
        for ($i = 1; $i <= $count; $i++) {
            $lectures[] = [
                'course_name' => "ClosureCourse{$i}",
                'course_identifier' => (string) (700 + $i),
                'lecture_number' => "Lecture {$i}",
                'instructor_name' => "Eng. Inst {$i}",
                'lecture_date' => $date,
                'start_time' => '06:00 PM',
                'end_time' => '09:00 PM',
                'review_status' => 'confirmed',
            ];
        }

        $this->actingAs($nightLead, 'sanctum')
            ->postJson('/api/mxc/lectures/import', [
                'operational_date' => $date,
                'submit_to_production' => $submitToProduction,
                'lectures' => $lectures,
            ])
            ->assertCreated();

        return LectureProduction::whereDate('operational_date', $date)
            ->orderBy('id')
            ->get()
            ->all();
    }

    /**
     * Covers Requirements 1-6 + the exact 10-lecture scenario:
     * - 10 lectures on 2026-12-15: 8 completed, 1 editing, 1 uploaded_to_vimeo (not verified)
     * - Daily closure = NOT CLOSED, MXC extract & import = BLOCKED (409)
     * - Handover does NOT count as completion
     * - Changing operational date forward or backward CANNOT bypass the gate
     * - Closing editing lecture leaves 1 uploaded_to_vimeo -> STILL BLOCKED
     * - Closing final lecture -> 10/10 completed -> UNLOCKED & import succeeds
     */
    public function test_strict_daily_closure_ten_lecture_scenario_and_all_anti_bypass_rules(): void
    {
        Storage::fake('local');

        $nightLead = User::where('username', 'night_lead')->firstOrFail();
        $eveningLead = User::where('username', 'evening_lead')->firstOrFail();

        $prods = $this->seedOperationalDayLectures($nightLead, '2026-12-15', 10, true);
        $this->assertCount(10, $prods);

        // 8 lectures explicitly completed
        for ($i = 0; $i < 8; $i++) {
            $this->actingAs($eveningLead, 'sanctum')
                ->patchJson("/api/production/{$prods[$i]->id}/status", [
                    'status' => LectureProduction::STATUS_COMPLETED,
                ])
                ->assertOk();
        }

        // 9th lecture: editing
        $this->actingAs($eveningLead, 'sanctum')
            ->patchJson("/api/production/{$prods[8]->id}/status", [
                'status' => LectureProduction::STATUS_EDITING,
            ])
            ->assertOk();

        // 10th lecture: uploaded to Vimeo but NOT finally verified/completed
        $this->actingAs($eveningLead, 'sanctum')
            ->postJson("/api/production/{$prods[9]->id}/vimeo", [
                'vimeo_url' => 'https://vimeo.com/888000010',
            ])
            ->assertOk();

        // Check Daily Closure Dashboard API for next operational date (2026-12-16)
        $statusRes = $this->actingAs($nightLead, 'sanctum')
            ->getJson('/api/mxc/closure-status?date=2026-12-16')
            ->assertOk()
            ->json('closure');

        $this->assertSame('2026-12-15', $statusRes['previous_operational_date']);
        $this->assertSame(10, $statusRes['total_lectures_count']);
        $this->assertSame(8, $statusRes['completed_lectures_count']);
        $this->assertSame(2, $statusRes['uncompleted_lectures_count']);
        $this->assertFalse($statusRes['is_closed']);
        $this->assertFalse($statusRes['can_import']);
        $this->assertSame(1, $statusRes['status_breakdown']['editing']);
        $this->assertSame(1, $statusRes['status_breakdown']['uploaded_to_vimeo']);
        $this->assertCount(2, $statusRes['remaining_lectures']);

        // 1. Handover MUST NOT satisfy closure
        $this->actingAs($eveningLead, 'sanctum')
            ->postJson('/api/production/handover', [
                'operational_date' => '2026-12-15',
                'handover_notes' => 'Handing over remaining 2 lectures',
            ])
            ->assertCreated();

        // 2. Uploading new MXC screenshot for 2026-12-16 MUST BE BLOCKED (409)
        $fakePng = UploadedFile::fake()->image('mxc_day2.png', 400, 300);
        $this->actingAs($nightLead, 'sanctum')
            ->post('/api/mxc/extract', [
                'operational_date' => '2026-12-16',
                'screenshots' => [$fakePng],
            ], ['Accept' => 'application/json'])
            ->assertStatus(409)
            ->assertJsonPath('code', 'DAILY_CLOSURE_REQUIRED');

        // 3. Confirming/importing lectures for 2026-12-16 MUST BE BLOCKED (409)
        $nextDayPayload = [
            'operational_date' => '2026-12-16',
            'submit_to_production' => true,
            'lectures' => [
                [
                    'course_name' => 'NextDayCourse',
                    'course_identifier' => '901',
                    'lecture_number' => 'Lecture 1',
                    'instructor_name' => 'Eng. Next',
                    'lecture_date' => '2026-12-16',
                    'start_time' => '06:00 PM',
                    'end_time' => '09:00 PM',
                    'review_status' => 'confirmed',
                ],
            ],
        ];
        $this->actingAs($nightLead, 'sanctum')
            ->postJson('/api/mxc/lectures/import', $nextDayPayload)
            ->assertStatus(409)
            ->assertJsonPath('code', 'DAILY_CLOSURE_REQUIRED');

        // 4. Changing operational date forward (2026-12-20) or backward (2026-12-14) MUST NOT bypass the gate
        $this->actingAs($nightLead, 'sanctum')
            ->postJson('/api/mxc/lectures/import', array_merge($nextDayPayload, ['operational_date' => '2026-12-20']))
            ->assertStatus(409)
            ->assertJsonPath('code', 'DAILY_CLOSURE_REQUIRED');

        $this->actingAs($nightLead, 'sanctum')
            ->postJson('/api/mxc/lectures/import', array_merge($nextDayPayload, ['operational_date' => '2026-12-14']))
            ->assertStatus(409)
            ->assertJsonPath('code', 'DAILY_CLOSURE_REQUIRED');

        // 5. Complete the 9th (editing) lecture -> 9/10 completed; 1 uploaded_to_vimeo still blocks!
        $this->actingAs($nightLead, 'sanctum')
            ->patchJson("/api/production/{$prods[8]->id}/status", [
                'status' => LectureProduction::STATUS_COMPLETED,
            ])
            ->assertOk();

        $this->actingAs($nightLead, 'sanctum')
            ->postJson('/api/mxc/lectures/import', $nextDayPayload)
            ->assertStatus(409)
            ->assertJsonPath('closure.completed_lectures_count', 9)
            ->assertJsonPath('closure.uncompleted_lectures_count', 1)
            ->assertJsonPath('closure.is_closed', false);

        // 6. Explicitly complete the 10th (uploaded_to_vimeo) lecture -> 10/10 completed -> UNLOCKED!
        $this->actingAs($nightLead, 'sanctum')
            ->patchJson("/api/production/{$prods[9]->id}/status", [
                'status' => LectureProduction::STATUS_COMPLETED,
            ])
            ->assertOk();

        // Verify completion timestamp and employee ID are recorded on the final lecture
        $prods[9]->refresh();
        $this->assertSame(LectureProduction::STATUS_COMPLETED, $prods[9]->status);
        $this->assertSame($nightLead->id, $prods[9]->completed_by_user_id);
        $this->assertNotNull($prods[9]->completed_at);

        $unlocked = $this->actingAs($nightLead, 'sanctum')
            ->getJson('/api/mxc/closure-status?date=2026-12-16')
            ->assertOk()
            ->json('closure');

        $this->assertTrue($unlocked['is_closed']);
        $this->assertTrue($unlocked['can_import']);
        $this->assertSame(10, $unlocked['completed_lectures_count']);
        $this->assertSame(0, $unlocked['uncompleted_lectures_count']);

        // 7. New day import now succeeds!
        $this->actingAs($nightLead, 'sanctum')
            ->postJson('/api/mxc/lectures/import', $nextDayPayload)
            ->assertCreated()
            ->assertJsonPath('summary.successfully_imported', 1);
    }

    /**
     * Requirement 4: Total must include EVERY lecture belonging to the previous operational date,
     * even lectures that were imported without being submitted to the production queue yet.
     */
    public function test_unsubmitted_previous_day_lecture_also_blocks_next_day_import(): void
    {
        $nightLead = User::where('username', 'night_lead')->firstOrFail();

        // Import 1 lecture WITHOUT submit_to_production
        $this->seedOperationalDayLectures($nightLead, '2026-12-15', 1, false);
        $this->assertSame(1, Lecture::whereDate('operational_date', '2026-12-15')->count());
        $this->assertSame(0, LectureProduction::count());

        $status = $this->actingAs($nightLead, 'sanctum')
            ->getJson('/api/mxc/closure-status?date=2026-12-16')
            ->assertOk()
            ->json('closure');

        $this->assertSame(1, $status['total_lectures_count']);
        $this->assertSame(0, $status['completed_lectures_count']);
        $this->assertSame(1, $status['uncompleted_lectures_count']);
        $this->assertSame(1, $status['status_breakdown']['not_in_production']);
        $this->assertFalse($status['can_import']);

        $this->actingAs($nightLead, 'sanctum')
            ->postJson('/api/mxc/lectures/import', [
                'operational_date' => '2026-12-16',
                'submit_to_production' => true,
                'lectures' => [
                    [
                        'course_name' => 'BlockedDay2',
                        'lecture_number' => 'Lecture 1',
                        'review_status' => 'confirmed',
                    ],
                ],
            ])
            ->assertStatus(409)
            ->assertJsonPath('code', 'DAILY_CLOSURE_REQUIRED');
    }
}
