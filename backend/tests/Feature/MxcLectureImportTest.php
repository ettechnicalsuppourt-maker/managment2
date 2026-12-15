<?php

namespace Tests\Feature;

use App\Models\Lecture;
use App\Models\MxcScreenshotUpload;
use App\Models\Shift;
use App\Models\User;
use App\Services\Mxc\MxcCardDetectorService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class MxcLectureImportTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        Storage::fake('local');
    }

    public function test_non_night_shift_employee_cannot_access_mxc_import(): void
    {
        $morningLead = User::where('username', 'morning_lead')->firstOrFail();

        $this->actingAs($morningLead, 'sanctum')
            ->getJson('/api/mxc/lectures')
            ->assertStatus(403);
    }

    public function test_extract_does_not_save_unreviewed_lectures_and_detects_duplicates_across_screenshots(): void
    {
        $nightLead = User::where('username', 'night_lead')->firstOrFail();

        config([
            'mxc.driver' => 'gemini',
            'mxc.gemini.api_key' => 'test-key',
            'mxc.gemini.model' => 'gemini-2.5-flash',
            'mxc.storage.disk' => 'local',
        ]);

        // Mock Gemini Vision API returning realistic MXC cards (Arabic + English, mixed RTL/LTR, uncertain field)
        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::sequence()
                ->push([
                    'candidates' => [[
                        'content' => [
                            'parts' => [[
                                'text' => json_encode([
                                    'page_date' => '2026-12-15',
                                    'cards' => [
                                        [
                                            'course_name' => 'PMP',
                                            'course_identifier' => '595',
                                            'badge_number' => 4,
                                            'lecture_number' => 'محاضرة رقم 4',
                                            'instructor_name' => 'عمرو طلعت',
                                            'delivery_mode' => 'Online',
                                            'start_time' => '05:30 PM',
                                            'end_time' => '09:30 PM',
                                            'session_status' => 'مباشرة',
                                            'lecture_date' => '2026-12-15',
                                            'confidence_score' => 98,
                                            'uncertain_fields' => [],
                                        ],
                                        [
                                            'course_name' => 'SIGMA',
                                            'course_identifier' => '66',
                                            'badge_number' => 10,
                                            'lecture_number' => 'آخر محاضرة',
                                            'instructor_name' => 'م محمد أبو نوارج',
                                            'delivery_mode' => 'Online',
                                            'start_time' => '06:00',
                                            'end_time' => '09:00',
                                            'session_status' => 'مباشرة',
                                            'lecture_date' => '',
                                            'confidence_score' => 96,
                                            'uncertain_fields' => [],
                                        ],
                                        [
                                            'course_name' => 'VIBRATION',
                                            'course_identifier' => '24',
                                            'badge_number' => 5,
                                            'lecture_number' => 'محاضرة رقم 5',
                                            'instructor_name' => '',
                                            'delivery_mode' => 'Online',
                                            'start_time' => '06:00',
                                            'end_time' => '09:00',
                                            'session_status' => 'مباشرة',
                                            'lecture_date' => '',
                                            'confidence_score' => 78,
                                            'uncertain_fields' => ['instructor_name'],
                                        ],
                                    ],
                                ], JSON_UNESCAPED_UNICODE),
                            ]],
                        ],
                    ]],
                ], 200)
                // Second screenshot contains a duplicate PMP 595 card plus a new PRIMAVERA 1011 card
                ->push([
                    'candidates' => [[
                        'content' => [
                            'parts' => [[
                                'text' => json_encode([
                                    'page_date' => '2026-12-15',
                                    'cards' => [
                                        [
                                            'course_name' => 'PMP',
                                            'course_identifier' => '595',
                                            'badge_number' => 4,
                                            'lecture_number' => 'محاضرة رقم 4',
                                            'instructor_name' => 'عمرو طلعت',
                                            'delivery_mode' => 'Online',
                                            'start_time' => '05:30 PM',
                                            'end_time' => '09:30 PM',
                                            'session_status' => 'مباشرة',
                                            'lecture_date' => '2026-12-15',
                                            'confidence_score' => 98,
                                            'uncertain_fields' => [],
                                        ],
                                        [
                                            'course_name' => 'PRIMAVERA',
                                            'course_identifier' => '1011',
                                            'badge_number' => 1,
                                            'lecture_number' => 'أول محاضرة',
                                            'instructor_name' => 'م محمد فاروق',
                                            'delivery_mode' => 'Online',
                                            'start_time' => '06:00 PM',
                                            'end_time' => '09:00 PM',
                                            'session_status' => 'مباشرة',
                                            'lecture_date' => '2026-12-15',
                                            'confidence_score' => 99,
                                            'uncertain_fields' => [],
                                        ],
                                    ],
                                ], JSON_UNESCAPED_UNICODE),
                            ]],
                        ],
                    ]],
                ], 200),
        ]);

        $file1 = UploadedFile::fake()->image('mxc_part1.png', 1024, 505);
        $file2 = UploadedFile::fake()->image('mxc_part2.png', 1024, 505);

        $response = $this->actingAs($nightLead, 'sanctum')
            ->post('/api/mxc/extract', [
                'operational_date' => '2026-12-15',
                'screenshots' => [$file1, $file2],
            ], ['Accept' => 'application/json']);

        $response->assertOk()
            ->assertJsonPath('detected_page_date', '2026-12-15')
            ->assertJsonPath('summary.total_screenshots', 2)
            ->assertJsonPath('summary.total_detected_cards', 5)
            ->assertJsonPath('summary.duplicate_lectures', 1)
            ->assertJsonPath('summary.requiring_manual_review', 1);

        $cards = $response->json('cards');
        // Page-level date propagated to SIGMA 66 whose card date was empty
        $this->assertSame('2026-12-15', $cards[1]['lecture_date']);
        // Badge number strictly separated from lecture_number
        $this->assertSame(10, $cards[1]['badge_number']);
        $this->assertSame('آخر محاضرة', $cards[1]['lecture_number']);
        // Uncertain field flagged when instructor is missing (not invented)
        $this->assertSame('', $cards[2]['instructor_name']);
        $this->assertTrue($cards[2]['needs_review']);
        $this->assertContains('instructor_name', $cards[2]['uncertain_fields']);
        // Duplicate card across screenshots flagged
        $this->assertTrue($cards[3]['is_duplicate']);
        $this->assertSame('duplicate_in_batch', $cards[3]['duplicate_reason']);

        // Restriction #9: Extraction MUST NOT save any records to lectures table before confirmation
        $this->assertDatabaseCount('lectures', 0);
        // Audit screenshots ARE preserved on disk and DB
        $this->assertDatabaseCount('mxc_screenshot_uploads', 2);
    }

    public function test_manual_review_import_and_automatic_night_shift_report_integration(): void
    {
        $nightLead = User::where('username', 'night_lead')->firstOrFail();

        $importPayload = [
            'operational_date' => '2026-12-15',
            'total_detected_cards' => 3,
            'failed_extractions' => 0,
            'lectures' => [
                [
                    'course_name' => 'PMP',
                    'course_identifier' => '595',
                    'badge_number' => 4,
                    'lecture_number' => 'محاضرة رقم 4',
                    'instructor_name' => 'عمرو طلعت',
                    'delivery_mode' => 'Online',
                    'start_time' => '05:30 PM',
                    'end_time' => '09:30 PM',
                    'session_status' => 'مباشرة',
                    'lecture_date' => '2026-12-15',
                    'source_image' => 'mxc_15_12.png',
                    'confidence_score' => 98,
                    'uncertain_fields' => [],
                    'review_status' => 'confirmed',
                ],
                [
                    // Manually corrected instructor name
                    'course_name' => 'VIBRATION',
                    'course_identifier' => '24',
                    'badge_number' => 5,
                    'lecture_number' => 'محاضرة رقم 5',
                    'instructor_name' => 'Moataz Abd El Salam',
                    'delivery_mode' => 'Online',
                    'start_time' => '06:00',
                    'end_time' => '09:00',
                    'session_status' => 'مباشرة',
                    'lecture_date' => '2026-12-15',
                    'source_image' => 'mxc_15_12.png',
                    'confidence_score' => 100,
                    'uncertain_fields' => [],
                    'review_status' => 'manually_edited',
                ],
                [
                    // Duplicate of PMP 595 submitted in same import request -> should be skipped
                    'course_name' => 'PMP',
                    'course_identifier' => '595',
                    'badge_number' => 4,
                    'lecture_number' => 'محاضرة رقم 4',
                    'instructor_name' => 'عمرو طلعت',
                    'delivery_mode' => 'Online',
                    'start_time' => '05:30 PM',
                    'end_time' => '09:30 PM',
                    'session_status' => 'مباشرة',
                    'lecture_date' => '2026-12-15',
                    'source_image' => 'mxc_15_12.png',
                    'confidence_score' => 98,
                    'uncertain_fields' => [],
                    'review_status' => 'confirmed',
                ],
            ],
        ];

        $importRes = $this->actingAs($nightLead, 'sanctum')
            ->postJson('/api/mxc/lectures/import', $importPayload);

        $importRes->assertCreated()
            ->assertJsonPath('summary.total_detected_cards', 3)
            ->assertJsonPath('summary.successfully_imported', 2)
            ->assertJsonPath('summary.duplicate_lectures', 1)
            ->assertJsonPath('summary.failed_extractions', 0);

        $this->assertDatabaseCount('lectures', 2);
        $this->assertDatabaseHas('lectures', [
            'course_name' => 'VIBRATION',
            'course_identifier' => '24',
            'instructor_name' => 'Moataz Abd El Salam',
            'review_status' => 'manually_edited',
        ]);

        // Generate Night Shift report and verify automatic MXC section integration
        $reportRes = $this->actingAs($nightLead, 'sanctum')
            ->postJson('/api/reports', [
                'report_date' => '2026-12-15',
                'include_pending' => false,
                'additional_notes' => 'تمت مراجعة جميع المحاضرات.',
                'channel' => 'saved',
            ]);

        $reportRes->assertCreated()
            ->assertJsonPath('report.imported_lectures_count', 2);

        $content = (string) $reportRes->json('report.report_content');
        $this->assertStringContainsString('المحاضرات التي تمت إضافتها من MXC Server:', $content);
        $this->assertStringContainsString('- PMP 595 – محاضرة رقم 4 – عمرو طلعت', $content);
        $this->assertStringContainsString('- VIBRATION 24 – محاضرة رقم 5 – Moataz Abd El Salam', $content);
        $this->assertStringContainsString('إجمالي المحاضرات التي تمت إضافتها بنجاح: 2', $content);
    }

    public function test_prune_expired_mxc_screenshots_command(): void
    {
        $nightLead = User::where('username', 'night_lead')->firstOrFail();
        $nightShift = Shift::where('code', 'night')->firstOrFail();

        Storage::disk('local')->put('mxc-screenshots/2026-01-01/old.png', 'dummy-image-bytes');

        $upload = MxcScreenshotUpload::create([
            'user_id' => $nightLead->id,
            'shift_id' => $nightShift->id,
            'operational_date' => '2026-01-01',
            'original_filename' => 'old.png',
            'stored_path' => 'mxc-screenshots/2026-01-01/old.png',
            'disk' => 'local',
            'file_size' => 17,
            'sha256_hash' => hash('sha256', 'dummy-image-bytes'),
            'detected_cards_count' => 1,
            'extraction_status' => MxcScreenshotUpload::STATUS_PROCESSED,
            'expires_at' => now()->subDay(),
        ]);
        $upload->created_at = now()->subDays(10);
        $upload->save();

        Lecture::create([
            'course_name' => 'PMP',
            'course_identifier' => '595',
            'lecture_number' => 'محاضرة رقم 4',
            'instructor_name' => 'عمرو طلعت',
            'operational_date' => '2026-01-01',
            'imported_by_user_id' => $nightLead->id,
            'shift_id' => $nightShift->id,
            'screenshot_upload_id' => $upload->id,
            'source_image' => 'old.png',
            'imported_at' => now()->subDays(10),
            'review_status' => Lecture::REVIEW_CONFIRMED,
            'fingerprint' => hash('sha256', 'pmp-595-old'),
        ]);

        $this->artisan('mxc:prune-screenshots')
            ->assertExitCode(0);

        $this->assertFalse(Storage::disk('local')->exists('mxc-screenshots/2026-01-01/old.png'));
        $this->assertSame(MxcScreenshotUpload::STATUS_DELETED_BY_RETENTION, $upload->fresh()->extraction_status);
        $this->assertNotNull($upload->fresh()->file_deleted_at);
    }

    public function test_unauthenticated_and_cross_user_access_controls(): void
    {
        $this->getJson('/api/mxc/lectures')->assertStatus(401);
        $this->postJson('/api/mxc/extract')->assertStatus(401);
        $this->postJson('/api/mxc/lectures/import')->assertStatus(401);

        $nightLead = User::where('username', 'night_lead')->firstOrFail();
        $nightShift = Shift::where('code', 'night')->firstOrFail();
        $otherUser = User::create([
            'name' => 'Night Operator 2',
            'username' => 'night_op_2',
            'email' => 'night2@engineeringtracks.com',
            'password' => bcrypt('Shift@123'),
            'role' => 'team_leader',
            'assigned_shift_id' => $nightShift->id,
            'is_active' => true,
        ]);

        Storage::disk('local')->put('mxc-screenshots/2026-12-15/private.png', 'png-bytes');
        $upload = MxcScreenshotUpload::create([
            'user_id' => $nightLead->id,
            'shift_id' => $nightShift->id,
            'operational_date' => '2026-12-15',
            'original_filename' => 'private.png',
            'stored_path' => 'mxc-screenshots/2026-12-15/private.png',
            'disk' => 'local',
            'sha256_hash' => hash('sha256', 'png-bytes'),
            'extraction_status' => MxcScreenshotUpload::STATUS_PROCESSED,
        ]);

        // Another user cannot view nightLead's private screenshot
        $this->actingAs($otherUser, 'sanctum')
            ->get("/api/mxc/screenshots/{$upload->id}")
            ->assertStatus(403);

        // Another user cannot bind nightLead's screenshot_upload_id to their own imported lecture (IDOR)
        $importRes = $this->actingAs($otherUser, 'sanctum')
            ->postJson('/api/mxc/lectures/import', [
                'operational_date' => '2026-12-15',
                'lectures' => [[
                    'course_name' => 'PMP',
                    'course_identifier' => '595',
                    'lecture_number' => 'محاضرة رقم 4',
                    'instructor_name' => 'عمرو طلعت',
                    'screenshot_upload_id' => $upload->id,
                ]],
            ]);
        $importRes->assertCreated();
        $this->assertNull(Lecture::firstOrFail()->screenshot_upload_id);
    }

    public function test_file_validation_rejects_non_image_and_invalid_dimensions(): void
    {
        $nightLead = User::where('username', 'night_lead')->firstOrFail();

        $fakeScript = UploadedFile::fake()->create('malicious.php', 10, 'application/x-php');
        $this->actingAs($nightLead, 'sanctum')
            ->post('/api/mxc/extract', [
                'operational_date' => '2026-12-15',
                'screenshots' => [$fakeScript],
            ], ['Accept' => 'application/json'])
            ->assertStatus(422);

        $tinyImage = UploadedFile::fake()->image('tiny.png', 10, 10);
        $this->actingAs($nightLead, 'sanctum')
            ->post('/api/mxc/extract', [
                'operational_date' => '2026-12-15',
                'screenshots' => [$tinyImage],
            ], ['Accept' => 'application/json'])
            ->assertStatus(422);
    }

    public function test_cross_batch_duplicate_detection_and_report_snapshot_immutability(): void
    {
        $nightLead = User::where('username', 'night_lead')->firstOrFail();

        // Batch 1 import
        $this->actingAs($nightLead, 'sanctum')
            ->postJson('/api/mxc/lectures/import', [
                'operational_date' => '2026-12-15',
                'lectures' => [[
                    'course_name' => 'PMP',
                    'course_identifier' => '595',
                    'badge_number' => 4,
                    'lecture_number' => 'محاضرة رقم 4',
                    'instructor_name' => 'عمرو طلعت',
                    'start_time' => '05:30 PM',
                    'end_time' => '09:30 PM',
                    'lecture_date' => '2026-12-15',
                ]],
            ])->assertCreated();

        // Save Night Shift report snapshot
        $reportRes = $this->actingAs($nightLead, 'sanctum')
            ->postJson('/api/reports', [
                'report_date' => '2026-12-15',
                'include_pending' => false,
                'channel' => 'saved',
            ])->assertCreated();

        $reportId = $reportRes->json('report.id');
        $originalContent = $reportRes->json('report.report_content');

        // Batch 2 extraction containing the already-imported card must flag it as already_imported
        config([
            'mxc.driver' => 'gemini',
            'mxc.gemini.api_key' => 'test-key',
            'mxc.gemini.model' => 'gemini-3.5-flash-lite',
        ]);
        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [[
                    'content' => ['parts' => [[
                        'text' => json_encode([
                            'page_date' => '2026-12-15',
                            'cards' => [[
                                'course_name' => 'PMP',
                                'course_identifier' => '595',
                                'badge_number' => 4,
                                'lecture_number' => 'محاضرة رقم 4',
                                'instructor_name' => 'عمرو طلعت',
                                'delivery_mode' => 'Online',
                                'start_time' => '05:30 PM',
                                'end_time' => '09:30 PM',
                                'session_status' => 'مباشرة',
                                'lecture_date' => '2026-12-15',
                                'confidence_score' => 98,
                                'uncertain_fields' => [],
                            ]],
                        ], JSON_UNESCAPED_UNICODE),
                    ]]],
                ]],
            ], 200),
        ]);

        $batch2Res = $this->actingAs($nightLead, 'sanctum')
            ->post('/api/mxc/extract', [
                'operational_date' => '2026-12-16',
                'screenshots' => [UploadedFile::fake()->image('batch2.png', 1024, 505)],
            ], ['Accept' => 'application/json'])
            ->assertOk();

        $this->assertTrue($batch2Res->json('cards.0.is_duplicate'));
        $this->assertSame('already_imported', $batch2Res->json('cards.0.duplicate_reason'));

        // Delete the imported lecture and verify the previously saved report snapshot is 100% immutable
        $lectureId = Lecture::firstOrFail()->id;
        $this->actingAs($nightLead, 'sanctum')
            ->deleteJson("/api/mxc/lectures/{$lectureId}")
            ->assertOk();

        $fetchedReport = $this->actingAs($nightLead, 'sanctum')
            ->getJson("/api/reports/{$reportId}")
            ->assertOk();

        $this->assertSame($originalContent, $fetchedReport->json('report.report_content'));
        $this->assertSame(1, $fetchedReport->json('report.imported_lectures_count'));
    }

    public function test_provider_failure_sanitizes_errors_and_never_leaks_api_key(): void
    {
        $nightLead = User::where('username', 'night_lead')->firstOrFail();

        config([
            'mxc.driver' => 'gemini',
            'mxc.gemini.api_key' => 'SECRET_TEST_KEY_12345',
            'mxc.gemini.model' => 'gemini-3.5-flash-lite',
        ]);

        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response(['error' => 'upstream failure'], 503),
        ]);

        $res = $this->actingAs($nightLead, 'sanctum')
            ->post('/api/mxc/extract', [
                'operational_date' => '2026-12-15',
                'screenshots' => [UploadedFile::fake()->image('fail.png', 1024, 505)],
            ], ['Accept' => 'application/json'])
            ->assertOk();

        $res->assertJsonPath('summary.failed_extractions', 1);
        $errorMsg = (string) $res->json('screenshots.0.error');
        $this->assertStringNotContainsString('SECRET_TEST_KEY_12345', $errorMsg);
        $this->assertStringNotContainsString('503', $errorMsg);
    }
}
