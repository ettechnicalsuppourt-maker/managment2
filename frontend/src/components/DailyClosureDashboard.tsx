import { useState } from 'react';
import {
  AlertTriangle,
  CheckCircle2,
  Lock,
  Loader2,
  RefreshCw,
  Send,
  ShieldCheck,
  Unlock,
} from 'lucide-react';
import { api, ApiError } from '../api/client';
import { useToast } from '../context/ToastContext';
import { cn } from '../lib/utils';
import type { DailyClosureRemainingLecture, DailyClosureStatus } from '../types';

interface DailyClosureDashboardProps {
  closure: DailyClosureStatus | null;
  loading: boolean;
  shiftId: number;
  operationalDate?: string;
  onRefresh: () => void;
  onLectureUpdated: () => void;
}

const STATUS_BREAKDOWN_LABELS: Array<{
  key: keyof DailyClosureStatus['status_breakdown'];
  label: string;
  badgeClass: string;
}> = [
  { key: 'not_in_production', label: 'لم تُرسل للإنتاج', badgeClass: 'bg-slate-100 text-slate-700' },
  { key: 'pending', label: 'قيد الانتظار (Pending)', badgeClass: 'bg-amber-100 text-amber-900' },
  { key: 'in_progress', label: 'جاري العمل (In Progress)', badgeClass: 'bg-blue-100 text-blue-900' },
  { key: 'processing', label: 'معالجة (Processing)', badgeClass: 'bg-cyan-100 text-cyan-900' },
  { key: 'editing', label: 'مونتاج (Editing)', badgeClass: 'bg-indigo-100 text-indigo-900' },
  {
    key: 'uploaded_to_vimeo',
    label: 'مرفوعة على Vimeo (بانتظار الإغلاق النهائي)',
    badgeClass: 'bg-sky-100 text-sky-900',
  },
  { key: 'needs_attention', label: 'يحتاج متابعة (Needs Attention)', badgeClass: 'bg-red-100 text-red-900' },
];

