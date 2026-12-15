import type {
  AdminAnalytics,
  AdminTask,
  DashboardResponse,
  DashboardSummary,
  ImportedLecture,
  MxcExtractResponse,
  MxcImportResponse,
  ShiftReport,
  ShiftSummary,
  User,
} from '../types';

const TOKEN_KEY = 'et_auth_token';
const API_BASE = (import.meta.env.VITE_API_BASE_URL as string | undefined) ?? '/api';

export class ApiError extends Error {
  status: number;
  errors?: Record<string, string[]>;

  constructor(message: string, status: number, errors?: Record<string, string[]>) {
    super(message);
    this.name = 'ApiError';
    this.status = status;
    this.errors = errors;
  }
}

export function getStoredToken(): string | null {
  return localStorage.getItem(TOKEN_KEY) ?? sessionStorage.getItem(TOKEN_KEY);
}

export function saveToken(token: string, remember: boolean): void {
  localStorage.removeItem(TOKEN_KEY);
  sessionStorage.removeItem(TOKEN_KEY);
  if (remember) {
    localStorage.setItem(TOKEN_KEY, token);
  } else {
    sessionStorage.setItem(TOKEN_KEY, token);
  }
}

export function clearToken(): void {
  localStorage.removeItem(TOKEN_KEY);
  sessionStorage.removeItem(TOKEN_KEY);
}

async function request<T>(path: string, options: RequestInit = {}): Promise<T> {
  const token = getStoredToken();
  const isFormData = options.body instanceof FormData;
  const headers: Record<string, string> = {
    Accept: 'application/json',
    ...(!isFormData && options.body ? { 'Content-Type': 'application/json' } : {}),
    ...(options.headers as Record<string, string> | undefined),
  };

  if (token) {
    headers.Authorization = `Bearer ${token}`;
  }

  const response = await fetch(`${API_BASE}${path}`, {
    ...options,
    headers,
  });

  if (response.status === 401) {
    clearToken();
    window.dispatchEvent(new CustomEvent('et:unauthorized'));
  }

  const contentType = response.headers.get('content-type') ?? '';
  const data = contentType.includes('application/json') ? await response.json() : null;

  if (!response.ok) {
    const firstFieldError = data?.errors
      ? (Object.values(data.errors)[0] as string[] | undefined)?.[0]
      : undefined;
    const message = firstFieldError || data?.message || 'حدث خطأ أثناء الاتصال بالخادم.';
    throw new ApiError(message, response.status, data?.errors);
  }

  return data as T;
}

