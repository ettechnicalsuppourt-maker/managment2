import { useCallback, useEffect, useMemo, useState } from 'react';
import {
  AlertTriangle,
  Ban,
  CheckCircle2,
  ExternalLink,
  History,
  Link2,
  Loader2,
  RefreshCw,
  RotateCcw,
  Send,
  Video,
  X,
} from 'lucide-react';
import { api, ApiError } from '../api/client';
import { useToast } from '../context/ToastContext';
import { cn, formatArabicDateTime } from '../lib/utils';
import type {
  ZoomActivityItem,
  ZoomAssignmentStatus,
  ZoomDashboardResponse,
  ZoomLectureRow,
} from '../types';

interface ZoomLinksManagerProps {
  operationalDate: string;
  refreshSignal?: number;
  isLocked?: boolean;
  onZoomChanged?: () => void;
}

const ZOOM_STATUS_BADGE: Record<ZoomAssignmentStatus, { label: string; className: string }> = {
  pending: {
    label: 'بانتظار رابط (Pending)',
    className: 'bg-amber-50 text-amber-900 ring-amber-200',
  },
  created: {
    label: 'تم الإنشاء (Created)',
    className: 'bg-emerald-50 text-emerald-800 ring-emerald-200',
  },
  needs_update: {
    label: 'يحتاج تعديل (Needs Update)',
    className: 'bg-orange-50 text-orange-900 ring-orange-300',
  },
  cancelled: {
    label: 'ملغي (Cancelled)',
    className: 'bg-slate-100 text-slate-600 ring-slate-300',
  },
};

interface ZoomGroupedRow {
  key: string;
  primary: ZoomLectureRow;
  rows: ZoomLectureRow[];
  isMerged: boolean;
  displayTitle: string;
}

function normalizeArabicText(value: string): string {
  return value
    .trim()
    .toLowerCase()
    .replace(/[أإآ]/g, 'ا')
    .replace(/ة/g, 'ه')
    .replace(/ى/g, 'ي')
    .replace(/\s+/g, ' ');
}

function normalizeTimeKey(time: string): string {
  const clean = time
    .trim()
    .toUpperCase()
    .replace(/صباحاً|صباحا|ص/g, 'AM')
    .replace(/مساءً|مساءا|مساء|م/g, 'PM');
  const m = clean.match(/^(\d{1,2}):(\d{2})(?::\d{2})?\s*(AM|PM)?$/);
  if (!m) return '';
  let hour = Number(m[1]);
  const minute = Number(m[2]);
  const ampm = m[3] ?? '';
  if (ampm === 'PM' && hour < 12) hour += 12;
  else if (ampm === 'AM' && hour === 12) hour = 0;
  else if (!ampm && hour >= 1 && hour <= 11) hour += 12;
  return `${String(hour).padStart(2, '0')}:${String(minute).padStart(2, '0')}`;
}

