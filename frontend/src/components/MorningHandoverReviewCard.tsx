import { useEffect, useState } from 'react';
import { ArrowRightLeft, Loader2 } from 'lucide-react';
import { api } from '../api/client';
import { formatArabicDateTime } from '../lib/utils';
import type { HandoverSummary, ShiftHandoverRecord } from '../types';

interface MorningHandoverReviewCardProps {
  operationalDate: string;
}

export function MorningHandoverReviewCard({ operationalDate }: MorningHandoverReviewCardProps) {
  const [loading, setLoading] = useState(true);
  const [latestHandover, setLatestHandover] = useState<ShiftHandoverRecord | null>(null);
  const [liveSummary, setLiveSummary] = useState<HandoverSummary | null>(null);

  useEffect(() => {
    let active = true;
    setLoading(true);
    api
      .getShiftHandover({ operational_date: operationalDate })
      .then((res) => {
        if (!active) return;
        setLatestHandover(res.latest_handover);
        setLiveSummary(res.live_summary);
      })
      .catch(() => {})
      .finally(() => {
        if (active) setLoading(false);
      });
    return () => {
      active = false;
    };
  }, [operationalDate]);

  if (loading) {
    return (
      <div className="flex items-center gap-2 rounded-2xl border border-slate-200 bg-white p-5 text-xs font-bold text-slate-500 shadow-xs">
        <Loader2 className="h-4 w-4 animate-spin" />
        <span>جاري تحميل ملخص تسليم الشيفت الليلي السابق...</span>
      </div>
    );
  }

  if (!latestHandover && !liveSummary) {
    return null;
  }

  const snap = latestHandover?.summary_snapshot ?? liveSummary;

  return (
    <section className="rounded-2xl border border-indigo-200 bg-white p-5 shadow-xs">
      <div className="flex flex-wrap items-center justify-between gap-2 border-b border-indigo-100 pb-3">
        <div className="flex items-center gap-2">
          <div className="flex h-9 w-9 items-center justify-center rounded-xl bg-indigo-50 text-indigo-700">
            <ArrowRightLeft className="h-5 w-5" />
          </div>
          <div>
            <h2 className="text-sm font-extrabold text-navy-900">
              استلام الشيفت الليلي السابق – Previous Overnight Handover
            </h2>
            <p className="text-xs text-slate-500">
              للمراجعة والمتابعة فقط – لا تُكرر مهام الشيفت الليلي في تقرير الشيفت الصباحي
            </p>
          </div>
        </div>
        {latestHandover && (
          <span className="rounded-full bg-indigo-50 px-3 py-1 text-[11px] font-bold text-indigo-800">
            {latestHandover.shift_name} ({latestHandover.user_name}) •{' '}
            {formatArabicDateTime(latestHandover.handed_over_at)}
          </span>
        )}
      </div>

      {snap && (
        <div className="mt-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-6">
          <div className="rounded-xl bg-slate-50 p-3 text-center">
            <p className="text-[11px] text-slate-500">محاضرات MXC الجديدة</p>
            <p className="mt-1 text-lg font-extrabold text-navy-900">
              {snap.new_mxc_imports_count ?? 0}
            </p>
          </div>
          <div className="rounded-xl bg-sky-50 p-3 text-center">
            <p className="text-[11px] text-sky-800">روابط Zoom المنشأة</p>
            <p className="mt-1 text-lg font-extrabold text-sky-900">
              {snap.zoom_created_count ?? 0}
            </p>
          </div>
          <div className="rounded-xl bg-emerald-50 p-3 text-center">
            <p className="text-[11px] text-emerald-800">روابط أُرسلت للمحاضرين</p>
            <p className="mt-1 text-lg font-extrabold text-emerald-900">
              {snap.zoom_sent_count ?? 0}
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
              {(snap.total_editing ?? 0) + (snap.total_processing ?? 0) + (snap.total_in_progress ?? 0)}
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

      {latestHandover?.notes && (
        <div className="mt-3 rounded-xl border border-amber-200 bg-amber-50/70 p-3 text-xs text-amber-950">
          <strong>ملاحظات الشيفت السابق:</strong> {latestHandover.notes}
        </div>
      )}
    </section>
  );
}
