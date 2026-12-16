import { useCallback, useEffect, useMemo, useState } from 'react';
import {
  AlertTriangle,
  ArrowRightLeft,
  Check,
  CheckCircle2,
  ExternalLink,
  Film,
  History,
  Loader2,
  Play,
  RefreshCw,
  Search,
  Send,
  UploadCloud,
  UserCheck,
  X,
} from 'lucide-react';
import { api, ApiError } from '../api/client';
import { ProductionActivityModal } from './ProductionActivityModal';
import { useAuth } from '../context/AuthContext';
import { useToast } from '../context/ToastContext';
import { cn, formatArabicDateTime } from '../lib/utils';
import type {
  HandoverSummary,
  LectureProductionItem,
  ProductionActivityItem,
  ProductionCounts,
  ProductionStatus,
  ShiftHandoverRecord,
} from '../types';

interface LectureProductionTrackerProps {
  shiftId: number;
  shiftCode: string;
  isNightShift: boolean;
  operationalDate: string;
  isAdmin: boolean;
  isLocked?: boolean;
  refreshSignal?: number;
  onQueueMutated?: () => void;
}

const STATUS_BADGE: Record<ProductionStatus, { label: string; className: string }> = {
  pending: {
    label: 'قيد الانتظار (Pending)',
    className: 'bg-slate-100 text-slate-700 ring-slate-200',
  },
  in_progress: {
    label: 'جاري العمل (In Progress)',
    className: 'bg-blue-50 text-blue-800 ring-blue-200',
  },
  processing: {
    label: 'معالجة (Processing)',
    className: 'bg-cyan-50 text-cyan-800 ring-cyan-200',
  },
  editing: {
    label: 'مونتاج (Editing)',
    className: 'bg-indigo-50 text-indigo-800 ring-indigo-200',
  },
  uploaded_to_vimeo: {
    label: 'تم الرفع على Vimeo',
    className: 'bg-purple-50 text-purple-800 ring-purple-200',
  },
  needs_attention: {
    label: 'يحتاج متابعة (Needs Attention)',
    className: 'bg-amber-50 text-amber-900 ring-amber-300',
  },
  completed: {
    label: 'مكتملة (Completed)',
    className: 'bg-emerald-50 text-emerald-800 ring-emerald-200',
  },
};

