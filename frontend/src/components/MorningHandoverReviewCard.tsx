import { useState } from 'react';
import { ArrowRightLeft, ChevronDown, ChevronUp, FileText, Sparkles } from 'lucide-react';
import { formatArabicDateTime } from '../lib/utils';
import type { ShiftHandoverRecord } from '../types';

interface MorningHandoverReviewCardProps {
  handover: ShiftHandoverRecord | null | undefined;
}

export function MorningHandoverReviewCard({ handover }: MorningHandoverReviewCardProps) {
  const [showFullReport, setShowFullReport] = useState(false);

  if (!handover) {
    return null;
  }

  const snap = handover.summary_snapshot;
  const shiftActivities = snap?.shift_activities ?? [];
  const unfinishedItems = snap?.unfinished_items ?? [];
  const hasTasksMetrics = snap?.total_tasks_count !== undefined;
  const reportContent = snap?.report_content;

  return (
    <section className="rounded-2xl border border-indigo-200 bg-white p-5 shadow-xs">
      <div className="flex flex-wrap items-center justify-between gap-2 border-b border-indigo-100 pb-3">
        <div className="flex items-center gap-2.5">
          <div className="flex h-9 w-9 items-center justify-center rounded-xl bg-indigo-50 text-indigo-700">
            <ArrowRightLeft className="h-5 w-5" />
          </div>
          <div>
            <h2 className="text-sm font-extrabold text-navy-900">
              تسليم وتعديلات الشيفت السابق ({handover.shift_name}) – Incoming Shift Handover
            </h2>
            <p className="text-xs text-slate-500">
              تم إرسال هذه التعديلات تلقائياً بعد حفظ تقرير {handover.shift_name} للمراجعة والاستكمال
            </p>
          </div>
        </div>
        <div className="flex flex-wrap items-center gap-2">
          <span className="rounded-full bg-indigo-50 px-3 py-1 text-[11px] font-bold text-indigo-800">
            {handover.shift_name} ({handover.user_name}) •{' '}
            {formatArabicDateTime(handover.handed_over_at)}
          </span>
          {reportContent && (
            <button
              type="button"
              onClick={() => setShowFullReport((v) => !v)}
              className="inline-flex items-center gap-1 rounded-xl border border-indigo-200 bg-indigo-50/70 px-3 py-1 text-[11px] font-bold text-indigo-900 transition hover:bg-indigo-100"
            >
              <FileText className="h-3.5 w-3.5" />
              <span>{showFullReport ? 'إخفاء التقرير الكامل' : 'عرض التقرير الكامل'}</span>
              {showFullReport ? (
                <ChevronUp className="h-3.5 w-3.5" />
              ) : (
                <ChevronDown className="h-3.5 w-3.5" />
              )}
            </button>
          )}
        </div>
      </div>

      {snap && (
        <div className="mt-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-6">
          {hasTasksMetrics && (
            <div className="rounded-xl bg-navy-50 p-3 text-center">
              <p className="text-[11px] text-navy-800">مهام الشيفت السابق</p>
              <p className="mt-1 text-lg font-extrabold text-navy-900">
                {snap.completed_tasks_count ?? 0} / {snap.total_tasks_count ?? 0}
              </p>
            </div>
          )}
          <div className="rounded-xl bg-slate-50 p-3 text-center">
            <p className="text-[11px] text-slate-500">محاضرات MXC</p>
            <p className="mt-1 text-lg font-extrabold text-navy-900">
              {snap.new_mxc_imports_count ?? 0}
            </p>
          </div>
          <div className="rounded-xl bg-sky-50 p-3 text-center">
            <p className="text-[11px] text-sky-800">روابط Zoom (أُرسلت / الكل)</p>
            <p className="mt-1 text-lg font-extrabold text-sky-900">
              {snap.zoom_sent_count ?? 0} / {snap.zoom_created_count ?? 0}
            </p>
          </div>
          <div className="rounded-xl bg-purple-50 p-3 text-center">
            <p className="text-[11px] text-purple-800">مرفوعة على Vimeo</p>
            <p className="mt-1 text-lg font-extrabold text-purple-900">
              {snap.total_uploaded_to_vimeo ?? 0}
            </p>
          </div>
          <div className="rounded-xl bg-indigo-50 p-3 text-center">
            <p className="text-[11px] text-indigo-800">قيد المونتاج / المعالجة</p>
            <p className="mt-1 text-lg font-extrabold text-indigo-900">
              {(snap.total_editing ?? 0) +
                (snap.total_processing ?? 0) +
                (snap.total_in_progress ?? 0)}
            </p>
          </div>
          <div className="rounded-xl bg-amber-50 p-3 text-center">
            <p className="text-[11px] text-amber-800">معلّقة / تحتاج متابعة</p>
            <p className="mt-1 text-lg font-extrabold text-amber-900">
              {(snap.total_pending ?? 0) + (snap.total_needs_attention ?? 0)}
            </p>
          </div>
        </div>
      )}

      {handover.notes && (
        <div className="mt-3 rounded-xl border border-amber-200 bg-amber-50/70 p-3 text-xs text-amber-950">
          <strong>ملاحظات الشيفت السابق:</strong> {handover.notes}
        </div>
      )}

      {shiftActivities.length > 0 && (
        <div className="mt-3 rounded-xl border border-slate-200 bg-slate-50/70 p-3">
          <p className="mb-1.5 flex items-center gap-1.5 text-xs font-extrabold text-navy-900">
            <Sparkles className="h-3.5 w-3.5 text-indigo-600" />
            <span>أهم الإنجازات والتعديلات المسجلة في {handover.shift_name} ({shiftActivities.length}):</span>
          </p>
          <ul className="space-y-1 pr-4 text-xs text-slate-700 list-disc">
            {shiftActivities.map((act) => (
              <li key={act.id}>
                <span className="font-semibold text-slate-900">{act.description}</span>
                {act.notes ? <span className="text-slate-500"> — {act.notes}</span> : null}
              </li>
            ))}
          </ul>
        </div>
      )}

      {unfinishedItems.length > 0 && (
        <div className="mt-3 rounded-xl border border-amber-200 bg-amber-50/40 p-3">
          <p className="mb-1.5 text-xs font-extrabold text-amber-950">
            محاضرات غير مكتملة للاستكمال ({unfinishedItems.length}):
          </p>
          <div className="flex flex-wrap gap-1.5">
            {unfinishedItems.slice(0, 12).map((item) => (
              <span
                key={item.production_id}
                className="inline-flex items-center gap-1 rounded-lg bg-white px-2.5 py-1 text-[11px] font-semibold text-slate-800 ring-1 ring-amber-200"
              >
                <span dir="ltr">{item.course_title}</span>
                {item.lecture_number ? <span>• {item.lecture_number}</span> : null}
                <span className="text-amber-700">({item.status_label})</span>
              </span>
            ))}
            {unfinishedItems.length > 12 && (
              <span className="inline-flex items-center rounded-lg bg-amber-100 px-2.5 py-1 text-[11px] font-bold text-amber-900">
                +{unfinishedItems.length - 12} أخرى
              </span>
            )}
          </div>
        </div>
      )}

      {showFullReport && reportContent && (
        <pre className="mt-3 max-h-80 overflow-y-auto whitespace-pre-wrap rounded-xl border border-indigo-200 bg-slate-50 p-4 font-sans text-xs leading-6 text-slate-800">
          {reportContent}
        </pre>
      )}
    </section>
  );
}
