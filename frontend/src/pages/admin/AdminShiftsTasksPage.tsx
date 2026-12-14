import React, { useCallback, useEffect, useState } from 'react';
import {
  ArrowDown,
  ArrowUp,
  Clock,
  Loader2,
  Moon,
  Pencil,
  Plus,
  Power,
  Trash2,
  X,
} from 'lucide-react';
import { api, ApiError } from '../../api/client';
import { useToast } from '../../context/ToastContext';
import { cn } from '../../lib/utils';
import type { AdminTask, ShiftSummary } from '../../types';

interface ShiftFormState {
  name: string;
  code: string;
  start_time: string;
  end_time: string;
  display_hours: string;
  display_hours_en: string;
  description: string;
  is_overnight: boolean;
  is_active: boolean;
}

interface TaskFormState {
  shift_id: string;
  title: string;
  description: string;
  is_active: boolean;
}

export function AdminShiftsTasksPage() {
  const { toast } = useToast();

  const [shifts, setShifts] = useState<ShiftSummary[]>([]);
  const [selectedShiftId, setSelectedShiftId] = useState<number | null>(null);
  const [tasks, setTasks] = useState<AdminTask[]>([]);
  const [loadingShifts, setLoadingShifts] = useState(true);
  const [loadingTasks, setLoadingTasks] = useState(false);

  // Shift Modal
  const [shiftModalOpen, setShiftModalOpen] = useState(false);
  const [editingShift, setEditingShift] = useState<ShiftSummary | null>(null);
  const [shiftForm, setShiftForm] = useState<ShiftFormState>({
    name: '',
    code: '',
    start_time: '08:00',
    end_time: '16:00',
    display_hours: '',
    display_hours_en: '',
    description: '',
    is_overnight: false,
    is_active: true,
  });
  const [savingShift, setSavingShift] = useState(false);

  // Task Modal
  const [taskModalOpen, setTaskModalOpen] = useState(false);
  const [editingTask, setEditingTask] = useState<AdminTask | null>(null);
  const [taskForm, setTaskForm] = useState<TaskFormState>({
    shift_id: '',
    title: '',
    description: '',
    is_active: true,
  });
  const [savingTask, setSavingTask] = useState(false);

  const loadShifts = useCallback(async () => {
    setLoadingShifts(true);
    try {
      const res = await api.getAdminShifts();
      setShifts(res.shifts);
      setSelectedShiftId((prev) => {
        if (prev && res.shifts.some((s) => s.id === prev)) return prev;
        return res.shifts[0]?.id ?? null;
      });
    } catch (err) {
      toast(err instanceof ApiError ? err.message : 'تعذر تحميل الشيفتات.', 'error');
    } finally {
      setLoadingShifts(false);
    }
  }, [toast]);

  const loadTasks = useCallback(
    async (shiftId: number) => {
      setLoadingTasks(true);
      try {
        const res = await api.getAdminTasks({ shift_id: shiftId });
        setTasks(res.tasks);
      } catch (err) {
        toast(err instanceof ApiError ? err.message : 'تعذر تحميل مهام الشيفت.', 'error');
      } finally {
        setLoadingTasks(false);
      }
    },
    [toast]
  );

  useEffect(() => {
    void loadShifts();
  }, [loadShifts]);

  useEffect(() => {
    if (selectedShiftId) {
      void loadTasks(selectedShiftId);
    }
  }, [selectedShiftId, loadTasks]);

  const selectedShift = shifts.find((s) => s.id === selectedShiftId) ?? null;

  // Shift Handlers
  const openCreateShift = () => {
    setEditingShift(null);
    setShiftForm({
      name: '',
      code: '',
      start_time: '08:00',
      end_time: '16:00',
      display_hours: '8:00 صباحاً – 4:00 عصراً',
      display_hours_en: '08:00 AM – 04:00 PM',
      description: '',
      is_overnight: false,
      is_active: true,
    });
    setShiftModalOpen(true);
  };

  const openEditShift = (shift: ShiftSummary) => {
    setEditingShift(shift);
    setShiftForm({
      name: shift.name,
      code: shift.code,
      start_time: shift.start_time,
      end_time: shift.end_time,
      display_hours: shift.display_hours,
      display_hours_en: shift.display_hours_en ?? '',
      description: shift.description ?? '',
      is_overnight: Boolean(shift.is_overnight),
      is_active: shift.is_active ?? true,
    });
    setShiftModalOpen(true);
  };

  const handleSaveShift = async (e: React.FormEvent) => {
    e.preventDefault();
    setSavingShift(true);
    try {
      if (editingShift) {
        await api.updateShift(editingShift.id, shiftForm);
        toast('تم تحديث بيانات الشيفت بنجاح.', 'success');
      } else {
        const res = await api.createShift(shiftForm);
        toast('تم إنشاء الشيفت بنجاح.', 'success');
        setSelectedShiftId(res.shift.id);
      }
      setShiftModalOpen(false);
      await loadShifts();
    } catch (err) {
      toast(err instanceof ApiError ? err.message : 'تعذر حفظ الشيفت.', 'error');
    } finally {
      setSavingShift(false);
    }
  };

  const handleDeleteShift = async (shift: ShiftSummary) => {
    if (!window.confirm(`هل أنت متأكد من حذف "${shift.name}" وجميع مهامه؟`)) return;
    try {
      const res = await api.deleteShift(shift.id);
      toast(res.message, 'success');
      await loadShifts();
    } catch (err) {
      toast(err instanceof ApiError ? err.message : 'تعذر حذف الشيفت.', 'error');
    }
  };

  // Task Handlers
  const openCreateTask = () => {
    setEditingTask(null);
    setTaskForm({
      shift_id: selectedShiftId ? String(selectedShiftId) : '',
      title: '',
      description: '',
      is_active: true,
    });
    setTaskModalOpen(true);
  };

  const openEditTask = (task: AdminTask) => {
    setEditingTask(task);
    setTaskForm({
      shift_id: String(task.shift_id),
      title: task.title,
      description: task.description ?? '',
      is_active: task.is_active,
    });
    setTaskModalOpen(true);
  };

  const handleSaveTask = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!taskForm.shift_id) return;
    setSavingTask(true);
    try {
      const shiftId = Number(taskForm.shift_id);
      if (editingTask) {
        await api.updateTask(editingTask.id, {
          shift_id: shiftId,
          title: taskForm.title,
          description: taskForm.description,
          is_active: taskForm.is_active,
        });
        toast('تم تحديث المهمة بنجاح.', 'success');
      } else {
        await api.createTask({
          shift_id: shiftId,
          title: taskForm.title,
          description: taskForm.description,
          is_active: taskForm.is_active,
        });
        toast('تم إضافة المهمة بنجاح.', 'success');
      }
      setTaskModalOpen(false);
      await loadShifts();
      if (selectedShiftId) {
        await loadTasks(selectedShiftId);
      }
    } catch (err) {
      toast(err instanceof ApiError ? err.message : 'تعذر حفظ المهمة.', 'error');
    } finally {
      setSavingTask(false);
    }
  };

  const handleToggleTaskActive = async (task: AdminTask) => {
    try {
      const res = await api.toggleTaskActive(task.id);
      setTasks((prev) => prev.map((t) => (t.id === task.id ? res.task : t)));
      toast(res.message, 'success');
      await loadShifts();
    } catch (err) {
      toast(err instanceof ApiError ? err.message : 'تعذر تحديث حالة المهمة.', 'error');
    }
  };

  const handleDeleteTask = async (task: AdminTask) => {
    if (!window.confirm(`هل أنت متأكد من حذف المهمة "${task.title}"؟`)) return;
    try {
      const res = await api.deleteTask(task.id);
      setTasks((prev) => prev.filter((t) => t.id !== task.id));
      toast(res.message, 'success');
      await loadShifts();
    } catch (err) {
      toast(err instanceof ApiError ? err.message : 'تعذر حذف المهمة.', 'error');
    }
  };

  const handleMoveTask = async (index: number, direction: -1 | 1) => {
    if (!selectedShiftId) return;
    const targetIndex = index + direction;
    if (targetIndex < 0 || targetIndex >= tasks.length) return;

    const reordered = [...tasks];
    const [moved] = reordered.splice(index, 1);
    reordered.splice(targetIndex, 0, moved);
    setTasks(reordered);

    try {
      const res = await api.reorderTasks(
        selectedShiftId,
        reordered.map((t) => t.id)
      );
      setTasks(res.tasks);
      toast('تم تحديث ترتيب المهام.', 'success');
    } catch (err) {
      toast(err instanceof ApiError ? err.message : 'تعذر حفظ الترتيب.', 'error');
      void loadTasks(selectedShiftId);
    }
  };

  return (
    <div className="space-y-6">
      {/* Header */}
      <div className="flex flex-col justify-between gap-4 rounded-2xl border border-slate-200 bg-white p-5 shadow-xs sm:flex-row sm:items-center">
        <div>
          <h1 className="text-xl font-extrabold text-navy-900">إدارة الشيفتات والمهام</h1>
          <p className="mt-1 text-sm text-slate-500">
            إضافة وتعديل جداول الشيفتات والمهام اليومية وإعادة ترتيبها أو تفعيلها وإيقافها فوراً
            دون تعديل الكود البرمجي.
          </p>
        </div>

        <button
          type="button"
          onClick={openCreateShift}
          className="inline-flex items-center justify-center gap-2 rounded-xl bg-navy-900 px-4 py-2.5 text-sm font-bold text-white shadow-xs hover:bg-navy-800"
        >
          <Plus className="h-4 w-4" />
          <span>إضافة شيفت جديد</span>
        </button>
      </div>

      {/* Shifts Selector Cards */}
      {loadingShifts ? (
        <div className="flex items-center justify-center py-10 text-sm font-semibold text-navy-900">
          <Loader2 className="ml-2 h-5 w-5 animate-spin" />
          <span>جاري تحميل الشيفتات...</span>
        </div>
      ) : (
        <div className="grid gap-4 md:grid-cols-3">
          {shifts.map((shift) => {
            const isSelected = shift.id === selectedShiftId;
            return (
              <div
                key={shift.id}
                onClick={() => setSelectedShiftId(shift.id)}
                className={cn(
                  'cursor-pointer rounded-2xl border p-5 transition',
                  isSelected
                    ? 'border-navy-800 bg-navy-900 text-white shadow-md'
                    : 'border-slate-200 bg-white text-slate-900 hover:border-navy-400'
                )}
              >
                <div className="flex items-start justify-between gap-2">
                  <div>
                    <div className="flex items-center gap-1.5">
                      <h2 className="text-base font-extrabold">{shift.name}</h2>
                      {shift.is_overnight && (
                        <Moon
                          className={cn(
                            'h-4 w-4',
                            isSelected ? 'text-sky-300' : 'text-indigo-600'
                          )}
                        />
                      )}
                    </div>
                    <p
                      className={cn(
                        'mt-1 flex items-center gap-1 text-xs font-medium',
                        isSelected ? 'text-blue-200' : 'text-slate-500'
                      )}
                    >
                      <Clock className="h-3.5 w-3.5" />
                      <span>{shift.display_hours}</span>
                    </p>
                  </div>

                  <div className="flex items-center gap-1" onClick={(e) => e.stopPropagation()}>
                    <button
                      type="button"
                      onClick={() => openEditShift(shift)}
                      className={cn(
                        'rounded-lg p-1.5',
                        isSelected
                          ? 'text-blue-200 hover:bg-white/10 hover:text-white'
                          : 'text-slate-400 hover:bg-slate-100 hover:text-navy-900'
                      )}
                      title="تعديل الشيفت"
                    >
                      <Pencil className="h-4 w-4" />
                    </button>
                    <button
                      type="button"
                      onClick={() => void handleDeleteShift(shift)}
                      className={cn(
                        'rounded-lg p-1.5',
                        isSelected
                          ? 'text-red-300 hover:bg-white/10'
                          : 'text-slate-400 hover:bg-red-50 hover:text-red-600'
                      )}
                      title="حذف الشيفت"
                    >
                      <Trash2 className="h-4 w-4" />
                    </button>
                  </div>
                </div>

                <div
                  className={cn(
                    'mt-4 flex items-center justify-between border-t pt-3 text-xs font-semibold',
                    isSelected
                      ? 'border-white/15 text-blue-100'
                      : 'border-slate-100 text-slate-600'
                  )}
                >
                  <span>
                    المهام المفعلة: {shift.active_tasks_count ?? 0} / {shift.tasks_count ?? 0}
                  </span>
                  <span>المسؤولون: {shift.team_leaders_count ?? 0}</span>
                </div>
              </div>
            );
          })}
        </div>
      )}

      {/* Selected Shift Tasks Management */}
      {selectedShift && (
        <section className="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-xs">
          <div className="flex flex-wrap items-center justify-between gap-3 border-b border-slate-200 px-6 py-4">
            <div>
              <h2 className="text-base font-extrabold text-navy-900">
                مهام {selectedShift.name} ({tasks.length})
              </h2>
              <p className="text-xs text-slate-500">
                استخدم أسهم الترتيب لتعديل ظهور المهام في قائمة مسؤول الشيفت والتقرير اليومي.
              </p>
            </div>

            <button
              type="button"
              onClick={openCreateTask}
              className="inline-flex items-center gap-1.5 rounded-xl bg-navy-900 px-4 py-2 text-xs font-bold text-white hover:bg-navy-800"
            >
              <Plus className="h-4 w-4" />
              <span>إضافة مهمة جديدة</span>
            </button>
          </div>

          {loadingTasks ? (
            <div className="flex items-center justify-center py-12 text-sm font-semibold text-navy-900">
              <Loader2 className="ml-2 h-5 w-5 animate-spin" />
              <span>جاري تحميل المهام...</span>
            </div>
          ) : tasks.length === 0 ? (
            <div className="p-12 text-center text-sm text-slate-500">
              لا توجد مهام مضافة لهذا الشيفت حتى الآن.
            </div>
          ) : (
            <ul className="divide-y divide-slate-100">
              {tasks.map((task, idx) => (
                <li
                  key={task.id}
                  className={cn(
                    'flex flex-col justify-between gap-3 px-6 py-4 sm:flex-row sm:items-center',
                    !task.is_active && 'bg-slate-50/90 opacity-70'
                  )}
                >
                  <div className="flex items-start gap-3">
                    <span className="mt-0.5 flex h-7 w-7 shrink-0 items-center justify-center rounded-lg bg-navy-50 text-xs font-extrabold text-navy-900">
                      {idx + 1}
                    </span>
                    <div>
                      <div className="flex flex-wrap items-center gap-2">
                        <p className="text-sm font-bold text-slate-900">{task.title}</p>
                        {!task.is_active && (
                          <span className="rounded-full bg-slate-200 px-2 py-0.5 text-[10px] font-bold text-slate-600">
                            غير مفعلة
                          </span>
                        )}
                      </div>
                      {task.description && (
                        <p className="mt-0.5 text-xs text-slate-500" dir="auto">
                          {task.description}
                        </p>
                      )}
                    </div>
                  </div>

                  <div className="flex shrink-0 items-center gap-1.5 self-end sm:self-center">
                    <button
                      type="button"
                      disabled={idx === 0}
                      onClick={() => void handleMoveTask(idx, -1)}
                      className="rounded-lg border border-slate-200 p-1.5 text-slate-600 hover:bg-slate-100 disabled:opacity-35"
                      title="تحريك لأعلى"
                    >
                      <ArrowUp className="h-4 w-4" />
                    </button>
                    <button
                      type="button"
                      disabled={idx === tasks.length - 1}
                      onClick={() => void handleMoveTask(idx, 1)}
                      className="rounded-lg border border-slate-200 p-1.5 text-slate-600 hover:bg-slate-100 disabled:opacity-35"
                      title="تحريك لأسفل"
                    >
                      <ArrowDown className="h-4 w-4" />
                    </button>
                    <button
                      type="button"
                      onClick={() => openEditTask(task)}
                      className="rounded-lg border border-slate-200 p-1.5 text-slate-600 hover:bg-slate-100 hover:text-navy-900"
                      title="تعديل المهمة"
                    >
                      <Pencil className="h-4 w-4" />
                    </button>
                    <button
                      type="button"
                      onClick={() => void handleToggleTaskActive(task)}
                      className={cn(
                        'rounded-lg border border-slate-200 p-1.5',
                        task.is_active
                          ? 'text-emerald-600 hover:bg-amber-50 hover:text-amber-600'
                          : 'text-slate-400 hover:bg-emerald-50 hover:text-emerald-600'
                      )}
                      title={task.is_active ? 'إيقاف المهمة' : 'تفعيل المهمة'}
                    >
                      <Power className="h-4 w-4" />
                    </button>
                    <button
                      type="button"
                      onClick={() => void handleDeleteTask(task)}
                      className="rounded-lg border border-slate-200 p-1.5 text-red-600 hover:bg-red-50"
                      title="حذف المهمة"
                    >
                      <Trash2 className="h-4 w-4" />
                    </button>
                  </div>
                </li>
              ))}
            </ul>
          )}
        </section>
      )}

      {/* Shift Create/Edit Modal */}
      {shiftModalOpen && (
        <div
          className="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/50 p-4 backdrop-blur-[2px]"
          onClick={() => setShiftModalOpen(false)}
        >
          <div
            className="w-full max-w-lg rounded-2xl border border-slate-200 bg-white shadow-2xl"
            onClick={(e) => e.stopPropagation()}
          >
            <div className="flex items-center justify-between border-b border-slate-200 bg-navy-900 px-6 py-4 text-white rounded-t-2xl">
              <h3 className="text-base font-bold">
                {editingShift ? 'تعديل جدول الشيفت' : 'إنشاء شيفت جديد'}
              </h3>
              <button
                type="button"
                onClick={() => setShiftModalOpen(false)}
                className="rounded-lg p-1 text-blue-200 hover:bg-white/10"
              >
                <X className="h-5 w-5" />
              </button>
            </div>

            <form onSubmit={handleSaveShift} className="space-y-4 p-6">
              <div className="grid gap-3 sm:grid-cols-2">
                <div>
                  <label className="mb-1 block text-xs font-bold text-slate-700">
                    اسم الشيفت
                  </label>
                  <input
                    type="text"
                    value={shiftForm.name}
                    onChange={(e) => setShiftForm({ ...shiftForm, name: e.target.value })}
                    required
                    placeholder="مثال: الشيفت الصباحي"
                    className="w-full rounded-xl border border-slate-300 px-3.5 py-2 text-sm outline-none focus:border-navy-700"
                  />
                </div>
                <div>
                  <label className="mb-1 block text-xs font-bold text-slate-700">
                    الكود التعريفي (اختياري)
                  </label>
                  <input
                    type="text"
                    value={shiftForm.code}
                    onChange={(e) => setShiftForm({ ...shiftForm, code: e.target.value })}
                    dir="ltr"
                    placeholder="e.g. weekend_shift"
                    className="w-full rounded-xl border border-slate-300 px-3.5 py-2 text-sm outline-none focus:border-navy-700"
                  />
                </div>
              </div>

              <div className="grid gap-3 sm:grid-cols-2">
                <div>
                  <label className="mb-1 block text-xs font-bold text-slate-700">
                    وقت البداية (24h)
                  </label>
                  <input
                    type="time"
                    value={shiftForm.start_time}
                    onChange={(e) => setShiftForm({ ...shiftForm, start_time: e.target.value })}
                    required
                    className="w-full rounded-xl border border-slate-300 px-3.5 py-2 text-sm outline-none focus:border-navy-700"
                  />
                </div>
                <div>
                  <label className="mb-1 block text-xs font-bold text-slate-700">
                    وقت النهاية (24h)
                  </label>
                  <input
                    type="time"
                    value={shiftForm.end_time}
                    onChange={(e) => setShiftForm({ ...shiftForm, end_time: e.target.value })}
                    required
                    className="w-full rounded-xl border border-slate-300 px-3.5 py-2 text-sm outline-none focus:border-navy-700"
                  />
                </div>
              </div>

              <div className="grid gap-3 sm:grid-cols-2">
                <div>
                  <label className="mb-1 block text-xs font-bold text-slate-700">
                    ساعات العمل (تظهر في التقرير العربي)
                  </label>
                  <input
                    type="text"
                    value={shiftForm.display_hours}
                    onChange={(e) =>
                      setShiftForm({ ...shiftForm, display_hours: e.target.value })
                    }
                    required
                    placeholder="مثال: 4:00 مساءً – 10:00 مساءً"
                    className="w-full rounded-xl border border-slate-300 px-3.5 py-2 text-sm outline-none focus:border-navy-700"
                  />
                </div>
                <div>
                  <label className="mb-1 block text-xs font-bold text-slate-700">
                    ساعات العمل بالإنجليزية (اختياري)
                  </label>
                  <input
                    type="text"
                    value={shiftForm.display_hours_en}
                    onChange={(e) =>
                      setShiftForm({ ...shiftForm, display_hours_en: e.target.value })
                    }
                    dir="ltr"
                    placeholder="04:00 PM – 10:00 PM"
                    className="w-full rounded-xl border border-slate-300 px-3.5 py-2 text-sm outline-none focus:border-navy-700"
                  />
                </div>
              </div>

              <div>
                <label className="mb-1 block text-xs font-bold text-slate-700">وصف الشيفت</label>
                <textarea
                  rows={2}
                  value={shiftForm.description}
                  onChange={(e) => setShiftForm({ ...shiftForm, description: e.target.value })}
                  className="w-full rounded-xl border border-slate-300 p-3 text-sm outline-none focus:border-navy-700"
                />
              </div>

              <div className="flex flex-wrap gap-4 text-sm">
                <label className="flex cursor-pointer items-center gap-2 font-semibold text-slate-700">
                  <input
                    type="checkbox"
                    checked={shiftForm.is_overnight}
                    onChange={(e) =>
                      setShiftForm({ ...shiftForm, is_overnight: e.target.checked })
                    }
                    className="h-4 w-4 rounded border-slate-300 text-navy-900"
                  />
                  <span>شيفت ليلي (يمتد عبر منتصف الليل)</span>
                </label>
                <label className="flex cursor-pointer items-center gap-2 font-semibold text-slate-700">
                  <input
                    type="checkbox"
                    checked={shiftForm.is_active}
                    onChange={(e) => setShiftForm({ ...shiftForm, is_active: e.target.checked })}
                    className="h-4 w-4 rounded border-slate-300 text-navy-900"
                  />
                  <span>شيفت نشط</span>
                </label>
              </div>

              <div className="flex justify-end gap-2 border-t border-slate-200 pt-4">
                <button
                  type="button"
                  onClick={() => setShiftModalOpen(false)}
                  className="rounded-xl border border-slate-300 px-4 py-2 text-sm font-semibold text-slate-700"
                >
                  إلغاء
                </button>
                <button
                  type="submit"
                  disabled={savingShift}
                  className="rounded-xl bg-navy-900 px-5 py-2 text-sm font-bold text-white hover:bg-navy-800 disabled:opacity-60"
                >
                  {savingShift ? 'جاري الحفظ...' : 'حفظ الشيفت'}
                </button>
              </div>
            </form>
          </div>
        </div>
      )}

      {/* Task Create/Edit Modal */}
      {taskModalOpen && (
        <div
          className="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/50 p-4 backdrop-blur-[2px]"
          onClick={() => setTaskModalOpen(false)}
        >
          <div
            className="w-full max-w-lg rounded-2xl border border-slate-200 bg-white shadow-2xl"
            onClick={(e) => e.stopPropagation()}
          >
            <div className="flex items-center justify-between border-b border-slate-200 bg-navy-900 px-6 py-4 text-white rounded-t-2xl">
              <h3 className="text-base font-bold">
                {editingTask ? 'تعديل المهمة' : 'إضافة مهمة جديدة'}
              </h3>
              <button
                type="button"
                onClick={() => setTaskModalOpen(false)}
                className="rounded-lg p-1 text-blue-200 hover:bg-white/10"
              >
                <X className="h-5 w-5" />
              </button>
            </div>

            <form onSubmit={handleSaveTask} className="space-y-4 p-6">
              <div>
                <label className="mb-1 block text-xs font-bold text-slate-700">الشيفت</label>
                <select
                  value={taskForm.shift_id}
                  onChange={(e) => setTaskForm({ ...taskForm, shift_id: e.target.value })}
                  required
                  className="w-full rounded-xl border border-slate-300 bg-white px-3 py-2 text-sm font-semibold outline-none focus:border-navy-700"
                >
                  {shifts.map((s) => (
                    <option key={s.id} value={String(s.id)}>
                      {s.name}
                    </option>
                  ))}
                </select>
              </div>

              <div>
                <label className="mb-1 block text-xs font-bold text-slate-700">
                  عنوان المهمة (يظهر في القائمة والتقرير العربي)
                </label>
                <textarea
                  rows={2}
                  value={taskForm.title}
                  onChange={(e) => setTaskForm({ ...taskForm, title: e.target.value })}
                  required
                  placeholder="مثال: مراجعة روابط Zoom والتأكد من صلاحيتها..."
                  className="w-full rounded-xl border border-slate-300 p-3 text-sm outline-none focus:border-navy-700"
                />
              </div>

              <div>
                <label className="mb-1 block text-xs font-bold text-slate-700">
                  وصف إضافي أو مرجع إنجليزي (اختياري)
                </label>
                <textarea
                  rows={2}
                  value={taskForm.description}
                  onChange={(e) => setTaskForm({ ...taskForm, description: e.target.value })}
                  placeholder="Optional operational details or English description..."
                  className="w-full rounded-xl border border-slate-300 p-3 text-sm outline-none focus:border-navy-700"
                />
              </div>

              <label className="flex cursor-pointer items-center gap-2 text-sm font-semibold text-slate-700">
                <input
                  type="checkbox"
                  checked={taskForm.is_active}
                  onChange={(e) => setTaskForm({ ...taskForm, is_active: e.target.checked })}
                  className="h-4 w-4 rounded border-slate-300 text-navy-900"
                />
                <span>مهمة مفعّلة وتظهر في القائمة اليومية</span>
              </label>

              <div className="flex justify-end gap-2 border-t border-slate-200 pt-4">
                <button
                  type="button"
                  onClick={() => setTaskModalOpen(false)}
                  className="rounded-xl border border-slate-300 px-4 py-2 text-sm font-semibold text-slate-700"
                >
                  إلغاء
                </button>
                <button
                  type="submit"
                  disabled={savingTask}
                  className="rounded-xl bg-navy-900 px-5 py-2 text-sm font-bold text-white hover:bg-navy-800 disabled:opacity-60"
                >
                  {savingTask ? 'جاري الحفظ...' : editingTask ? 'حفظ التعديلات' : 'إضافة المهمة'}
                </button>
              </div>
            </form>
          </div>
        </div>
      )}
    </div>
  );
}
