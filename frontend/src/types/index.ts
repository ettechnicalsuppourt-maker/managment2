export type UserRole = 'admin' | 'team_leader';

export interface ShiftSummary {
  id: number;
  name: string;
  code: string;
  start_time: string;
  end_time: string;
  display_hours: string;
  display_hours_en?: string | null;
  description?: string | null;
  is_overnight: boolean;
  is_active?: boolean;
  sort_order?: number;
  tasks_count?: number;
  active_tasks_count?: number;
  team_leaders_count?: number;
  reports_count?: number;
}

export interface User {
  id: number;
  name: string;
  full_name: string;
  username: string;
  email: string;
  role: UserRole;
  is_active: boolean;
  assigned_shift_id: number | null;
  assigned_shift: ShiftSummary | null;
  shift_reports_count?: number;
  created_at?: string;
}

export interface ChecklistTask {
  id: number;
  shift_id: number;
  title: string;
  description: string | null;
  sort_order: number;
  is_completed: boolean;
  completed_at: string | null;
  notes: string;
}

export interface DashboardSummary {
  total_tasks: number;
  completed_tasks: number;
  pending_tasks: number;
  completion_percentage: number;
  reports_generated_today?: number;
}

export interface DashboardResponse {
  operational_date: string;
  formatted_date: string;
  shift: ShiftSummary | null;
  summary: DashboardSummary;
  tasks: ChecklistTask[];
  message?: string;
}

export interface ReportTaskSnapshot {
  id: number;
  title: string;
  completed_at?: string | null;
  notes?: string | null;
}

export interface ShiftReport {
  id: number;
  user_id: number;
  team_leader_name: string;
  team_leader_username?: string;
  shift_id: number;
  shift_name: string;
  shift_hours: string;
  report_date: string;
  formatted_date: string;
  completed_tasks: ReportTaskSnapshot[];
  pending_tasks: ReportTaskSnapshot[];
  completed_count: number;
  total_tasks_count: number;
  pending_count: number;
  additional_notes: string | null;
  report_content: string;
  completion_percentage: number;
  include_pending: boolean;
  status: 'saved' | 'shared_whatsapp';
  shared_via_whatsapp_at: string | null;
  whatsapp_url: string;
  created_at: string;
}

export interface AdminTask {
  id: number;
  shift_id: number;
  title: string;
  description: string | null;
  sort_order: number;
  is_active: boolean;
  shift?: {
    id: number;
    name: string;
    code: string;
  };
  created_at?: string;
}

export interface AdminAnalytics {
  date: string;
  formatted_date: string;
  kpis: {
    total_team_leaders: number;
    active_team_leaders: number;
    total_shifts: number;
    active_shifts: number;
    completed_tasks_today: number;
    pending_tasks_today: number;
    expected_tasks_today: number;
    daily_completion_rate: number;
    reports_today_count: number;
  };
  shift_performance: Array<{
    shift_id: number;
    shift_name: string;
    code: string;
    display_hours: string;
    is_active: boolean;
    active_tasks_count: number;
    assigned_leaders_count: number;
    completed_tasks: number;
    expected_tasks: number;
    pending_tasks: number;
    completion_rate: number;
    reports_today_count: number;
  }>;
  employee_performance: Array<{
    user_id: number;
    name: string;
    username: string;
    email: string;
    is_active: boolean;
    shift_id: number | null;
    shift_name: string;
    completed_today: number;
    pending_today: number;
    total_tasks: number;
    completion_rate_today: number;
    total_reports_count: number;
    avg_report_completion: number;
    last_report_at: string | null;
  }>;
}