export const api = {
  // Auth
  login: (payload: { login: string; password: string; remember: boolean }) =>
    request<{ token: string; expires_at: string; user: User }>('/auth/login', {
      method: 'POST',
      body: JSON.stringify(payload),
    }),

  me: () => request<{ user: User }>('/auth/me'),

  logout: () =>
    request<{ message: string }>('/auth/logout', {
      method: 'POST',
    }),

  forgotPassword: (login: string) =>
    request<{ message: string }>('/auth/forgot-password', {
      method: 'POST',
      body: JSON.stringify({ login }),
    }),

  // Dashboard & Checklist
  getDashboard: (params?: { date?: string; shift_id?: number }) => {
    const qs = new URLSearchParams();
    if (params?.date) qs.set('date', params.date);
    if (params?.shift_id) qs.set('shift_id', String(params.shift_id));
    const suffix = qs.toString() ? `?${qs.toString()}` : '';
    return request<DashboardResponse>(`/dashboard${suffix}`);
  },

  toggleTask: (
    taskId: number,
    payload: { is_completed: boolean; completion_date: string; notes?: string }
  ) =>
    request<{
      completion: {
        id: number;
        task_id: number;
        completion_date: string;
        is_completed: boolean;
        completed_at: string | null;
        notes: string;
      };
      summary: DashboardSummary;
    }>(`/tasks/${taskId}/toggle`, {
      method: 'POST',
      body: JSON.stringify(payload),
    }),

  updateTaskNotes: (taskId: number, payload: { completion_date: string; notes: string }) =>
    request<{
      completion: {
        id: number;
        task_id: number;
        completion_date: string;
        is_completed: boolean;
        completed_at: string | null;
        notes: string;
      };
    }>(`/tasks/${taskId}/notes`, {
      method: 'PATCH',
      body: JSON.stringify(payload),
    }),

  // Reports (Team Leader & shared)
  getMyReports: (params?: { date?: string }) => {
    const qs = new URLSearchParams();
    if (params?.date) qs.set('date', params.date);
    const suffix = qs.toString() ? `?${qs.toString()}` : '';
    return request<{ reports: ShiftReport[] }>(`/reports${suffix}`);
  },

  getReport: (id: number) => request<{ report: ShiftReport }>(`/reports/${id}`),

  createReport: (payload: {
    shift_id?: number;
    report_date: string;
    include_pending: boolean;
    additional_notes: string;
    channel: 'saved' | 'whatsapp';
  }) =>
    request<{ message: string; report: ShiftReport; whatsapp_url: string }>('/reports', {
      method: 'POST',
      body: JSON.stringify(payload),
    }),

  markReportShared: (id: number) =>
    request<{ report: ShiftReport; whatsapp_url: string }>(`/reports/${id}/mark-shared`, {
      method: 'POST',
    }),

  // Night Shift MXC Screenshot Lecture Import
  getMxcLectures: (params?: { date?: string; shift_id?: number }) => {
    const qs = new URLSearchParams();
    if (params?.date) qs.set('date', params.date);
    if (params?.shift_id) qs.set('shift_id', String(params.shift_id));
    const suffix = qs.toString() ? `?${qs.toString()}` : '';
    return request<{
      operational_date: string;
      shift_id: number;
      total_imported: number;
      lectures: ImportedLecture[];
    }>(`/mxc/lectures${suffix}`);
  },

  extractMxcScreenshots: (formData: FormData) =>
    request<MxcExtractResponse>('/mxc/extract', {
      method: 'POST',
      body: formData,
    }),

  importMxcLectures: (payload: {
    operational_date: string;
    shift_id?: number;
    total_detected_cards?: number;
    failed_extractions?: number;
    lectures: Array<{
      course_name: string;
      course_identifier?: string;
      badge_number?: number | null;
      lecture_number?: string;
      instructor_name?: string;
      delivery_mode?: string;
      start_time?: string;
      end_time?: string;
      session_status?: string;
      lecture_date?: string;
      source_image?: string;
      screenshot_upload_id?: number | null;
      confidence_score?: number;
      uncertain_fields?: string[];
      review_status?: 'confirmed' | 'manually_edited' | 'manually_added';
      needs_review?: boolean;
    }>;
  }) =>
    request<MxcImportResponse>('/mxc/lectures/import', {
      method: 'POST',
      body: JSON.stringify(payload),
    }),

  deleteMxcLecture: (id: number) =>
    request<{ message: string }>(`/mxc/lectures/${id}`, {
      method: 'DELETE',
    }),

  // Admin: Analytics
  getAdminAnalytics: (date?: string) => {
    const suffix = date ? `?date=${encodeURIComponent(date)}` : '';
    return request<AdminAnalytics>(`/admin/analytics${suffix}`);
  },

  // Admin: Users
  getAdminUsers: (params?: { search?: string; role?: string; shift_id?: string }) => {
    const qs = new URLSearchParams();
    if (params?.search) qs.set('search', params.search);
    if (params?.role) qs.set('role', params.role);
    if (params?.shift_id) qs.set('shift_id', params.shift_id);
    const suffix = qs.toString() ? `?${qs.toString()}` : '';
    return request<{ users: User[] }>(`/admin/users${suffix}`);
  },

  createUser: (payload: {
    name: string;
    username: string;
    email: string;
    password: string;
    role: 'admin' | 'team_leader';
    assigned_shift_id: number | null;
    is_active: boolean;
  }) =>
    request<{ message: string; user: User }>('/admin/users', {
      method: 'POST',
      body: JSON.stringify(payload),
    }),

  updateUser: (
    id: number,
    payload: {
      name: string;
      username: string;
      email: string;
      role: 'admin' | 'team_leader';
      assigned_shift_id: number | null;
      is_active: boolean;
    }
  ) =>
    request<{ message: string; user: User }>(`/admin/users/${id}`, {
      method: 'PUT',
      body: JSON.stringify(payload),
    }),

  toggleUserActive: (id: number) =>
    request<{ message: string; user: User }>(`/admin/users/${id}/toggle-active`, {
      method: 'PATCH',
    }),

  resetUserPassword: (id: number, password: string) =>
    request<{ message: string }>(`/admin/users/${id}/reset-password`, {
      method: 'POST',
      body: JSON.stringify({ password }),
    }),

  deleteUser: (id: number) =>
    request<{ message: string }>(`/admin/users/${id}`, {
      method: 'DELETE',
    }),

  // Admin: Shifts
  getAdminShifts: () => request<{ shifts: ShiftSummary[] }>('/admin/shifts'),

  createShift: (payload: {
    name: string;
    code?: string;
    start_time: string;
    end_time: string;
    display_hours: string;
    display_hours_en?: string;
    description?: string;
    is_overnight: boolean;
    is_active: boolean;
  }) =>
    request<{ message: string; shift: ShiftSummary }>('/admin/shifts', {
      method: 'POST',
      body: JSON.stringify(payload),
    }),

  updateShift: (
    id: number,
    payload: {
      name: string;
      code?: string;
      start_time: string;
      end_time: string;
      display_hours: string;
      display_hours_en?: string;
      description?: string;
      is_overnight: boolean;
      is_active: boolean;
    }
  ) =>
    request<{ message: string; shift: ShiftSummary }>(`/admin/shifts/${id}`, {
      method: 'PUT',
      body: JSON.stringify(payload),
    }),

  deleteShift: (id: number) =>
    request<{ message: string }>(`/admin/shifts/${id}`, {
      method: 'DELETE',
    }),

  // Admin: Tasks
  getAdminTasks: (params?: { shift_id?: number; is_active?: string; search?: string }) => {
    const qs = new URLSearchParams();
    if (params?.shift_id) qs.set('shift_id', String(params.shift_id));
    if (params?.is_active !== undefined && params.is_active !== '') {
      qs.set('is_active', params.is_active);
    }
    if (params?.search) qs.set('search', params.search);
    const suffix = qs.toString() ? `?${qs.toString()}` : '';
    return request<{ tasks: AdminTask[] }>(`/admin/tasks${suffix}`);
  },

  createTask: (payload: {
    shift_id: number;
    title: string;
    description?: string;
    is_active?: boolean;
  }) =>
    request<{ message: string; task: AdminTask }>('/admin/tasks', {
      method: 'POST',
      body: JSON.stringify(payload),
    }),

  updateTask: (
    id: number,
    payload: {
      shift_id: number;
      title: string;
      description?: string;
      is_active: boolean;
    }
  ) =>
    request<{ message: string; task: AdminTask }>(`/admin/tasks/${id}`, {
      method: 'PUT',
      body: JSON.stringify(payload),
    }),

  toggleTaskActive: (id: number) =>
    request<{ message: string; task: AdminTask }>(`/admin/tasks/${id}/toggle-active`, {
      method: 'PATCH',
    }),

  reorderTasks: (shift_id: number, ordered_ids: number[]) =>
    request<{ message: string; tasks: AdminTask[] }>('/admin/tasks/reorder', {
      method: 'POST',
      body: JSON.stringify({ shift_id, ordered_ids }),
    }),

  deleteTask: (id: number) =>
    request<{ message: string }>(`/admin/tasks/${id}`, {
      method: 'DELETE',
    }),

  // Admin: Reports & Export
  getAdminReports: (params?: {
    date_from?: string;
    date_to?: string;
    shift_id?: string;
    user_id?: string;
    status?: string;
    search?: string;
  }) => {
    const qs = new URLSearchParams();
    if (params?.date_from) qs.set('date_from', params.date_from);
    if (params?.date_to) qs.set('date_to', params.date_to);
    if (params?.shift_id) qs.set('shift_id', params.shift_id);
    if (params?.user_id) qs.set('user_id', params.user_id);
    if (params?.status) qs.set('status', params.status);
    if (params?.search) qs.set('search', params.search);
    const suffix = qs.toString() ? `?${qs.toString()}` : '';
    return request<{ reports: ShiftReport[] }>(`/admin/reports${suffix}`);
  },

  exportAdminReportsCsv: async (params?: {
    date_from?: string;
    date_to?: string;
    shift_id?: string;
    user_id?: string;
    status?: string;
    search?: string;
  }) => {
    const qs = new URLSearchParams();
    if (params?.date_from) qs.set('date_from', params.date_from);
    if (params?.date_to) qs.set('date_to', params.date_to);
    if (params?.shift_id) qs.set('shift_id', params.shift_id);
    if (params?.user_id) qs.set('user_id', params.user_id);
    if (params?.status) qs.set('status', params.status);
    if (params?.search) qs.set('search', params.search);
    const suffix = qs.toString() ? `?${qs.toString()}` : '';

    const token = getStoredToken();
    const res = await fetch(`${API_BASE}/admin/reports/export${suffix}`, {
      headers: {
        ...(token ? { Authorization: `Bearer ${token}` } : {}),
      },
    });
    if (!res.ok) {
      throw new ApiError('تعذر تصدير التقارير.', res.status);
    }
    const blob = await res.blob();
    const url = URL.createObjectURL(blob);
    const a = document.createElement('a');
    a.href = url;
    a.download = `engineering-tracks-reports-${new Date().toISOString().slice(0, 10)}.csv`;
    document.body.appendChild(a);
    a.click();
    a.remove();
    URL.revokeObjectURL(url);
  },
};
