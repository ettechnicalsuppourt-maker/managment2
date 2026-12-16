<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\ShiftReport;
use App\Services\ShiftReportGeneratorService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ReportController extends Controller
{
    public function __construct(
        private readonly ShiftReportGeneratorService $reportGenerator
    ) {}

    public function index(Request $request): JsonResponse
    {
        $query = $this->filteredQuery($request);

        $reports = $query->limit(250)->get()->map(function (ShiftReport $report) {
            return [
                'id' => $report->id,
                'user_id' => $report->user_id,
                'team_leader_name' => $report->user?->name ?? '—',
                'team_leader_username' => $report->user?->username ?? '',
                'shift_id' => $report->shift_id,
                'shift_name' => $report->shift?->name ?? '—',
                'shift_hours' => $report->shift?->display_hours ?? '',
                'report_date' => $report->report_date->format('Y-m-d'),
                'formatted_date' => $report->report_date->format('d/m/Y'),
                'completed_tasks' => $report->completed_tasks ?? [],
                'pending_tasks' => $report->pending_tasks ?? [],
                'completed_count' => $report->completed_count,
                'total_tasks_count' => $report->total_tasks_count,
                'pending_count' => max(0, $report->total_tasks_count - $report->completed_count),
                'additional_notes' => $report->additional_notes,
                'report_content' => $report->report_content,
                'completion_percentage' => (float) $report->completion_percentage,
                'include_pending' => (bool) $report->include_pending,
                'status' => $report->status,
                'shared_via_whatsapp_at' => $report->shared_via_whatsapp_at?->toIso8601String(),
                'is_shift_locked' => $report->unlocked_at === null,
                'unlocked_at' => $report->unlocked_at?->toIso8601String(),
                'whatsapp_url' => $this->reportGenerator->buildWhatsAppUrl($report->report_content),
                'created_at' => $report->created_at?->toIso8601String(),
            ];
        });

        return response()->json([
            'reports' => $reports,
        ]);
    }

    public function export(Request $request): StreamedResponse
    {
        $reports = $this->filteredQuery($request)->get();
        $filename = 'engineering-tracks-reports-'.now()->format('Y-m-d-His').'.csv';

        return response()->streamDownload(function () use ($reports) {
            $handle = fopen('php://output', 'w');
            // UTF-8 BOM for Microsoft Excel Arabic support
            fwrite($handle, "\xEF\xBB\xBF");

            fputcsv($handle, [
                'رقم التقرير',
                'تاريخ التشغيل',
                'الشيفت',
                'مسؤول الشيفت',
                'المهام المكتملة',
                'إجمالي المهام',
                'نسبة الإنجاز %',
                'حالة التقرير',
                'ملاحظات إضافية',
                'تاريخ الإنشاء',
            ]);

            foreach ($reports as $report) {
                fputcsv($handle, [
                    $report->id,
                    $report->report_date->format('d/m/Y'),
                    $report->shift?->name ?? '—',
                    $report->user?->name ?? '—',
                    $report->completed_count,
                    $report->total_tasks_count,
                    $report->completion_percentage.'%',
                    $report->status === ShiftReport::STATUS_SHARED_WHATSAPP ? 'تمت المشاركة عبر WhatsApp' : 'محفوظ',
                    $report->additional_notes ?? '',
                    $report->created_at?->format('Y-m-d H:i:s') ?? '',
                ]);
            }

            fclose($handle);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    private function filteredQuery(Request $request): Builder
    {
        $query = ShiftReport::with(['shift', 'user'])
            ->orderByDesc('report_date')
            ->orderByDesc('created_at');

        if ($date = $request->query('date')) {
            $query->whereDate('report_date', $date);
        }

        if ($dateFrom = $request->query('date_from')) {
            $query->whereDate('report_date', '>=', $dateFrom);
        }

        if ($dateTo = $request->query('date_to')) {
            $query->whereDate('report_date', '<=', $dateTo);
        }

        if ($shiftId = $request->query('shift_id')) {
            $query->where('shift_id', $shiftId);
        }

        if ($userId = $request->query('user_id')) {
            $query->where('user_id', $userId);
        }

        if ($status = $request->query('status')) {
            $query->where('status', $status);
        }

        if ($search = trim((string) $request->query('search', ''))) {
            $query->where(function ($q) use ($search) {
                $q->where('report_content', 'like', "%{$search}%")
                    ->orWhere('additional_notes', 'like', "%{$search}%")
                    ->orWhereHas('user', fn ($uq) => $uq->where('name', 'like', "%{$search}%"));
            });
        }

        return $query;
    }
}
