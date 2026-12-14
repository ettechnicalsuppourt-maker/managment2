import { useCallback, useEffect, useState } from 'react';
import {
  Calendar,
  Copy,
  Eye,
  FileText,
  Loader2,
  MessageCircle,
  RotateCcw,
} from 'lucide-react';
import { api, ApiError } from '../api/client';
import { ReportPreviewModal } from '../components/ReportPreviewModal';
import { useToast } from '../context/ToastContext';
import { cn, copyTextToClipboard, formatArabicDateTime } from '../lib/utils';
import type { ShiftReport } from '../types';

export function ReportsHistoryPage() {
  const { toast } = useToast();

  const [reports, setReports] = useState<ShiftReport[]>([]);
  const [dateFilter, setDateFilter] = useState('');
  const [loading, setLoading] = useState(true);
  const [selectedReport, setSelectedReport] = useState<ShiftReport | null>(null);

  const loadReports = useCallback(async (date?: string) => {
    setLoading(true);
    try {
      const res = await api.getMyReports(date ? { date } : undefined);
      setReports(res.reports);
    } catch (err) {
      toast(err instanceof ApiError ? err.message : 'تعذر تحميل سجل التقارير.', 'error');
    } finally {
      setLoading(false);
    }
  }, [toast]);

  useEffect(() => {
    void loadReports(dateFilter || undefined);
  }, [loadReports, dateFilter]);

  const handleCopy = async (report: ShiftReport) => {
    const ok = await copyTextToClipboard(report.report_content);
    if (ok) {
      toast('تم نسخ التقرير المحفوظ إلى الحافظة.', 'success');
    } else {
      toast('تعذر نسخ التقرير.', 'error');
    }
  };

  return (
    <div className="space-y-6">
      <div className="flex flex-col justify-between gap-4 rounded-2xl border border-slate-200 bg-white p-5 shadow-xs sm:flex-row sm:items-center">
        <div>
          <h1 className="text-xl font-extrabold text-navy-900">سجل تقارير الشيفت السابقة</h1>
          <p className="mt-1 text-sm text-slate-500">
            جميع التقارير محفوظة بشكل دائم في قاعدة البيانات ولا تتغير محتوياتها عند إعادة فتحها.
          </p>
        </div>

        <div className="flex flex-wrap items-center gap-2.5">
          <div className="flex items-center gap-2 rounded-xl border border-slate-300 bg-slate-50 px-3 py-1.5">
            <Calendar className="h-4 w-4 text-navy-700" />
            <input
              type="date"
              value={dateFilter}
              onChange={(e) => setDateFilter(e.target.value)}
              className="bg-transparent text-sm font-semibold text-navy-900 outline-none"
            />
          </div>
          {dateFilter && (
            <button
              type="button"
              onClick={() => setDateFilter('')}
              className="inline-flex items-center gap-1 rounded-xl border border-slate-300 bg-white px-3 py-2 text-xs font-bold text-slate-600 hover:bg-slate-50"
            >
              <RotateCcw className="h-3.5 w-3.5" />
              <span>الكل</span>
            </button>
          )}
        </div>
      </div>

      <div className="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-xs">
        {loading ? (
          <div className="flex items-center justify-center py-16 text-sm font-semibold text-navy-900">
            <Loader2 className="ml-2 h-5 w-5 animate-spin" />
            <span>جاري تحميل التقارير...</span>
          </div>
        ) : reports.length === 0 ? (
          <div className="px-6 py-16 text-center">
            <FileText className="mx-auto mb-3 h-10 w-10 text-slate-300" />
            <p className="text-base font-bold text-slate-700">لا توجد تقارير محفوظة بعد</p>
            <p className="mt-1 text-sm text-slate-500">
              يمكنك إنشاء وحفظ تقرير الشيفت اليومي من لوحة المهام.
            </p>
          </div>
        ) : (
          <div className="overflow-x-auto">
            <table className="w-full text-right text-sm">
              <thead className="border-b border-slate-200 bg-slate-50 text-xs font-bold text-slate-600">
                <tr>
                  <th className="px-5 py-3.5">التاريخ</th>
                  <th className="px-5 py-3.5">الشيفت</th>
                  <th className="px-5 py-3.5">المسؤول</th>
                  <th className="px-5 py-3.5">المهام المكتملة</th>
                  <th className="px-5 py-3.5">نسبة الإنجاز</th>
                  <th className="px-5 py-3.5">الحالة</th>
                  <th className="px-5 py-3.5">وقت الحفظ</th>
                  <th className="px-5 py-3.5 text-center">الإجراءات</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100">
                {reports.map((report) => (
                  <tr key={report.id} className="hover:bg-slate-50/70">
                    <td className="whitespace-nowrap px-5 py-3.5 font-bold text-navy-900">
                      {report.formatted_date}
                    </td>
                    <td className="whitespace-nowrap px-5 py-3.5 font-semibold text-slate-800">
                      {report.shift_name}
                    </td>
                    <td className="whitespace-nowrap px-5 py-3.5 text-slate-700">
                      {report.team_leader_name}
                    </td>
                    <td className="whitespace-nowrap px-5 py-3.5 font-bold text-emerald-700">
                      {report.completed_count} / {report.total_tasks_count}
                    </td>
                    <td className="whitespace-nowrap px-5 py-3.5">
                      <div className="flex items-center gap-2">
                        <div className="h-2 w-16 overflow-hidden rounded-full bg-slate-100">
                          <div
                            className="h-full rounded-full bg-navy-700"
                            style={{ width: `${Math.min(100, report.completion_percentage)}%` }}
                          />
                        </div>
                        <span className="text-xs font-bold text-navy-900">
                          {report.completion_percentage}%
                        </span>
                      </div>
                    </td>
                    <td className="whitespace-nowrap px-5 py-3.5">
                      <span
                        className={cn(
                          'inline-flex rounded-full px-2.5 py-0.5 text-xs font-bold',
                          report.status === 'shared_whatsapp'
                            ? 'bg-emerald-100 text-emerald-800'
                            : 'bg-blue-100 text-navy-800'
                        )}
                      >
                        {report.status === 'shared_whatsapp' ? 'تمت المشاركة' : 'محفوظ'}
                      </span>
                    </td>
                    <td className="whitespace-nowrap px-5 py-3.5 text-xs text-slate-500">
                      {formatArabicDateTime(report.created_at)}
                    </td>
                    <td className="whitespace-nowrap px-5 py-3.5">
                      <div className="flex items-center justify-center gap-1.5">
                        <button
                          type="button"
                          onClick={() => setSelectedReport(report)}
                          className="inline-flex items-center gap-1 rounded-lg border border-slate-200 bg-white px-2.5 py-1.5 text-xs font-bold text-navy-900 hover:bg-slate-50"
                          title="عرض تفاصيل التقرير"
                        >
                          <Eye className="h-3.5 w-3.5" />
                          <span>عرض</span>
                        </button>
                        <button
                          type="button"
                          onClick={() => void handleCopy(report)}
                          className="inline-flex items-center gap-1 rounded-lg bg-navy-50 px-2.5 py-1.5 text-xs font-bold text-navy-900 hover:bg-navy-100"
                          title="نسخ التقرير"
                        >
                          <Copy className="h-3.5 w-3.5" />
                          <span>نسخ</span>
                        </button>
                        <a
                          href={report.whatsapp_url}
                          target="_blank"
                          rel="noopener noreferrer"
                          className="inline-flex items-center justify-center rounded-lg bg-emerald-50 p-1.5 text-emerald-700 hover:bg-emerald-100"
                          title="مشاركة عبر WhatsApp"
                        >
                          <MessageCircle className="h-4 w-4" />
                        </a>
                      </div>
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      </div>

      <ReportPreviewModal report={selectedReport} onClose={() => setSelectedReport(null)} />
    </div>
  );
}
