import { useEffect, useState } from 'react';
import { Loader2, Plus, Sparkles, Tag, Trash2 } from 'lucide-react';
import { api, ApiError } from '../api/client';
import { useToast } from '../context/ToastContext';
import type {
  ShiftActivityCategory,
  ShiftActivityItem,
  ShiftActivityStatus,
} from '../types';

const CATEGORY_OPTIONS: Array<{ value: ShiftActivityCategory; label: string }> = [
  { value: 'completed_tasks', label: 'المهام المكتملة' },
  { value: 'zoom_lectures', label: 'محاضرات Zoom' },
  { value: 'vimeo_uploads', label: 'الرفع على Vimeo' },
  { value: 'edited_lectures', label: 'المونتاج' },
  { value: 'course_management', label: 'إدارة الكورسات والراوندات' },
  { value: 'trainee_accounts', label: 'تحديثات أكونتات المتدربين' },
  { value: 'international_exams', label: 'الاختبارات الدولية' },
  { value: 'instructor_coordination', label: 'التنسيق مع المحاضرين' },
  { value: 'website_updates', label: 'تحديثات الموقع والبانرات' },
  { value: 'notes_pending', label: 'ملاحظات ومتابعات معلّقة' },
];

const STATUS_OPTIONS: Array<{ value: ShiftActivityStatus; label: string }> = [
  { value: 'completed', label: 'تم الانتهاء (مكتمل)' },
  { value: 'in_progress', label: 'جاري العمل' },
  { value: 'pending', label: 'معلّق' },
  { value: 'follow_up', label: 'يحتاج متابعة' },
];

interface ShiftActivitiesPanelProps {
  shiftId: number;
  operationalDate: string;
  isAdmin: boolean;
  isLocked?: boolean;
  activities: ShiftActivityItem[];
  onActivitiesChanged: (next: ShiftActivityItem[]) => void;
}