export function LectureProductionTracker({
  shiftId,
  isNightShift,
  operationalDate,
  isAdmin,
  isLocked = false,
  refreshSignal = 0,
  onQueueMutated,
}: LectureProductionTrackerProps) {
  const { user } = useAuth();
  const { toast } = useToast();

  const [loading, setLoading] = useState(true);
  const [items, setItems] = useState<LectureProductionItem[]>([]);
  const [counts, setCounts] = useState<ProductionCounts>({
    total: 0,
    pending: 0,
    in_progress: 0,
    uploaded_to_vimeo: 0,
    needs_attention: 0,
    completed: 0,
    unfinished: 0,
    delayed: 0,
  });
  const [previousHandover, setPreviousHandover] = useState<ShiftHandoverRecord | null>(null);
  const [liveHandoverSummary, setLiveHandoverSummary] = useState<HandoverSummary | null>(null);

  // Filters & selection
  const [statusFilter, setStatusFilter] = useState<string>('all');
  const [searchQuery, setSearchQuery] = useState('');
  const [selectedIds, setSelectedIds] = useState<number[]>([]);
  const [claiming, setClaiming] = useState(false);
  const [showAllDates, setShowAllDates] = useState(false);
  const [otherDatesUnfinishedCount, setOtherDatesUnfinishedCount] = useState(0);
  const [otherUnfinishedDates, setOtherUnfinishedDates] = useState<string[]>([]);

  useEffect(() => {
    setShowAllDates(false);
    setStatusFilter('all');
    setSearchQuery('');
    setSelectedIds([]);
    setHandoverNotes('');
  }, [operationalDate, shiftId]);

  // Vimeo Upload Modal
  const [vimeoTarget, setVimeoTarget] = useState<LectureProductionItem | null>(null);
  const [vimeoUrl, setVimeoUrl] = useState('');
  const [vimeoNotes, setVimeoNotes] = useState('');
  const [savingVimeo, setSavingVimeo] = useState(false);

  // Activity Log Modal
  const [activityTarget, setActivityTarget] = useState<LectureProductionItem | null>(null);
  const [activities, setActivities] = useState<ProductionActivityItem[]>([]);
  const [loadingActivity, setLoadingActivity] = useState(false);

  // Shift Handover Panel
  const [handoverNotes, setHandoverNotes] = useState('');
  const [savingHandover, setSavingHandover] = useState(false);
  const [updatingStatusId, setUpdatingStatusId] = useState<number | null>(null);

  const fetchQueue = useCallback(async () => {
    setLoading(true);
    try {
      const [queueRes, handoverRes] = await Promise.all([
        api.getProductionQueue({
          operational_date: showAllDates ? undefined : operationalDate,
          status: statusFilter,
          shift_id: isAdmin ? shiftId : undefined,
          search: searchQuery.trim() || undefined,
        }),
        api.getShiftHandover({
          operational_date: operationalDate,
          shift_id: isAdmin ? shiftId : undefined,
        }),
      ]);
      setItems(queueRes.items);
      setCounts(queueRes.counts);
      setOtherDatesUnfinishedCount(queueRes.other_dates_unfinished_count ?? 0);
      setOtherUnfinishedDates(queueRes.other_unfinished_dates ?? []);
      setPreviousHandover(handoverRes.latest_handover ?? queueRes.previous_handover);
      setLiveHandoverSummary(handoverRes.live_summary);
    } catch (err) {
      toast(
        err instanceof ApiError ? err.message : 'تعذر تحميل قائمة إنتاج المحاضرات.',
        'error'
      );
    } finally {
      setLoading(false);
    }
  }, [statusFilter, searchQuery, operationalDate, showAllDates, shiftId, isAdmin, toast]);

  useEffect(() => {
    void fetchQueue();
  }, [fetchQueue, refreshSignal]);

  // Split items for Night Shift view: Unfinished remaining work vs Completed/Vimeo-uploaded section
  const unfinishedItems = useMemo(
    () =>
      items.filter((i) =>
        ['pending', 'in_progress', 'processing', 'editing', 'needs_attention'].includes(i.status)
      ),
    [items]
  );

  const uploadedOrCompletedItems = useMemo(
    () =>
      items.filter((i) => ['uploaded_to_vimeo', 'completed'].includes(i.status)),
    [items]
  );

  const activeList = isNightShift && statusFilter === 'all' ? unfinishedItems : items;

  const allVisibleSelected =
    activeList.length > 0 && activeList.every((item) => selectedIds.includes(item.id));

  const toggleSelectAll = () => {
    if (allVisibleSelected) {
      setSelectedIds([]);
    } else {
      setSelectedIds(activeList.map((i) => i.id));
    }
  };

  const toggleSelect = (id: number) => {
    setSelectedIds((prev) =>
      prev.includes(id) ? prev.filter((x) => x !== id) : [...prev, id]
    );
  };

  const handleClaimSelected = async (ids?: number[]) => {
    if (isLocked) return;
    const targetIds = ids ?? selectedIds;
    if (targetIds.length === 0) {
      toast('يرجى تحديد محاضرة واحدة على الأقل أولاً.', 'error');
      return;
    }

    setClaiming(true);
    try {
      const res = await api.claimProductionLectures({
        production_ids: targetIds,
        shift_id: isAdmin ? shiftId : undefined,
        operational_date: operationalDate,
      });
      if (res.conflicts.length > 0) {
        const conflictMsg = res.conflicts
          .map((c) => `${c.course_title}: ${c.reason}`)
          .join(' | ');
        toast(`${res.message} (${conflictMsg})`, 'info');
      } else {
        toast(res.message, 'success');
      }
      setSelectedIds([]);
      await fetchQueue();
      onQueueMutated?.();
    } catch (err) {
      toast(
        err instanceof ApiError ? err.message : 'تعذر تخصيص المحاضرات المحددة.',
        'error'
      );
    } finally {
      setClaiming(false);
    }
  };

  const openVimeoModal = (item: LectureProductionItem) => {
    setVimeoTarget(item);
    setVimeoUrl(item.vimeo_url || '');
    setVimeoNotes(item.production_notes || '');
  };

  const handleSubmitVimeo = async () => {
    if (!vimeoTarget || isLocked) return;

    setSavingVimeo(true);
    try {
      const res = await api.markProductionUploadedToVimeo(vimeoTarget.id, {
        vimeo_url: vimeoUrl.trim() || undefined,
        production_notes: vimeoNotes.trim() || undefined,
        shift_id: isAdmin ? shiftId : undefined,
        operational_date: operationalDate,
      });
      toast(res.message, 'success');
      setVimeoTarget(null);
      await fetchQueue();
      onQueueMutated?.();
    } catch (err) {
      toast(
        err instanceof ApiError ? err.message : 'تعذر تأكيد الرفع على Vimeo.',
        'error'
      );
    } finally {
      setSavingVimeo(false);
    }
  };

  const handleQuickStatusChange = async (
    item: LectureProductionItem,
    nextStatus: ProductionStatus
  ) => {
    if (isLocked) return;
    setUpdatingStatusId(item.id);
    try {
      const res = await api.updateProductionStatus(item.id, {
        status: nextStatus,
        shift_id: isAdmin ? shiftId : undefined,
        operational_date: operationalDate,
      });
      toast(res.message, 'success');
      await fetchQueue();
      onQueueMutated?.();
    } catch (err) {
      toast(
        err instanceof ApiError ? err.message : 'تعذر تحديث حالة المحاضرة.',
        'error'
      );
    } finally {
      setUpdatingStatusId(null);
    }
  };

  const handleOpenActivity = async (item: LectureProductionItem) => {
    setActivityTarget(item);
    setLoadingActivity(true);
    try {
      const res = await api.getProductionActivity(item.id, operationalDate);
      setActivities(res.activities);
    } catch {
      setActivities([]);
    } finally {
      setLoadingActivity(false);
    }
  };

  const handleSaveHandover = async () => {
    if (isLocked) return;
    setSavingHandover(true);
    try {
      const res = await api.saveShiftHandover({
        operational_date: operationalDate,
        shift_id: isAdmin ? shiftId : undefined,
        notes: handoverNotes.trim() || undefined,
      });
      setPreviousHandover(res.handover);
      setHandoverNotes('');
      toast(res.message, 'success');
    } catch (err) {
      toast(
        err instanceof ApiError ? err.message : 'تعذر حفظ ملخص تسليم الشيفت.',
        'error'
      );
    } finally {
      setSavingHandover(false);
    }
  };

  const filterButtons: Array<{ key: string; label: string; count: number }> = [
    { key: 'all', label: 'الكل (All)', count: counts.total },
    { key: 'unfinished', label: 'غير مكتملة', count: counts.unfinished },
    { key: 'pending', label: 'قيد الانتظار', count: counts.pending },
    { key: 'processing', label: 'معالجة (Processing)', count: counts.processing ?? 0 },
    { key: 'editing', label: 'مونتاج (Editing)', count: counts.editing ?? 0 },
    { key: 'in_progress', label: 'جاري العمل', count: counts.in_progress },
    { key: 'uploaded_to_vimeo', label: 'على Vimeo', count: counts.uploaded_to_vimeo },
    { key: 'needs_attention', label: 'يحتاج متابعة', count: counts.needs_attention },
    { key: 'completed', label: 'مكتملة', count: counts.completed },
  ];

  const renderProductionRow = (item: LectureProductionItem, showCheckbox: boolean) => {
    const badge = STATUS_BADGE[item.status] ?? STATUS_BADGE.pending;
    const isMine = item.assigned_to_user_id === user?.id;
    const isOtherActive =
      item.assigned_to_user_id !== null &&
      item.assigned_to_user_id !== user?.id &&
      ['in_progress', 'needs_attention'].includes(item.status);
    const isBusy = updatingStatusId === item.id;

    return (
      <tr
        key={item.id}
        className={cn(
          'transition hover:bg-slate-50/80',
          item.status === 'needs_attention' && 'bg-amber-50/40',
          item.is_delayed && 'border-r-4 border-r-red-500'
        )}
      >
        {showCheckbox && (
          <td className="px-3 py-3 text-center">
            <input
              type="checkbox"
              disabled={isLocked}
              checked={selectedIds.includes(item.id)}
              onChange={() => toggleSelect(item.id)}
              className="h-4 w-4 rounded border-slate-300 text-navy-900 disabled:opacity-50"
            />
          </td>
        )}
        <td className="px-3 py-3">
          <div className="font-extrabold text-navy-900" dir="ltr">
            {item.course_name}
            {item.course_identifier ? (
              <span className="ml-1.5 rounded bg-slate-100 px-1.5 py-0.5 text-[10px] font-bold text-slate-600">
                {item.course_identifier}
              </span>
            ) : null}
          </div>
          <div className="mt-0.5 text-[11px] text-slate-500">
            {item.lecture_number || '—'} • {item.instructor_name || '—'}
          </div>
          {item.production_notes && (
            <div className="mt-1 rounded bg-blue-50/70 px-2 py-0.5 text-[10px] text-navy-800">
              ملاحظة: {item.production_notes}
            </div>
          )}
        </td>

        <td className="px-3 py-3 whitespace-nowrap text-xs text-slate-700">
          <div className="font-semibold">{item.lecture_date || item.operational_date}</div>
          <div className="text-[11px] text-slate-500" dir="ltr">
            {item.start_time && item.end_time ? `${item.start_time} – ${item.end_time}` : '—'}
          </div>
        </td>

        <td className="px-3 py-3">
          <span
            className={cn(
              'inline-flex items-center gap-1 rounded-full px-2.5 py-1 text-[11px] font-bold ring-1',
              badge.className
            )}
          >
            {item.status === 'needs_attention' && <AlertTriangle className="h-3 w-3" />}
            {badge.label}
          </span>
          {item.is_delayed && (
            <div className="mt-1 text-[10px] font-bold text-red-600">متأخرة (+12 ساعة)</div>
          )}
        </td>

        <td className="px-3 py-3 text-xs">
          <div className="font-semibold text-slate-700">{item.submitted_by_name || '—'}</div>
          <div className="text-[10px] text-slate-400">
            {formatArabicDateTime(item.submitted_at)}
          </div>
        </td>

        <td className="px-3 py-3 text-xs">
          {item.assigned_to_name ? (
            <div>
              <span
                className={cn(
                  'inline-flex items-center gap-1 rounded-lg px-2 py-0.5 text-[11px] font-bold',
                  isMine
                    ? 'bg-emerald-50 text-emerald-800'
                    : isOtherActive
                    ? 'bg-amber-50 text-amber-900'
                    : 'bg-slate-100 text-slate-700'
                )}
              >
                <UserCheck className="h-3 w-3" />
                <span>{item.assigned_to_name}</span>
              </span>
              {item.assigned_shift_name && (
                <div className="mt-0.5 text-[10px] text-slate-400">
                  {item.assigned_shift_name}
                </div>
              )}
            </div>
          ) : (
            <span className="text-slate-400">غير معيّن</span>
          )}
        </td>

        <td className="px-3 py-3 text-xs">
          {item.vimeo_url ? (
            <div className="space-y-0.5">
              <a
                href={item.vimeo_url}
                target="_blank"
                rel="noopener noreferrer"
                className="inline-flex items-center gap-1 font-bold text-purple-700 hover:underline"
              >
                <ExternalLink className="h-3.5 w-3.5" />
                <span>تم الرفع على Vimeo</span>
              </a>
              <div className="text-[10px] text-slate-500">
                رفع: {item.uploaded_by_name || '—'}
              </div>
            </div>
          ) : item.status === 'uploaded_to_vimeo' || item.uploaded_at ? (
            <div className="space-y-0.5">
              <span className="inline-flex items-center gap-1 font-bold text-purple-700">
                <CheckCircle2 className="h-3.5 w-3.5" />
                <span>تم الرفع على Vimeo</span>
              </span>
              <div className="text-[10px] text-slate-500">
                رفع: {item.uploaded_by_name || '—'}
              </div>
            </div>
          ) : (
            <span className="text-slate-400">—</span>
          )}
        </td>

        <td className="px-3 py-3">
          <div className="flex flex-wrap items-center gap-1.5">
            {!isLocked && item.status !== 'completed' && (
              <>
                {(!item.assigned_to_user_id ||
                  (item.assigned_shift_id !== null && item.assigned_shift_id !== shiftId)) &&
                  ['pending', 'in_progress', 'processing', 'editing', 'needs_attention'].includes(
                    item.status
                  ) && (
                    <button
                      type="button"
                      disabled={claiming}
                      onClick={() => void handleClaimSelected([item.id])}
                      className="inline-flex items-center gap-1 rounded-lg bg-navy-900 px-2.5 py-1 text-[11px] font-bold text-white hover:bg-navy-800 disabled:opacity-50"
                      title="بدء العمل / استلام المحاضرة"
                    >
                      <Play className="h-3 w-3" />
                      <span>{item.assigned_to_user_id ? 'استكمال' : 'بدء'}</span>
                    </button>
                  )}

                {item.status !== 'processing' && item.status !== 'uploaded_to_vimeo' && (
                  <button
                    type="button"
                    disabled={isBusy}
                    onClick={() => void handleQuickStatusChange(item, 'processing')}
                    className="rounded-lg border border-cyan-300 bg-cyan-50 px-2 py-1 text-[11px] font-bold text-cyan-900 hover:bg-cyan-100 disabled:opacity-50"
                    title="تحديد كـ جاري المعالجة (Processing)"
                  >
                    معالجة
                  </button>
                )}

                {item.status !== 'editing' && item.status !== 'uploaded_to_vimeo' && (
                  <button
                    type="button"
                    disabled={isBusy}
                    onClick={() => void handleQuickStatusChange(item, 'editing')}
                    className="rounded-lg border border-indigo-300 bg-indigo-50 px-2 py-1 text-[11px] font-bold text-indigo-900 hover:bg-indigo-100 disabled:opacity-50"
                    title="تحديد كـ جاري المونتاج (Editing)"
                  >
                    مونتاج
                  </button>
                )}

                <button
                  type="button"
                  onClick={() => openVimeoModal(item)}
                  className="inline-flex items-center gap-1 rounded-lg bg-purple-600 px-2.5 py-1 text-[11px] font-bold text-white hover:bg-purple-700"
                  title="تأكيد الرفع على Vimeo"
                >
                  <UploadCloud className="h-3 w-3" />
                  <span>تم الرفع على Vimeo</span>
                </button>

                {item.status === 'uploaded_to_vimeo' && (
                  <button
                    type="button"
                    disabled={isBusy}
                    onClick={() => void handleQuickStatusChange(item, 'completed')}
                    className="inline-flex items-center gap-1 rounded-lg bg-emerald-600 px-2.5 py-1 text-[11px] font-bold text-white hover:bg-emerald-700 disabled:opacity-50"
                    title="تأكيد اكتمال كافة خطوات الإنتاج"
                  >
                    <Check className="h-3 w-3" />
                    <span>تأكيد الاكتمال</span>
                  </button>
                )}

                {item.status !== 'needs_attention' && (
                  <button
                    type="button"
                    disabled={isBusy}
                    onClick={() => void handleQuickStatusChange(item, 'needs_attention')}
                    className="rounded-lg border border-amber-300 bg-amber-50 p-1.5 text-amber-800 hover:bg-amber-100 disabled:opacity-50"
                    title="تحديد كـ يحتاج متابعة"
                  >
                    <AlertTriangle className="h-3.5 w-3.5" />
                  </button>
                )}
              </>
            )}

            <button
              type="button"
              onClick={() => void handleOpenActivity(item)}
              className="rounded-lg border border-slate-200 bg-white p-1.5 text-slate-600 hover:bg-slate-100"
              title="سجل النشاط والتعديلات"
            >
              <History className="h-3.5 w-3.5" />
            </button>
          </div>
        </td>
      </tr>
    );
  };

  return (
    <div className="space-y-6">
      {/* Main Shared Lecture Production Tracker Card */}
      <section className="rounded-2xl border border-slate-200 bg-white shadow-xs">
        <div className="flex flex-wrap items-center justify-between gap-3 rounded-t-2xl border-b border-slate-200 bg-gradient-to-l from-slate-900 to-navy-900 px-5 py-4 text-white">
          <div className="flex items-center gap-3">
            <div className="flex h-10 w-10 items-center justify-center rounded-xl bg-white/10 text-sky-300">
              <Film className="h-5 w-5" />
            </div>
            <div>
              <h2 className="text-base font-extrabold">
                {isNightShift
                  ? 'المحاضرات المتبقية – Remaining Lectures (Lecture Production Tracker)'
                  : 'المحاضرات بانتظار الإنتاج – Lectures Awaiting Production'}
              </h2>
              <p className="text-xs text-blue-200">
                قائمة إنتاج مشتركة ومستمرة بين الشيفت الليلي والشيفت المسائي – لا تُمسح بتغير اليوم
              </p>
            </div>
          </div>

          <div className="flex flex-wrap items-center gap-2">
            <span className="rounded-full bg-amber-400/20 px-3 py-1 text-xs font-bold text-amber-200 ring-1 ring-amber-300/30">
              غير مكتملة: {counts.unfinished}
            </span>
            <span className="rounded-full bg-purple-400/20 px-3 py-1 text-xs font-bold text-purple-200 ring-1 ring-purple-300/30">
              على Vimeo: {counts.uploaded_to_vimeo}
            </span>
            <span className="rounded-full bg-emerald-400/20 px-3 py-1 text-xs font-bold text-emerald-200 ring-1 ring-emerald-300/30">
              مكتملة: {counts.completed}
            </span>
            <button
              type="button"
              onClick={() => void fetchQueue()}
              className="rounded-lg bg-white/10 p-2 text-white hover:bg-white/20"
              title="تحديث القائمة"
            >
              <RefreshCw className={cn('h-4 w-4', loading && 'animate-spin')} />
            </button>
          </div>
        </div>

        <div className="space-y-4 p-5">
          {/* Previous Shift Handover Banner */}
          {previousHandover && (
            <div className="rounded-xl border border-indigo-200 bg-indigo-50/60 p-4">
              <div className="flex flex-wrap items-center justify-between gap-2">
                <div className="flex items-center gap-2 text-xs font-extrabold text-indigo-950">
                  <ArrowRightLeft className="h-4 w-4 text-indigo-700" />
                  <span>
                    آخر تسليم شيفت من: {previousHandover.shift_name} ({previousHandover.user_name})
                  </span>
                </div>
                <span className="text-[11px] font-semibold text-indigo-700">
                  {formatArabicDateTime(previousHandover.handed_over_at)}
                </span>
              </div>
              <div className="mt-2 flex flex-wrap gap-3 text-[11px] font-semibold text-indigo-900">
                <span>المستلمة: {previousHandover.summary_snapshot.total_received ?? 0}</span>
                <span>• قيد الانتظار: {previousHandover.summary_snapshot.total_pending ?? 0}</span>
                <span>• جاري العمل: {previousHandover.summary_snapshot.total_in_progress ?? 0}</span>
                <span>• على Vimeo: {previousHandover.summary_snapshot.total_uploaded_to_vimeo ?? 0}</span>
                <span>• مكتملة: {previousHandover.summary_snapshot.total_completed ?? 0}</span>
              </div>
              {previousHandover.notes && (
                <p className="mt-2 rounded-lg bg-white/80 px-3 py-2 text-xs text-slate-800">
                  <strong>ملاحظات الشيفت السابق:</strong> {previousHandover.notes}
                </p>
              )}
            </div>
          )}

          {/* Banner for unfinished lectures on other dates / scope toggle */}
          {!showAllDates && otherDatesUnfinishedCount > 0 && (
            <div className="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-amber-300 bg-amber-50 px-4 py-3 text-xs text-amber-950">
              <div className="flex items-center gap-2 font-semibold">
                <AlertTriangle className="h-4 w-4 shrink-0 text-amber-600" />
                <span>
                  توجد <strong>{otherDatesUnfinishedCount}</strong> محاضرة غير مكتملة من تواريخ أخرى
                  {otherUnfinishedDates.length > 0 ? ` (${otherUnfinishedDates.join('، ')})` : ''}{' '}
                  بانتظار المونتاج والرفع.
                </span>
              </div>
              <button
                type="button"
                onClick={() => {
                  setShowAllDates(true);
                  setStatusFilter('unfinished');
                  setSelectedIds([]);
                }}
                className="rounded-lg bg-amber-600 px-3 py-1.5 text-xs font-bold text-white shadow-xs transition hover:bg-amber-700"
              >
                عرض جميع المحاضرات غير المكتملة ({otherDatesUnfinishedCount})
              </button>
            </div>
          )}

          {showAllDates && (
            <div className="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-sky-200 bg-sky-50 px-4 py-2.5 text-xs text-sky-950">
              <span className="font-bold">
                يتم الآن عرض المحاضرات من جميع التواريخ (بما فيها المحاضرات المرحلة غير المكتملة).
              </span>
              <button
                type="button"
                onClick={() => {
                  setShowAllDates(false);
                  setStatusFilter('all');
                  setSelectedIds([]);
                }}
                className="rounded-lg border border-sky-300 bg-white px-3 py-1 text-xs font-bold text-sky-900 hover:bg-sky-100"
              >
                العودة لمحاضرات اليوم ({operationalDate})
              </button>
            </div>
          )}

          {/* Filter Pills + Search + Bulk Selection Actions */}
          <div className="flex flex-col justify-between gap-3 lg:flex-row lg:items-center">
            <div className="flex flex-wrap items-center gap-1.5">
              {filterButtons.map((btn) => (
                <button
                  key={btn.key}
                  type="button"
                  onClick={() => {
                    setStatusFilter(btn.key);
                    setSelectedIds([]);
                  }}
                  className={cn(
                    'rounded-xl px-3 py-1.5 text-xs font-bold transition',
                    statusFilter === btn.key
                      ? 'bg-navy-900 text-white shadow-xs'
                      : 'bg-slate-100 text-slate-700 hover:bg-slate-200'
                  )}
                >
                  {btn.label} ({btn.count})
                </button>
              ))}
            </div>

            <div className="flex flex-wrap items-center gap-2">
              <div className="relative">
                <Search className="pointer-events-none absolute top-2.5 right-2.5 h-3.5 w-3.5 text-slate-400" />
                <input
                  type="text"
                  value={searchQuery}
                  onChange={(e) => setSearchQuery(e.target.value)}
                  placeholder="بحث بالكورس أو المحاضر..."
                  className="w-52 rounded-xl border border-slate-300 bg-white py-1.5 pr-8 pl-3 text-xs outline-none focus:border-navy-700"
                />
              </div>

              {!isLocked && (
                <>
                  <button
                    type="button"
                    onClick={toggleSelectAll}
                    className="inline-flex items-center gap-1.5 rounded-xl border border-slate-300 bg-white px-3 py-1.5 text-xs font-bold text-slate-700 hover:bg-slate-100"
                  >
                    <Check className="h-3.5 w-3.5" />
                    <span>{allVisibleSelected ? 'إلغاء التحديد' : 'تحديد الكل'}</span>
                  </button>

                  <button
                    type="button"
                    disabled={claiming || selectedIds.length === 0}
                    onClick={() => void handleClaimSelected()}
                    className="inline-flex items-center gap-1.5 rounded-xl bg-navy-900 px-3.5 py-1.5 text-xs font-bold text-white shadow-xs hover:bg-navy-800 disabled:opacity-50"
                  >
                    {claiming ? (
                      <Loader2 className="h-3.5 w-3.5 animate-spin" />
                    ) : (
                      <Play className="h-3.5 w-3.5 text-sky-300" />
                    )}
                    <span>بدء الإنتاج / Assign to Me ({selectedIds.length})</span>
                  </button>
                </>
              )}
            </div>
          </div>

          {/* Active Queue Table */}
          {loading && items.length === 0 ? (
            <div className="flex items-center justify-center py-10 text-xs font-bold text-slate-500">
              <Loader2 className="ml-2 h-4 w-4 animate-spin" />
              <span>جاري تحميل قائمة الإنتاج...</span>
            </div>
          ) : activeList.length === 0 ? (
            <div className="rounded-xl border border-slate-200 bg-slate-50 p-8 text-center text-xs text-slate-500">
              {isNightShift && statusFilter === 'all'
                ? 'لا توجد محاضرات متبقية غير مكتملة حالياً.'
                : 'لا توجد محاضرات مطابقة للفلتر المحدد حالياً.'}
            </div>
          ) : (
            <div className="overflow-x-auto rounded-xl border border-slate-200">
              <table className="min-w-[980px] w-full text-right text-xs">
                <thead className="border-b border-slate-200 bg-slate-100 text-[11px] font-bold text-slate-700">
                  <tr>
                    <th className="px-3 py-3 text-center">
                      <input
                        type="checkbox"
                        checked={allVisibleSelected}
                        onChange={toggleSelectAll}
                        aria-label="تحديد جميع المحاضرات"
                        className="h-4 w-4 rounded border-slate-300 text-navy-900"
                      />
                    </th>
                    <th className="px-3 py-3">الكورس والمحاضر</th>
                    <th className="px-3 py-3">التاريخ والوقت</th>
                    <th className="px-3 py-3">حالة الإنتاج</th>
                    <th className="px-3 py-3">رُفعت بواسطة</th>
                    <th className="px-3 py-3">المسؤول عن الإنتاج</th>
                    <th className="px-3 py-3">حالة الرفع على Vimeo</th>
                    <th className="px-3 py-3">إجراءات</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-slate-100">
                  {activeList.map((item) => renderProductionRow(item, true))}
                </tbody>
              </table>
            </div>
          )}

          {/* Night Shift: Separate Completed / Uploaded to Vimeo Section */}
          {isNightShift && statusFilter === 'all' && uploadedOrCompletedItems.length > 0 && (
            <div className="space-y-2.5 pt-2">
              <div className="flex items-center justify-between">
                <h3 className="flex items-center gap-1.5 text-xs font-extrabold text-emerald-900">
                  <CheckCircle2 className="h-4 w-4 text-emerald-600" />
                  <span>
                    المحاضرات المرفوعة على Vimeo والمكتملة ({uploadedOrCompletedItems.length})
                  </span>
                </h3>
              </div>
              <div className="overflow-x-auto rounded-xl border border-emerald-200 bg-emerald-50/20">
                <table className="min-w-[940px] w-full text-right text-xs">
                  <thead className="border-b border-emerald-200 bg-emerald-50/70 text-[11px] font-bold text-emerald-900">
                    <tr>
                      <th className="px-3 py-2.5">الكورس والمحاضر</th>
                      <th className="px-3 py-2.5">التاريخ والوقت</th>
                      <th className="px-3 py-2.5">الحالة</th>
                      <th className="px-3 py-2.5">رُفعت بواسطة</th>
                      <th className="px-3 py-2.5">المسؤول</th>
                      <th className="px-3 py-2.5">حالة الرفع على Vimeo</th>
                      <th className="px-3 py-2.5">إجراءات</th>
                    </tr>
                  </thead>
                  <tbody className="divide-y divide-emerald-100">
                    {uploadedOrCompletedItems.map((item) => renderProductionRow(item, false))}
                  </tbody>
                </table>
              </div>
            </div>
          )}
        </div>
      </section>

      {/* Shift Handover – تسليم الشيفت */}
      <section className="rounded-2xl border border-slate-200 bg-white p-5 shadow-xs">
        <div className="flex flex-wrap items-center justify-between gap-2 border-b border-slate-200 pb-3">
          <div className="flex items-center gap-2">
            <ArrowRightLeft className="h-5 w-5 text-navy-900" />
            <div>
              <h3 className="text-sm font-extrabold text-navy-900">
                تسليم الشيفت – Shift Handover
              </h3>
              <p className="text-xs text-slate-500">
                ملخص تلقائي لحالة الإنتاج يُحفظ للشيفت التالي دون تصفير أو حذف أي محاضرات غير مكتملة
              </p>
            </div>
          </div>
        </div>

        {liveHandoverSummary && (
          <div className="mt-4 grid gap-3 sm:grid-cols-3 lg:grid-cols-7">
            <div className="rounded-xl bg-slate-50 p-3 text-center">
              <p className="text-[11px] text-slate-500">المستلمة</p>
              <p className="mt-1 text-lg font-extrabold text-navy-900">
                {liveHandoverSummary.total_received}
              </p>
            </div>
            <div className="rounded-xl bg-slate-50 p-3 text-center">
              <p className="text-[11px] text-slate-500">المعيّنة</p>
              <p className="mt-1 text-lg font-extrabold text-navy-900">
                {liveHandoverSummary.total_assigned}
              </p>
            </div>
            <div className="rounded-xl bg-emerald-50 p-3 text-center">
              <p className="text-[11px] text-emerald-700">مكتملة</p>
              <p className="mt-1 text-lg font-extrabold text-emerald-800">
                {liveHandoverSummary.total_completed}
              </p>
            </div>
            <div className="rounded-xl bg-purple-50 p-3 text-center">
              <p className="text-[11px] text-purple-700">على Vimeo</p>
              <p className="mt-1 text-lg font-extrabold text-purple-800">
                {liveHandoverSummary.total_uploaded_to_vimeo}
              </p>
            </div>
            <div className="rounded-xl bg-slate-100 p-3 text-center">
              <p className="text-[11px] text-slate-600">قيد الانتظار</p>
              <p className="mt-1 text-lg font-extrabold text-slate-800">
                {liveHandoverSummary.total_pending}
              </p>
            </div>
            <div className="rounded-xl bg-blue-50 p-3 text-center">
              <p className="text-[11px] text-blue-700">جاري العمل</p>
              <p className="mt-1 text-lg font-extrabold text-blue-800">
                {liveHandoverSummary.total_in_progress}
              </p>
            </div>
            <div className="rounded-xl bg-amber-50 p-3 text-center">
              <p className="text-[11px] text-amber-800">تحتاج متابعة</p>
              <p className="mt-1 text-lg font-extrabold text-amber-900">
                {liveHandoverSummary.total_needs_attention}
              </p>
            </div>
          </div>
        )}

        {!isLocked && (
        <div className="mt-4 flex flex-col gap-3 sm:flex-row">
          <textarea
            rows={2}
            value={handoverNotes}
            onChange={(e) => setHandoverNotes(e.target.value)}
            placeholder="أضف ملاحظات تسليم للشيفت القادم (مثلاً: محاضرات بها مشكلة صوت، أو أولوية رفع معينة)..."
            className="flex-1 rounded-xl border border-slate-300 bg-white p-3 text-xs outline-none focus:border-navy-700"
          />
          <button
            type="button"
            disabled={savingHandover}
            onClick={() => void handleSaveHandover()}
            className="inline-flex shrink-0 items-center justify-center gap-2 self-end rounded-xl bg-navy-900 px-5 py-3 text-xs font-bold text-white shadow-xs hover:bg-navy-800 disabled:opacity-50"
          >
            {savingHandover ? (
              <Loader2 className="h-4 w-4 animate-spin" />
            ) : (
              <Send className="h-4 w-4 text-sky-300" />
            )}
            <span>حفظ تسليم الشيفت</span>
          </button>
        </div>
        )}
      </section>

      {/* Vimeo Upload Tracking Modal */}
      {vimeoTarget && (
        <div
          className="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/65 p-4"
          onClick={() => setVimeoTarget(null)}
        >
          <div
            className="w-full max-w-lg rounded-2xl bg-white shadow-2xl"
            onClick={(e) => e.stopPropagation()}
          >
            <div className="flex items-center justify-between border-b border-slate-200 px-5 py-4">
              <div>
                <h3 className="text-sm font-extrabold text-navy-900">
                  تسجيل الرفع على Vimeo – Mark as Uploaded to Vimeo
                </h3>
                <p className="text-xs text-slate-500" dir="ltr">
                  {vimeoTarget.display_course_title} • {vimeoTarget.lecture_number}
                </p>
              </div>
              <button
                type="button"
                onClick={() => setVimeoTarget(null)}
                className="rounded-lg p-1 text-slate-400 hover:bg-slate-100"
              >
                <X className="h-4 w-4" />
              </button>
            </div>

            <div className="space-y-4 p-5">
              <div className="rounded-xl border border-purple-200 bg-purple-50/70 p-3 text-xs font-semibold text-purple-900">
                سيتم تسجيل الحالة كـ «تم الرفع على Vimeo» باسمك ووقت الرفع الحالي مباشرة، دون الحاجة لإدخال Vimeo ID أو رابط.
              </div>

              <div>
                <label className="mb-1 block text-xs font-bold text-slate-700">
                  رابط الفيديو على Vimeo (اختياري)
                </label>
                <input
                  type="url"
                  dir="ltr"
                  value={vimeoUrl}
                  onChange={(e) => setVimeoUrl(e.target.value)}
                  placeholder="https://vimeo.com/123456789 (اختياري)"
                  className="w-full rounded-xl border border-slate-300 px-3 py-2 text-sm outline-none focus:border-purple-600"
                />
              </div>

              <div>
                <label className="mb-1 block text-xs font-bold text-slate-700">
                  ملاحظات الإنتاج (اختياري)
                </label>
                <textarea
                  rows={3}
                  value={vimeoNotes}
                  onChange={(e) => setVimeoNotes(e.target.value)}
                  placeholder="أي ملاحظات حول المونتاج أو جودة الصوت أو الرفع..."
                  className="w-full rounded-xl border border-slate-300 p-3 text-xs outline-none focus:border-purple-600"
                />
              </div>
            </div>

            <div className="flex items-center justify-end gap-2 border-t border-slate-200 px-5 py-3">
              <button
                type="button"
                onClick={() => setVimeoTarget(null)}
                className="rounded-xl border border-slate-300 px-4 py-2 text-xs font-bold text-slate-700 hover:bg-slate-50"
              >
                إلغاء
              </button>
              <button
                type="button"
                disabled={savingVimeo}
                onClick={() => void handleSubmitVimeo()}
                className="inline-flex items-center gap-1.5 rounded-xl bg-purple-600 px-4 py-2 text-xs font-bold text-white hover:bg-purple-700 disabled:opacity-50"
              >
                {savingVimeo ? (
                  <Loader2 className="h-3.5 w-3.5 animate-spin" />
                ) : (
                  <UploadCloud className="h-3.5 w-3.5" />
                )}
                <span>تأكيد الرفع على Vimeo</span>
              </button>
            </div>
          </div>
        </div>
      )}

      {/* Production Activity History & Undo Modal */}
      <ProductionActivityModal
        target={activityTarget}
        activities={activities}
        loading={loadingActivity}
        isLocked={isLocked}
        operationalDate={operationalDate}
        onClose={() => setActivityTarget(null)}
        onUndoCompleted={async () => {
          if (activityTarget) {
            await handleOpenActivity(activityTarget);
          }
          await fetchQueue();
          onQueueMutated?.();
        }}
      />
    </div>
  );
}
