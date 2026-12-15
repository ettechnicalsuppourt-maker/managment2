import { useCallback, useEffect, useState } from 'react';
import {
  AlertTriangle,
  Clock,
  Download,
  ExternalLink,
  Film,
  History,
  Loader2,
  RefreshCw,
  Search,
  UserCog,
  X,
} from 'lucide-react';
import { api, ApiError } from '../../api/client';
import { useToast } from '../../context/ToastContext';
import { cn, formatArabicDateTime } from '../../lib/utils';
import type {
  LectureProductionItem,
  ProductionActivityItem,
  ProductionStatus,
} from '../../types';

const STATUS_OPTIONS: Array<{ value: ProductionStatus; label: string }> = [
  { value: 'pending', label: 'قيد الانتظار (Pending)' },
  { value: 'in_progress', label: 'جاري الإنتاج (In Progress)' },
  { value: 'uploaded_to_vimeo', label: 'تم الرفع على Vimeo' },
  { value: 'needs_attention', label: 'يحتاج متابعة (Needs Attention)' },
  { value: 'completed', label: 'مكتملة (Completed)' },
];

export function AdminProductionPage() {
  const { toast } = useToast();

  const [loading, setLoading] = useState(true);
  const [exporting, setExporting] = useState(false);
  const [items, setItems] = useState<LectureProductionItem[]>([]);
  const [kpis, setKpis] = useState({
    total: 0,
    pending: 0,
    in_progress: 0,
    uploaded_to_vimeo: 0,
    needs_attention: 0,
    completed: 0,
    delayed: 0,
  });
  const [employees, setEmployees] = useState<
    Array<{ id: number; name: string; shift_name: string }>
  >([]);
  const [shifts, setShifts] = useState<Array<{ id: number; name: string; code: string }>>([]);

  // Filters
  const [dateFilter, setDateFilter] = useState('');
  const [shiftFilter, setShiftFilter] = useState('');
  const [statusFilter, setStatusFilter] = useState('all');
  const [employeeFilter, setEmployeeFilter] = useState('');
  const [courseFilter, setCourseFilter] = useState('');
  const [instructorFilter, setInstructorFilter] = useState('');
  const [delayedOnly, setDelayedOnly] = useState(false);

  // Reassign / Status Modal
  const [editTarget, setEditTarget] = useState<LectureProductionItem | null>(null);
  const [editEmployeeId, setEditEmployeeId] = useState<string>('');
  const [editStatus, setEditStatus] = useState<ProductionStatus>('pending');
  const [editNotes, setEditNotes] = useState('');
  const [savingEdit, setSavingEdit] = useState(false);

  // Activity Modal
  const [activityTarget, setActivityTarget] = useState<LectureProductionItem | null>(null);
  const [activities, setActivities] = useState<ProductionActivityItem[]>([]);
  const [loadingActivity, setLoadingActivity] = useState(false);

  const fetchProduction = useCallback(async () => {
    setLoading(true);
    try {
      const res = await api.getAdminProduction({
        operational_date: dateFilter || undefined,
        shift_id: shiftFilter || undefined,
        status: statusFilter,
        employee_id: employeeFilter || undefined,
        course: courseFilter.trim() || undefined,
        instructor: instructorFilter.trim() || undefined,
        delayed_only: delayedOnly || undefined,
      });
      setItems(res.items);
      setKpis(res.kpis);
      setEmployees(res.employees);
      setShifts(res.shifts);
    } catch (err) {
      toast(
        err instanceof ApiError ? err.message : 'تعذر تحميل بيانات إنتاج المحاضرات.',
        'error'
      );
    } finally {
      setLoading(false);
    }
  }, [
    dateFilter,
    shiftFilter,
    statusFilter,
    employeeFilter,
    courseFilter,
    instructorFilter,
    delayedOnly,
    toast,
  ]);

  useEffect(() => {
    void fetchProduction();
  }, [fetchProduction]);

  const openEditModal = (item: LectureProductionItem) => {
    setEditTarget(item);
    setEditEmployeeId(item.assigned_to_user_id ? String(item.assigned_to_user_id) : '');
    setEditStatus(item.status);
    setEditNotes(item.production_notes || '');
  };

  const handleSaveReassign = async () => {
    if (!editTarget) return;
    setSavingEdit(true);
    try {
      const res = await api.reassignAdminProduction(editTarget.id, {
        assigned_to_user_id: editEmployeeId ? Number(editEmployeeId) : null,
        status: editStatus,
        production_notes: editNotes.trim(),
      });
      toast(res.message, 'success');
      setEditTarget(null);
      await fetchProduction();
    } catch (err) {
      toast(
        err instanceof ApiError ? err.message : 'تعذر تحديث التخصيص.',
        'error'
      );
    } finally {
      setSavingEdit(false);
    }
  };

  const handleOpenActivity = async (item: LectureProductionItem) => {
    setActivityTarget(item);
    setLoadingActivity(true);
    try {
      const res = await api.getProductionActivity(item.id);
      setActivities(res.activities);
    } catch {
      setActivities([]);
    } finally {
      setLoadingActivity(false);
    }
  };

  const handleExportCsv = async () => {
    setExporting(true);
    try {
      await api.exportAdminProductionCsv({
        operational_date: dateFilter || undefined,
        shift_id: shiftFilter || undefined,
        status: statusFilter,
        employee_id: employeeFilter || undefined,
        course: courseFilter.trim() || undefined,
        instructor: instructorFilter.trim() || undefined,
        delayed_only: delayedOnly || undefined,
      });
      toast('تم تصدير تقرير الإنتاج بصيغة CSV بنجاح.', 'success');
    } catch (err) {
      toast(err instanceof ApiError ? err.message : 'تعذر تصدير التقرير.', 'error');
    } finally {
      setExporting(false);
    }
  };

  return (
    <div className="space-y-6">
      {/* Header */}
      <div className="flex flex-wrap items-center justify-between gap-4 rounded-2xl border border-slate-200 bg-white p-5 shadow-xs">
        <div className="flex items-center gap-3">
          <div className="flex h-11 w-11 items-center justify-center rounded-xl bg-navy-900 text-sky-300">
            <Film className="h-6 w-6" />
          </div>
          <div>
            <h1 className="text-xl font-extrabold text-navy-900">
              إدارة إنتاج المحاضرات – Production Management
            </h1>
            <p className="text-xs text-slate-500">
              متابعة فورية لجميع المحاضرات عبر الشيفتات، روابط Vimeo، المحاضرات المتأخرة، وإعادة التخصيص
            </p>
          </div>
        </div>

        <div className="flex items-center gap-2">
          <button
            type="button"
            onClick={() => void fetchProduction()}
            className="inline-flex items-center gap-1.5 rounded-xl border border-slate-300 bg-white px-3.5 py-2 text-xs font-bold text-slate-700 hover:bg-slate-50"
          >
            <RefreshCw className={cn('h-4 w-4', loading && 'animate-spin')} />
            <span>تحديث</span>
          </button>
          <button
            type="button"
            disabled={exporting}
            onClick={() => void handleExportCsv()}
            className="inline-flex items-center gap-1.5 rounded-xl bg-emerald-600 px-4 py-2 text-xs font-bold text-white shadow-xs hover:bg-emerald-700 disabled:opacity-50"
          >
            {exporting ? (
              <Loader2 className="h-4 w-4 animate-spin" />
            ) : (
              <Download className="h-4 w-4" />
            )}
            <span>تصدير CSV</span>
          </button>
        </div>
      </div>

      {/* KPIs */}
      <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-7">
        <div className="rounded-2xl border border-slate-200 bg-white p-4 text-center shadow-xs">
          <p className="text-xs text-slate-500">الإجمالي</p>
          <p className="mt-1 text-2xl font-extrabold text-navy-900">{kpis.total}</p>
        </div>
        <div className="rounded-2xl border border-slate-200 bg-white p-4 text-center shadow-xs">
          <p className="text-xs text-slate-500">قيد الانتظار</p>
          <p className="mt-1 text-2xl font-extrabold text-slate-700">{kpis.pending}</p>
        </div>
        <div className="rounded-2xl border border-blue-200 bg-blue-50/50 p-4 text-center shadow-xs">
          <p className="text-xs text-blue-700">جاري الإنتاج</p>
          <p className="mt-1 text-2xl font-extrabold text-blue-800">{kpis.in_progress}</p>
        </div>
        <div className="rounded-2xl border border-purple-200 bg-purple-50/50 p-4 text-center shadow-xs">
          <p className="text-xs text-purple-700">على Vimeo</p>
          <p className="mt-1 text-2xl font-extrabold text-purple-800">{kpis.uploaded_to_vimeo}</p>
        </div>
        <div className="rounded-2xl border border-emerald-200 bg-emerald-50/50 p-4 text-center shadow-xs">
          <p className="text-xs text-emerald-700">مكتملة</p>
          <p className="mt-1 text-2xl font-extrabold text-emerald-800">{kpis.completed}</p>
        </div>
        <div className="rounded-2xl border border-amber-200 bg-amber-50/50 p-4 text-center shadow-xs">
          <p className="text-xs text-amber-800">تحتاج متابعة</p>
          <p className="mt-1 text-2xl font-extrabold text-amber-900">{kpis.needs_attention}</p>
        </div>
        <div className="rounded-2xl border border-red-200 bg-red-50/60 p-4 text-center shadow-xs">
          <p className="text-xs font-bold text-red-700">متأخرة (+12س)</p>
          <p className="mt-1 text-2xl font-extrabold text-red-700">{kpis.delayed}</p>
        </div>
      </div>

      {/* Filters */}
      <div className="grid gap-3 rounded-2xl border border-slate-200 bg-white p-4 shadow-xs sm:grid-cols-2 lg:grid-cols-7">
        <input
          type="date"
          value={dateFilter}
          onChange={(e) => setDateFilter(e.target.value)}
          className="rounded-xl border border-slate-300 px-3 py-2 text-xs outline-none focus:border-navy-700"
          title="تاريخ التشغيل"
        />
        <select
          value={shiftFilter}
          onChange={(e) => setShiftFilter(e.target.value)}
          className="rounded-xl border border-slate-300 px-3 py-2 text-xs outline-none focus:border-navy-700"
        >
          <option value="">جميع الشيفتات</option>
          {shifts.map((s) => (
            <option key={s.id} value={s.id}>
              {s.name}
            </option>
          ))}
        </select>
        <select
          value={statusFilter}
          onChange={(e) => setStatusFilter(e.target.value)}
          className="rounded-xl border border-slate-300 px-3 py-2 text-xs outline-none focus:border-navy-700"
        >
          <option value="all">جميع الحالات</option>
          <option value="unfinished">غير المكتملة فقط</option>
          {STATUS_OPTIONS.map((opt) => (
            <option key={opt.value} value={opt.value}>
              {opt.label}
            </option>
          ))}
        </select>
        <select
          value={employeeFilter}
          onChange={(e) => setEmployeeFilter(e.target.value)}
          className="rounded-xl border border-slate-300 px-3 py-2 text-xs outline-none focus:border-navy-700"
        >
          <option value="">جميع الموظفين</option>
          {employees.map((e) => (
            <option key={e.id} value={e.id}>
              {e.name} ({e.shift_name})
            </option>
          ))}
        </select>
        <div className="relative">
          <Search className="pointer-events-none absolute top-2.5 right-2.5 h-3.5 w-3.5 text-slate-400" />
          <input
            type="text"
            value={courseFilter}
            onChange={(e) => setCourseFilter(e.target.value)}
            placeholder="فلترة باسم الكورس..."
            className="w-full rounded-xl border border-slate-300 py-2 pr-8 pl-3 text-xs outline-none focus:border-navy-700"
          />
        </div>
        <input
          type="text"
          value={instructorFilter}
          onChange={(e) => setInstructorFilter(e.target.value)}
          placeholder="فلترة باسم المحاضر..."
          className="rounded-xl border border-slate-300 px-3 py-2 text-xs outline-none focus:border-navy-700"
        />
        <label className="flex cursor-pointer items-center justify-center gap-2 rounded-xl border border-red-200 bg-red-50/50 px-3 py-2 text-xs font-bold text-red-800">
          <input
            type="checkbox"
            checked={delayedOnly}
            onChange={(e) => setDelayedOnly(e.target.checked)}
            className="h-4 w-4 rounded border-red-300 text-red-600"
          />
          <span>المتأخرة فقط</span>
        </label>
      </div>

      {/* Production Table */}
      <div className="overflow-x-auto rounded-2xl border border-slate-200 bg-white shadow-xs">
        {loading && items.length === 0 ? (
          <div className="flex items-center justify-center py-12 text-xs font-bold text-slate-500">
            <Loader2 className="ml-2 h-4 w-4 animate-spin" />
            <span>جاري تحميل المحاضرات...</span>
          </div>
        ) : items.length === 0 ? (
          <div className="p-10 text-center text-xs text-slate-500">
            لا توجد سجلات إنتاج مطابقة لمعايير البحث.
          </div>
        ) : (
          <table className="min-w-[1050px] w-full text-right text-xs">
            <thead className="border-b border-slate-200 bg-slate-100 text-[11px] font-bold text-slate-700">
              <tr>
                <th className="px-3 py-3">الكورس والمحاضرة</th>
                <th className="px-3 py-3">المحاضر</th>
                <th className="px-3 py-3">تاريخ التشغيل</th>
                <th className="px-3 py-3">الحالة</th>
                <th className="px-3 py-3">رُفعت بواسطة</th>
                <th className="px-3 py-3">المسؤول عن الإنتاج</th>
                <th className="px-3 py-3">الرفع على Vimeo</th>
                <th className="px-3 py-3">إجراءات المدير</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-slate-100">
              {items.map((item) => (
                <tr
                  key={item.id}
                  className={cn(
                    'hover:bg-slate-50/80',
                    item.is_delayed && 'bg-red-50/30'
                  )}
                >
                  <td className="px-3 py-3">
                    <div className="font-extrabold text-navy-900" dir="ltr">
                      {item.display_course_title}
                    </div>
                    <div className="text-[11px] text-slate-500">{item.lecture_number || '—'}</div>
                  </td>
                  <td className="px-3 py-3 font-semibold text-slate-700">
                    {item.instructor_name || '—'}
                  </td>
                  <td className="px-3 py-3 whitespace-nowrap">
                    <div className="font-semibold text-slate-800">{item.operational_date}</div>
                    <div className="text-[10px] text-slate-400">
                      {formatArabicDateTime(item.submitted_at)}
                    </div>
                  </td>
                  <td className="px-3 py-3">
                    <span className="inline-flex items-center gap-1 rounded-full bg-slate-100 px-2.5 py-1 text-[11px] font-bold text-slate-800">
                      {item.is_delayed && <AlertTriangle className="h-3 w-3 text-red-600" />}
                      {item.status_label}
                    </span>
                  </td>
                  <td className="px-3 py-3 text-slate-700">{item.submitted_by_name || '—'}</td>
                  <td className="px-3 py-3">
                    <div className="font-bold text-navy-900">
                      {item.assigned_to_name || 'غير معيّن'}
                    </div>
                    {item.assigned_shift_name && (
                      <div className="text-[10px] text-slate-400">{item.assigned_shift_name}</div>
                    )}
                  </td>
                  <td className="px-3 py-3">
                    {item.vimeo_url ? (
                      <a
                        href={item.vimeo_url}
                        target="_blank"
                        rel="noopener noreferrer"
                        className="inline-flex items-center gap-1 font-bold text-purple-700 hover:underline"
                      >
                        <ExternalLink className="h-3.5 w-3.5" />
                        <span>تم الرفع على Vimeo</span>
                      </a>
                    ) : item.status === 'uploaded_to_vimeo' || item.uploaded_at ? (
                      <span className="font-bold text-purple-700">تم الرفع على Vimeo</span>
                    ) : (
                      <span className="text-slate-400">—</span>
                    )}
                  </td>
                  <td className="px-3 py-3">
                    <div className="flex items-center gap-1.5">
                      <button
                        type="button"
                        onClick={() => openEditModal(item)}
                        className="inline-flex items-center gap-1 rounded-lg bg-navy-900 px-2.5 py-1 text-[11px] font-bold text-white hover:bg-navy-800"
                      >
                        <UserCog className="h-3.5 w-3.5" />
                        <span>تعديل / إعادة تخصيص</span>
                      </button>
                      <button
                        type="button"
                        onClick={() => void handleOpenActivity(item)}
                        className="rounded-lg border border-slate-200 bg-white p-1.5 text-slate-600 hover:bg-slate-100"
                        title="سجل النشاط"
                      >
                        <History className="h-3.5 w-3.5" />
                      </button>
                    </div>
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        )}
      </div>

      {/* Admin Reassign / Status Modal */}
      {editTarget && (
        <div
          className="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/65 p-4"
          onClick={() => setEditTarget(null)}
        >
          <div
            className="w-full max-w-md rounded-2xl bg-white shadow-2xl"
            onClick={(e) => e.stopPropagation()}
          >
            <div className="flex items-center justify-between border-b border-slate-200 px-5 py-4">
              <div>
                <h3 className="text-sm font-extrabold text-navy-900">
                  إعادة تخصيص وتعديل حالة المحاضرة
                </h3>
                <p className="text-xs text-slate-500" dir="ltr">
                  {editTarget.display_course_title}
                </p>
              </div>
              <button
                type="button"
                onClick={() => setEditTarget(null)}
                className="rounded-lg p-1 text-slate-400 hover:bg-slate-100"
              >
                <X className="h-4 w-4" />
              </button>
            </div>
            <div className="space-y-4 p-5">
              <div>
                <label className="mb-1 block text-xs font-bold text-slate-700">
                  الموظف المسؤول
                </label>
                <select
                  value={editEmployeeId}
                  onChange={(e) => setEditEmployeeId(e.target.value)}
                  className="w-full rounded-xl border border-slate-300 px-3 py-2 text-xs outline-none focus:border-navy-700"
                >
                  <option value="">غير معيّن</option>
                  {employees.map((e) => (
                    <option key={e.id} value={e.id}>
                      {e.name} ({e.shift_name})
                    </option>
                  ))}
                </select>
              </div>

              <div>
                <label className="mb-1 block text-xs font-bold text-slate-700">حالة الإنتاج</label>
                <select
                  value={editStatus}
                  onChange={(e) => setEditStatus(e.target.value as ProductionStatus)}
                  className="w-full rounded-xl border border-slate-300 px-3 py-2 text-xs outline-none focus:border-navy-700"
                >
                  {STATUS_OPTIONS.map((opt) => (
                    <option key={opt.value} value={opt.value}>
                      {opt.label}
                    </option>
                  ))}
                </select>
              </div>

              <div>
                <label className="mb-1 block text-xs font-bold text-slate-700">ملاحظات</label>
                <textarea
                  rows={3}
                  value={editNotes}
                  onChange={(e) => setEditNotes(e.target.value)}
                  className="w-full rounded-xl border border-slate-300 p-3 text-xs outline-none focus:border-navy-700"
                />
              </div>
            </div>
            <div className="flex justify-end gap-2 border-t border-slate-200 px-5 py-3">
              <button
                type="button"
                onClick={() => setEditTarget(null)}
                className="rounded-xl border border-slate-300 px-4 py-2 text-xs font-bold text-slate-700"
              >
                إلغاء
              </button>
              <button
                type="button"
                disabled={savingEdit}
                onClick={() => void handleSaveReassign()}
                className="inline-flex items-center gap-1.5 rounded-xl bg-navy-900 px-4 py-2 text-xs font-bold text-white hover:bg-navy-800 disabled:opacity-50"
              >
                {savingEdit && <Loader2 className="h-3.5 w-3.5 animate-spin" />}
                <span>حفظ التغييرات</span>
              </button>
            </div>
          </div>
        </div>
      )}

      {/* Activity Modal */}
      {activityTarget && (
        <div
          className="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/65 p-4"
          onClick={() => setActivityTarget(null)}
        >
          <div
            className="max-h-[85vh] w-full max-w-xl overflow-hidden rounded-2xl bg-white shadow-2xl"
            onClick={(e) => e.stopPropagation()}
          >
            <div className="flex items-center justify-between border-b border-slate-200 px-5 py-4">
              <div>
                <h3 className="text-sm font-extrabold text-navy-900">سجل التدقيق والنشاط</h3>
                <p className="text-xs text-slate-500" dir="ltr">
                  {activityTarget.display_course_title}
                </p>
              </div>
              <button
                type="button"
                onClick={() => setActivityTarget(null)}
                className="rounded-lg p-1 text-slate-400 hover:bg-slate-100"
              >
                <X className="h-4 w-4" />
              </button>
            </div>
            <div className="max-h-[65vh] overflow-y-auto p-5">
              {loadingActivity ? (
                <div className="flex items-center justify-center py-8 text-xs text-slate-500">
                  <Loader2 className="ml-2 h-4 w-4 animate-spin" />
                  <span>جاري التحميل...</span>
                </div>
              ) : (
                <ul className="space-y-3">
                  {activities.map((act) => (
                    <li
                      key={act.id}
                      className="rounded-xl border border-slate-200 bg-slate-50 p-3 text-xs"
                    >
                      <div className="flex items-center justify-between">
                        <span className="font-bold text-navy-900">{act.user_name}</span>
                        <span className="inline-flex items-center gap-1 text-[10px] text-slate-500">
                          <Clock className="h-3 w-3" />
                          {formatArabicDateTime(act.created_at)}
                        </span>
                      </div>
                      <p className="mt-1">
                        {act.action} ({act.from_status || '—'} ← {act.to_status || '—'})
                      </p>
                      {act.notes && <p className="mt-1 text-[11px] text-slate-600">{act.notes}</p>}
                    </li>
                  ))}
                </ul>
              )}
            </div>
          </div>
        </div>
      )}
    </div>
  );
}