export function ZoomLinksManager({
  operationalDate,
  refreshSignal = 0,
  isLocked = false,
  onZoomChanged,
}: ZoomLinksManagerProps) {
  const { toast } = useToast();

  const [loading, setLoading] = useState(true);
  const [data, setData] = useState<ZoomDashboardResponse | null>(null);

  // Assign / Edit Modal state (operates on a single or merged group of lectures)
  const [assignGroup, setAssignGroup] = useState<ZoomGroupedRow | null>(null);
  const [selectedRoom, setSelectedRoom] = useState<number>(0);
  const [meetingUrl, setMeetingUrl] = useState('');
  const [assignStatus, setAssignStatus] = useState<'created' | 'needs_update'>('created');
  const [instructorContact, setInstructorContact] = useState('');
  const [assignNotes, setAssignNotes] = useState('');
  const [savingAssign, setSavingAssign] = useState(false);
  const [conflictInfo, setConflictInfo] = useState<{
    message: string;
    availableRooms: Array<{ room_number: number; name: string }>;
  } | null>(null);

  // Activity & Undo Modal state
  const [activityTarget, setActivityTarget] = useState<ZoomLectureRow | null>(null);
  const [activities, setActivities] = useState<ZoomActivityItem[]>([]);
  const [loadingActivity, setLoadingActivity] = useState(false);
  const [undoingId, setUndoingId] = useState<number | null>(null);
  const [busyGroupKey, setBusyGroupKey] = useState<string | null>(null);

  const fetchZoomDashboard = useCallback(async () => {
    setLoading(true);
    try {
      const res = await api.getZoomDashboard(operationalDate);
      setData(res);
    } catch (err) {
      toast(
        err instanceof ApiError ? err.message : 'تعذر تحميل بيانات روابط Zoom.',
        'error'
      );
    } finally {
      setLoading(false);
    }
  }, [operationalDate, toast]);

  useEffect(() => {
    void fetchZoomDashboard();
  }, [fetchZoomDashboard, refreshSignal]);

  // Group courses with the exact same instructor + date + time into ONE single row
  const groupedLectures = useMemo<ZoomGroupedRow[]>(() => {
    if (!data?.lectures) return [];
    const map = new Map<string, ZoomLectureRow[]>();

    for (const row of data.lectures) {
      const normInst = normalizeArabicText(row.instructor_name || '');
      const sKey = normalizeTimeKey(row.start_time || '');
      const eKey = normalizeTimeKey(row.end_time || '');
      const key =
        normInst && sKey && eKey
          ? `joint|${row.lecture_date}|${normInst}|${sKey}|${eKey}`
          : `single|${row.lecture_id}`;

      const list = map.get(key);
      if (list) {
        list.push(row);
      } else {
        map.set(key, [row]);
      }
    }

    return Array.from(map.entries()).map(([key, rows]) => {
      // Prefer a row that already has an assignment as the primary representative
      const primary =
        rows.find((r) => r.status === 'created' || r.status === 'needs_update') ??
        rows.find((r) => r.assignment_id !== null) ??
        rows[0];
      const displayTitle = rows.map((r) => r.display_course_title).join(' + ');

      return {
        key,
        primary,
        rows,
        isMerged: rows.length > 1,
        displayTitle,
      };
    });
  }, [data?.lectures]);

  const openAssignModal = (group: ZoomGroupedRow) => {
    const row = group.primary;
    setAssignGroup(group);
    const firstAvailable = data?.rooms.find((r) => r.assignments_count < 2)?.room_number ?? 0;
    setSelectedRoom(row.zoom_room_number !== null ? row.zoom_room_number : firstAvailable);
    setMeetingUrl(row.meeting_url || '');
    setInstructorContact(row.instructor_contact || '');
    setAssignStatus(row.status === 'needs_update' ? 'needs_update' : 'created');
    setAssignNotes(row.notes || '');
    setConflictInfo(null);
  };

  const handleSaveAssign = async () => {
    if (!assignGroup) return;

    setSavingAssign(true);
    setConflictInfo(null);
    try {
      let lastMessage = 'تم حفظ تعيين Zoom بنجاح.';
      for (const row of assignGroup.rows) {
        const res = await api.assignZoomLink(row.lecture_id, {
          zoom_room_number: selectedRoom,
          meeting_url: meetingUrl.trim() || undefined,
          status: assignStatus,
          instructor_name: row.instructor_name || undefined,
          instructor_contact: instructorContact.trim() || undefined,
          notes: assignNotes.trim() || undefined,
          operational_date: operationalDate,
        });
        lastMessage = res.message;
      }
      toast(
        assignGroup.isMerged
          ? `تم تعيين Zoom ${selectedRoom} لجميع الكورسات المدمجة (${assignGroup.rows.length}) في خانة واحدة بنجاح.`
          : lastMessage,
        'success'
      );
      setAssignGroup(null);
      await fetchZoomDashboard();
      onZoomChanged?.();
    } catch (err) {
      const typedErr = err as ApiError & {
        available_rooms?: Array<{ room_number: number; name: string }>;
      };
      if (typedErr.status === 409) {
        setConflictInfo({
          message: typedErr.message,
          availableRooms: typedErr.available_rooms ?? [],
        });
      }
      toast(typedErr.message || 'تعذر حفظ تعيين Zoom.', 'error');
    } finally {
      setSavingAssign(false);
    }
  };

  const handleMarkSentToInstructor = async (group: ZoomGroupedRow) => {
    const targets = group.rows.filter(
      (r) => r.assignment_id && r.notification_state === 'created_not_sent'
    );
    if (targets.length === 0) return;
    setBusyGroupKey(group.key);
    try {
      for (const row of targets) {
        await api.markZoomSentToInstructor(row.assignment_id!, {
          instructor_name: row.instructor_name || undefined,
          instructor_contact: row.instructor_contact || undefined,
          operational_date: operationalDate,
        });
      }
      toast('تم تأكيد إرسال رابط Zoom للمحاضر بنجاح.', 'success');
      await fetchZoomDashboard();
      onZoomChanged?.();
    } catch (err) {
      toast(
        err instanceof ApiError ? err.message : 'تعذر تأكيد إرسال الرابط للمحاضر.',
        'error'
      );
    } finally {
      setBusyGroupKey(null);
    }
  };

  const handleCancel = async (group: ZoomGroupedRow) => {
    const targets = group.rows.filter((r) => r.assignment_id && r.status !== 'cancelled');
    if (targets.length === 0) return;
    setBusyGroupKey(group.key);
    try {
      for (const row of targets) {
        await api.cancelZoomAssignment(row.assignment_id!, undefined, operationalDate);
      }
      toast('تم إلغاء تعيين Zoom بنجاح.', 'success');
      await fetchZoomDashboard();
      onZoomChanged?.();
    } catch (err) {
      toast(err instanceof ApiError ? err.message : 'تعذر إلغاء تعيين Zoom.', 'error');
    } finally {
      setBusyGroupKey(null);
    }
  };

  const handleRestore = async (group: ZoomGroupedRow) => {
    const targets = group.rows.filter((r) => r.assignment_id && r.status === 'cancelled');
    if (targets.length === 0) return;
    setBusyGroupKey(group.key);
    try {
      for (const row of targets) {
        await api.restoreZoomAssignment(row.assignment_id!, undefined, operationalDate);
      }
      toast('تمت استعادة تعيين Zoom بنجاح.', 'success');
      await fetchZoomDashboard();
      onZoomChanged?.();
    } catch (err) {
      toast(err instanceof ApiError ? err.message : 'تعذر استعادة تعيين Zoom.', 'error');
    } finally {
      setBusyGroupKey(null);
    }
  };

  const handleOpenActivity = async (row: ZoomLectureRow) => {
    if (!row.assignment_id) return;
    setActivityTarget(row);
    setLoadingActivity(true);
    try {
      const res = await api.getZoomActivity(row.assignment_id);
      setActivities(res.activities);
    } catch {
      setActivities([]);
    } finally {
      setLoadingActivity(false);
    }
  };

  const handleUndoActivity = async (act: ZoomActivityItem) => {
    if (!activityTarget?.assignment_id) return;
    setUndoingId(act.id);
    try {
      const res = await api.undoZoomActivity(activityTarget.assignment_id, act.id);
      toast(res.message, 'success');
      await handleOpenActivity(activityTarget);
      await fetchZoomDashboard();
      onZoomChanged?.();
    } catch (err) {
      toast(err instanceof ApiError ? err.message : 'تعذر التراجع عن الإجراء.', 'error');
    } finally {
      setUndoingId(null);
    }
  };

  const canManage = Boolean(data?.can_manage) && !isLocked;

  // For read-only shifts (Evening/Morning), hide section if there are zero lectures for this date
  if (!loading && data && !canManage && data.lectures.length === 0) {
    return null;
  }

  return (
    <section className="rounded-2xl border border-slate-200 bg-white shadow-xs">
      {/* Header */}
      <div className="flex flex-wrap items-center justify-between gap-3 rounded-t-2xl border-b border-slate-200 bg-gradient-to-l from-sky-900 to-navy-900 px-5 py-4 text-white">
        <div className="flex items-center gap-3">
          <div className="flex h-10 w-10 items-center justify-center rounded-xl bg-white/10 text-sky-300">
            <Video className="h-5 w-5" />
          </div>
          <div>
            <h2 className="text-base font-extrabold">
              إدارة روابط Zoom – Zoom Links Management
            </h2>
            <p className="text-xs text-sky-200">
              {canManage
                ? 'تعيين رومات Zoom (0 – 11) ومنع تعارض الأوقات تلقائياً مع إدراجها في تقرير الشيفت الليلي'
                : 'عرض روابط ورومات Zoom المعينة لمحاضرات اليوم (للقراءة فقط)'}
            </p>
          </div>
        </div>

        <div className="flex flex-wrap items-center gap-2">
          {data && (
            <>
              <span className="rounded-full bg-emerald-400/20 px-3 py-1 text-xs font-bold text-emerald-200">
                تم الإنشاء: {data.summary.created}
              </span>
              <span className="rounded-full bg-amber-400/20 px-3 py-1 text-xs font-bold text-amber-200">
                بانتظار رابط: {data.summary.pending}
              </span>
              <span className="rounded-full bg-white/15 px-3 py-1 text-xs font-bold text-white">
                متاح: {data.summary.rooms_available} / {data.summary.rooms_total} روم
              </span>
            </>
          )}
          <button
            type="button"
            onClick={() => void fetchZoomDashboard()}
            className="rounded-lg bg-white/10 p-2 text-white hover:bg-white/20"
            title="تحديث بيانات Zoom"
          >
            <RefreshCw className={cn('h-4 w-4', loading && 'animate-spin')} />
          </button>
        </div>
      </div>

      <div className="space-y-5 p-5">
        {/* 12-Room Visual Availability Overview (Zoom 0 – Zoom 11) */}
        {data && data.rooms.length > 0 && (
          <div className="space-y-2">
            <h3 className="text-xs font-extrabold text-navy-900">
              خريطة توفر رومات Zoom (Zoom 0 – Zoom 11) – محسوبة تلقائياً من جدول المحاضرات
            </h3>
            <div className="grid gap-2.5 grid-cols-2 sm:grid-cols-3 md:grid-cols-4 lg:grid-cols-6">
              {data.rooms.map((room) => (
                <div
                  key={room.room_number}
                  className={cn(
                    'rounded-xl border p-2.5 text-xs transition',
                    room.is_occupied
                      ? 'border-blue-200 bg-blue-50/70'
                      : 'border-emerald-200 bg-emerald-50/60'
                  )}
                >
                  <div className="flex items-center justify-between">
                    <span className="font-extrabold text-navy-900" dir="ltr">
                      {room.name}
                    </span>
                    <span
                      className={cn(
                        'rounded-full px-1.5 py-0.5 text-[10px] font-bold',
                        room.assignments_count >= 2
                          ? 'bg-red-100 text-red-800'
                          : room.is_occupied
                          ? 'bg-blue-100 text-blue-800'
                          : 'bg-emerald-100 text-emerald-800'
                      )}
                    >
                      {room.assignments_count >= 2
                        ? 'ممتلئ (2/2)'
                        : room.is_occupied
                        ? `1/2 مشغول`
                        : 'متاح (0/2)'}
                    </span>
                  </div>
                  {room.assignments.length > 0 ? (
                    <div className="mt-1.5 space-y-1">
                      {room.assignments.map((a) => (
                        <div
                          key={a.assignment_id}
                          className="rounded bg-white/90 px-1.5 py-1 text-[10px] shadow-2xs"
                        >
                          <div className="flex items-center justify-between gap-1">
                            <p className="truncate font-bold text-slate-800" dir="ltr" title={a.course_title}>
                              {a.course_title}
                            </p>
                            {a.is_merged && (
                              <span className="shrink-0 rounded bg-indigo-100 px-1 py-0.2 text-[9px] font-extrabold text-indigo-800">
                                مدمج ({a.merged_count})
                              </span>
                            )}
                          </div>
                          {a.instructor_name && (
                            <p className="truncate text-[9px] text-slate-600">{a.instructor_name}</p>
                          )}
                          <p className="text-slate-500" dir="ltr">
                            {a.start_time && a.end_time ? `${a.start_time} – ${a.end_time}` : '—'}
                          </p>
                        </div>
                      ))}
                    </div>
                  ) : (
                    <p className="mt-1.5 text-[10px] text-emerald-700">جاهز لتعيين محاضرة</p>
                  )}
                </div>
              ))}
            </div>
          </div>
        )}

        {/* Lectures Zoom Assignment Table */}
        {loading && !data ? (
          <div className="flex items-center justify-center py-8 text-xs text-slate-500">
            <Loader2 className="ml-2 h-4 w-4 animate-spin" />
            <span>جاري تحميل محاضرات اليوم...</span>
          </div>
        ) : !data || data.lectures.length === 0 ? (
          <div className="rounded-xl border border-slate-200 bg-slate-50 p-6 text-center text-xs text-slate-500">
            لا توجد محاضرات مستوردة لتاريخ التشغيل ({operationalDate}) بعد. استورد محاضرات MXC أولاً لتعيين رومات Zoom لها.
          </div>
        ) : (
          <div className="overflow-x-auto rounded-xl border border-slate-200">
            <table className="min-w-[1000px] w-full text-right text-xs">
              <thead className="border-b border-slate-200 bg-slate-100 text-[11px] font-bold text-slate-700">
                <tr>
                  <th className="px-3 py-3">الكورس والمحاضرة</th>
                  <th className="px-3 py-3">المحاضر</th>
                  <th className="px-3 py-3">التاريخ والوقت</th>
                  <th className="px-3 py-3">حالة Zoom</th>
                  <th className="px-3 py-3">روم Zoom</th>
                  <th className="px-3 py-3">رابط الاجتماع</th>
                  <th className="px-3 py-3">أنشئ بواسطة</th>
                  <th className="px-3 py-3">إجراءات</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100">
                {groupedLectures.map((group) => {
                  const row = group.primary;
                  const badge = ZOOM_STATUS_BADGE[row.status] ?? ZOOM_STATUS_BADGE.pending;
                  const isBusy = busyGroupKey === group.key;
                  const hasAnyUnsent = group.rows.some(
                    (r) => r.assignment_id && r.notification_state === 'created_not_sent'
                  );
                  const allSent =
                    group.rows.some((r) => r.assignment_id) &&
                    group.rows
                      .filter((r) => r.assignment_id)
                      .every((r) => r.notification_state === 'sent_to_instructor');
                  const hasActiveAssignment = group.rows.some(
                    (r) => r.assignment_id && r.status !== 'cancelled'
                  );
                  const hasCancelledAssignment = group.rows.some(
                    (r) => r.assignment_id && r.status === 'cancelled'
                  );

                  return (
                    <tr
                      key={group.key}
                      className={cn(
                        'hover:bg-slate-50/80',
                        group.isMerged && 'bg-indigo-50/25'
                      )}
                    >
                      <td className="px-3 py-3">
                        <div className="space-y-1">
                          {group.rows.map((item) => (
                            <div key={item.lecture_id}>
                              <div className="font-extrabold text-navy-900" dir="ltr">
                                {item.course_name}
                                {item.course_identifier && (
                                  <span className="ml-1.5 rounded bg-slate-100 px-1.5 py-0.5 text-[10px] font-bold text-slate-600">
                                    {item.course_identifier}
                                  </span>
                                )}
                              </div>
                              <div className="text-[11px] text-slate-500">
                                {item.lecture_number || '—'}
                              </div>
                            </div>
                          ))}
                          {group.isMerged && (
                            <span className="inline-flex items-center rounded-full bg-indigo-100 px-2 py-0.5 text-[10px] font-extrabold text-indigo-800">
                              مدمج ({group.rows.length} كورسات • نفس المحاضر والوقت • خانة واحدة)
                            </span>
                          )}
                        </div>
                      </td>
                      <td className="px-3 py-3 font-semibold text-slate-700">
                        {row.instructor_name || '—'}
                      </td>
                      <td className="px-3 py-3 whitespace-nowrap">
                        <div className="font-semibold text-slate-800">{row.lecture_date}</div>
                        <div className="text-[11px] text-slate-500" dir="ltr">
                          {row.start_time && row.end_time ? `${row.start_time} – ${row.end_time}` : '—'}
                        </div>
                      </td>
                      <td className="px-3 py-3">
                        <span
                          className={cn(
                            'inline-flex rounded-full px-2.5 py-0.5 text-[11px] font-bold ring-1',
                            badge.className
                          )}
                        >
                          {badge.label}
                        </span>
                        {allSent ? (
                          <div className="mt-1 text-[10px] font-bold text-emerald-700">
                            ✓ تم الإرسال للمحاضر
                          </div>
                        ) : hasAnyUnsent ? (
                          <div className="mt-1 text-[10px] font-bold text-amber-700">
                            لم يُرسل للمحاضر بعد
                          </div>
                        ) : null}
                      </td>
                      <td className="px-3 py-3">
                        {row.zoom_room_number !== null ? (
                          <span
                            className="inline-flex rounded-lg bg-navy-900 px-2.5 py-1 text-[11px] font-extrabold text-white"
                            dir="ltr"
                          >
                            Zoom {row.zoom_room_number}
                          </span>
                        ) : (
                          <span className="text-slate-400">—</span>
                        )}
                      </td>
                      <td className="px-3 py-3">
                        {row.meeting_url ? (
                          <a
                            href={row.meeting_url}
                            target="_blank"
                            rel="noopener noreferrer"
                            className="inline-flex items-center gap-1 font-bold text-sky-700 hover:underline"
                            dir="ltr"
                          >
                            <ExternalLink className="h-3.5 w-3.5" />
                            <span>فتح رابط Zoom</span>
                          </a>
                        ) : (
                          <span className="text-slate-400">—</span>
                        )}
                      </td>
                      <td className="px-3 py-3 text-[11px]">
                        <div className="font-semibold text-slate-700">
                          {row.created_by_name || '—'}
                        </div>
                        {row.created_at && (
                          <div className="text-[10px] text-slate-400">
                            {formatArabicDateTime(row.created_at)}
                          </div>
                        )}
                      </td>
                      <td className="px-3 py-3">
                        <div className="flex flex-wrap items-center gap-1.5">
                          {canManage && (
                            <>
                              <button
                                type="button"
                                onClick={() => openAssignModal(group)}
                                className="inline-flex items-center gap-1 rounded-lg bg-sky-700 px-2.5 py-1 text-[11px] font-bold text-white hover:bg-sky-800"
                              >
                                <Link2 className="h-3 w-3" />
                                <span>{row.assignment_id ? 'تعديل' : 'تعيين Zoom'}</span>
                              </button>

                              {hasAnyUnsent && (
                                <button
                                  type="button"
                                  disabled={isBusy}
                                  onClick={() => void handleMarkSentToInstructor(group)}
                                  className="inline-flex items-center gap-1 rounded-lg bg-emerald-600 px-2.5 py-1 text-[11px] font-bold text-white hover:bg-emerald-700 disabled:opacity-50"
                                  title="تأكيد إرسال رابط Zoom للمحاضر"
                                >
                                  <Send className="h-3 w-3" />
                                  <span>تم الإرسال للمحاضر</span>
                                </button>
                              )}

                              {hasActiveAssignment && (
                                <button
                                  type="button"
                                  disabled={isBusy}
                                  onClick={() => void handleCancel(group)}
                                  className="rounded-lg border border-red-200 bg-red-50 p-1.5 text-red-700 hover:bg-red-100 disabled:opacity-50"
                                  title="إلغاء اجتماع Zoom"
                                >
                                  <Ban className="h-3.5 w-3.5" />
                                </button>
                              )}

                              {hasCancelledAssignment && !hasActiveAssignment && (
                                <button
                                  type="button"
                                  disabled={isBusy}
                                  onClick={() => void handleRestore(group)}
                                  className="inline-flex items-center gap-1 rounded-lg border border-emerald-300 bg-emerald-50 px-2 py-1 text-[11px] font-bold text-emerald-800 hover:bg-emerald-100 disabled:opacity-50"
                                >
                                  <RotateCcw className="h-3 w-3" />
                                  <span>استعادة</span>
                                </button>
                              )}
                            </>
                          )}

                          {row.assignment_id && (
                            <button
                              type="button"
                              onClick={() => void handleOpenActivity(row)}
                              className="rounded-lg border border-slate-200 bg-white p-1.5 text-slate-600 hover:bg-slate-100"
                              title="سجل تغييرات Zoom والتراجع"
                            >
                              <History className="h-3.5 w-3.5" />
                            </button>
                          )}
                        </div>
                      </td>
                    </tr>
                  );
                })}
              </tbody>
            </table>
          </div>
        )}
      </div>

      {/* Assign / Edit Zoom Room Modal */}
      {assignGroup && (
        <div
          className="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/65 p-4"
          onClick={() => setAssignGroup(null)}
        >
          <div
            className="w-full max-w-lg rounded-2xl bg-white shadow-2xl"
            onClick={(e) => e.stopPropagation()}
          >
            <div className="flex items-center justify-between border-b border-slate-200 bg-navy-900 px-5 py-4 text-white rounded-t-2xl">
              <div>
                <h3 className="text-sm font-extrabold">
                  تعيين روم Zoom – Assign Zoom Room
                </h3>
                <p className="text-xs text-sky-200" dir="ltr">
                  {assignGroup.displayTitle} • {assignGroup.primary.start_time} – {assignGroup.primary.end_time}
                </p>
              </div>
              <button
                type="button"
                onClick={() => setAssignGroup(null)}
                className="rounded-lg p-1 text-blue-200 hover:bg-white/10"
              >
                <X className="h-4 w-4" />
              </button>
            </div>

            <div className="space-y-4 p-5">
              {/* Conflict Alert with Suggested Available Rooms */}
              {conflictInfo && (
                <div className="rounded-xl border border-red-200 bg-red-50 p-3.5 text-xs text-red-900">
                  <div className="flex items-start gap-2">
                    <AlertTriangle className="mt-0.5 h-4 w-4 shrink-0 text-red-600" />
                    <div className="space-y-2">
                      <p className="font-bold">{conflictInfo.message}</p>
                      {conflictInfo.availableRooms.length > 0 && (
                        <div>
                          <p className="mb-1 text-[11px] font-semibold text-red-800">
                            رومات Zoom المتاحة في نفس التوقيت (اضغط للاختيار):
                          </p>
                          <div className="flex flex-wrap gap-1.5">
                            {conflictInfo.availableRooms.map((r) => (
                              <button
                                key={r.room_number}
                                type="button"
                                onClick={() => {
                                  setSelectedRoom(r.room_number);
                                  setConflictInfo(null);
                                }}
                                className="rounded-lg bg-emerald-600 px-2.5 py-1 text-[11px] font-bold text-white hover:bg-emerald-700"
                              >
                                {r.name}
                              </button>
                            ))}
                          </div>
                        </div>
                      )}
                    </div>
                  </div>
                </div>
              )}

              <div className="grid gap-3 sm:grid-cols-2">
                <div>
                  <label className="mb-1 block text-xs font-bold text-slate-700">
                    اختر روم Zoom (Zoom 0 – Zoom 11) *
                  </label>
                  <select
                    value={selectedRoom}
                    onChange={(e) => {
                      setSelectedRoom(Number(e.target.value));
                      setConflictInfo(null);
                    }}
                    className="w-full rounded-xl border border-slate-300 px-3 py-2 text-xs font-bold outline-none focus:border-navy-700"
                  >
                    {(data?.rooms ?? []).map((room) => (
                      <option key={room.room_number} value={room.room_number}>
                        {room.name} {room.is_occupied ? `(مشغول: ${room.assignments_count})` : '(متاح)'}
                      </option>
                    ))}
                  </select>
                </div>

                <div>
                  <label className="mb-1 block text-xs font-bold text-slate-700">الحالة</label>
                  <select
                    value={assignStatus}
                    onChange={(e) => setAssignStatus(e.target.value as 'created' | 'needs_update')}
                    className="w-full rounded-xl border border-slate-300 px-3 py-2 text-xs font-bold outline-none focus:border-navy-700"
                  >
                    <option value="created">تم الإنشاء (Created)</option>
                    <option value="needs_update">يحتاج تعديل (Needs Update)</option>
                  </select>
                </div>
              </div>

              <div>
                <label className="mb-1 block text-xs font-bold text-slate-700">
                  رابط اجتماع Zoom (اختياري – Meeting URL)
                </label>
                <input
                  type="url"
                  dir="ltr"
                  value={meetingUrl}
                  onChange={(e) => setMeetingUrl(e.target.value)}
                  placeholder="https://us06web.zoom.us/j/1234567890 (اختياري)"
                  className="w-full rounded-xl border border-slate-300 px-3 py-2 text-sm outline-none focus:border-navy-700"
                />
              </div>

              <div>
                <label className="mb-1 block text-xs font-bold text-slate-700">
                  بريد أو وسيلة تواصل المحاضر (اختياري)
                </label>
                <input
                  type="text"
                  value={instructorContact}
                  onChange={(e) => setInstructorContact(e.target.value)}
                  placeholder="مثال: instructor@email.com أو رقم واتساب"
                  className="w-full rounded-xl border border-slate-300 px-3 py-2 text-xs outline-none focus:border-navy-700"
                />
              </div>

              <div>
                <label className="mb-1 block text-xs font-bold text-slate-700">ملاحظات (اختياري)</label>
                <input
                  type="text"
                  value={assignNotes}
                  onChange={(e) => setAssignNotes(e.target.value)}
                  placeholder="مثال: تم إرسال الرابط للمحاضر..."
                  className="w-full rounded-xl border border-slate-300 px-3 py-2 text-xs outline-none focus:border-navy-700"
                />
              </div>
            </div>

            <div className="flex justify-end gap-2 border-t border-slate-200 px-5 py-3">
              <button
                type="button"
                onClick={() => setAssignGroup(null)}
                className="rounded-xl border border-slate-300 px-4 py-2 text-xs font-bold text-slate-700"
              >
                إلغاء
              </button>
              <button
                type="button"
                disabled={savingAssign}
                onClick={() => void handleSaveAssign()}
                className="inline-flex items-center gap-1.5 rounded-xl bg-sky-700 px-4 py-2 text-xs font-bold text-white hover:bg-sky-800 disabled:opacity-50"
              >
                {savingAssign ? (
                  <Loader2 className="h-3.5 w-3.5 animate-spin" />
                ) : (
                  <CheckCircle2 className="h-3.5 w-3.5" />
                )}
                <span>حفظ تعيين Zoom</span>
              </button>
            </div>
          </div>
        </div>
      )}

      {/* Zoom Activity History & Undo Modal */}
      {activityTarget && (
        <div
          className="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/65 p-4"
          onClick={() => setActivityTarget(null)}
        >
          <div
            className="max-h-[85vh] w-full max-w-xl overflow-hidden rounded-2xl bg-white shadow-2xl"
            onClick={(e) => e.stopPropagation()}
          >
            <div className="flex items-center justify-between border-b border-slate-200 bg-navy-900 px-5 py-4 text-white">
              <div>
                <h3 className="text-sm font-extrabold">سجل تغييرات Zoom والتراجع (Audit Log)</h3>
                <p className="text-xs text-sky-200" dir="ltr">
                  {activityTarget.display_course_title}
                </p>
              </div>
              <button
                type="button"
                onClick={() => setActivityTarget(null)}
                className="rounded-lg p-1 text-blue-200 hover:bg-white/10"
              >
                <X className="h-4 w-4" />
              </button>
            </div>
            <div className="max-h-[65vh] overflow-y-auto p-5">
              {loadingActivity ? (
                <div className="flex items-center justify-center py-8 text-xs text-slate-500">
                  <Loader2 className="ml-2 h-4 w-4 animate-spin" />
                  <span>جاري تحميل السجل...</span>
                </div>
              ) : (
                <ul className="space-y-3">
                  {activities.map((act) => (
                    <li
                      key={act.id}
                      className={cn(
                        'rounded-xl border p-3 text-xs',
                        act.is_reversed
                          ? 'border-slate-200 bg-slate-100/70 opacity-75'
                          : 'border-slate-200 bg-white'
                      )}
                    >
                      <div className="flex items-start justify-between gap-2">
                        <div>
                          <p className={cn('font-extrabold text-navy-900', act.is_reversed && 'line-through')}>
                            {act.action_label}
                          </p>
                          <p className="text-[11px] text-slate-600">
                            بواسطة: {act.user_name} • {formatArabicDateTime(act.created_at)}
                          </p>
                          {act.notes && <p className="mt-1 text-[11px] text-slate-500">{act.notes}</p>}
                          {act.is_reversed && (
                            <p className="mt-1 text-[10px] font-bold text-red-700">
                              تم التراجع بواسطة {act.reversed_by_name}
                            </p>
                          )}
                        </div>
                        {act.can_undo && (
                          <button
                            type="button"
                            disabled={undoingId === act.id}
                            onClick={() => void handleUndoActivity(act)}
                            className="inline-flex items-center gap-1 rounded-lg border border-amber-300 bg-amber-50 px-2.5 py-1 text-[11px] font-bold text-amber-900 hover:bg-amber-100 disabled:opacity-50"
                          >
                            {undoingId === act.id ? (
                              <Loader2 className="h-3 w-3 animate-spin" />
                            ) : (
                              <RotateCcw className="h-3 w-3" />
                            )}
                            <span>تراجع (Undo)</span>
                          </button>
                        )}
                      </div>
                    </li>
                  ))}
                </ul>
              )}
            </div>
          </div>
        </div>
      )}
    </section>
  );
}
