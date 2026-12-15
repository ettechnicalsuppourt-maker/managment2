import { CheckCircle2, CircleDashed, Copy, MessageCircle, X } from 'lucide-react';
import { useToast } from '../context/ToastContext';
import { copyTextToClipboard, formatArabicDateTime } from '../lib/utils';
import type { ShiftReport } from '../types';

interface ReportPreviewModalProps {
  report: ShiftReport | null;
  onClose: () => void;
}

export function ReportPreviewModal({ report, onClose }: ReportPreviewModalProps) {
  const { toast } = useToast();

  if (!report) return null;

  const handleCopy = async () => {
    const ok = await copyTextToClipboard(report.report_content);
    if (ok) {
      toast('تم نسخ نص التقرير المحفوظ إلى الحافظة.', 'success');
    } else {
      toast('تعذر نسخ التقرير تلقائياً.', 'error');
    }
  };

  const handleOpenWhatsApp = async () => {
    if (report.whatsapp_url.length > 4000) {
      await copyTextToClipboard(report.report_content);
      toast(
        'التقرير طويل – تم نسخ النص الكامل إلى الحافظة، الصقه مباشرة في WhatsApp دون اقتطاع.',
        'info'
      );
      window.open('https://wa.me/', '_blank', 'noopener,noreferrer');
    } else {
      window.open(report.whatsapp_url, '_blank', 'noopener,noreferrer');
    }
  };

  return (
    <div
      className="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/55 p-4 backdrop-blur-[2px]"
      onClick={onClose}
    >
      <div
        className="flex max-h-[90vh] w-full max-w-3xl flex-col overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-2xl"
        onClick={(e) => e.stopPropagation()}
      >
        {/* Header */}
        <div className="flex items-center justify-between border-b border-slate-200 bg-navy-900 px-6 py-4 text-white">
          <div>
            <h3 className="text-base font-bold">
              تفاصيل التقرير اليومي #{report.id}
            </h3>
            <p className="mt-0.5 text-xs text-blue-200">
              {report.shift_name} • {report.formatted_date} • المسؤول: {report.team_leader_name}
            </p>
          </div>
          <button
            type="button"
            onClick={onClose}
            className="rounded-lg p-1.5 text-blue-200 hover:bg-white/10 hover:text-white"
            aria-label="إغلاق"
          >
            <X className="h-5 w-5" />
          </button>
        </div>

        {/* Body */}
        <div className="flex-1 space-y-5 overflow-y-auto p-6">
          {/* Summary Stats */}
          <div className="grid grid-cols-2 gap-3 sm:grid-cols-4">
            <div className="rounded-xl border border-slate-200 bg-slate-50 p-3 text-center">
              <p className="text-xs text-slate-500">نسبة الإنجاز</p>
              <p className="mt-1 text-lg font-extrabold text-navy-900">
                {report.completion_percentage}%
              </p>
            </div>
            <div className="rounded-xl border border-emerald-200 bg-emerald-50 p-3 text-center">
              <p className="text-xs text-emerald-700">المهام المكتملة</p>
              <p className="mt-1 text-lg font-extrabold text-emerald-700">
                {report.completed_count}
              </p>
            </div>
            <div className="rounded-xl border border-amber-200 bg-amber-50 p-3 text-center">
              <p className="text-xs text-amber-700">غير المكتملة</p>
              <p className="mt-1 text-lg font-extrabold text-amber-700">
                {report.pending_count}
              </p>
            </div>
            <div className="rounded-xl border border-slate-200 bg-slate-50 p-3 text-center">
              <p className="text-xs text-slate-500">وقت الحفظ</p>
              <p className="mt-1 text-xs font-bold text-slate-700">
                {formatArabicDateTime(report.created_at)}
              </p>
            </div>
          </div>

          {/* Frozen Task Breakdown */}
          <div className="grid gap-4 md:grid-cols-2">
            <div className="rounded-xl border border-emerald-200/80 bg-emerald-50/40 p-4">
              <h4 className="mb-2.5 flex items-center gap-1.5 text-sm font-bold text-emerald-900">
                <CheckCircle2 className="h-4 w-4 text-emerald-600" />
                <span>المهام المكتملة ({report.completed_tasks.length})</span>
              </h4>
              {report.completed_tasks.length === 0 ? (
                <p className="text-xs text-slate-500">لم تُسجّل مهام مكتملة في هذا التقرير.</p>
              ) : (
                <ul className="space-y-1.5 text-xs text-slate-800">
                  {report.completed_tasks.map((t, idx) => (
                    <li key={`${t.id}-${idx}`} className="flex gap-1.5 leading-relaxed">
                      <span className="font-bold text-emerald-700">{idx + 1}.</span>
                      <span>
                        {t.title}
                        {t.notes ? (
                          <span className="block text-[11px] text-slate-500">
                            ملاحظة: {t.notes}
                          </span>
                        ) : null}
                      </span>
                    </li>
                  ))}
                </ul>
              )}
            </div>

            <div className="rounded-xl border border-amber-200/80 bg-amber-50/40 p-4">
              <h4 className="mb-2.5 flex items-center gap-1.5 text-sm font-bold text-amber-900">
                <CircleDashed className="h-4 w-4 text-amber-600" />
                <span>المهام غير المكتملة ({report.pending_tasks.length})</span>
              </h4>
              {report.pending_tasks.length === 0 ? (
                <p className="text-xs text-emerald-700">تم إنجاز جميع مهام الشيفت بالكامل.</p>
              ) : (
                <ul className="space-y-1.5 text-xs text-slate-800">
                  {report.pending_tasks.map((t, idx) => (
                    <li key={`${t.id}-${idx}`} className="flex gap-1.5 leading-relaxed">
                      <span className="font-bold text-amber-700">•</span>
                      <span>{t.title}</span>
                    </li>
                  ))}
                </ul>
              )}
            </div>
          </div>

          {/* Exact Frozen Report Text */}
          <div>
            <div className="mb-2 flex items-center justify-between">
              <h4 className="text-sm font-bold text-navy-900">
                نص التقرير المحفوظ (نسخة ثابتة غير قابلة للتغيير)
              </h4>
              <span className="text-[11px] text-slate-500">
                الحالة:{' '}
                {report.status === 'shared_whatsapp'
                  ? 'تمت المشاركة عبر WhatsApp'
                  : 'محفوظ في السجل'}
              </span>
            </div>
            <pre className="whitespace-pre-wrap rounded-xl border border-slate-200 bg-slate-50 p-4 font-sans text-sm leading-7 text-slate-800">
              {report.report_content}
            </pre>
          </div>
        </div>

        {/* Footer Actions */}
        <div className="flex flex-wrap items-center justify-between gap-3 border-t border-slate-200 bg-slate-50 px-6 py-4">
          <button
            type="button"
            onClick={onClose}
            className="rounded-xl border border-slate-300 bg-white px-4 py-2 text-sm font-semibold text-slate-700 hover:bg-slate-100"
          >
            إغلاق
          </button>
          <div className="flex flex-wrap items-center gap-2.5">
            <button
              type="button"
              onClick={handleCopy}
              className="inline-flex items-center gap-2 rounded-xl bg-navy-900 px-4 py-2 text-sm font-semibold text-white hover:bg-navy-800"
            >
              <Copy className="h-4 w-4" />
              <span>نسخ التقرير</span>
            </button>
            <button
              type="button"
              onClick={() => void handleOpenWhatsApp()}
              className="inline-flex items-center gap-2 rounded-xl bg-emerald-600 px-4 py-2 text-sm font-semibold text-white hover:bg-emerald-700"
            >
              <MessageCircle className="h-4 w-4" />
              <span>فتح في WhatsApp</span>
            </button>
          </div>
        </div>
      </div>
    </div>
  );
}