export function DailyClosureDashboard({
  closure,
  loading,
  shiftId,
  operationalDate,
  onRefresh,
  onLectureUpdated,
}: DailyClosureDashboardProps) {
  const { toast } = useToast();
  const [busyLectureId, setBusyLectureId] = useState<number | null>(null);

  if (!closure && loading) {
    return (
      <div className="flex items-center justify-center rounded-xl border border-slate-200 bg-slate-50 p-4 text-xs text-slate-500">
        <Loader2 className="ml-2 h-4 w-4 animate-spin" />
        <span>جاري فحص حالة إغلاق اليوم التشغيلي السابق...</span>
      </div>
    );
  }

  if (!closure) {
    return null;
  }

  const pct =
    closure.total_lectures_count > 0
      ? Math.round((closure.completed_lectures_count / closure.total_lectures_count) * 100)
      : 100;

  const handleConfirmComplete = async (row: DailyClosureRemainingLecture) => {
    if (!row.production_id) return;
    const confirmed = window.confirm(
      `تأكيد الإغلاق النهائي للمحاضرة:\n${row.display_course_title}${row.lecture_number ? ` – ${row.lecture_number}` : ''}\n\nهل تم إنهاء ومراجعة جميع خطوات الإنتاج والرفع فعلياً؟`
    );
    if (!confirmed) return;

    setBusyLectureId(row.lecture_id);
    try {
      const res = await api.updateProductionStatus(row.production_id, {
        status: 'completed',
        operational_date: operationalDate,
      });
      toast(res.message || 'تم تأكيد إغلاق المحاضرة كمكتملة بنجاح.', 'success');
      onLectureUpdated();
    } catch (err) {
      toast(err instanceof ApiError ? err.message : 'تعذر إغلاق المحاضرة.', 'error');
    } finally {
      setBusyLectureId(null);
    }
  };

  const handleSubmitToProduction = async (row: DailyClosureRemainingLecture) => {
    setBusyLectureId(row.lecture_id);
    try {
      const res = await api.submitToProductionQueue({
        lecture_ids: [row.lecture_id],
        shift_id: shiftId,
        operational_date: operationalDate,
      });
      toast(res.message || 'تم إرسال المحاضرة لقائمة الإنتاج.', 'success');
      onLectureUpdated();
    } catch (err) {
      toast(err instanceof ApiError ? err.message : 'تعذر إرسال المحاضرة لقائمة الإنتاج.', 'error');
    } finally {
      setBusyLectureId(null);
    }
  };

  return (
    <div
      className={cn(
        'rounded-2xl border p-4 shadow-2xs transition',
        closure.is_closed
          ? 'border-emerald-200 bg-emerald-50/50'
          : 'border-red-300 bg-red-50/70'
      )}
    >
      {/* Top Status Header */}
      <div className="flex flex-wrap items-start justify-between gap-3">
        <div className="flex items-start gap-2.5">
          <div
            className={cn(
              'mt-0.5 flex h-9 w-9 shrink-0 items-center justify-center rounded-xl',
              closure.is_closed ? 'bg-emerald-100 text-emerald-700' : 'bg-red-100 text-red-700'
            )}
          >
            {closure.is_closed ? <Unlock className="h-5 w-5" /> : <Lock className="h-5 w-5" />}
          </div>
          <div>
            <div className="flex flex-wrap items-center gap-2">
              <h3 className="text-sm font-extrabold text-navy-900">
                حالة إغلاق اليوم التشغيلي السابق ({closure.previous_operational_date})
              </h3>
              <span
                className={cn(
                  'inline-flex items-center gap-1 rounded-full px-2.5 py-0.5 text-[11px] font-extrabold ring-1',
                  closure.is_closed
                    ? 'bg-emerald-100 text-emerald-800 ring-emerald-300'
                    : 'bg-red-100 text-red-800 ring-red-300'
                )}
              >
                {closure.is_closed ? (
                  <>
                    <ShieldCheck className="h-3.5 w-3.5" />
                    <span>مغلق بالكامل (100%) – الاستيراد متاح</span>
                  </>
                ) : (
                  <>
                    <AlertTriangle className="h-3.5 w-3.5" />
                    <span>غير مغلق – الاستيراد محجوب</span>
                  </>
                )}
              </span>
            </div>
            <p className="mt-1 text-xs text-slate-700">
              {closure.is_closed
                ? 'جميع محاضرات اليوم التشغيلي السابق مكتملة ومغلقة رسمياً. يمكنك الآن رفع لقطات شاشة MXC واستيراد محاضرات اليوم الجديد.'
                : closure.blocking_reason}
            </p>
          </div>
        </div>

        <button
          type="button"
          onClick={onRefresh}
          disabled={loading}
          className="inline-flex items-center gap-1.5 rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-xs font-bold text-slate-700 hover:bg-slate-50 disabled:opacity-50"
        >
          <RefreshCw className={cn('h-3.5 w-3.5', loading && 'animate-spin')} />
          <span>تحديث الحالة</span>
        </button>
      </div>

      {/* KPI Row */}
      <div className="mt-3 grid gap-2.5 sm:grid-cols-4">
        <div className="rounded-xl border border-white/80 bg-white/90 px-3 py-2">
          <p className="text-[11px] font-semibold text-slate-500">إجمالي محاضرات اليوم السابق</p>
          <p className="mt-0.5 text-lg font-extrabold text-navy-900">{closure.total_lectures_count}</p>
        </div>
        <div className="rounded-xl border border-white/80 bg-white/90 px-3 py-2">
          <p className="text-[11px] font-semibold text-slate-500">مكتملة ومغلقة نهائياً</p>
          <p className="mt-0.5 text-lg font-extrabold text-emerald-700">
            {closure.completed_lectures_count}
          </p>
        </div>
        <div className="rounded-xl border border-white/80 bg-white/90 px-3 py-2">
          <p className="text-[11px] font-semibold text-slate-500">غير مكتملة (تمنع الاستيراد)</p>
          <p
            className={cn(
              'mt-0.5 text-lg font-extrabold',
              closure.total_blocking_uncompleted_count > 0 ? 'text-red-700' : 'text-emerald-700'
            )}
          >
            {closure.total_blocking_uncompleted_count}
          </p>
        </div>
        <div className="rounded-xl border border-white/80 bg-white/90 px-3 py-2">
          <div className="flex items-center justify-between text-[11px] font-semibold text-slate-500">
            <span>نسبة الإغلاق</span>
            <span className="font-extrabold text-navy-900">{pct}%</span>
          </div>
          <div className="mt-2 h-2 w-full overflow-hidden rounded-full bg-slate-200">
            <div
              className={cn(
                'h-full rounded-full transition-all',
                closure.is_closed ? 'bg-emerald-600' : 'bg-red-600'
              )}
              style={{ width: `${Math.min(100, pct)}%` }}
            />
          </div>
        </div>
      </div>

      {/* Remaining Status Breakdown & Actionable Table */}
      {!closure.is_closed && closure.remaining_lectures.length > 0 && (
        <div className="mt-4 space-y-3">
          {/* Breakdown Pills */}
          <div className="flex flex-wrap items-center gap-1.5">
            <span className="text-[11px] font-bold text-red-900">توزيع المحاضرات المتبقية:</span>
            {STATUS_BREAKDOWN_LABELS.filter((item) => closure.status_breakdown[item.key] > 0).map(
              (item) => (
                <span
                  key={item.key}
                  className={cn('rounded-full px-2.5 py-0.5 text-[11px] font-bold', item.badgeClass)}
                >
                  {item.label}: {closure.status_breakdown[item.key]}
                </span>
              )
            )}
          </div>

          {/* Remaining Lectures Table */}
          <div className="overflow-x-auto rounded-xl border border-red-200 bg-white">
            <table className="min-w-[760px] w-full text-right text-xs">
              <thead className="border-b border-slate-200 bg-slate-100 text-[11px] font-bold text-slate-700">
                <tr>
                  <th className="px-3 py-2.5">التاريخ التشغيلي</th>
                  <th className="px-3 py-2.5">الكورس والمحاضرة</th>
                  <th className="px-3 py-2.5">الحالة الحالية</th>
                  <th className="px-3 py-2.5">الموظف المسؤول</th>
                  <th className="px-3 py-2.5">إجراء سريع</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100">
                {closure.remaining_lectures.map((row) => {
                  const isBusy = busyLectureId === row.lecture_id;
                  return (
                    <tr key={row.lecture_id} className="hover:bg-slate-50/70">
                      <td className="px-3 py-2.5 font-semibold text-slate-700 whitespace-nowrap">
                        {row.operational_date}
                      </td>
                      <td className="px-3 py-2.5">
                        <div className="font-extrabold text-navy-900" dir="ltr">
                          {row.display_course_title}
                        </div>
                        <div className="text-[11px] text-slate-500">
                          {row.lecture_number || '—'}
                          {row.instructor_name ? ` • ${row.instructor_name}` : ''}
                        </div>
                      </td>
                      <td className="px-3 py-2.5">
                        <span className="inline-flex rounded-full bg-amber-50 px-2.5 py-0.5 text-[11px] font-bold text-amber-900 ring-1 ring-amber-200">
                          {row.status_label}
                        </span>
                      </td>
                      <td className="px-3 py-2.5 font-semibold text-slate-700">
                        {row.responsible_user_name}
                      </td>
                      <td className="px-3 py-2.5">
                        {row.production_id ? (
                          <button
                            type="button"
                            disabled={isBusy}
                            onClick={() => void handleConfirmComplete(row)}
                            className="inline-flex items-center gap-1 rounded-lg bg-emerald-700 px-2.5 py-1 text-[11px] font-bold text-white hover:bg-emerald-800 disabled:opacity-50"
                          >
                            {isBusy ? (
                              <Loader2 className="h-3 w-3 animate-spin" />
                            ) : (
                              <CheckCircle2 className="h-3 w-3" />
                            )}
                            <span>تأكيد الإغلاق النهائي (Completed)</span>
                          </button>
                        ) : (
                          <button
                            type="button"
                            disabled={isBusy}
                            onClick={() => void handleSubmitToProduction(row)}
                            className="inline-flex items-center gap-1 rounded-lg bg-navy-900 px-2.5 py-1 text-[11px] font-bold text-white hover:bg-navy-800 disabled:opacity-50"
                          >
                            {isBusy ? (
                              <Loader2 className="h-3 w-3 animate-spin" />
                            ) : (
                              <Send className="h-3 w-3" />
                            )}
                            <span>إرسال للإنتاج أولاً</span>
                          </button>
                        )}
                      </td>
                    </tr>
                  );
                })}
              </tbody>
            </table>
          </div>
        </div>
      )}
    </div>
  );
}
