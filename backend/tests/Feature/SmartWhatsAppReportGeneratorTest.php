<?php

namespace Tests\Feature;

use App\Models\ShiftActivity;
use App\Models\User;
use App\Services\ShiftReportGeneratorService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SmartWhatsAppReportGeneratorTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    public function test_smart_whatsapp_reports_for_all_three_shifts_with_dynamic_activities_and_editing(): void
    {
        $nightLead = User::where('username', 'night_lead')->firstOrFail();
        $morningLead = User::where('username', 'morning_lead')->firstOrFail();
        $eveningLead = User::where('username', 'evening_lead')->firstOrFail();

        // ---------------------------------------------------------------------
        // 1. NIGHT SHIFT: Course creation, Vimeo upload, Editing, Pending follow-up
        // ---------------------------------------------------------------------
        $this->actingAs($nightLead, 'sanctum')->postJson('/api/shift-activities', [
            'activity_date' => '2026-12-15',
            'description' => 'تم إنشاء كورس CASH FLOW 1010',
            'category' => 'auto',
            'related_course' => 'CASH FLOW 1010',
            'status' => 'completed',
        ])->assertCreated()->assertJsonPath('activity.category', ShiftActivity::CAT_COURSE_MANAGEMENT);

        $this->actingAs($nightLead, 'sanctum')->postJson('/api/shift-activities', [
            'activity_date' => '2026-12-15',
            'description' => 'تم رفع المحاضرة الأولى على Vimeo',
            'category' => 'vimeo_uploads',
            'related_course' => 'Cash Flow 1010',
            'related_lecture' => 'Lecture 1',
            'status' => 'completed',
        ])->assertCreated();

        $this->actingAs($nightLead, 'sanctum')->postJson('/api/shift-activities', [
            'activity_date' => '2026-12-15',
            'description' => 'تم مونتاج المحاضرة الثانية ولم يتم رفعها بعد',
            'category' => 'auto',
            'related_course' => 'CMMS Maximo 26',
            'related_lecture' => 'Lecture 2',
            'status' => 'completed',
        ])->assertCreated()->assertJsonPath('activity.category', ShiftActivity::CAT_EDITED_LECTURES);

        $pendingAct = $this->actingAs($nightLead, 'sanctum')->postJson('/api/shift-activities', [
            'activity_date' => '2026-12-15',
            'description' => 'بانتظار إرسال الماتريال من المحاضر',
            'category' => 'completed_tasks',
            'status' => 'follow_up',
        ])->assertCreated();

        // Employee can reclassify an activity before generating report
        $actId = $pendingAct->json('activity.id');
        $this->actingAs($nightLead, 'sanctum')->putJson("/api/shift-activities/{$actId}", [
            'category' => ShiftActivity::CAT_NOTES_PENDING,
        ])->assertOk()->assertJsonPath('activity.category', ShiftActivity::CAT_NOTES_PENDING);

        $nightReportRes = $this->actingAs($nightLead, 'sanctum')->postJson('/api/reports', [
            'report_date' => '2026-12-15',
            'include_pending' => false,
            'involved_employees' => ['أحمد سامي'],
            'channel' => 'saved',
        ])->assertCreated();

        $nightText = (string) $nightReportRes->json('report.report_content');
        $this->assertStringStartsWith(ShiftReportGeneratorService::RELIGIOUS_INTRO, $nightText);
        $this->assertStringContainsString('تم إنشاء كورس CASH FLOW 1010', $nightText);
        $this->assertStringContainsString('Cash Flow 1010 - Lecture 1 Vimeo', $nightText);
        $this->assertStringContainsString('CMMS Maximo 26 - Lecture 2 مونتاج', $nightText);
        $this->assertStringContainsString('*ملاحظات ومتابعات:*', $nightText);
        $this->assertStringContainsString('بانتظار إرسال الماتريال من المحاضر', $nightText);
        $this->assertStringContainsString("*فريق الشيفت:* {$nightLead->name} – أحمد سامي", $nightText);

        // ---------------------------------------------------------------------
        // 2. MORNING SHIFT: Trainee accounts, International Exams, Website update
        // ---------------------------------------------------------------------
        $this->actingAs($morningLead, 'sanctum')->postJson('/api/shift-activities', [
            'activity_date' => '2026-12-15',
            'description' => 'تم إضافة كورس Technical Office Diploma 24 على أكونتات المتدربين',
            'category' => 'auto',
            'status' => 'completed',
        ])->assertCreated()->assertJsonPath('activity.category', ShiftActivity::CAT_TRAINEE_ACCOUNTS);

        $this->actingAs($morningLead, 'sanctum')->postJson('/api/shift-activities', [
            'activity_date' => '2026-12-15',
            'description' => 'تم إرسال رسائل التذكير لعدد 14 ممتحن في الاختبارات الدولية ومشاركة التقرير على الجروب',
            'category' => 'auto',
            'status' => 'completed',
        ])->assertCreated()->assertJsonPath('activity.category', ShiftActivity::CAT_INTERNATIONAL_EXAMS);

        $morningReportRes = $this->actingAs($morningLead, 'sanctum')->postJson('/api/reports', [
            'report_date' => '2026-12-15',
            'include_pending' => false,
            'channel' => 'saved',
        ])->assertCreated();

        $morningText = (string) $morningReportRes->json('report.report_content');
        $this->assertStringStartsWith(ShiftReportGeneratorService::RELIGIOUS_INTRO, $morningText);
        $this->assertStringContainsString('*تحديثات الكورسات والمنصة:*', $morningText);
        $this->assertStringContainsString('Technical Office Diploma 24', $morningText);
        $this->assertStringContainsString('*الاختبارات الدولية:*', $morningText);
        $this->assertStringContainsString('14 ممتحن', $morningText);

        // ---------------------------------------------------------------------
        // 3. EVENING SHIFT: Zoom room formatting + Custom edited immutable report
        // ---------------------------------------------------------------------
        $this->actingAs($eveningLead, 'sanctum')->postJson('/api/shift-activities', [
            'activity_date' => '2026-12-15',
            'description' => 'متابعة محاضرة CMRP 81 على Zoom',
            'category' => 'zoom_lectures',
            'related_course' => 'CMRP 81',
            'related_lecture' => 'Lecture 7',
            'zoom_room' => '0',
            'status' => 'completed',
        ])->assertCreated();

        $eveningAutoRes = $this->actingAs($eveningLead, 'sanctum')->postJson('/api/reports', [
            'report_date' => '2026-12-15',
            'include_pending' => false,
            'channel' => 'saved',
        ])->assertCreated();

        $eveningText = (string) $eveningAutoRes->json('report.report_content');
        $this->assertStringContainsString('*محاضرات Zoom:*', $eveningText);
        $this->assertStringContainsString('ZOOM (0) 👉 CMRP 81 - Lecture 7', $eveningText);

        // Employee edits the report text before saving on a fresh operational day; underlying activities remain untouched
        $customEditedText = ShiftReportGeneratorService::RELIGIOUS_INTRO."\n\nتعديل يدوي نهائي قبل الإرسال على WhatsApp";
        $editedReportRes = $this->actingAs($eveningLead, 'sanctum')->postJson('/api/reports', [
            'report_date' => '2026-12-16',
            'include_pending' => false,
            'custom_report_content' => $customEditedText,
            'channel' => 'whatsapp',
        ])->assertCreated();

        $this->assertSame($customEditedText, $editedReportRes->json('report.report_content'));
        $this->assertDatabaseHas('shift_activities', [
            'related_course' => 'CMRP 81',
            'zoom_room' => '0',
        ]);
    }
}