export function ShiftActivitiesPanel({
  shiftId,
  operationalDate,
  isAdmin,
  isLocked = false,
  activities,
  onActivitiesChanged,
}: ShiftActivitiesPanelProps) {
  const { toast } = useToast();

  const [description, setDescription] = useState('');
  const [category, setCategory] = useState<ShiftActivityCategory | 'auto'>('auto');
  const [relatedCourse, setRelatedCourse] = useState('');
  const [relatedLecture, setRelatedLecture] = useState('');
  const [zoomRoom, setZoomRoom] = useState('');
  const [status, setStatus] = useState<ShiftActivityStatus>('completed');
  const [notes, setNotes] = useState('');
  const [submitting, setSubmitting] = useState(false);
  const [busyId, setBusyId] = useState<number | null>(null);

  useEffect(() => {
    setDescription('');
    setCategory('auto');
    setRelatedCourse('');
    setRelatedLecture('');
    setZoomRoom('');
    setStatus('completed');
    setNotes('');
  }, [operationalDate, shiftId]);

  const handleAdd = async (e: React.FormEvent) => {
    e.preventDefault();
    if (isLocked) return;
    if (!description.trim()) {
      toast('يرجى كتابة وصف الإنجاز أو النشاط.', 'error');
      return;
    }

    setSubmitting(true);
    try {
      const res = await api.createShiftActivity({
        activity_date: operationalDate,
        shift_id: isAdmin ? shiftId : undefined,
        description: description.trim(),
        category,
        related_course: relatedCourse.trim() || undefined,
        related_lecture: relatedLecture.trim() || undefined,
        zoom_room: zoomRoom.trim() || undefined,
        status,
        notes: notes.trim() || undefined,
      });

      onActivitiesChanged([...activities, res.activity]);
      setDescription('');
      setRelatedCourse('');
      setRelatedLecture('');
      setZoomRoom('');
      setNotes('');
      setCategory('auto');
      setStatus('completed');
      toast(res.message, 'success');
    } catch (err) {
      toast(err instanceof ApiError ? err.message : 'تعذر إضافة الإنجاز.', 'error');
    } finally {
      setSubmitting(false);
    }
  };

  const handleReclassify = async (act: ShiftActivityItem, nextCategory: ShiftActivityCategory) => {
    setBusyId(act.id);
    try {
      const res = await api.updateShiftActivity(act.id, { category: nextCategory });
      onActivitiesChanged(activities.map((a) => (a.id === act.id ? res.activity : a)));
      toast('تم تعديل تصنيف الإنجاز في التقرير.', 'success');
    } catch (err) {
      toast(err instanceof ApiError ? err.message : 'تعذر تعديل التصنيف.', 'error');
    } finally {
      setBusyId(null);
    }
  };

  const handleDelete = async (id: number) => {
    setBusyId(id);
    try {
      await api.deleteShiftActivity(id);
      onActivitiesChanged(activities.filter((a) => a.id !== id));
      toast('تم حذف الإنجاز.', 'success');
    } catch (err) {
      toast(err instanceof ApiError ? err.message : 'تعذر حذف الإنجاز.', 'error');
    } finally {
      setBusyId(null);
    }
  };

  return (
    <section className="rounded-2xl border border-slate-200 bg-white shadow-xs">
      <div className="flex flex-wrap items-center justify-between gap-2 border-b border-slate-200 px-5 py-4">
        <div className="flex items-center gap-2">
          <Sparkles className="h-4 w-4 text-navy-800" />
          <div>
            <h2 className="text-base font-extrabold text-navy-900">
              إضافة إنجاز جديد – أنشطة الشيفت الإضافية
            </h2>
            <p className="text-xs text-slate-500">
              سجّل أي إنجاز تشغيلي (Zoom، مونتاج، Vimeo، أكونتات متدربين، اختبارات دولية، متابعات) وسيُصنّف تلقائياً داخل تقرير WhatsApp.
            </p>
          </div>
        </div>
        <span className="rounded-full bg-navy-50 px-3 py-1 text-xs font-bold text-navy-900">
          {activities.length} إنجاز مضاف
        </span>
      </div>

      {!isLocked && (
      <form onSubmit={(e) => void handleAdd(e)} className="space-y-3 border-b border-slate-100 bg-slate-50/60 p-5">
        <div>
          <label className="mb-1 block text-xs font-bold text-slate-700">
            وصف الإنجاز أو النشاط (مثال: تم إنشاء كورس CASH FLOW 1010) *
          </label>
          <input
            type="text"
            value={description}
            onChange={(e) => setDescription(e.target.value)}
            placeholder="اكتب ما تم إنجازه بلغة العمل المعتادة (تم الانتهاء من / تم إضافة / تم رفع / تم متابعة)..."
            className="w-full rounded-xl border border-slate-300 bg-white px-3.5 py-2.5 text-sm outline-none focus:border-navy-700"
          />
        </div>

        <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
          <div>
            <label className="mb-1 block text-[11px] font-bold text-slate-600">التصنيف (Category)</label>
            <select
              value={category}
              onChange={(e) => setCategory(e.target.value as ShiftActivityCategory | 'auto')}
              className="w-full rounded-xl border border-slate-300 bg-white px-3 py-2 text-xs font-semibold outline-none focus:border-navy-700"
            >
              <option value="auto">تصنيف ذكي تلقائي (Auto)</option>
              {CATEGORY_OPTIONS.map((opt) => (
                <option key={opt.value} value={opt.value}>
                  {opt.label}
                </option>
              ))}
            </select>
          </div>

          <div>
            <label className="mb-1 block text-[11px] font-bold text-slate-600">الكورس (اختياري)</label>
            <input
              type="text"
              dir="ltr"
              value={relatedCourse}
              onChange={(e) => setRelatedCourse(e.target.value)}
              placeholder="مثال: CMRP 81"
              className="w-full rounded-xl border border-slate-300 bg-white px-3 py-2 text-xs outline-none focus:border-navy-700"
            />
          </div>

          <div>
            <label className="mb-1 block text-[11px] font-bold text-slate-600">المحاضرة (اختياري)</label>
            <input
              type="text"
              value={relatedLecture}
              onChange={(e) => setRelatedLecture(e.target.value)}
              placeholder="مثال: Lecture 7"
              className="w-full rounded-xl border border-slate-300 bg-white px-3 py-2 text-xs outline-none focus:border-navy-700"
            />
          </div>

          <div>
            <label className="mb-1 block text-[11px] font-bold text-slate-600">الحالة (Status)</label>
            <select
              value={status}
              onChange={(e) => setStatus(e.target.value as ShiftActivityStatus)}
              className="w-full rounded-xl border border-slate-300 bg-white px-3 py-2 text-xs font-semibold outline-none focus:border-navy-700"
            >
              {STATUS_OPTIONS.map((opt) => (
                <option key={opt.value} value={opt.value}>
                  {opt.label}
                </option>
              ))}
            </select>
          </div>
        </div>

        <div className="grid gap-3 sm:grid-cols-12">
          <div className="sm:col-span-3">
            <input
              type="text"
              dir="ltr"
              value={zoomRoom}
              onChange={(e) => setZoomRoom(e.target.value)}
              placeholder="رقم روم Zoom (اختياري، مثل 0)"
              className="w-full rounded-xl border border-slate-300 bg-white px-3 py-2 text-xs outline-none focus:border-navy-700"
            />
          </div>
          <div className="sm:col-span-6">
            <input
              type="text"
              value={notes}
              onChange={(e) => setNotes(e.target.value)}
              placeholder="ملاحظات إضافية (اختياري)..."
              className="w-full rounded-xl border border-slate-300 bg-white px-3 py-2 text-xs outline-none focus:border-navy-700"
            />
          </div>
          <div className="sm:col-span-3">
            <button
              type="submit"
              disabled={submitting}
              className="inline-flex w-full items-center justify-center gap-1.5 rounded-xl bg-navy-900 px-4 py-2 text-xs font-bold text-white shadow-xs hover:bg-navy-800 disabled:opacity-50"
            >
              {submitting ? (
                <Loader2 className="h-4 w-4 animate-spin" />
              ) : (
                <Plus className="h-4 w-4" />
              )}
              <span>إضافة إنجاز جديد</span>
            </button>
          </div>
        </div>
      </form>
      )}

      {activities.length > 0 && (
        <ul className="divide-y divide-slate-100">
          {activities.map((act) => (
            <li key={act.id} className="flex flex-wrap items-center justify-between gap-3 px-5 py-3 text-xs">
              <div className="min-w-0 flex-1">
                <p className="font-bold text-slate-900">{act.description}</p>
                <div className="mt-1 flex flex-wrap items-center gap-2 text-[11px] text-slate-500">
                  {act.related_course && (
                    <span className="rounded bg-slate-100 px-1.5 py-0.5 font-semibold text-navy-900" dir="ltr">
                      {act.related_course}
                      {act.related_lecture ? ` - ${act.related_lecture}` : ''}
                    </span>
                  )}
                  {act.zoom_room && (
                    <span className="rounded bg-blue-50 px-1.5 py-0.5 font-semibold text-blue-800" dir="ltr">
                      ZOOM ({act.zoom_room})
                    </span>
                  )}
                  {act.notes && <span>ملاحظة: {act.notes}</span>}
                </div>
              </div>

              <div className="flex items-center gap-2">
                <div className="flex items-center gap-1">
                  <Tag className="h-3.5 w-3.5 text-slate-400" />
                  <select
                    disabled={isLocked || busyId === act.id}
                    value={act.category}
                    onChange={(e) =>
                      void handleReclassify(act, e.target.value as ShiftActivityCategory)
                    }
                    className="rounded-lg border border-slate-200 bg-slate-50 px-2 py-1 text-[11px] font-bold text-navy-900 outline-none disabled:opacity-60"
                    title="تغيير تصنيف النشاط داخل التقرير"
                  >
                    {CATEGORY_OPTIONS.map((opt) => (
                      <option key={opt.value} value={opt.value}>
                        {opt.label}
                      </option>
                    ))}
                  </select>
                </div>

                {!isLocked && (
                  <button
                    type="button"
                    disabled={busyId === act.id}
                    onClick={() => void handleDelete(act.id)}
                    className="rounded-lg p-1.5 text-slate-400 hover:bg-red-50 hover:text-red-600 disabled:opacity-50"
                    title="حذف النشاط"
                  >
                    <Trash2 className="h-3.5 w-3.5" />
                  </button>
                )}
              </div>
            </li>
          ))}
        </ul>
      )}
    </section>
  );
}
