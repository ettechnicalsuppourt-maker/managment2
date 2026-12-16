import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import {
  AlertCircle,
  Calendar,
  Check,
  CheckCircle2,
  ClipboardCheck,
  Clock,
  Copy,
  FileText,
  ListTodo,
  Loader2,
  Lock,
  MessageCircle,
  MessageSquarePlus,
  Moon,
  Pencil,
  RefreshCw,
  Save,
  Sparkles,
  Unlock,
  Users,
} from 'lucide-react';
import { api, ApiError } from '../api/client';
import { LectureProductionTracker } from '../components/LectureProductionTracker';
import { MorningHandoverReviewCard } from '../components/MorningHandoverReviewCard';
import { MxcLectureImporter } from '../components/MxcLectureImporter';
import { ShiftActivitiesPanel } from '../components/ShiftActivitiesPanel';
import { ZoomLinksManager } from '../components/ZoomLinksManager';
import { useAuth } from '../context/AuthContext';
import { useToast } from '../context/ToastContext';
import {
  buildLiveArabicReport,
  cn,
  copyTextToClipboard,
  formatArabicDateTime,
  formatArabicTime,
} from '../lib/utils';
import type { ChecklistTask, DashboardResponse, ShiftSummary } from '../types';

function getCurrentCairoDate(): string {
  try {
    return new Intl.DateTimeFormat('en-CA', {
      timeZone: 'Africa/Cairo',
      year: 'numeric',
      month: '2-digit',
      day: '2-digit',
    }).format(new Date());
  } catch {
    return new Date().toISOString().slice(0, 10);
  }
}

