import React, { useCallback, useEffect, useState } from 'react';
import {
  KeyRound,
  Loader2,
  Pencil,
  Power,
  Search,
  ShieldCheck,
  Trash2,
  Unlock,
  UserPlus,
  X,
} from 'lucide-react';
import { api, ApiError } from '../../api/client';
import { useAuth } from '../../context/AuthContext';
import { useToast } from '../../context/ToastContext';
import { cn } from '../../lib/utils';
import type { ShiftSummary, User, UserRole } from '../../types';

interface UserFormState {
  name: string;
  username: string;
  email: string;
  password: string;
  role: UserRole;
  assigned_shift_id: string;
  is_active: boolean;
}

const emptyForm: UserFormState = {
  name: '',
  username: '',
  email: '',
  password: '',
  role: 'team_leader',
  assigned_shift_id: '',
  is_active: true,
};

export function AdminUsersPage() {
  const { user: currentUser } = useAuth();
  const { toast } = useToast();

  const [users, setUsers] = useState<User[]>([]);
  const [shifts, setShifts] = useState<ShiftSummary[]>([]);
  const [loading, setLoading] = useState(true);

  const [search, setSearch] = useState('');
  const [roleFilter, setRoleFilter] = useState('');
  const [shiftFilter, setShiftFilter] = useState('');

  // Create/Edit Modal
  const [modalOpen, setModalOpen] = useState(false);
  const [editingUser, setEditingUser] = useState<User | null>(null);
  const [form, setForm] = useState<UserFormState>(emptyForm);
  const [saving, setSaving] = useState(false);

  // Reset Password Modal
  const [resetUser, setResetUser] = useState<User | null>(null);
  const [newPassword, setNewPassword] = useState('');
  const [resetting, setResetting] = useState(false);

  const loadData = useCallback(async () => {
    setLoading(true);
    try {
      const [usersRes, shiftsRes] = await Promise.all([
        api.getAdminUsers({
          search: search || undefined,
          role: roleFilter || undefined,
          shift_id: shiftFilter || undefined,
        }),
        api.getAdminShifts(),
      ]);
      setUsers(usersRes.users);
      setShifts(shiftsRes.shifts);
    } catch (err) {
      toast(err instanceof ApiError ? err.message : 'تعذر تحميل قائمة المستخدمين.', 'error');
    } finally {
      setLoading(false);
    }
  }, [search, roleFilter, shiftFilter, toast]);

  useEffect(() => {
    void loadData();
  }, [loadData]);

  const openCreateModal = () => {
    setEditingUser(null);
    setForm({
      ...emptyForm,
      assigned_shift_id: shifts[0] ? String(shifts[0].id) : '',
    });
    setModalOpen(true);
  };

  const openEditModal = (u: User) => {
    setEditingUser(u);
    setForm({
      name: u.name,
      username: u.username,
      email: u.email,
      password: '',
      role: u.role,
      assigned_shift_id: u.assigned_shift_id ? String(u.assigned_shift_id) : '',
      is_active: u.is_active,
    });
    setModalOpen(true);
  };

  const handleSaveUser = async (e: React.FormEvent) => {
    e.preventDefault();
    setSaving(true);
    try {
      const shiftId =
        form.role === 'team_leader' && form.assigned_shift_id
          ? Number(form.assigned_shift_id)
          : form.assigned_shift_id
          ? Number(form.assigned_shift_id)
          : null;

      if (editingUser) {
        await api.updateUser(editingUser.id, {
          name: form.name,
          username: form.username,
          email: form.email,
          role: form.role,
          assigned_shift_id: shiftId,
          is_active: form.is_active,
        });
        toast('تم تحديث بيانات الحساب بنجاح.', 'success');
      } else {
        await api.createUser({
          name: form.name,
          username: form.username,
          email: form.email,
          password: form.password,
          role: form.role,
          assigned_shift_id: shiftId,
          is_active: form.is_active,
        });
        toast('تم إنشاء حساب المستخدم بنجاح.', 'success');
      }
      setModalOpen(false);
      await loadData();
    } catch (err) {
      toast(err instanceof ApiError ? err.message : 'تعذر حفظ بيانات المستخدم.', 'error');
    } finally {
      setSaving(false);
    }
  };

  const handleToggleActive = async (u: User) => {
    try {
      const res = await api.toggleUserActive(u.id);
      setUsers((prev) => prev.map((item) => (item.id === u.id ? res.user : item)));
      toast(res.message, 'success');
    } catch (err) {
      toast(err instanceof ApiError ? err.message : 'تعذر تغيير حالة الحساب.', 'error');
    }
  };

  const handleResetPassword = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!resetUser || newPassword.length < 6) return;
    setResetting(true);
    try {
      const res = await api.resetUserPassword(resetUser.id, newPassword);
      toast(res.message, 'success');
      setResetUser(null);
      setNewPassword('');
    } catch (err) {
      toast(err instanceof ApiError ? err.message : 'تعذر إعادة تعيين كلمة المرور.', 'error');
    } finally {
      setResetting(false);
    }
  };

  const handleDeleteUser = async (u: User) => {
    if (!window.confirm(`هل أنت متأكد من حذف الحساب "${u.name}" نهائياً؟`)) return;
    try {
      const res = await api.deleteUser(u.id);
      setUsers((prev) => prev.filter((item) => item.id !== u.id));
      toast(res.message, 'success');
    } catch (err) {
      toast(err instanceof ApiError ? err.message : 'تعذر حذف المستخدم.', 'error');
    }
  };

  const [openingShiftUserId, setOpeningShiftUserId] = useState<number | null>(null);

  const handleOpenNewShiftForUser = async (u: User) => {
    setOpeningShiftUserId(u.id);
    try {
      const res = await api.openNewShiftForUser(u.id);
      toast(res.message, 'success');
    } catch (err) {
      toast(err instanceof ApiError ? err.message : 'تعذر فتح شيفت جديد للموظف.', 'error');
    } finally {
      setOpeningShiftUserId(null);
    }
  };

  return (
    <div className="space-y-6">
      {/* Header */}
      <div className="flex flex-col justify-between gap-4 rounded-2xl border border-slate-200 bg-white p-5 shadow-xs sm:flex-row sm:items-center">
        <div>
          <h1 className="text-xl font-extrabold text-navy-900">إدارة المستخدمين والصلاحيات</h1>
          <p className="mt-1 text-sm text-slate-500">
            إنشاء حسابات مسؤولي الشيفتات، تخصيص الشيفتات، تفعيل أو إيقاف الحسابات، وإعادة تعيين
            كلمات المرور.
          </p>
        </div>

        <button
          type="button"
          onClick={openCreateModal}
          className="inline-flex items-center justify-center gap-2 rounded-xl bg-navy-900 px-4 py-2.5 text-sm font-bold text-white shadow-xs hover:bg-navy-800"
        >
          <UserPlus className="h-4 w-4" />
          <span>إضافة حساب جديد</span>
        </button>
      </div>

      {/* Filters */}
      <div className="grid gap-3 rounded-2xl border border-slate-200 bg-white p-4 shadow-xs md:grid-cols-4">
        <div className="relative md:col-span-2">
          <Search className="pointer-events-none absolute right-3 top-1/2 h-4 w-4 -translate-y-1/2 text-slate-400" />
          <input
            type="text"
            value={search}
            onChange={(e) => setSearch(e.target.value)}
            placeholder="بحث بالاسم أو اسم المستخدم أو البريد الإلكتروني..."
            className="w-full rounded-xl border border-slate-300 py-2 pl-3 pr-9 text-sm outline-none focus:border-navy-700"
          />
        </div>
        <select
          value={roleFilter}
          onChange={(e) => setRoleFilter(e.target.value)}
          className="rounded-xl border border-slate-300 bg-white px-3 py-2 text-sm font-semibold text-slate-700 outline-none focus:border-navy-700"
        >
          <option value="">كل الصلاحيات</option>
          <option value="team_leader">مسؤول شيفت (Team Leader)</option>
          <option value="admin">مدير النظام (Admin)</option>
        </select>
        <select
          value={shiftFilter}
          onChange={(e) => setShiftFilter(e.target.value)}
          className="rounded-xl border border-slate-300 bg-white px-3 py-2 text-sm font-semibold text-slate-700 outline-none focus:border-navy-700"
        >
          <option value="">كل الشيفتات</option>
          {shifts.map((s) => (
            <option key={s.id} value={String(s.id)}>
              {s.name}
            </option>
          ))}
        </select>
      </div>

      {/* Users Table */}
      <div className="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-xs">
        {loading ? (
          <div className="flex items-center justify-center py-14 text-sm font-semibold text-navy-900">
            <Loader2 className="ml-2 h-5 w-5 animate-spin" />
            <span>جاري تحميل المستخدمين...</span>
          </div>
        ) : (
          <div className="overflow-x-auto">
            <table className="w-full text-right text-sm">
              <thead className="border-b border-slate-200 bg-slate-50 text-xs font-bold text-slate-600">
                <tr>
                  <th className="px-5 py-3.5">الاسم</th>
                  <th className="px-5 py-3.5">بيانات الدخول</th>
                  <th className="px-5 py-3.5">الصلاحية</th>
                  <th className="px-5 py-3.5">الشيفت المخصص</th>
                  <th className="px-5 py-3.5">التقارير</th>
                  <th className="px-5 py-3.5">الحالة</th>
                  <th className="px-5 py-3.5 text-center">الإجراءات</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100">
                {users.map((u) => {
                  const isSelf = currentUser?.id === u.id;
                  return (
                    <tr key={u.id} className="hover:bg-slate-50/70">
                      <td className="whitespace-nowrap px-5 py-3.5 font-bold text-navy-900">
                        {u.name}
                        {isSelf && (
                          <span className="mr-2 rounded bg-blue-100 px-1.5 py-0.5 text-[10px] font-bold text-navy-800">
                            أنت
                          </span>
                        )}
                      </td>
                      <td className="whitespace-nowrap px-5 py-3.5">
                        <p className="font-semibold text-slate-700" dir="ltr">
                          @{u.username}
                        </p>
                        <p className="text-xs text-slate-500" dir="ltr">
                          {u.email}
                        </p>
                      </td>
                      <td className="whitespace-nowrap px-5 py-3.5">
                        <span
                          className={cn(
                            'inline-flex items-center gap-1 rounded-full px-2.5 py-0.5 text-xs font-bold',
                            u.role === 'admin'
                              ? 'bg-navy-100 text-navy-900'
                              : 'bg-sky-50 text-sky-800'
                          )}
                        >
                          {u.role === 'admin' && <ShieldCheck className="h-3.5 w-3.5" />}
                          {u.role === 'admin' ? 'مدير النظام' : 'مسؤول شيفت'}
                        </span>
                      </td>
                      <td className="whitespace-nowrap px-5 py-3.5 font-semibold text-slate-700">
                        {u.assigned_shift ? u.assigned_shift.name : '—'}
                      </td>
                      <td className="whitespace-nowrap px-5 py-3.5 font-bold text-slate-700">
                        {u.shift_reports_count ?? 0}
                      </td>
                      <td className="whitespace-nowrap px-5 py-3.5">
                        <span
                          className={cn(
                            'inline-flex rounded-full px-2.5 py-0.5 text-xs font-bold',
                            u.is_active
                              ? 'bg-emerald-100 text-emerald-800'
                              : 'bg-red-100 text-red-700'
                          )}
                        >
                          {u.is_active ? 'نشط' : 'موقوف'}
                        </span>
                      </td>
                      <td className="whitespace-nowrap px-5 py-3.5">
                        <div className="flex items-center justify-center gap-1.5">
                          {u.assigned_shift && (
                            <button
                              type="button"
                              disabled={openingShiftUserId === u.id}
                              onClick={() => void handleOpenNewShiftForUser(u)}
                              className="inline-flex items-center gap-1 rounded-lg bg-amber-600 px-2.5 py-1.5 text-xs font-bold text-white shadow-xs hover:bg-amber-700 disabled:opacity-60"
                              title="فتح شيفت جديد لهذا الموظف لتاريخ اليوم مع فك القفل والسماح بالتعديل والاستيراد"
                            >
                              {openingShiftUserId === u.id ? (
                                <Loader2 className="h-3.5 w-3.5 animate-spin" />
                              ) : (
                                <Unlock className="h-3.5 w-3.5" />
                              )}
                              <span>فتح شيفت جديد</span>
                            </button>
                          )}
                          <button
                            type="button"
                            onClick={() => openEditModal(u)}
                            className="rounded-lg border border-slate-200 p-1.5 text-slate-600 hover:bg-slate-100 hover:text-navy-900"
                            title="تعديل البيانات"
                          >
                            <Pencil className="h-4 w-4" />
                          </button>
                          <button
                            type="button"
                            onClick={() => {
                              setResetUser(u);
                              setNewPassword('');
                            }}
                            className="rounded-lg border border-slate-200 p-1.5 text-amber-600 hover:bg-amber-50"
                            title="إعادة تعيين كلمة المرور"
                          >
                            <KeyRound className="h-4 w-4" />
                          </button>
                          {!isSelf && (
                            <>
                              <button
                                type="button"
                                onClick={() => void handleToggleActive(u)}
                                className={cn(
                                  'rounded-lg border border-slate-200 p-1.5',
                                  u.is_active
                                    ? 'text-slate-600 hover:bg-red-50 hover:text-red-600'
                                    : 'text-emerald-600 hover:bg-emerald-50'
                                )}
                                title={u.is_active ? 'إيقاف الحساب' : 'تفعيل الحساب'}
                              >
                                <Power className="h-4 w-4" />
                              </button>
                              <button
                                type="button"
                                onClick={() => void handleDeleteUser(u)}
                                className="rounded-lg border border-slate-200 p-1.5 text-red-600 hover:bg-red-50"
                                title="حذف الحساب"
                              >
                                <Trash2 className="h-4 w-4" />
                              </button>
                            </>
                          )}
                        </div>
                      </td>
                    </tr>
                  );
                })}
                {users.length === 0 && (
                  <tr>
                    <td colSpan={7} className="px-5 py-10 text-center text-slate-500">
                      لا توجد نتائج مطابقة للبحث.
                    </td>
                  </tr>
                )}
              </tbody>
            </table>
          </div>
        )}
      </div>

      {/* Create / Edit User Modal */}
      {modalOpen && (
        <div
          className="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/50 p-4 backdrop-blur-[2px]"
          onClick={() => setModalOpen(false)}
        >
          <div
            className="w-full max-w-lg rounded-2xl border border-slate-200 bg-white shadow-2xl"
            onClick={(e) => e.stopPropagation()}
          >
            <div className="flex items-center justify-between border-b border-slate-200 bg-navy-900 px-6 py-4 text-white rounded-t-2xl">
              <h3 className="text-base font-bold">
                {editingUser ? 'تعديل بيانات الحساب' : 'إنشاء حساب مستخدم جديد'}
              </h3>
              <button
                type="button"
                onClick={() => setModalOpen(false)}
                className="rounded-lg p-1 text-blue-200 hover:bg-white/10 hover:text-white"
              >
                <X className="h-5 w-5" />
              </button>
            </div>

            <form onSubmit={handleSaveUser} className="space-y-4 p-6">
              <div>
                <label className="mb-1 block text-xs font-bold text-slate-700">
                  الاسم الكامل
                </label>
                <input
                  type="text"
                  value={form.name}
                  onChange={(e) => setForm({ ...form, name: e.target.value })}
                  required
                  className="w-full rounded-xl border border-slate-300 px-3.5 py-2 text-sm outline-none focus:border-navy-700"
                />
              </div>

              <div className="grid gap-3 sm:grid-cols-2">
                <div>
                  <label className="mb-1 block text-xs font-bold text-slate-700">
                    اسم المستخدم (Username)
                  </label>
                  <input
                    type="text"
                    value={form.username}
                    onChange={(e) => setForm({ ...form, username: e.target.value })}
                    required
                    dir="ltr"
                    placeholder="e.g. ahmed_lead"
                    className="w-full rounded-xl border border-slate-300 px-3.5 py-2 text-sm outline-none focus:border-navy-700"
                  />
                </div>
                <div>
                  <label className="mb-1 block text-xs font-bold text-slate-700">
                    البريد الإلكتروني
                  </label>
                  <input
                    type="email"
                    value={form.email}
                    onChange={(e) => setForm({ ...form, email: e.target.value })}
                    required
                    dir="ltr"
                    placeholder="name@engineeringtracks.com"
                    className="w-full rounded-xl border border-slate-300 px-3.5 py-2 text-sm outline-none focus:border-navy-700"
                  />
                </div>
              </div>

              {!editingUser && (
                <div>
                  <label className="mb-1 block text-xs font-bold text-slate-700">
                    كلمة المرور (6 أحرف على الأقل)
                  </label>
                  <input
                    type="password"
                    value={form.password}
                    onChange={(e) => setForm({ ...form, password: e.target.value })}
                    required
                    minLength={6}
                    className="w-full rounded-xl border border-slate-300 px-3.5 py-2 text-sm outline-none focus:border-navy-700"
                  />
                </div>
              )}

              <div className="grid gap-3 sm:grid-cols-2">
                <div>
                  <label className="mb-1 block text-xs font-bold text-slate-700">الصلاحية</label>
                  <select
                    value={form.role}
                    onChange={(e) => setForm({ ...form, role: e.target.value as UserRole })}
                    className="w-full rounded-xl border border-slate-300 bg-white px-3 py-2 text-sm font-semibold outline-none focus:border-navy-700"
                  >
                    <option value="team_leader">مسؤول شيفت (Team Leader)</option>
                    <option value="admin">مدير النظام (Admin)</option>
                  </select>
                </div>

                <div>
                  <label className="mb-1 block text-xs font-bold text-slate-700">
                    الشيفت المخصص
                  </label>
                  <select
                    value={form.assigned_shift_id}
                    onChange={(e) => setForm({ ...form, assigned_shift_id: e.target.value })}
                    required={form.role === 'team_leader'}
                    className="w-full rounded-xl border border-slate-300 bg-white px-3 py-2 text-sm font-semibold outline-none focus:border-navy-700"
                  >
                    <option value="">
                      {form.role === 'admin' ? 'بدون شيفت محدد' : 'اختر الشيفت...'}
                    </option>
                    {shifts.map((s) => (
                      <option key={s.id} value={String(s.id)}>
                        {s.name} ({s.display_hours})
                      </option>
                    ))}
                  </select>
                </div>
              </div>

              <label className="flex cursor-pointer items-center gap-2 text-sm font-semibold text-slate-700">
                <input
                  type="checkbox"
                  checked={form.is_active}
                  onChange={(e) => setForm({ ...form, is_active: e.target.checked })}
                  className="h-4 w-4 rounded border-slate-300 text-navy-900"
                />
                <span>حساب نشط ومسموح له بتسجيل الدخول</span>
              </label>

              <div className="flex items-center justify-end gap-2 border-t border-slate-200 pt-4">
                <button
                  type="button"
                  onClick={() => setModalOpen(false)}
                  className="rounded-xl border border-slate-300 px-4 py-2 text-sm font-semibold text-slate-700 hover:bg-slate-50"
                >
                  إلغاء
                </button>
                <button
                  type="submit"
                  disabled={saving}
                  className="rounded-xl bg-navy-900 px-5 py-2 text-sm font-bold text-white hover:bg-navy-800 disabled:opacity-60"
                >
                  {saving ? 'جاري الحفظ...' : editingUser ? 'حفظ التعديلات' : 'إنشاء الحساب'}
                </button>
              </div>
            </form>
          </div>
        </div>
      )}

      {/* Reset Password Modal */}
      {resetUser && (
        <div
          className="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/50 p-4 backdrop-blur-[2px]"
          onClick={() => setResetUser(null)}
        >
          <div
            className="w-full max-w-md rounded-2xl border border-slate-200 bg-white p-6 shadow-2xl"
            onClick={(e) => e.stopPropagation()}
          >
            <div className="mb-4 flex items-center justify-between">
              <h3 className="text-base font-bold text-navy-900">
                إعادة تعيين كلمة المرور – {resetUser.name}
              </h3>
              <button
                type="button"
                onClick={() => setResetUser(null)}
                className="rounded-lg p-1 text-slate-400 hover:bg-slate-100"
              >
                <X className="h-5 w-5" />
              </button>
            </div>
            <form onSubmit={handleResetPassword} className="space-y-4">
              <p className="text-xs leading-6 text-slate-500">
                سيتم إنهاء جميع جلسات الدخول النشطة لهذا المستخدم وتفعيل كلمة المرور الجديدة فوراً.
              </p>
              <input
                type="password"
                value={newPassword}
                onChange={(e) => setNewPassword(e.target.value)}
                required
                minLength={6}
                placeholder="أدخل كلمة المرور الجديدة (6 أحرف على الأقل)"
                className="w-full rounded-xl border border-slate-300 px-3.5 py-2.5 text-sm outline-none focus:border-navy-700"
              />
              <div className="flex justify-end gap-2">
                <button
                  type="button"
                  onClick={() => setResetUser(null)}
                  className="rounded-xl border border-slate-300 px-4 py-2 text-sm font-semibold text-slate-700"
                >
                  إلغاء
                </button>
                <button
                  type="submit"
                  disabled={resetting}
                  className="rounded-xl bg-navy-900 px-4 py-2 text-sm font-bold text-white hover:bg-navy-800 disabled:opacity-60"
                >
                  {resetting ? 'جاري التحديث...' : 'تحديث كلمة المرور'}
                </button>
              </div>
            </form>
          </div>
        </div>
      )}
    </div>
  );
}
