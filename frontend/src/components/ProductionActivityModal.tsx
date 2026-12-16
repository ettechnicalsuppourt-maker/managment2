import { useState } from 'react';
import {
  AlertTriangle,
  CheckCircle2,
  Clock,
  ExternalLink,
  History,
  Loader2,
  RotateCcw,
  X,
} from 'lucide-react';
import { api, ApiError } from '../api/client';
import { useToast } from '../context/ToastContext';
import { cn, formatArabicDateTime } from '../lib/utils';
import type { LectureProductionItem, ProductionActivityItem } from '../types';

interface ProductionActivityModalProps {
  target: LectureProductionItem | null;
  activities: ProductionActivityItem[];
  loading: boolean;
  isLocked?: boolean;
  operationalDate?: string;
  onClose: () => void;
  onUndoCompleted: () => Promise<void>;
}

export function ProductionActivityModal({
  target,
  activities,
  loading,
  isLocked = false,
  operationalDate,
  onClose,
  onUndoCompleted,
}: ProductionActivityModalProps) {
  const { toast } = useToast();
  const [confirmUndoAct, setConfirmUndoAct] = useState<ProductionActivityItem | null>(null);
  const [undoReason, setUndoReason] = useState('');
  const [undoing, setUndoing] = useState(false);

  if (!target) return null;

  const handleConfirmUndo = async () => {
    if (!confirmUndoAct) return;
    setUndoing(true);
    try {
      const res = await api.undoProductionActivity(
        target.id,
        confirmUndoAct.id,
        undoReason.trim() || undefined,
        operationalDate
      );
      toast(res.message, 'success');
      setConfirmUndoAct(null);
      setUndoReason('');
      await onUndoCompleted();
    } catch (err) {
      toast(
        err instanceof ApiError ? err.message : 'تعذر التراجع عن هذا الإجراء.',
        'error'
      );
    } finally {
      setUndoing(false);
    }
  };

  return (
    <div
      className="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/65 p-4"
      onClick={onClose}
    >
      <div
        className="flex max-h-[88vh] w-full max-w-2xl flex-col overflow-hidden rounded-2xl bg-white shadow-2xl"
        onClick={(e) => e.stopPropagation()}
      >
        {/* Header */}
        <div className="flex items-center justify-between border-b border-slate-200 bg-navy-900 px-5 py-4 text-white">
          <div className="flex items-center gap-2.5">
            <History className="h-5 w-5 text-sky-300" />
            <div>
              <h3 className="text-sm font-extrabold">
                سجل النشاط والتراجع عن الإجراءات (Activity History &amp; Undo)
              </h3>
              <p className="text-xs text-blue-200" dir="ltr">
                {target.display_course_title} {target.lecture_number ? `– ${target.lecture_number}` : ''}
              </p>
            </div>
          </div>
          <button
            type="button"
            onClick={onClose}
            className="rounded-lg p-1 text-blue-200 hover:bg-white/10 hover:text-white"
          >
            <X className="h-4 w-4" />
          </button>
        </div>

        {/* Inline Undo Confirmation Banner */}
        {confirmUndoAct && (
          <div className="border-b border-amber-200 bg-amber-50 p-4">
            <div className="flex items-start gap-2.5">
              <AlertTriangle className="mt-0.5 h-5 w-5 shrink-0 text-amber-700" />
              <div className="flex-1 space-y-2 text-xs text-amber-950">
                <p className="font-extrabold">
                  تأكيد التراجع عن الإجراء: {confirmUndoAct.action_label || confirmUndoAct.action}
                </p>
                <p className="leading-5">
                  سيتم استعادة الحالة السابقة ({confirmUndoAct.from_status || 'pending'}) وإعادة المحاضرة للقائمة المناسبة إذا لزم الأمر. لن يتم حذف سجل التدقيق الأصلي، ولن يتم حذف أي فيديو من منصة Vimeo.
                </p>
                <input
                  type="text"
                  value={undoReason}
                  onChange={(e) => setUndoReason(e.target.value)}
                  placeholder="سبب التراجع (اختياري، مثال: تم اختيار المحاضرة بالخطأ)..."
                  className="w-full rounded-xl border border-amber-300 bg-white px-3 py-2 text-xs outline-none focus:border-navy-700"
                />
                <div className="flex items-center gap-2 pt-1">
                  <button
                    type="button"
                    disabled={undoing}
                    onClick={() => void handleConfirmUndo()}
                    className="inline-flex items-center gap-1.5 rounded-xl bg-amber-700 px-3.5 py-1.5 text-xs font-bold text-white hover:bg-amber-800 disabled:opacity-50"
                  >
                    {undoing ? (
                      <Loader2 className="h-3.5 w-3.5 animate-spin" />
                    ) : (
                      <RotateCcw className="h-3.5 w-3.5" />
                    )}
                    <span>تأكيد التراجع الآن</span>
                  </button>
                  <button
                    type="button"
                    disabled={undoing}
                    onClick={() => {
                      setConfirmUndoAct(null);
                      setUndoReason('');
                    }}
                    className="rounded-xl border border-amber-300 bg-white px-3 py-1.5 text-xs font-bold text-amber-900"
                  >
                    إلغاء
                  </button>
                </div>
              </div>
            </div>
          </div>
        )}

        {/* Timeline Body */}
        <div className="flex-1 overflow-y-auto p-5">
          {loading ? (
            <div className="flex items-center justify-center py-10 text-xs text-slate-500">
              <Loader2 className="ml-2 h-4 w-4 animate-spin" />
              <span>جاري تحميل سجل النشاط...</span>
            </div>
          ) : activities.length === 0 ? (
            <p className="py-8 text-center text-xs text-slate-500">لا توجد سجلات نشاط بعد.</p>
          ) : (
            <ol className="space-y-3">
              {activities.map((act) => (
                <li
                  key={act.id}
                  className={cn(
                    'rounded-xl border p-3.5 text-xs transition',
                    act.is_reversed
                      ? 'border-slate-200 bg-slate-100/70 opacity-80'
                      : act.action === 'rollback'
                      ? 'border-amber-200 bg-amber-50/50'
                      : 'border-slate-200 bg-white'
                  )}
                >
                  <div className="flex flex-wrap items-start justify-between gap-2">
                    <div className="space-y-1">
                      <div className="flex flex-wrap items-center gap-1.5">
                        <span
                          className={cn(
                            'font-extrabold text-navy-900',
                            act.is_reversed && 'line-through text-slate-500'
                          )}
                        >
                          {act.action_label || act.action}
                        </span>
                        {act.is_reversed && (
                          <span className="rounded-full bg-red-100 px-2 py-0.5 text-[10px] font-bold text-red-700">
                            تم التراجع عنه
                          </span>
                        )}
                        {act.is_reported && (
                          <span className="inline-flex items-center gap-0.5 rounded-full bg-emerald-100 px-2 py-0.5 text-[10px] font-bold text-emerald-800">
                            <CheckCircle2 className="h-3 w-3" />
                            <span>تقرير #{act.reported_in_shift_report_id}</span>
                          </span>
                        )}
                      </div>

                      <div className="text-[11px] text-slate-600">
                        بواسطة: <strong>{act.user_name}</strong>
                        {act.shift_name ? ` (${act.shift_name})` : ''}
                      </div>

                      {(act.from_status || act.to_status) && (
                        <div className="text-[11px] text-slate-500">
                          الحالة: <span className="font-semibold">{act.from_status || '—'}</span> ←{' '}
                          <span className="font-bold text-navy-900">{act.to_status || '—'}</span>
                        </div>
                      )}

                      {act.vimeo_url && (
                        <a
                          href={act.vimeo_url}
                          target="_blank"
                          rel="noopener noreferrer"
                          className="inline-flex items-center gap-1 text-[11px] font-bold text-purple-700 hover:underline"
                          dir="ltr"
                        >
                          <ExternalLink className="h-3 w-3" />
                          <span>{act.vimeo_url}</span>
                        </a>
                      )}

                      {act.notes && <p className="text-[11px] text-slate-600">{act.notes}</p>}

                      {act.is_reversed && (
                        <p className="rounded-lg bg-red-50 px-2 py-1 text-[10px] font-semibold text-red-800">
                          تم التراجع بواسطة {act.reversed_by_name || 'مسؤول'} (
                          {formatArabicDateTime(act.reversed_at)})
                          {act.reversal_reason ? ` – ${act.reversal_reason}` : ''}
                        </p>
                      )}
                    </div>

                    <div className="flex flex-col items-end gap-1.5">
                      <span className="inline-flex items-center gap-1 text-[10px] text-slate-500">
                        <Clock className="h-3 w-3" />
                        {formatArabicDateTime(act.created_at)}
                      </span>

                      {!isLocked && act.can_undo ? (
                        <button
                          type="button"
                          onClick={() => setConfirmUndoAct(act)}
                          className="inline-flex items-center gap-1 rounded-lg border border-amber-300 bg-amber-50 px-2.5 py-1 text-[11px] font-bold text-amber-900 hover:bg-amber-100"
                        >
                          <RotateCcw className="h-3 w-3" />
                          <span>التراجع (Undo)</span>
                        </button>
                      ) : !act.is_reversed &&
                        act.action !== 'submitted' &&
                        act.action !== 'rollback' &&
                        act.undo_blocked_reason ? (
                        <span
                          className="max-w-[200px] text-left text-[10px] text-slate-400"
                          title={act.undo_blocked_reason}
                        >
                          {act.undo_blocked_reason}
                        </span>
                      ) : null}
                    </div>
                  </div>
                </li>
              ))}
            </ol>
          )}
        </div>
      </div>
    </div>
  );
}
