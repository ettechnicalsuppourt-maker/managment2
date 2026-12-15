import { useCallback, useEffect, useState } from 'react';
import {
  AlertTriangle,
  CalendarClock,
  CheckCircle2,
  HardDrive,
  Loader2,
  RefreshCw,
  ShieldCheck,
  Trash2,
  X,
} from 'lucide-react';
import { api, ApiError } from '../api/client';
import { useToast } from '../context/ToastContext';
import { cn, formatArabicDateTime } from '../lib/utils';
import type { MxcStorageStats } from '../types';

function formatBytes(bytes: number): string {
  if (bytes <= 0) return '0 KB';
  if (bytes < 1024 * 1024) {
    return `${(bytes / 1024).toFixed(1)} KB`;
  }
  return `${(bytes / (1024 * 1024)).toFixed(2)} MB`;
}

export function AdminMxcStoragePanel() {
  const { toast } = useToast();
  const [stats, setStats] = useState<MxcStorageStats | null>(null);
  const [loading, setLoading] = useState(true);
  const [confirmOpen, setConfirmOpen] = useState(false);
  const [runningCleanup, setRunningCleanup] = useState(false);

  const fetchStats = useCallback(async () => {
    setLoading(true);
    try {
      const res = await api.getAdminMxcStorage();
      setStats(res.storage);
    } catch (err) {
      toast(
        err instanceof ApiError ? err.message : 'تعذر تحميل إحصائيات تخزين لقطات MXC.',
        'error'
      );
    } finally {
      setLoading(false);
    }
  }, [toast]);

  useEffect(() => {
    void fetchStats();
  }, [fetchStats]);

  const handleConfirmCleanup = async () => {
    setRunningCleanup(true);
    try {
      const res = await api.runAdminMxcCleanup();
      setStats(res.storage);
      setConfirmOpen(false);
      toast(res.message, 'success');
    } catch (err) {
      toast(
        err instanceof ApiError ? err.message : 'تعذر تنفيذ تنظيف لقطات الشاشة.',
        'error'
      );
    } finally {
      setRunningCleanup(false);
    }
  };

  return (
    <section className="rounded-2xl border border-slate-200 bg-white shadow-xs">
      <div className="flex flex-wrap items-center justify-between gap-3 border-b border-slate-200 px-6 py-4">
        <div className="flex items-center gap-2.5">
          <div className="flex h-9 w-9 items-center justify-center rounded-xl bg-navy-50 text-navy-900">
            <HardDrive className="h-5 w-5" />
          </div>
          <div>
            <h2 className="text-base font-extrabold text-navy-900">
              إدارة تخزين لقطات شاشة MXC – Screenshot Storage Management
            </h2>
            <p className="text-xs text-slate-500">
              تنظيف أسبوعي تلقائي للصور الأقدم من {stats?.retention_days ?? 7} أيام فقط مع حفظ كامل لسجلات المحاضرات والتقارير
            </p>
          </div>
        </div>

        <div className="flex items-center gap-2">
          <button
            type="button"
            onClick={() => void fetchStats()}
            className="inline-flex items-center gap-1.5 rounded-xl border border-slate-300 bg-white px-3 py-2 text-xs font-bold text-slate-700 hover:bg-slate-50"
          >
            <RefreshCw className={cn('h-3.5 w-3.5', loading && 'animate-spin')} />
            <span>تحديث</span>
          </button>

          <button
            type="button"
            disabled={runningCleanup}
            onClick={() => setConfirmOpen(true)}
            className="inline-flex items-center gap-1.5 rounded-xl bg-navy-900 px-4 py-2 text-xs font-bold text-white shadow-xs hover:bg-navy-800 disabled:opacity-50"
          >
            <Trash2 className="h-3.5 w-3.5 text-amber-300" />
            <span>تشغيل التنظيف الآن (Run Cleanup Now)</span>
          </button>
        </div>
      </div>

      {loading && !stats ? (
        <div className="flex items-center justify-center py-10 text-xs text-slate-500">
          <Loader2 className="ml-2 h-4 w-4 animate-spin" />
          <span>جاري تحميل إحصائيات التخزين...</span>
        </div>
      ) : stats ? (
        <div className="space-y-4 p-6">
          {/* 6 Required Storage & Schedule Metrics */}
          <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-6">
            <div className="rounded-xl border border-slate-200 bg-slate-50 p-3.5">
              <p className="text-[11px] font-semibold text-slate-500">إجمالي الصور المرفوعة</p>
              <p className="mt-1 text-xl font-extrabold text-navy-900">{stats.total_uploaded}</p>
            </div>

            <div className="rounded-xl border border-slate-200 bg-slate-50 p-3.5">
              <p className="text-[11px] font-semibold text-slate-500">المساحة المستخدمة حالياً</p>
              <p className="mt-1 text-xl font-extrabold text-navy-900" dir="ltr">
                {formatBytes(stats.total_storage_bytes)}
              </p>
            </div>

            <div className="rounded-xl border border-amber-200 bg-amber-50/70 p-3.5">
              <p className="text-[11px] font-semibold text-amber-800">مجدولة للحذف (&gt;{stats.retention_days} أيام)</p>
              <p className="mt-1 text-xl font-extrabold text-amber-900">
                {stats.scheduled_for_deletion}
              </p>
            </div>

            <div className="rounded-xl border border-emerald-200 bg-emerald-50/70 p-3.5">
              <p className="text-[11px] font-semibold text-emerald-800">تم حذفها بالسياسة</p>
              <p className="mt-1 text-xl font-extrabold text-emerald-900">
                {stats.already_deleted}
              </p>
            </div>

            <div className="rounded-xl border border-slate-200 bg-slate-50 p-3.5">
              <p className="text-[11px] font-semibold text-slate-500">آخر عملية تنظيف</p>
              <p className="mt-1 text-xs font-bold text-slate-800">
                {stats.last_cleanup ? formatArabicDateTime(stats.last_cleanup.executed_at) : 'لم تُنفّذ بعد'}
              </p>
              {stats.last_cleanup && (
                <p className="mt-0.5 text-[10px] text-emerald-700">
                  حُذف {stats.last_cleanup.files_deleted} • وُفّر {formatBytes(stats.last_cleanup.bytes_recovered)}
                </p>
              )}
            </div>

            <div className="rounded-xl border border-indigo-200 bg-indigo-50/60 p-3.5">
              <p className="flex items-center gap-1 text-[11px] font-semibold text-indigo-800">
                <CalendarClock className="h-3.5 w-3.5" />
                <span>التنظيف القادم</span>
              </p>
              <p className="mt-1 text-xs font-bold text-indigo-950">
                {formatArabicDateTime(stats.next_scheduled_cleanup)}
              </p>
              <p className="mt-0.5 text-[10px] text-indigo-700">كل أحد 03:00 ص</p>
            </div>
          </div>

          <div className="flex items-center gap-2 rounded-xl border border-emerald-200 bg-emerald-50/50 px-4 py-2.5 text-xs text-emerald-900">
            <ShieldCheck className="h-4 w-4 shrink-0 text-emerald-700" />
            <span>
              قواعد الأمان مفعّلة: لا يتم حذف أي صورة إلا بعد مرور {stats.retention_days} أيام والتأكد من اكتمال الاستخراج وتأكيد جميع المحاضرات المرتبطة بها. جميع بيانات المحاضرات وروابط Vimeo والتقارير محفوظة دائماً في قاعدة البيانات.
            </span>
          </div>

          {stats.recent_logs.length > 0 && (
            <div className="overflow-x-auto rounded-xl border border-slate-200">
              <table className="w-full text-right text-xs">
                <thead className="border-b border-slate-200 bg-slate-50 text-[11px] font-bold text-slate-600">
                  <tr>
                    <th className="px-4 py-2.5">وقت التنفيذ</th>
                    <th className="px-4 py-2.5">المصدر</th>
                    <th className="px-4 py-2.5">فُحصت</th>
                    <th className="px-4 py-2.5">حُذفت</th>
                    <th className="px-4 py-2.5">تم تخطيها</th>
                    <th className="px-4 py-2.5">المساحة الموفرة</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-slate-100">
                  {stats.recent_logs.slice(0, 5).map((log) => (
                    <tr key={log.id} className="hover:bg-slate-50/70">
                      <td className="px-4 py-2.5 font-semibold text-slate-800">
                        {formatArabicDateTime(log.executed_at)}
                      </td>
                      <td className="px-4 py-2.5 text-slate-600">{log.triggered_by_name}</td>
                      <td className="px-4 py-2.5 font-bold">{log.files_scanned}</td>
                      <td className="px-4 py-2.5 font-bold text-emerald-700">{log.files_deleted}</td>
                      <td className="px-4 py-2.5 font-bold text-amber-700">{log.files_skipped}</td>
                      <td className="px-4 py-2.5 font-bold text-navy-900" dir="ltr">
                        {formatBytes(log.bytes_recovered)}
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          )}
        </div>
      ) : null}

      {/* Confirmation Modal for Manual Cleanup */}
      {confirmOpen && (
        <div
          className="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/65 p-4"
          onClick={() => !runningCleanup && setConfirmOpen(false)}
        >
          <div
            className="w-full max-w-md rounded-2xl bg-white shadow-2xl"
            onClick={(e) => e.stopPropagation()}
          >
            <div className="flex items-center justify-between border-b border-slate-200 px-5 py-4">
              <div className="flex items-center gap-2 text-amber-800">
                <AlertTriangle className="h-5 w-5" />
                <h3 className="text-sm font-extrabold">تأكيد تنظيف لقطات الشاشة</h3>
              </div>
              <button
                type="button"
                disabled={runningCleanup}
                onClick={() => setConfirmOpen(false)}
                className="rounded-lg p-1 text-slate-400 hover:bg-slate-100"
              >
                <X className="h-4 w-4" />
              </button>
            </div>
            <div className="space-y-3 p-5 text-xs leading-6 text-slate-700">
              <p>
                سيتم حذف ملفات الصور الأصلية الأقدم من{' '}
                <strong>{stats?.retention_days ?? 7} أيام</strong> فقط والتي اكتمل استخراجها وتأكيد
                محاضراتها بنجاح.
              </p>
              <div className="flex items-start gap-2 rounded-xl bg-emerald-50 p-3 text-emerald-900">
                <CheckCircle2 className="mt-0.5 h-4 w-4 shrink-0 text-emerald-700" />
                <span>
                  لن يتم حذف أي سجل محاضرات أو روابط Vimeo أو تقارير شيفتات أو سجل تدقيق من قاعدة
                  البيانات.
                </span>
              </div>
            </div>
            <div className="flex justify-end gap-2 border-t border-slate-200 px-5 py-3">
              <button
                type="button"
                disabled={runningCleanup}
                onClick={() => setConfirmOpen(false)}
                className="rounded-xl border border-slate-300 px-4 py-2 text-xs font-bold text-slate-700"
              >
                إلغاء
              </button>
              <button
                type="button"
                disabled={runningCleanup}
                onClick={() => void handleConfirmCleanup()}
                className="inline-flex items-center gap-1.5 rounded-xl bg-navy-900 px-4 py-2 text-xs font-bold text-white hover:bg-navy-800 disabled:opacity-50"
              >
                {runningCleanup ? (
                  <Loader2 className="h-3.5 w-3.5 animate-spin" />
                ) : (
                  <Trash2 className="h-3.5 w-3.5" />
                )}
                <span>تأكيد وتشغيل التنظيف</span>
              </button>
            </div>
          </div>
        </div>
      )}
    </section>
  );
}