export function TeamLeaderDashboard() {
  const { user } = useAuth();
  const { toast } = useToast();

  const isAdmin = user?.role === 'admin';

  const [dashboard, setDashboard] = useState<DashboardResponse | null>(null);
  const [selectedDate, setSelectedDate] = useState<string>('');
  const [selectedShiftId, setSelectedShiftId] = useState<number | undefined>(undefined);
  const [adminShifts, setAdminShifts] = useState<ShiftSummary[]>([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);

  // Per-task interaction states
  const [togglingTaskIds, setTogglingTaskIds] = useState<Record<number, boolean>>({});
  const [expandedNoteTaskId, setExpandedNoteTaskId] = useState<number | null>(null);
  const [noteDrafts, setNoteDrafts] = useState<Record<number, string>>({});
  const [savingNoteId, setSavingNoteId] = useState<number | null>(null);

  // Report generator states
  const [includePending, setIncludePending] = useState<boolean>(false);
  const [additionalNotes, setAdditionalNotes] = useState<string>('');
  const [involvedEmployeesText, setInvolvedEmployeesText] = useState<string>('');
  const [isEditingReport, setIsEditingReport] = useState<boolean>(false);
  const [editedReportText, setEditedReportText] = useState<string | null>(null);
  const [reportSubmitting, setReportSubmitting] = useState<'copy' | 'whatsapp' | 'save' | null>(
    null
  );
  const [unlockingShift, setUnlockingShift] = useState(false);
  const [productionRefreshKey, setProductionRefreshKey] = useState(0);
  const isManualDateRef = useRef(false);

  const resetShiftLocalState = useCallback(() => {
    setIncludePending(false);
    setAdditionalNotes('');
    setInvolvedEmployeesText('');
    setIsEditingReport(false);
    setEditedReportText(null);
    setExpandedNoteTaskId(null);
  }, []);

  // Load shifts list if Admin is previewing checklist
  useEffect(() => {
    if (!isAdmin) return;
    api
      .getAdminShifts()
      .then((res) => setAdminShifts(res.shifts))
      .catch(() => {});
  }, [isAdmin]);

  const fetchDashboard = useCallback(
    async (opts?: { date?: string; shift_id?: number }) => {
      setLoading(true);
      setError(null);
      try {
        const data = await api.getDashboard({
          date: opts?.date || undefined,
          shift_id: opts?.shift_id,
        });
        setDashboard(data);
        setSelectedDate(data.operational_date);
        if (data.shift && isAdmin && !opts?.shift_id) {
          setSelectedShiftId(data.shift.id);
        }
        const drafts: Record<number, string> = {};
        data.tasks.forEach((t) => {
          drafts[t.id] = t.notes || '';
        });
        setNoteDrafts(drafts);
      } catch (err) {
        setError(err instanceof ApiError ? err.message : 'تعذر تحميل بيانات الشيفت.');
      } finally {
        setLoading(false);
      }
    },
    [isAdmin]
  );

  useEffect(() => {
    resetShiftLocalState();
    void fetchDashboard({ shift_id: selectedShiftId });
  }, [fetchDashboard, resetShiftLocalState, selectedShiftId]);

  // Automatically reset & reload the shift when Cairo date rolls over into a new operational day
  useEffect(() => {
    const activeDate = dashboard?.operational_date;
    if (!activeDate) return;

    const checkForNewDay = () => {
      if (isManualDateRef.current) return;
      const cairoToday = getCurrentCairoDate();
      if (cairoToday > activeDate) {
        resetShiftLocalState();
        setProductionRefreshKey((k) => k + 1);
        void fetchDashboard({ shift_id: selectedShiftId });
        toast('بدأ يوم تشغيلي جديد — تم تصفير الشيفت تلقائياً لتاريخ اليوم.', 'info');
      }
    };

    const timer = window.setInterval(checkForNewDay, 60_000);
    const onVisibility = () => {
      if (document.visibilityState === 'visible') {
        checkForNewDay();
      }
    };
    window.addEventListener('focus', checkForNewDay);
    document.addEventListener('visibilitychange', onVisibility);

    return () => {
      window.clearInterval(timer);
      window.removeEventListener('focus', checkForNewDay);
      document.removeEventListener('visibilitychange', onVisibility);
    };
  }, [dashboard?.operational_date, fetchDashboard, resetShiftLocalState, selectedShiftId, toast]);

  const handleDateChange = (newDate: string) => {
    if (!newDate) return;
    isManualDateRef.current = newDate !== getCurrentCairoDate();
    setSelectedDate(newDate);
    resetShiftLocalState();
    setProductionRefreshKey((k) => k + 1);
    void fetchDashboard({ date: newDate, shift_id: selectedShiftId });
  };

  const handleToggleTask = async (task: ChecklistTask) => {
    if (!dashboard || togglingTaskIds[task.id] || (!isAdmin && dashboard.shift_lock?.is_locked)) {
      return;
    }

    const nextCompleted = !task.is_completed;
    setTogglingTaskIds((prev) => ({ ...prev, [task.id]: true }));

    // Optimistic update for crisp responsiveness
    setDashboard((prev) => {
      if (!prev) return prev;
      const updatedTasks = prev.tasks.map((t) =>
        t.id === task.id ? { ...t, is_completed: nextCompleted } : t
      );
      const completedCount = updatedTasks.filter((t) => t.is_completed).length;
      const total = updatedTasks.length;
      return {
        ...prev,
        tasks: updatedTasks,
        summary: {
          ...prev.summary,
          completed_tasks: completedCount,
          pending_tasks: total - completedCount,
          completion_percentage:
            total > 0 ? Math.round((completedCount / total) * 1000) / 10 : 0,
        },
      };
    });

    try {
      const res = await api.toggleTask(task.id, {
        is_completed: nextCompleted,
        completion_date: dashboard.operational_date,
      });

      setDashboard((prev) => {
        if (!prev) return prev;
        return {
          ...prev,
          tasks: prev.tasks.map((t) =>
            t.id === task.id
              ? {
                  ...t,
                  is_completed: res.completion.is_completed,
                  completed_at: res.completion.completed_at,
                  notes: res.completion.notes,
                }
              : t
          ),
          summary: {
            ...prev.summary,
            ...res.summary,
          },
        };
      });
    } catch (err) {
      // Revert on failure
      void fetchDashboard({ date: dashboard.operational_date, shift_id: selectedShiftId });
      toast(
        err instanceof ApiError ? err.message : 'تعذر حفظ حالة المهمة في قاعدة البيانات.',
        'error'
      );
    } finally {
      setTogglingTaskIds((prev) => ({ ...prev, [task.id]: false }));
    }
  };

  const handleSaveTaskNote = async (task: ChecklistTask) => {
    if (!dashboard || (!isAdmin && dashboard.shift_lock?.is_locked)) return;
    setSavingNoteId(task.id);
    try {
      const noteValue = noteDrafts[task.id] ?? '';
      const res = await api.updateTaskNotes(task.id, {
        completion_date: dashboard.operational_date,
        notes: noteValue,
      });
      setDashboard((prev) => {
        if (!prev) return prev;
        return {
          ...prev,
          tasks: prev.tasks.map((t) =>
            t.id === task.id ? { ...t, notes: res.completion.notes } : t
          ),
        };
      });
      setExpandedNoteTaskId(null);
      toast('تم حفظ الملاحظة على المهمة.', 'success');
    } catch (err) {
      toast(err instanceof ApiError ? err.message : 'تعذر حفظ الملاحظة.', 'error');
    } finally {
      setSavingNoteId(null);
    }
  };

  const involvedEmployeesList = useMemo(
    () =>
      involvedEmployeesText
        .split(/[,،\n]+/)
        .map((s) => s.trim())
        .filter(Boolean),
    [involvedEmployeesText]
  );

  const liveReportText = useMemo(() => {
    if (!dashboard?.shift || !user) return '';
    return buildLiveArabicReport({
      shift: dashboard.shift,
      teamLeaderName: user.name,
      reportDate: dashboard.operational_date,
      tasks: dashboard.tasks,
      includePending,
      additionalNotes,
      importedLectures: dashboard.imported_lectures ?? [],
      productionReportData: dashboard.production_report_data,
      zoomReportData: dashboard.zoom_report_data,
      shiftActivities: dashboard.shift_activities ?? [],
      involvedEmployees: involvedEmployeesList,
    });
  }, [dashboard, user, includePending, additionalNotes, involvedEmployeesList]);

  const shiftLock = dashboard?.shift_lock;
  const isShiftLockedForUser = !isAdmin && Boolean(shiftLock?.is_locked);

  const effectiveReportText =
    isShiftLockedForUser && shiftLock?.report_content
      ? shiftLock.report_content
      : editedReportText !== null
      ? editedReportText
      : liveReportText;

  const handleUnlockShift = async () => {
    if (!dashboard?.shift || !isAdmin) return;
    setUnlockingShift(true);
    try {
      const res = await api.unlockAdminShift(dashboard.shift.id, dashboard.operational_date);
      toast(res.message, 'success');
      setProductionRefreshKey((k) => k + 1);
      await fetchDashboard({ date: dashboard.operational_date, shift_id: selectedShiftId });
    } catch (err) {
      toast(err instanceof ApiError ? err.message : 'تعذر إعادة فتح الشيفت.', 'error');
    } finally {
      setUnlockingShift(false);
    }
  };

  const handleRegenerateReport = () => {
    if (isShiftLockedForUser) return;
    setEditedReportText(null);
    setIsEditingReport(false);
    toast('تم إعادة توليد التقرير تلقائياً من أحدث المهام والإنجازات.', 'info');
  };

  const handleCopyReport = async () => {
    if (!dashboard?.shift) return;
    if (isShiftLockedForUser && shiftLock?.report_content) {
      const copied = await copyTextToClipboard(shiftLock.report_content);
      toast(
        copied
          ? 'تم نسخ التقرير المحفوظ بنجاح إلى الحافظة.'
          : 'تعذر النسخ التلقائي للحافظة، يمكنك نسخ النص يدوياً.',
        copied ? 'success' : 'info'
      );
      return;
    }

    setReportSubmitting('copy');
    try {
      const res = await api.createReport({
        shift_id: isAdmin ? dashboard.shift.id : undefined,
        report_date: dashboard.operational_date,
        include_pending: includePending,
        additional_notes: additionalNotes,
        custom_report_content: editedReportText !== null ? editedReportText : undefined,
        involved_employees: involvedEmployeesList,
        channel: 'saved',
      });
      const copied = await copyTextToClipboard(res.report.report_content);
      setIsEditingReport(false);
      setEditedReportText(null);
      setDashboard((prev) =>
        prev
          ? {
              ...prev,
              shift_lock: res.shift_lock ?? prev.shift_lock,
              summary: {
                ...prev.summary,
                reports_generated_today: (prev.summary.reports_generated_today ?? 0) + 1,
              },
            }
          : prev
      );
      setProductionRefreshKey((k) => k + 1);
      toast(
        copied
          ? `${res.message} وتم نسخ التقرير إلى الحافظة.`
          : `${res.message} (تعذر النسخ التلقائي للحافظة).`,
        copied ? 'success' : 'info'
      );
    } catch (err) {
      toast(err instanceof ApiError ? err.message : 'تعذر إنشاء التقرير.', 'error');
    } finally {
      setReportSubmitting(null);
    }
  };

  const handleSendWhatsApp = async () => {
    if (!dashboard?.shift) return;
    if (isShiftLockedForUser && shiftLock?.report_content) {
      setReportSubmitting('whatsapp');
      try {
        let targetUrl = shiftLock.whatsapp_url || '';
        if (shiftLock.report_id && shiftLock.report_status !== 'shared_whatsapp') {
          const sharedRes = await api.markReportShared(shiftLock.report_id);
          targetUrl = sharedRes.whatsapp_url || targetUrl;
          setDashboard((prev) =>
            prev && prev.shift_lock
              ? {
                  ...prev,
                  shift_lock: { ...prev.shift_lock, report_status: 'shared_whatsapp' },
                }
              : prev
          );
        }
        if (targetUrl.length > 4000 || !targetUrl) {
          await copyTextToClipboard(shiftLock.report_content);
          toast('تم نسخ التقرير المحفوظ للحافظة (يمكنك لصقه مباشرة في WhatsApp).', 'success');
          window.open('https://wa.me/', '_blank', 'noopener,noreferrer');
        } else {
          toast('جاري فتح WhatsApp لإرسال التقرير المحفوظ.', 'success');
          window.open(targetUrl, '_blank', 'noopener,noreferrer');
        }
      } catch (err) {
        toast(err instanceof ApiError ? err.message : 'تعذر فتح WhatsApp.', 'error');
      } finally {
        setReportSubmitting(null);
      }
      return;
    }

    setReportSubmitting('whatsapp');
    try {
      // Business rule #8: Save report to database BEFORE opening WhatsApp
      const res = await api.createReport({
        shift_id: isAdmin ? dashboard.shift.id : undefined,
        report_date: dashboard.operational_date,
        include_pending: includePending,
        additional_notes: additionalNotes,
        custom_report_content: editedReportText !== null ? editedReportText : undefined,
        involved_employees: involvedEmployeesList,
        channel: 'whatsapp',
      });
      setIsEditingReport(false);
      setEditedReportText(null);
      setDashboard((prev) =>
        prev
          ? {
              ...prev,
              shift_lock: res.shift_lock ?? prev.shift_lock,
              summary: {
                ...prev.summary,
                reports_generated_today: (prev.summary.reports_generated_today ?? 0) + 1,
              },
            }
          : prev
      );
      setProductionRefreshKey((k) => k + 1);
      if (res.whatsapp_url.length > 4000) {
        await copyTextToClipboard(res.report.report_content);
        toast(
          `${res.message} وتم نسخ النص الكامل للحافظة (يمكنك لصقه مباشرة في WhatsApp).`,
          'success'
        );
        window.open('https://wa.me/', '_blank', 'noopener,noreferrer');
      } else {
        toast(`${res.message} وجاري فتح WhatsApp.`, 'success');
        window.open(res.whatsapp_url, '_blank', 'noopener,noreferrer');
      }
    } catch (err) {
      toast(err instanceof ApiError ? err.message : 'تعذر حفظ التقرير قبل الإرسال.', 'error');
    } finally {
      setReportSubmitting(null);
    }
  };

  const handleSaveOnly = async () => {
    if (!dashboard?.shift || isShiftLockedForUser) return;
    setReportSubmitting('save');
    try {
      const res = await api.createReport({
        shift_id: isAdmin ? dashboard.shift.id : undefined,
        report_date: dashboard.operational_date,
        include_pending: includePending,
        additional_notes: additionalNotes,
        custom_report_content: editedReportText !== null ? editedReportText : undefined,
        involved_employees: involvedEmployeesList,
        channel: 'saved',
      });
      setIsEditingReport(false);
      setEditedReportText(null);
      setDashboard((prev) =>
        prev
          ? {
              ...prev,
              shift_lock: res.shift_lock ?? prev.shift_lock,
              summary: {
                ...prev.summary,
                reports_generated_today: (prev.summary.reports_generated_today ?? 0) + 1,
              },
            }
          : prev
      );
      setProductionRefreshKey((k) => k + 1);
      toast(res.message, 'success');
    } catch (err) {
      toast(err instanceof ApiError ? err.message : 'تعذر حفظ التقرير.', 'error');
    } finally {
      setReportSubmitting(null);
    }
  };

  if (loading && !dashboard) {
    return (
      <div className="flex min-h-[50vh] items-center justify-center">
        <div className="flex items-center gap-2.5 text-sm font-semibold text-navy-900">
          <Loader2 className="h-5 w-5 animate-spin" />
          <span>جاري تحميل قائمة مهام الشيفت...</span>
        </div>
      </div>
    );
  }

  if (error) {
    return (
      <div className="rounded-2xl border border-red-200 bg-red-50 p-6 text-center text-red-800">
        <AlertCircle className="mx-auto mb-2 h-8 w-8 text-red-600" />
        <p className="font-bold">{error}</p>
        <button
          type="button"
          onClick={() => void fetchDashboard({ date: selectedDate, shift_id: selectedShiftId })}
          className="mt-4 rounded-xl bg-navy-900 px-4 py-2 text-sm font-semibold text-white"
        >
          إعادة المحاولة
        </button>
      </div>
    );
  }

  if (!dashboard?.shift) {
    return (
      <div className="rounded-2xl border border-amber-200 bg-amber-50 p-8 text-center">
        <AlertCircle className="mx-auto mb-3 h-10 w-10 text-amber-600" />
        <h2 className="text-lg font-bold text-amber-950">لا يوجد شيفت مخصص حالياً</h2>
        <p className="mt-1 text-sm text-amber-800">
          {dashboard?.message || 'يرجى التواصل مع مدير النظام لتخصيص الشيفت الخاص بك.'}
        </p>
      </div>
    );
  }

  const { shift, summary, tasks } = dashboard;
  const isNightShift = shift.is_overnight || shift.code === 'night';
  const isEveningShift = shift.code === 'evening';
  const importedLectures = dashboard.imported_lectures ?? [];

  return (
    <div className="space-y-6">
      {/* Top Welcome & Date / Shift Selector Bar */}
      <div className="flex flex-col justify-between gap-4 rounded-2xl border border-slate-200 bg-white p-5 shadow-xs sm:flex-row sm:items-center">
        <div>
          <div className="flex flex-wrap items-center gap-2">
            <h1 className="text-xl font-extrabold text-navy-900">
              قائمة مهام {shift.name}
            </h1>
            {shift.is_overnight && (
              <span className="inline-flex items-center gap-1 rounded-full bg-indigo-50 px-2.5 py-0.5 text-xs font-semibold text-indigo-700 ring-1 ring-indigo-200">
                <Moon className="h-3 w-3" />
                <span>شيفت ليلي – مرتبط بتاريخ البداية</span>
              </span>
            )}
          </div>
          <p className="mt-1 text-sm text-slate-500">
            أهلاً بك يا <strong className="text-slate-800">{user?.name}</strong> • ساعات العمل:{' '}
            <span className="font-semibold text-navy-800">{shift.display_hours}</span>
            {shift.display_hours_en ? (
              <span className="mr-1.5 text-xs text-slate-400" dir="ltr">
                ({shift.display_hours_en})
              </span>
            ) : null}
          </p>
        </div>

        <div className="flex flex-wrap items-center gap-3">
          {isAdmin && adminShifts.length > 0 && (
            <div className="flex items-center gap-2">
              <label htmlFor="admin-shift-preview" className="text-xs font-semibold text-slate-600">
                الشيفت:
              </label>
              <select
                id="admin-shift-preview"
                value={selectedShiftId ?? shift.id}
                onChange={(e) => setSelectedShiftId(Number(e.target.value))}
                className="rounded-xl border border-slate-300 bg-slate-50 px-3 py-2 text-sm font-semibold text-navy-900 outline-none focus:border-navy-700"
              >
                {adminShifts.map((s) => (
                  <option key={s.id} value={s.id}>
                    {s.name}
                  </option>
                ))}
              </select>
            </div>
          )}

          <div className="flex items-center gap-2 rounded-xl border border-slate-300 bg-slate-50 px-3 py-1.5">
            <Calendar className="h-4 w-4 text-navy-700" />
            <label htmlFor="operational-date" className="text-xs font-semibold text-slate-600">
              تاريخ التشغيل:
            </label>
            <input
              id="operational-date"
              type="date"
              value={selectedDate}
              onChange={(e) => handleDateChange(e.target.value)}
              className="bg-transparent text-sm font-bold text-navy-900 outline-none"
            />
          </div>
        </div>
      </div>

      {/* Shift Information KPI Cards */}
      <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
        <div className="rounded-2xl border border-slate-200 bg-white p-5 shadow-xs">
          <div className="flex items-center justify-between">
            <span className="text-xs font-semibold text-slate-500">الشيفت وساعات العمل</span>
            <div className="flex h-9 w-9 items-center justify-center rounded-xl bg-navy-50 text-navy-900">
              <Clock className="h-5 w-5" />
            </div>
          </div>
          <p className="mt-3 text-lg font-extrabold text-navy-900">{shift.name}</p>
          <p className="mt-0.5 text-xs font-medium text-slate-500">{shift.display_hours}</p>
        </div>

        <div className="rounded-2xl border border-slate-200 bg-white p-5 shadow-xs">
          <div className="flex items-center justify-between">
            <span className="text-xs font-semibold text-slate-500">إجمالي المهام</span>
            <div className="flex h-9 w-9 items-center justify-center rounded-xl bg-blue-50 text-blue-700">
              <ListTodo className="h-5 w-5" />
            </div>
          </div>
          <p className="mt-3 text-2xl font-extrabold text-navy-900">{summary.total_tasks}</p>
          <p className="mt-0.5 text-xs text-slate-500">مهمة تشغيلية يومية</p>
        </div>

        <div className="rounded-2xl border border-slate-200 bg-white p-5 shadow-xs">
          <div className="flex items-center justify-between">
            <span className="text-xs font-semibold text-slate-500">المهام المكتملة / المتبقية</span>
            <div className="flex h-9 w-9 items-center justify-center rounded-xl bg-emerald-50 text-emerald-700">
              <CheckCircle2 className="h-5 w-5" />
            </div>
          </div>
          <div className="mt-3 flex items-baseline gap-2">
            <span className="text-2xl font-extrabold text-emerald-700">
              {summary.completed_tasks}
            </span>
            <span className="text-xs font-semibold text-slate-400">مكتملة</span>
            <span className="text-slate-300">|</span>
            <span className="text-xl font-bold text-amber-600">{summary.pending_tasks}</span>
            <span className="text-xs font-semibold text-slate-400">قيد التنفيذ</span>
          </div>
          <p className="mt-0.5 text-xs text-slate-500">
            التقارير المحفوظة اليوم: {summary.reports_generated_today ?? 0}
          </p>
        </div>

        <div className="rounded-2xl border border-slate-200 bg-white p-5 shadow-xs">
          <div className="flex items-center justify-between">
            <span className="text-xs font-semibold text-slate-500">نسبة الإنجاز</span>
            <div className="flex h-9 w-9 items-center justify-center rounded-xl bg-sky-50 text-sky-700">
              <ClipboardCheck className="h-5 w-5" />
            </div>
          </div>
          <p className="mt-3 text-2xl font-extrabold text-navy-900">
            {summary.completion_percentage}%
          </p>
          <div className="mt-2 h-2 w-full overflow-hidden rounded-full bg-slate-100">
            <div
              className={cn(
                'h-full rounded-full transition-all duration-300',
                summary.completion_percentage === 100
                  ? 'bg-emerald-600'
                  : summary.completion_percentage >= 50
                  ? 'bg-navy-700'
                  : 'bg-amber-500'
              )}
              style={{ width: `${Math.min(100, summary.completion_percentage)}%` }}
            />
          </div>
        </div>
      </div>

      {/* Shift Locked Banner (shown after shift report is saved) */}
      {shiftLock?.is_locked && (
        <div className="flex flex-wrap items-center justify-between gap-3 rounded-2xl border-2 border-red-300 bg-red-50 px-5 py-4 text-red-950 shadow-xs">
          <div className="flex items-start gap-3">
            <div className="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-red-600 text-white">
              <Lock className="h-5 w-5" />
            </div>
            <div>
              <h2 className="text-sm font-extrabold text-red-900">
                تم إغلاق الشيفت بعد حفظ التقرير – Shift Locked (للقراءة فقط)
              </h2>
              <p className="mt-0.5 text-xs leading-5 text-red-800">
                تم حفظ التقرير
                {shiftLock.locked_by_name ? ` بواسطة ${shiftLock.locked_by_name}` : ''}
                {shiftLock.locked_at ? ` (${formatArabicDateTime(shiftLock.locked_at)})` : ''}
                ، وتم إرسال كافة التعديلات والتسليم تلقائياً
                {shiftLock.handed_over_to_shift_name
                  ? ` إلى ${shiftLock.handed_over_to_shift_name}`
                  : ' للشيفت التالي'}
                .{' '}
                {isAdmin
                  ? 'يمكنك كمدير نظام إعادة فتح الشيفت عند الضرورة.'
                  : 'لا يمكن إجراء أي تعديلات على هذا الشيفت لهذا اليوم.'}
              </p>
            </div>
          </div>

          {isAdmin && (
            <button
              type="button"
              disabled={unlockingShift}
              onClick={() => void handleUnlockShift()}
              className="inline-flex items-center gap-1.5 rounded-xl bg-red-700 px-4 py-2 text-xs font-bold text-white shadow-xs transition hover:bg-red-800 disabled:opacity-60"
            >
              {unlockingShift ? (
                <Loader2 className="h-4 w-4 animate-spin" />
              ) : (
                <Unlock className="h-4 w-4" />
              )}
              <span>إعادة فتح الشيفت للتعديل (Admin)</span>
            </button>
          )}
        </div>
      )}

      {/* Incoming Handover from Previous Shift (shown automatically for ALL shifts) */}
      <MorningHandoverReviewCard handover={dashboard.incoming_handover} />

      {/* Night Shift MXC Screenshot-Based Lecture Import */}
      {isNightShift && (
        <MxcLectureImporter
          shiftId={shift.id}
          operationalDate={dashboard.operational_date}
          isAdmin={isAdmin}
          isLocked={isShiftLockedForUser}
          importedLectures={importedLectures}
          refreshSignal={productionRefreshKey}
          onLecturesChanged={(nextLectures) => {
            setDashboard((prev) =>
              prev
                ? {
                    ...prev,
                    imported_lectures: nextLectures,
                    summary: {
                      ...prev.summary,
                      imported_lectures_count: nextLectures.length,
                    },
                  }
                : prev
            );
          }}
          onProductionChanged={() => {
            setProductionRefreshKey((k) => k + 1);
            void fetchDashboard({ date: dashboard.operational_date, shift_id: selectedShiftId });
          }}
        />
      )}

      {/* Night Shift Zoom Link Assignment Tracker (Full Manage for Night/Admin, Read-Only for Evening/Morning) */}
      <ZoomLinksManager
        operationalDate={dashboard.operational_date}
        refreshSignal={productionRefreshKey}
        isLocked={isShiftLockedForUser}
        onZoomChanged={() => {
          void fetchDashboard({ date: dashboard.operational_date, shift_id: selectedShiftId });
        }}
      />

      {/* Cross-Shift Lecture Production Tracker & Handover (Evening & Night Shifts) */}
      {(isNightShift || isEveningShift) && (
        <LectureProductionTracker
          shiftId={shift.id}
          shiftCode={shift.code}
          isNightShift={isNightShift}
          operationalDate={dashboard.operational_date}
          isAdmin={isAdmin}
          isLocked={isShiftLockedForUser}
          refreshSignal={productionRefreshKey}
          onQueueMutated={() => {
            setProductionRefreshKey((k) => k + 1);
            void fetchDashboard({ date: dashboard.operational_date, shift_id: selectedShiftId });
          }}
        />
      )}

      {/* Main Split Grid: Task Checklist + Dynamic Activities (Right/7 cols) + Report Generator (Left/5 cols) */}
      <div className="grid gap-6 lg:grid-cols-12">
        {/* Daily Task Checklist + Dynamic Operational Activities */}
        <div className="space-y-6 lg:col-span-7">
        <section className="rounded-2xl border border-slate-200 bg-white shadow-xs">
          <div className="flex flex-wrap items-center justify-between gap-2 border-b border-slate-200 px-5 py-4">
            <div>
              <h2 className="text-base font-extrabold text-navy-900">
                قائمة المهام اليومية (Shift Checklist)
              </h2>
              <p className="text-xs text-slate-500">
                يتم حفظ كل مهمة فوراً في قاعدة البيانات مع تسجيل وقت الإنجاز.
              </p>
            </div>
            <span className="rounded-full bg-navy-50 px-3 py-1 text-xs font-bold text-navy-900">
              {summary.completed_tasks} / {summary.total_tasks} مكتملة
            </span>
          </div>

          {tasks.length === 0 ? (
            <div className="p-10 text-center text-sm text-slate-500">
              لا توجد مهام مفعّلة لهذا الشيفت حالياً.
            </div>
          ) : (
            <ul className="divide-y divide-slate-100">
              {tasks.map((task, idx) => {
                const isBusy = Boolean(togglingTaskIds[task.id]);
                const isNoteOpen = expandedNoteTaskId === task.id;

                return (
                  <li
                    key={task.id}
                    className={cn(
                      'px-5 py-4 transition-colors',
                      task.is_completed ? 'bg-emerald-50/35' : 'hover:bg-slate-50/70'
                    )}
                  >
                    <div className="flex items-start gap-3.5">
                      {/* Custom Crisp Checkbox */}
                      <button
                        type="button"
                        role="checkbox"
                        aria-checked={task.is_completed}
                        disabled={isBusy || isShiftLockedForUser}
                        onClick={() => void handleToggleTask(task)}
                        className={cn(
                          'mt-0.5 flex h-6 w-6 shrink-0 items-center justify-center rounded-lg border-2 transition',
                          task.is_completed
                            ? 'border-emerald-600 bg-emerald-600 text-white'
                            : 'border-slate-300 bg-white text-transparent hover:border-navy-700',
                          (isBusy || isShiftLockedForUser) && 'cursor-not-allowed opacity-60'
                        )}
                        aria-label={`تحديد المهمة رقم ${idx + 1}`}
                      >
                        <Check className="h-4 w-4 stroke-[3]" />
                      </button>

                      {/* Task Content */}
                      <div className="min-w-0 flex-1">
                        <div className="flex flex-wrap items-start justify-between gap-2">
                          <button
                            type="button"
                            disabled={isShiftLockedForUser}
                            onClick={() => void handleToggleTask(task)}
                            className="text-right disabled:cursor-default"
                          >
                            <span className="ml-1.5 inline-flex h-5 w-5 items-center justify-center rounded-md bg-slate-100 text-[11px] font-bold text-slate-600">
                              {idx + 1}
                            </span>
                            <span
                              className={cn(
                                'text-sm font-bold leading-6',
                                task.is_completed
                                  ? 'text-slate-500 line-through decoration-emerald-600/60'
                                  : 'text-slate-900'
                              )}
                            >
                              {task.title}
                            </span>
                          </button>

                          <div className="flex shrink-0 items-center gap-2">
                            <span
                              className={cn(
                                'inline-flex items-center rounded-full px-2.5 py-0.5 text-[11px] font-bold',
                                task.is_completed
                                  ? 'bg-emerald-100 text-emerald-800'
                                  : 'bg-amber-100 text-amber-800'
                              )}
                            >
                              {task.is_completed ? 'مكتملة' : 'قيد التنفيذ'}
                            </span>

                            {!isShiftLockedForUser && (
                              <button
                                type="button"
                                onClick={() =>
                                  setExpandedNoteTaskId(isNoteOpen ? null : task.id)
                                }
                                className={cn(
                                  'rounded-lg p-1.5 text-xs transition',
                                  task.notes || isNoteOpen
                                    ? 'bg-blue-50 text-navy-800'
                                    : 'text-slate-400 hover:bg-slate-100 hover:text-slate-700'
                                )}
                                title="إضافة أو تعديل ملاحظة على المهمة"
                              >
                                <MessageSquarePlus className="h-4 w-4" />
                              </button>
                            )}
                          </div>
                        </div>

                        {task.description && (
                          <p
                            className="mt-1 text-xs leading-5 text-slate-500"
                            dir="auto"
                          >
                            {task.description}
                          </p>
                        )}

                        <div className="mt-1.5 flex flex-wrap items-center gap-3 text-[11px] text-slate-500">
                          {task.is_completed && task.completed_at && (
                            <span className="inline-flex items-center gap-1 font-medium text-emerald-700">
                              <Clock className="h-3 w-3" />
                              تم التنفيذ الساعة {formatArabicTime(task.completed_at)}
                            </span>
                          )}
                          {task.notes && !isNoteOpen && (
                            <span className="rounded-md bg-blue-50 px-2 py-0.5 text-navy-800">
                              ملاحظة: {task.notes}
                            </span>
                          )}
                        </div>

                        {/* Inline Task Note Editor */}
                        {isNoteOpen && (
                          <div className="mt-3 flex flex-col gap-2 rounded-xl border border-slate-200 bg-slate-50 p-3 sm:flex-row">
                            <input
                              type="text"
                              value={noteDrafts[task.id] ?? ''}
                              onChange={(e) =>
                                setNoteDrafts((prev) => ({
                                  ...prev,
                                  [task.id]: e.target.value,
                                }))
                              }
                              placeholder="أضف ملاحظة تشغيلية لهذه المهمة..."
                              className="flex-1 rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-xs outline-none focus:border-navy-700"
                            />
                            <div className="flex items-center gap-1.5">
                              <button
                                type="button"
                                disabled={savingNoteId === task.id}
                                onClick={() => void handleSaveTaskNote(task)}
                                className="rounded-lg bg-navy-900 px-3 py-1.5 text-xs font-bold text-white hover:bg-navy-800 disabled:opacity-60"
                              >
                                {savingNoteId === task.id ? 'حفظ...' : 'حفظ الملاحظة'}
                              </button>
                              <button
                                type="button"
                                onClick={() => setExpandedNoteTaskId(null)}
                                className="rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-xs font-semibold text-slate-600 hover:bg-slate-100"
                              >
                                إلغاء
                              </button>
                            </div>
                          </div>
                        )}
                      </div>
                    </div>
                  </li>
                );
              })}
            </ul>
          )}
        </section>

        {/* Dynamic Operational Activities (إضافة إنجاز جديد) */}
        <ShiftActivitiesPanel
          shiftId={shift.id}
          operationalDate={dashboard.operational_date}
          isAdmin={isAdmin}
          isLocked={isShiftLockedForUser}
          activities={dashboard.shift_activities ?? []}
          onActivitiesChanged={(nextActivities) => {
            setDashboard((prev) =>
              prev ? { ...prev, shift_activities: nextActivities } : prev
            );
          }}
        />
        </div>

        {/* Automatic WhatsApp Report Generator */}
        <section className="flex flex-col rounded-2xl border border-slate-200 bg-white shadow-xs lg:col-span-5">
          <div className="border-b border-slate-200 bg-navy-900 px-5 py-4 text-white rounded-t-2xl">
            <div className="flex items-center gap-2">
              <Sparkles className="h-4 w-4 text-sky-300" />
              <h2 className="text-base font-extrabold">
                إنشاء تقرير الشيفت – Generate Shift Report
              </h2>
            </div>
            <p className="mt-1 text-xs text-blue-200">
              يتم توليد التقرير تلقائياً من المهام المكتملة فقط مع إمكانية النسخ أو الإرسال عبر
              WhatsApp.
            </p>
          </div>

          <div className="flex flex-1 flex-col space-y-4 p-5">
            {!isShiftLockedForUser ? (
              <>
                {/* Options */}
                <label className="flex cursor-pointer items-center justify-between rounded-xl border border-slate-200 bg-slate-50 px-3.5 py-2.5 text-sm select-none">
                  <span className="font-semibold text-slate-700">
                    تضمين قسم «المهام غير المكتملة» في التقرير
                  </span>
                  <input
                    type="checkbox"
                    checked={includePending}
                    onChange={(e) => setIncludePending(e.target.checked)}
                    className="h-4 w-4 rounded border-slate-300 text-navy-900 focus:ring-navy-700"
                  />
                </label>

                <div>
                  <label
                    htmlFor="additional-notes"
                    className="mb-1.5 block text-xs font-bold text-slate-700"
                  >
                    ملاحظات إضافية (Team Leader Notes)
                  </label>
                  <textarea
                    id="additional-notes"
                    rows={3}
                    value={additionalNotes}
                    onChange={(e) => setAdditionalNotes(e.target.value)}
                    placeholder="اكتب أي ملاحظات تشغيلية، أعطال تم التعامل معها، أو تسليمات للشيفت التالي..."
                    className="w-full rounded-xl border border-slate-300 bg-white p-3 text-sm text-slate-800 outline-none transition focus:border-navy-700 focus:ring-2 focus:ring-navy-700/15"
                  />
                </div>

                <div>
                  <label
                    htmlFor="involved-employees"
                    className="mb-1.5 flex items-center gap-1.5 text-xs font-bold text-slate-700"
                  >
                    <Users className="h-3.5 w-3.5 text-navy-700" />
                    <span>فريق الشيفت المشارك (اختياري – افصل الأسماء بفاصلة)</span>
                  </label>
                  <input
                    id="involved-employees"
                    type="text"
                    value={involvedEmployeesText}
                    onChange={(e) => setInvolvedEmployeesText(e.target.value)}
                    placeholder="مثال: أحمد علي، محمد سامي"
                    className="w-full rounded-xl border border-slate-300 bg-white px-3 py-2 text-xs text-slate-800 outline-none transition focus:border-navy-700"
                  />
                </div>
              </>
            ) : (
              <div className="flex items-center gap-2 rounded-xl border border-emerald-200 bg-emerald-50 px-3.5 py-2.5 text-xs font-bold text-emerald-900">
                <Lock className="h-4 w-4 shrink-0 text-emerald-700" />
                <span>
                  تم حفظ التقرير النهائي وإغلاق الشيفت وإرسال التعديلات للشيفت التالي. يمكنك نسخ التقرير المحفوظ أو إرساله عبر WhatsApp.
                </span>
              </div>
            )}

            {/* Live & Editable Arabic Report Preview */}
            <div className="flex flex-1 flex-col">
              <div className="mb-1.5 flex flex-wrap items-center justify-between gap-2">
                <span className="flex items-center gap-1.5 text-xs font-bold text-navy-900">
                  <FileText className="h-3.5 w-3.5" />
                  {isShiftLockedForUser
                    ? 'التقرير النهائي المحفوظ (مغلق)'
                    : 'معاينة وتعديل التقرير الجاهز لـ WhatsApp'}
                </span>
                {!isShiftLockedForUser && (
                  <div className="flex items-center gap-1.5">
                    <button
                      type="button"
                      onClick={handleRegenerateReport}
                      className="inline-flex items-center gap-1 rounded-lg border border-slate-200 bg-white px-2 py-1 text-[11px] font-bold text-slate-700 hover:bg-slate-100"
                      title="إعادة توليد التقرير تلقائياً"
                    >
                      <RefreshCw className="h-3 w-3" />
                      <span>توليد التقرير</span>
                    </button>
                    <button
                      type="button"
                      onClick={() => {
                        if (!isEditingReport && editedReportText === null) {
                          setEditedReportText(liveReportText);
                        }
                        setIsEditingReport((v) => !v);
                      }}
                      className={cn(
                        'inline-flex items-center gap-1 rounded-lg px-2 py-1 text-[11px] font-bold transition',
                        isEditingReport
                          ? 'bg-navy-900 text-white'
                          : 'border border-navy-200 bg-navy-50 text-navy-900 hover:bg-navy-100'
                      )}
                    >
                      <Pencil className="h-3 w-3" />
                      <span>{isEditingReport ? 'عرض المعاينة' : 'تعديل النص'}</span>
                    </button>
                  </div>
                )}
              </div>
              {isEditingReport && !isShiftLockedForUser ? (
                <textarea
                  rows={14}
                  value={effectiveReportText}
                  onChange={(e) => setEditedReportText(e.target.value)}
                  className="max-h-96 flex-1 rounded-xl border-2 border-navy-400 bg-white p-3.5 font-sans text-xs leading-6 text-slate-900 outline-none"
                />
              ) : (
                <pre className="max-h-80 flex-1 overflow-y-auto whitespace-pre-wrap rounded-xl border border-slate-200 bg-slate-50 p-4 font-sans text-xs leading-6 text-slate-800">
                  {effectiveReportText}
                </pre>
              )}
              {editedReportText !== null && !isShiftLockedForUser && (
                <p className="mt-1 text-[11px] font-semibold text-amber-700">
                  تم تعديل نص التقرير يدوياً (سيُحفظ النص المعدّل كنسخة ثابتة دون تعديل سجلات المهام).
                </p>
              )}
            </div>

            {!isShiftLockedForUser && (
              <div className="rounded-xl border border-amber-200 bg-amber-50/80 px-3 py-2 text-[11px] font-semibold text-amber-900">
                تنبيه: عند حفظ التقرير سيتم إغلاق الشيفت تلقائياً (لن يمكنك تعديل أي بيانات بعد الحفظ) وإرسال كافة التعديلات للشيفت التالي.
              </div>
            )}

            {/* Action Buttons */}
            <div className="space-y-2.5 pt-1">
              <div className="grid grid-cols-1 gap-2.5 sm:grid-cols-2">
                <button
                  type="button"
                  disabled={reportSubmitting !== null}
                  onClick={() => void handleCopyReport()}
                  className="inline-flex items-center justify-center gap-2 rounded-xl bg-navy-900 px-4 py-3 text-sm font-bold text-white shadow-xs transition hover:bg-navy-800 disabled:opacity-60"
                >
                  {reportSubmitting === 'copy' ? (
                    <Loader2 className="h-4 w-4 animate-spin" />
                  ) : (
                    <Copy className="h-4 w-4" />
                  )}
                  <span>{isShiftLockedForUser ? 'نسخ التقرير المحفوظ' : 'حفظ ونسخ التقرير'}</span>
                </button>

                <button
                  type="button"
                  disabled={reportSubmitting !== null}
                  onClick={() => void handleSendWhatsApp()}
                  className="inline-flex items-center justify-center gap-2 rounded-xl bg-emerald-600 px-4 py-3 text-sm font-bold text-white shadow-xs transition hover:bg-emerald-700 disabled:opacity-60"
                >
                  {reportSubmitting === 'whatsapp' ? (
                    <Loader2 className="h-4 w-4 animate-spin" />
                  ) : (
                    <MessageCircle className="h-4 w-4" />
                  )}
                  <span>إرسال عبر WhatsApp</span>
                </button>
              </div>

              {!isShiftLockedForUser && (
                <button
                  type="button"
                  disabled={reportSubmitting !== null}
                  onClick={() => void handleSaveOnly()}
                  className="inline-flex w-full items-center justify-center gap-2 rounded-xl border border-slate-300 bg-white px-4 py-2 text-xs font-bold text-slate-700 transition hover:bg-slate-50 disabled:opacity-60"
                >
                  {reportSubmitting === 'save' ? (
                    <Loader2 className="h-3.5 w-3.5 animate-spin" />
                  ) : (
                    <Save className="h-3.5 w-3.5" />
                  )}
                  <span>حفظ وإغلاق الشيفت وإرسال للشيفت التالي</span>
                </button>
              )}
            </div>
          </div>
        </section>
      </div>
    </div>
  );
}
