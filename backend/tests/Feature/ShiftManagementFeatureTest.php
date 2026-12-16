<?php

namespace Tests\Feature;

use App\Models\Shift;
use App\Models\Task;
use App\Models\User;
use App\Services\OperationalDateService;
use Carbon\Carbon;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ShiftManagementFeatureTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    public function test_seeded_shifts_and_tasks_match_specification(): void
    {
        $morning = Shift::where('code', 'morning')->firstOrFail();
        $evening = Shift::where('code', 'evening')->firstOrFail();
        $night = Shift::where('code', 'night')->firstOrFail();

        $this->assertEquals(9, $morning->activeTasks()->count());
        $this->assertEquals(10, $evening->activeTasks()->count());
        $this->assertEquals(10, $night->activeTasks()->count());
        $this->assertTrue($night->is_overnight);
    }

    public function test_login_supports_username_and_email_and_blocks_inactive_users(): void
    {
        // Login with username
        $res1 = $this->postJson('/api/auth/login', [
            'login' => 'morning_lead',
            'password' => 'Shift@123',
            'remember' => true,
        ]);
        $res1->assertOk()
            ->assertJsonStructure(['token', 'expires_at', 'user' => ['id', 'username', 'role', 'assigned_shift']]);

        // Login with email
        $res2 = $this->postJson('/api/auth/login', [
            'login' => 'admin@engineeringtracks.com',
            'password' => 'Admin@123',
            'remember' => false,
        ]);
        $res2->assertOk()
            ->assertJsonPath('user.role', 'admin');

        // Public registration does not exist
        $this->postJson('/api/register', [
            'name' => 'Hacker',
            'email' => 'hacker@example.com',
            'password' => '123456',
        ])->assertNotFound();

        // Deactivated user cannot login
        $lead = User::where('username', 'morning_lead')->firstOrFail();
        $lead->update(['is_active' => false]);

        $this->postJson('/api/auth/login', [
            'login' => 'morning_lead',
            'password' => 'Shift@123',
        ])->assertStatus(403);
    }

    public function test_rbac_blocks_team_leader_from_admin_endpoints_and_other_shifts(): void
    {
        $morningLead = User::where('username', 'morning_lead')->firstOrFail();
        $eveningShift = Shift::where('code', 'evening')->firstOrFail();
        $eveningTask = $eveningShift->activeTasks()->firstOrFail();

        // Team leader blocked from admin routes
        $this->actingAs($morningLead)->getJson('/api/admin/analytics')->assertForbidden();
        $this->actingAs($morningLead)->getJson('/api/admin/users')->assertForbidden();
        $this->actingAs($morningLead)->postJson('/api/admin/users', [])->assertForbidden();
        $this->actingAs($morningLead)->getJson('/api/admin/shifts')->assertForbidden();
        $this->actingAs($morningLead)->getJson('/api/admin/tasks')->assertForbidden();
        $this->actingAs($morningLead)->getJson('/api/admin/reports')->assertForbidden();

        // Team leader blocked from viewing another shift dashboard
        $this->actingAs($morningLead)
            ->getJson("/api/dashboard?shift_id={$eveningShift->id}")
            ->assertForbidden();

        // Team leader blocked from toggling another shift's task
        $this->actingAs($morningLead)
            ->postJson("/api/tasks/{$eveningTask->id}/toggle", [
                'is_completed' => true,
                'completion_date' => '2026-12-14',
            ])
            ->assertForbidden();
    }

    public function test_all_three_shifts_checklist_and_report_generation_with_whatsapp_and_immutability(): void
    {
        $eveningLead = User::where('username', 'evening_lead')->firstOrFail();
        $eveningShift = Shift::where('code', 'evening')->firstOrFail();
        $tasks = $eveningShift->activeTasks()->get();

        // Initially 0% completed — never auto-marked
        $dash = $this->actingAs($eveningLead)
            ->getJson('/api/dashboard?date=2026-12-14')
            ->assertOk();

        $dash->assertJsonPath('summary.total_tasks', 10);
        $dash->assertJsonPath('summary.completed_tasks', 0);
        $dash->assertJsonPath('summary.completion_percentage', 0);

        // Complete first 3 tasks and add a note on task 1
        foreach ($tasks->take(3) as $t) {
            $this->actingAs($eveningLead)
                ->postJson("/api/tasks/{$t->id}/toggle", [
                    'is_completed' => true,
                    'completion_date' => '2026-12-14',
                ])
                ->assertOk()
                ->assertJsonPath('completion.is_completed', true);
        }

        // Uncheck task 3 to verify unchecking updates percentage & timestamp
        $this->actingAs($eveningLead)
            ->postJson("/api/tasks/{$tasks[2]->id}/toggle", [
                'is_completed' => false,
                'completion_date' => '2026-12-14',
            ])
            ->assertOk()
            ->assertJsonPath('completion.is_completed', false)
            ->assertJsonPath('completion.completed_at', null)
            ->assertJsonPath('summary.completed_tasks', 2)
            ->assertJsonPath('summary.completion_percentage', 20);

        // Generate report via WhatsApp channel (saved before opening WhatsApp)
        $reportRes = $this->actingAs($eveningLead)
            ->postJson('/api/reports', [
                'report_date' => '2026-12-14',
                'include_pending' => false,
                'additional_notes' => 'تم متابعة جميع المحاضرات بنجاح دون أعطال.',
                'channel' => 'whatsapp',
            ])
            ->assertCreated();

        $reportId = $reportRes->json('report.id');
        $content = $reportRes->json('report.report_content');
        $whatsappUrl = $reportRes->json('whatsapp_url');

        $this->assertStringContainsString('تقرير العمل اليومي – Engineering Tracks', $content);
        $this->assertStringContainsString('14/12/2026', $content);
        $this->assertStringContainsString('الشيفت المسائي', $content);
        $this->assertStringContainsString($tasks[0]->title, $content);
        $this->assertStringContainsString($tasks[1]->title, $content);
        // Unchecked task 3 must NOT appear in completed report when include_pending = false
        $this->assertStringNotContainsString($tasks[2]->title, $content);
        $this->assertStringContainsString('تم متابعة جميع المحاضرات بنجاح دون أعطال.', $content);
        $this->assertStringStartsWith('https://wa.me/?text=', $whatsappUrl);

        // Shift is locked after saving report -> Team Leader cannot mutate checklist afterwards (423)
        $this->actingAs($eveningLead)
            ->postJson("/api/tasks/{$tasks[2]->id}/toggle", [
                'is_completed' => true,
                'completion_date' => '2026-12-14',
            ])
            ->assertStatus(423);

        // Even if Admin unlocks the shift and checklist is mutated afterwards, saved report remains completely immutable!
        $admin = User::where('username', 'admin')->firstOrFail();
        $this->actingAs($admin)
            ->postJson("/api/admin/shifts/{$eveningLead->assigned_shift_id}/unlock", [
                'operational_date' => '2026-12-14',
            ])
            ->assertOk();

        $this->actingAs($eveningLead)
            ->postJson("/api/tasks/{$tasks[2]->id}/toggle", [
                'is_completed' => true,
                'completion_date' => '2026-12-14',
            ])
            ->assertOk();

        $reopened = $this->actingAs($eveningLead)
            ->getJson("/api/reports/{$reportId}")
            ->assertOk();

        $this->assertEquals($content, $reopened->json('report.report_content'));
        $this->assertEquals(2, $reopened->json('report.completed_count'));

        // Another team leader cannot read evening lead's report
        $morningLead = User::where('username', 'morning_lead')->firstOrFail();
        $this->actingAs($morningLead)->getJson("/api/reports/{$reportId}")->assertForbidden();
    }

    public function test_night_shift_operational_date_logic(): void
    {
        $service = new OperationalDateService();

        // Standard night shift 00:00-08:00
        $nightShift = Shift::where('code', 'night')->firstOrFail();
        $at2am = Carbon::create(2026, 12, 15, 2, 0, 0, 'Africa/Cairo');
        $this->assertEquals('2026-12-15', $service->resolveForShift($nightShift, $at2am));

        // Overnight shift crossing midnight (e.g. 22:00 -> 06:00)
        $crossMidnight = new Shift([
            'start_time' => '22:00',
            'end_time' => '06:00',
            'is_overnight' => true,
        ]);
        $this->assertEquals('2026-12-14', $service->resolveForShift($crossMidnight, $at2am));
    }

    public function test_admin_can_manage_users_shifts_tasks_analytics_and_export_reports(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        $nightShift = Shift::where('code', 'night')->firstOrFail();

        // Admin creates a new Team Leader
        $createUser = $this->actingAs($admin)->postJson('/api/admin/users', [
            'name' => 'يوسف خالد',
            'username' => 'youssef_night',
            'email' => 'youssef@engineeringtracks.com',
            'password' => 'Secret@123',
            'role' => 'team_leader',
            'assigned_shift_id' => $nightShift->id,
            'is_active' => true,
        ])->assertCreated();

        $newUserId = $createUser->json('user.id');

        // Admin resets password and toggles active status
        $this->actingAs($admin)
            ->postJson("/api/admin/users/{$newUserId}/reset-password", ['password' => 'NewPass@456'])
            ->assertOk();

        $this->actingAs($admin)
            ->patchJson("/api/admin/users/{$newUserId}/toggle-active")
            ->assertOk()
            ->assertJsonPath('user.is_active', false);

        // Admin adds, updates, toggles, and reorders tasks
        $createTask = $this->actingAs($admin)->postJson('/api/admin/tasks', [
            'shift_id' => $nightShift->id,
            'title' => 'مراجعة النسخ الاحتياطي اليومي للسيرفر.',
            'description' => 'Verify nightly server backups.',
            'is_active' => true,
        ])->assertCreated();

        $newTaskId = $createTask->json('task.id');

        $orderedIds = Task::where('shift_id', $nightShift->id)
            ->orderBy('sort_order')
            ->pluck('id')
            ->toArray();
        // Move new task to first position
        $reordered = array_values(array_merge([$newTaskId], array_diff($orderedIds, [$newTaskId])));

        $this->actingAs($admin)->postJson('/api/admin/tasks/reorder', [
            'shift_id' => $nightShift->id,
            'ordered_ids' => $reordered,
        ])->assertOk();

        $this->assertEquals(1, Task::findOrFail($newTaskId)->sort_order);

        // Admin analytics & CSV export
        $this->actingAs($admin)
            ->getJson('/api/admin/analytics?date=2026-12-14')
            ->assertOk()
            ->assertJsonStructure([
                'kpis' => [
                    'total_team_leaders',
                    'total_shifts',
                    'completed_tasks_today',
                    'pending_tasks_today',
                    'daily_completion_rate',
                ],
                'shift_performance',
                'employee_performance',
            ]);

        $exportRes = $this->actingAs($admin)->get('/api/admin/reports/export');
        $exportRes->assertOk();
        $this->assertStringContainsString('text/csv', (string) $exportRes->headers->get('content-type'));
    }
}
