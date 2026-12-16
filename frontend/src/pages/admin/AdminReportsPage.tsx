import { useCallback, useEffect, useState } from 'react';
import {
  Copy,
  Download,
  Eye,
  FileText,
  Loader2,
  Lock,
  MessageCircle,
  RotateCcw,
  Search,
  Unlock,
} from 'lucide-react';
import { api, ApiError } from '../../api/client';
import { ReportPreviewModal } from '../../components/ReportPreviewModal';
import { useToast } from '../../context/ToastContext';
import { cn, copyTextToClipboard, formatArabicDateTime } from '../../lib/utils';
import type { ShiftReport, ShiftSummary, User } from '../../types';

export function AdminReportsPage() {
  const { toast } = useToast();

  const [reports, setReports] = useState<ShiftReport[]>([]);
  const [shifts, setShifts] = useState<ShiftSummary[]>([]);
  const [users, setUsers] = useState<User[]>([]);
  const [loading, setLoading] = useState(true);
  const [exporting, setExporting] = useState(false);
  const [unlockingReportId, setUnlockingReportId] = useState<number | null>(null);
  const [selectedReport, setSelectedReport] = useState<ShiftReport | null>(null);

  // Filters
  const [dateFrom, setDateFrom] = useState('');
  const [dateTo, setDateTo] = useState('');
  const [shiftId, setShiftId] = useState('');
  const [userId, setUserId] = useState('');
  const [search, setSearch] = useState('');

  useEffect(() => {
    Promise.all([api.getAdminShifts(), api.getAdminUsers()])
      .then(([sRes, uRes]) => {
        setShifts(sRes.shifts);
        setUsers(uRes.users);
      })
      .catch(() => {});
  }, []);

  const loadReports = useCallback(async () => {
    setLoading(true);
    try {
      const res = await api.getAdminReports({
        date_from: dateFrom || undefined,
        date_to: dateTo || undefined,
        shift_id: shiftId || undefined,
        user_id: userId || undefined,
        search: search || undefined,
      });
      setReports(res.reports);
    } catch (err) {
      toast(err instanceof ApiError ? err.message : 'تعذر تحميل التقارير.', 'error');
    } finally {
      setLoading(false);
    }
  }, [dateFrom, dateTo, shiftId, userId, search, toast]);

  useEffect(() => {
    void loadReports();
  }, [loadReports]);

  const handleResetFilters = () => {
    setDateFrom('');
    setDateTo('');
    setShiftId('');
    setUserId('');
    setSearch('');
  };

  const handleExport = async () => {
    setExporting(true);
    try {
      await api.exportAdminReportsCsv({
        date_from: dateFrom || undefined,
        date_to: dateTo || undefined,
        shift_id: shiftId || undefined,
        user_id: userId || undefined,
        search: search || undefined,
      });
      toast('تم تصدير التقارير بصيغة CSV بنجاح.', 'success');
    } catch (err) {
      toast(err instanceof ApiError ? err.message : 'تعذر تصدير التقارير.', 'error');
    } finally {
      setExporting(false);
    }
  };

  const handleCopy = async (report: ShiftReport) => {
    const ok = await copyTextToClipboard(report.report_content);
    if (ok) {
      toast('تم نسخ نص التقرير إلى الحافظة.', 'success');
    } else {
      toast('تعذر نسخ التقرير.', 'error');
    }
  };

  const handleUnlockShift = async (report: ShiftReport) => {
    setUnlockingReportId(report.id);
    try {
      const res = await api.unlockAdminShift(report.shift_id, report.report_date);
      toast(res.message, 'success');
      await loadReports();
    } catch (err) {
      toast(err instanceof ApiError ? err.message : 'تعذر إعادة فتح الشيفت للتعديل.', 'error');
    } finally {
      setUnlockingReportId(null);
    }
  };

  const hasFilters = Boolean(dateFrom || dateTo || shiftId || userId || search);

  return (
    <div className="space-y-6">
      {/* Header */}
      <div className="flex flex-col justify-between gap-4 rounded-2xl border border-slate-200 bg-white p-5 shadow-xs sm:flex-row sm:items-center">
        <div>
          <h1 className="text-xl font-extrabold text-navy-900">إدارة جميع التقارير اليومية</h1>
          <p className="mt-1 text-sm text-slate-500">
            استعراض وبحث وتصفية جميع تقارير الشيفتات وتصديرها بصيغة CSV متوافقة مع Excel.
          </p>
        </div>

        <button
          type="button"
          disabled={exporting}
          onClick={() => void handleExport()}
          className="inline-flex items-center justify-center gap-2 rounded-xl bg-navy-900 px-4 py-2.5 text-sm font-bold text-white shadow-xs hover:bg-navy-800 disabled:opacity-60"
        >
          {exporting ? (
            <Loader2 className="h-4 w-4 animate-spin" />
          ) : (
            <Download className="h-4 w-4" />
          )}
          <span>تصدير CSV</span>
        </button>
      </div>

      {/* Filters Bar */}
      <div className="grid gap-3 rounded-2xl border border-slate-200 bg-white p-4 shadow-xs sm:grid-cols-2 lg:grid-cols-6">
        <div className="relative lg:col-span-2">
          <Search className="pointer-events-none absolute right-3 top-1/2 h-4 w-4 -translate-y-1/2 text-slate-400" />
          <input
            type="text"
            value={search}
            onChange={(e) => setSearch(e.target.value)}
            placeholder="بحث في محتوى التقرير أو الملاحظات أو المسؤول..."
            className="w-full rounded-xl border border-slate-300 py-2 pl-3 pr-9 text-sm outline-none focus:border-navy-700"
          />
        </div>

        <select
          value={shiftId}
          onChange={(e) => setShiftId(e.target.value)}
          className="rounded-xl border border-slate-300 bg-white px-3 py-2 text-sm font-semibold text-slate-700 outline-none focus:border-navy-700"
        >
          <option value="">كل الشيفتات</option>
          {shifts.map((s) => (
            <option key={s.id} value={String(s.id)}>
              {s.name}
            </option>
          ))}
        </select>

        <select
          value={userId}
          onChange={(e) => setUserId(e.target.value)}
          className="rounded-xl border border-slate-300 bg-white px-3 py-2 text-sm font-semibold text-slate-700 outline-none focus:border-navy-700"
        >
          <option value="">كل المسؤولين</option>
          {users.map((u) => (
            <option key={u.id} value={String(u.id)}>
              {u.name}
            </option>
          ))}
        </select>

        <input
          type="date"
          value={dateFrom}
          onChange={(e) => setDateFrom(e.target.value)}
          title="من تاريخ"
          className="rounded-xl border border-slate-300 px-3 py-2 text-sm font-semibold text-slate-700 outline-none focus:border-navy-700"
        />

        <div className="flex items-center gap-2">
          <input
            type="date"
            value={dateTo}
            onChange={(e) => setDateTo(e.target.value)}
            title="إلى تاريخ"
            className="w-full rounded-xl border border-slate-300 px-3 py-2 text-sm font-semibold text-slate-700 outline-none focus:border-navy-700"
          />
          {hasFilters && (
            <button
              type="button"
              onClick={handleResetFilters}
              className="rounded-xl border border-slate-300 p-2 text-slate-600 hover:bg-slate-50"
              title="مسح الفلاتر"
            >
              <RotateCcw className="h-4 w-4" />
            </button>
          )}
        </div>
      </div>

      {/* Reports Table */}
      <div className="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-xs">
        {loading ? (
          <div className="flex items-center justify-center py-14 text-sm font-semibold text-navy-900">
            <Loader2 className="ml-2 h-5 w-5 animate-spin" />
            <span>جاري تحميل التقارير...</span>
          </div>
        ) : reports.length === 0 ? (
          <div className="px-6 py-16 text-center">
            <FileText className="mx-auto mb-3 h-10 w-10 text-slate-300" />
            <p className="text-base font-bold text-slate-700">لا توجد تقارير مطابقة للتصفية</p>
          </div>
        ) : (
          <div className="overflow-x-auto">
            <table className="w-full text-right text-sm">
              <thead className="border-b border-slate-200 bg-slate-50 text-xs font-bold text-slate-600">
                <tr>
                  <th className="px-5 py-3.5">#</th>
                  <th className="px-5 py-3.5">التاريخ</th>
                  <th className="px-5 py-3.5">الشيفت</th>
                  <th className="px-5 py-3.5">مسؤول الشيفت</th>
                  <th className="px-5 py-3.5">المكتمل</th>
                  <th className="px-5 py-3.5">نسبة الإنجاز</th>
                  <th className="px-5 py-3.5">الحالة</th>
                  <th className="px-5 py-3.5">وقت الحفظ</th>
                  <th className="px-5 py-3.5 text-center">الإجراءات</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100">
                {reports.map((report) => (
                  <tr key={report.id} className="hover:bg-slate-50/70">
                    <td className="whitespace-nowrap px-5 py-3.5 text-xs font-bold text-slate-400">
                      #{report.id}
                    </td>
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
                      <span className="font-extrabold text-navy-900">
                        {report.completion_percentage}%
                      </span>
                    </td>
                    <td className="whitespace-nowrap px-5 py-3.5">
                      <div className="flex flex-wrap items-center gap-1.5">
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
                        {report.is_shift_locked ? (
                          <span className="inline-flex items-center gap-1 rounded-full bg-red-100 px-2 py-0.5 text-[11px] font-bold text-red-800">
                            <Lock className="h-3 w-3" />
                            <span>الشيفت مغلق</span>
                          </span>
                        ) : (
                          <span className="inline-flex items-center gap-1 rounded-full bg-amber-100 px-2 py-0.5 text-[11px] font-bold text-amber-800">
                            <Unlock className="h-3 w-3" />
                            <span>مفتوح للتعديل</span>
                          </span>
                        )}
                      </div>
                    </td>
                    <td className="whitespace-nowrap px-5 py-3.5 text-xs text-slate-500">
                      {formatArabicDateTime(report.created_at)}
                    </td>
                    <td className="whitespace-nowrap px-5 py-3.5">
                      <div className="flex items-center justify-center gap-1.5">
                        {report.is_shift_locked && (
                          <button
                            type="button"
                            disabled={unlockingReportId === report.id}
                            onClick={() => void handleUnlockShift(report)}
                            className="inline-flex items-center gap-1 rounded-lg bg-amber-600 px-2.5 py-1.5 text-xs font-bold text-white shadow-xs hover:bg-amber-700 disabled:opacity-60"
                            title="السماح للشيفت باستكمال التعديل لهذا اليوم"
                          >
                            {unlockingReportId === report.id ? (
                              <Loader2 className="h-3.5 w-3.5 animate-spin" />
                            ) : (
                              <Unlock className="h-3.5 w-3.5" />
                            )}
                            <span>فتح التعديل</span>
                          </button>
                        )}
                        <button
                          type="button"
                          onClick={() => setSelectedReport(report)}
                          className="inline-flex items-center gap-1 rounded-lg border border-slate-200 bg-white px-2.5 py-1.5 text-xs font-bold text-navy-900 hover:bg-slate-50"
                        >
                          <Eye className="h-3.5 w-3.5" />
                          <span>عرض</span>
                        </button>
                        <button
                          type="button"
                          onClick={() => void handleCopy(report)}
                          className="rounded-lg bg-navy-50 p-1.5 text-navy-900 hover:bg-navy-100"
                          title="نسخ التقرير"
                        >
                          <Copy className="h-4 w-4" />
                        </button>
                        <a
                          href={report.whatsapp_url}
                          target="_blank"
                          rel="noopener noreferrer"
                          className="rounded-lg bg-emerald-50 p-1.5 text-emerald-700 hover:bg-emerald-100"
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
