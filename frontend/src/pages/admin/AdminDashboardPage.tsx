import { useCallback, useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import {
  Activity,
  BarChart3,
  Calendar,
  CheckCircle2,
  Clock,
  FileText,
  Layers,
  Loader2,
  Lock,
  TrendingUp,
  Unlock,
  Users,
} from 'lucide-react';
import { api, ApiError } from '../../api/client';
import { AdminMxcStoragePanel } from '../../components/AdminMxcStoragePanel';
import { useToast } from '../../context/ToastContext';
import { cn } from '../../lib/utils';
import type { AdminAnalytics } from '../../types';

export function AdminDashboardPage() {
  const { toast } = useToast();

  const [date, setDate] = useState<string>('');
  const [analytics, setAnalytics] = useState<AdminAnalytics | null>(null);
  const [loading, setLoading] = useState(true);
  const [unlockingShiftId, setUnlockingShiftId] = useState<number | null>(null);
  const [openingUserId, setOpeningUserId] = useState<number | null>(null);

  const loadAnalytics = useCallback(
    async (targetDate?: string) => {
      setLoading(true);
      try {
        const data = await api.getAdminAnalytics(targetDate || undefined);
        setAnalytics(data);
        setDate(data.date);
      } catch (err) {
        toast(err instanceof ApiError ? err.message : 'تعذر تحميل التحليلات.', 'error');
      } finally {
        setLoading(false);
      }
    },
    [toast]
  );

  useEffect(() => {
    void loadAnalytics();
  }, [loadAnalytics]);

  const handleDateChange = (newDate: string) => {
    setDate(newDate);
    void loadAnalytics(newDate);
  };

  const handleOpenNewShift = async (shiftId: number) => {
    if (!analytics) return;
    setUnlockingShiftId(shiftId);
    try {
      const res = await api.openNewShiftForShift(shiftId, analytics.date);
      toast(res.message, 'success');
      await loadAnalytics(analytics.date);
    } catch (err) {
      toast(err instanceof ApiError ? err.message : 'تعذر فتح شيفت جديد.', 'error');
    } finally {
      setUnlockingShiftId(null);
    }
  };

  const handleOpenNewShiftForUser = async (userId: number) => {
    if (!analytics) return;
    setOpeningUserId(userId);
    try {
      const res = await api.openNewShiftForUser(userId, { operational_date: analytics.date });
      toast(res.message, 'success');
      await loadAnalytics(analytics.date);
    } catch (err) {
      toast(err instanceof ApiError ? err.message : 'تعذر فتح شيفت جديد للموظف.', 'error');
    } finally {
      setOpeningUserId(null);
    }
  };

  if (loading && !analytics) {
    return (
      <div className="flex min-h-[50vh] items-center justify-center text-sm font-semibold text-navy-900">
        <Loader2 className="ml-2 h-5 w-5 animate-spin" />
        <span>جاري تحميل تحليلات الإدارة...</span>
      </div>
    );
  }

  if (!analytics) return null;

  const { kpis, shift_performance, employee_performance } = analytics;

  return (
    <div className="space-y-6">
      {/* Header */}
      <div className="flex flex-col justify-between gap-4 rounded-2xl border border-slate-200 bg-white p-5 shadow-xs sm:flex-row sm:items-center">
        <div>
          <h1 className="text-xl font-extrabold text-navy-900">
            لوحة تحكم مدير النظام – التحليلات التشغيلية
          </h1>
          <p className="mt-1 text-sm text-slate-500">
            نظرة شاملة على أداء الشيفتات الثلاثة، نسب الإنجاز اليومية، ومتابعة مسؤولي الشيفتات.
          </p>
        </div>

        <div className="flex flex-wrap items-center gap-3">
          <div className="flex items-center gap-2 rounded-xl border border-slate-300 bg-slate-50 px-3 py-1.5">
            <Calendar className="h-4 w-4 text-navy-700" />
            <label htmlFor="analytics-date" className="text-xs font-semibold text-slate-600">
              التاريخ:
            </label>
            <input
              id="analytics-date"
              type="date"
              value={date}
              onChange={(e) => handleDateChange(e.target.value)}
              className="bg-transparent text-sm font-bold text-navy-900 outline-none"
            />
          </div>
          <Link
            to="/admin/reports"
            className="inline-flex items-center gap-1.5 rounded-xl bg-navy-900 px-4 py-2 text-xs font-bold text-white hover:bg-navy-800"
          >
            <FileText className="h-4 w-4" />
            <span>استعراض التقارير</span>
          </Link>
        </div>
      </div>

      {/* KPI Cards */}
      <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-5">
        <div className="rounded-2xl border border-slate-200 bg-white p-5 shadow-xs">
          <div className="flex items-center justify-between">
            <span className="text-xs font-semibold text-slate-500">مسؤولو الشيفتات</span>
            <div className="flex h-9 w-9 items-center justify-center rounded-xl bg-navy-50 text-navy-900">
              <Users className="h-5 w-5" />
            </div>
          </div>
          <p className="mt-3 text-2xl font-extrabold text-navy-900">
            {kpis.total_team_leaders}
          </p>
          <p className="mt-0.5 text-xs text-slate-500">
            نشط حالياً: {kpis.active_team_leaders}
          </p>
        </div>

        <div className="rounded-2xl border border-slate-200 bg-white p-5 shadow-xs">
          <div className="flex items-center justify-between">
            <span className="text-xs font-semibold text-slate-500">إجمالي الشيفتات</span>
            <div className="flex h-9 w-9 items-center justify-center rounded-xl bg-blue-50 text-blue-700">
              <Layers className="h-5 w-5" />
            </div>
          </div>
          <p className="mt-3 text-2xl font-extrabold text-navy-900">{kpis.total_shifts}</p>
          <p className="mt-0.5 text-xs text-slate-500">مفعّلة: {kpis.active_shifts}</p>
        </div>

        <div className="rounded-2xl border border-slate-200 bg-white p-5 shadow-xs">
          <div className="flex items-center justify-between">
            <span className="text-xs font-semibold text-slate-500">المهام المكتملة اليوم</span>
            <div className="flex h-9 w-9 items-center justify-center rounded-xl bg-emerald-50 text-emerald-700">
              <CheckCircle2 className="h-5 w-5" />
            </div>
          </div>
          <p className="mt-3 text-2xl font-extrabold text-emerald-700">
            {kpis.completed_tasks_today}
          </p>
          <p className="mt-0.5 text-xs text-slate-500">
            من أصل {kpis.expected_tasks_today} مهمة
          </p>
        </div>

        <div className="rounded-2xl border border-slate-200 bg-white p-5 shadow-xs">
          <div className="flex items-center justify-between">
            <span className="text-xs font-semibold text-slate-500">المهام المتبقية</span>
            <div className="flex h-9 w-9 items-center justify-center rounded-xl bg-amber-50 text-amber-600">
              <Clock className="h-5 w-5" />
            </div>
          </div>
          <p className="mt-3 text-2xl font-extrabold text-amber-600">
            {kpis.pending_tasks_today}
          </p>
          <p className="mt-0.5 text-xs text-slate-500">
            تقارير اليوم: {kpis.reports_today_count}
          </p>
        </div>

        <div className="rounded-2xl border border-slate-200 bg-white p-5 shadow-xs">
          <div className="flex items-center justify-between">
            <span className="text-xs font-semibold text-slate-500">نسبة الإنجاز اليومية</span>
            <div className="flex h-9 w-9 items-center justify-center rounded-xl bg-sky-50 text-sky-700">
              <TrendingUp className="h-5 w-5" />
            </div>
          </div>
          <p className="mt-3 text-2xl font-extrabold text-navy-900">
            {kpis.daily_completion_rate}%
          </p>
          <div className="mt-2 h-2 w-full overflow-hidden rounded-full bg-slate-100">
            <div
              className="h-full rounded-full bg-navy-800 transition-all"
              style={{ width: `${Math.min(100, kpis.daily_completion_rate)}%` }}
            />
          </div>
        </div>
      </div>

      {/* Shift Performance Comparison */}
      <section className="rounded-2xl border border-slate-200 bg-white p-6 shadow-xs">
        <div className="mb-5 flex items-center justify-between">
          <div className="flex items-center gap-2">
            <BarChart3 className="h-5 w-5 text-navy-800" />
            <h2 className="text-base font-extrabold text-navy-900">
              مقارنة أداء الشيفتات ({analytics.formatted_date})
            </h2>
          </div>
          <Link
            to="/admin/shifts"
            className="text-xs font-bold text-navy-700 hover:underline"
          >
            إدارة الشيفتات والمهام ←
          </Link>
        </div>

        <div className="grid gap-4 md:grid-cols-3">
          {shift_performance.map((sp) => (
            <div
              key={sp.shift_id}
              className="rounded-xl border border-slate-200 bg-slate-50/70 p-4"
            >
              <div className="flex items-start justify-between gap-2">
                <div>
                  <h3 className="text-sm font-extrabold text-navy-900">{sp.shift_name}</h3>
                  <p className="mt-0.5 text-xs text-slate-500">{sp.display_hours}</p>
                </div>
                <span
                  className={cn(
                    'rounded-full px-2.5 py-0.5 text-xs font-extrabold',
                    sp.completion_rate >= 80
                      ? 'bg-emerald-100 text-emerald-800'
                      : sp.completion_rate >= 40
                      ? 'bg-blue-100 text-navy-800'
                      : 'bg-amber-100 text-amber-800'
                  )}
                >
                  {sp.completion_rate}%
                </span>
              </div>

              <div className="mt-3 h-2.5 w-full overflow-hidden rounded-full bg-slate-200">
                <div
                  className={cn(
                    'h-full rounded-full transition-all',
                    sp.completion_rate >= 80
                      ? 'bg-emerald-600'
                      : sp.completion_rate >= 40
                      ? 'bg-navy-700'
                      : 'bg-amber-500'
                  )}
                  style={{ width: `${Math.min(100, sp.completion_rate)}%` }}
                />
              </div>

              <div className="mt-3 grid grid-cols-3 gap-2 border-t border-slate-200/80 pt-3 text-center text-xs">
                <div>
                  <p className="text-slate-500">المكتملة</p>
                  <p className="font-extrabold text-emerald-700">
                    {sp.completed_tasks}/{sp.expected_tasks}
                  </p>
                </div>
                <div>
                  <p className="text-slate-500">المسؤولون</p>
                  <p className="font-extrabold text-navy-900">{sp.assigned_leaders_count}</p>
                </div>
                <div>
                  <p className="text-slate-500">التقارير</p>
                  <p className="font-extrabold text-blue-700">{sp.reports_today_count}</p>
                </div>
              </div>

              <div className="mt-3 flex flex-wrap items-center justify-between gap-2 border-t border-slate-200/80 pt-3">
                {sp.is_locked ? (
                  <span className="inline-flex items-center gap-1 rounded-full bg-red-100 px-2.5 py-0.5 text-[11px] font-bold text-red-800">
                    <Lock className="h-3 w-3" />
                    <span>مغلق بعد حفظ التقرير</span>
                  </span>
                ) : (
                  <span className="inline-flex items-center gap-1 rounded-full bg-emerald-100 px-2.5 py-0.5 text-[11px] font-bold text-emerald-800">
                    <Unlock className="h-3 w-3" />
                    <span>مفتوح للتعديل</span>
                  </span>
                )}
                <button
                  type="button"
                  disabled={unlockingShiftId === sp.shift_id}
                  onClick={() => void handleOpenNewShift(sp.shift_id)}
                  className={cn(
                    'inline-flex items-center gap-1 rounded-lg px-2.5 py-1 text-[11px] font-bold shadow-xs transition disabled:opacity-60',
                    sp.is_locked
                      ? 'bg-amber-600 text-white hover:bg-amber-700'
                      : 'border border-navy-200 bg-navy-50 text-navy-900 hover:bg-navy-100'
                  )}
                  title="فتح شيفت جديد لهذا التاريخ مع فك القفل والسماح بالاستيراد والتعديل"
                >
                  {unlockingShiftId === sp.shift_id ? (
                    <Loader2 className="h-3 w-3 animate-spin" />
                  ) : (
                    <Unlock className="h-3 w-3" />
                  )}
                  <span>{sp.is_locked ? 'فتح شيفت جديد / السماح بالتعديل' : 'فتح شيفت جديد'}</span>
                </button>
              </div>
            </div>
          ))}
        </div>
      </section>

      {/* Employee Performance Table */}
      <section className="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-xs">
        <div className="flex items-center justify-between border-b border-slate-200 px-6 py-4">
          <div className="flex items-center gap-2">
            <Activity className="h-5 w-5 text-navy-800" />
            <h2 className="text-base font-extrabold text-navy-900">
              أداء مسؤولي الشيفتات (Employee Performance)
            </h2>
          </div>
          <Link
            to="/admin/users"
            className="text-xs font-bold text-navy-700 hover:underline"
          >
            إدارة الحسابات ←
          </Link>
        </div>

        <div className="overflow-x-auto">
          <table className="w-full text-right text-sm">
            <thead className="border-b border-slate-200 bg-slate-50 text-xs font-bold text-slate-600">
              <tr>
                <th className="px-5 py-3.5">مسؤول الشيفت</th>
                <th className="px-5 py-3.5">الشيفت المخصص</th>
                <th className="px-5 py-3.5">الحالة</th>
                <th className="px-5 py-3.5">إنجاز اليوم</th>
                <th className="px-5 py-3.5">نسبة اليوم</th>
                <th className="px-5 py-3.5">إجمالي التقارير</th>
                <th className="px-5 py-3.5">متوسط الإنجاز بالتقارير</th>
                <th className="px-5 py-3.5 text-center">إجراء سريع</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-slate-100">
              {employee_performance.map((emp) => (
                <tr key={emp.user_id} className="hover:bg-slate-50/70">
                  <td className="whitespace-nowrap px-5 py-3.5">
                    <p className="font-bold text-navy-900">{emp.name}</p>
                    <p className="text-xs text-slate-500" dir="ltr">
                      @{emp.username}
                    </p>
                  </td>
                  <td className="whitespace-nowrap px-5 py-3.5 font-semibold text-slate-700">
                    {emp.shift_name}
                  </td>
                  <td className="whitespace-nowrap px-5 py-3.5">
                    <span
                      className={cn(
                        'inline-flex rounded-full px-2.5 py-0.5 text-xs font-bold',
                        emp.is_active
                          ? 'bg-emerald-100 text-emerald-800'
                          : 'bg-slate-200 text-slate-600'
                      )}
                    >
                      {emp.is_active ? 'نشط' : 'موقوف'}
                    </span>
                  </td>
                  <td className="whitespace-nowrap px-5 py-3.5 font-bold text-slate-800">
                    {emp.completed_today} / {emp.total_tasks}
                  </td>
                  <td className="whitespace-nowrap px-5 py-3.5">
                    <div className="flex items-center gap-2">
                      <div className="h-2 w-16 overflow-hidden rounded-full bg-slate-100">
                        <div
                          className="h-full rounded-full bg-navy-700"
                          style={{ width: `${Math.min(100, emp.completion_rate_today)}%` }}
                        />
                      </div>
                      <span className="text-xs font-bold text-navy-900">
                        {emp.completion_rate_today}%
                      </span>
                    </div>
                  </td>
                  <td className="whitespace-nowrap px-5 py-3.5 font-bold text-navy-900">
                    {emp.total_reports_count}
                  </td>
                  <td className="whitespace-nowrap px-5 py-3.5 font-bold text-emerald-700">
                    {emp.avg_report_completion}%
                  </td>
                  <td className="whitespace-nowrap px-5 py-3.5 text-center">
                    {emp.shift_id ? (
                      <button
                        type="button"
                        disabled={openingUserId === emp.user_id}
                        onClick={() => void handleOpenNewShiftForUser(emp.user_id)}
                        className="inline-flex items-center gap-1 rounded-lg bg-amber-600 px-3 py-1.5 text-xs font-bold text-white shadow-xs transition hover:bg-amber-700 disabled:opacity-60"
                        title="فتح شيفت جديد لهذا الموظف لتاريخ اليوم مع السماح بالتعديل والاستيراد"
                      >
                        {openingUserId === emp.user_id ? (
                          <Loader2 className="h-3.5 w-3.5 animate-spin" />
                        ) : (
                          <Unlock className="h-3.5 w-3.5" />
                        )}
                        <span>فتح شيفت جديد</span>
                      </button>
                    ) : (
                      <span className="text-xs text-slate-400">—</span>
                    )}
                  </td>
                </tr>
              ))}
              {employee_performance.length === 0 && (
                <tr>
                  <td colSpan={8} className="px-5 py-10 text-center text-sm text-slate-500">
                    لا يوجد مسؤولو شيفتات مسجلون بعد.
                  </td>
                </tr>
              )}
            </tbody>
          </table>
        </div>
      </section>

      {/* MXC Screenshot Weekly Retention & Storage Management */}
      <AdminMxcStoragePanel />
    </div>
  );
}
