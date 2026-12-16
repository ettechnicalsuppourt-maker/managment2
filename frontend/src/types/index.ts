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
  imported_lectures_count?: number;
}

export interface ImportedLecture {
  id: number;
  course_name: string;
  course_identifier: string;
  display_course_title: string;
  badge_number: number | null;
  lecture_number: string;
  instructor_name: string;
  delivery_mode: string;
  start_time: string;
  end_time: string;
  session_status: string;
  lecture_date: string;
  operational_date: string;
  source_image: string;
  screenshot_upload_id: number | null;
  imported_by_user_id: number;
  imported_by_name: string;
  shift_id: number;
  imported_at: string;
  review_status: 'confirmed' | 'manually_edited' | 'manually_added';
  confidence_score: number | null;
  uncertain_fields: string[];
  production_id?: number | null;
  production_status?: ProductionStatus | null;
}

export type ProductionStatus =
  | 'pending'
  | 'in_progress'
  | 'processing'
  | 'editing'
  | 'uploaded_to_vimeo'
  | 'needs_attention'
  | 'completed';

export interface LectureProductionItem {
  id: number;
  lecture_id: number;
  operational_date: string;
  status: ProductionStatus;
  status_label: string;
  is_delayed: boolean;
  course_name: string;
  course_identifier: string;
  display_course_title: string;
  badge_number: number | null;
  lecture_number: string;
  instructor_name: string;
  delivery_mode: string;
  lecture_date: string;
  start_time: string;
  end_time: string;
  session_status: string;
  source_image: string;
  screenshot_upload_id: number | null;
  source_shift_id: number | null;
  source_shift_name: string;
  submitted_by_user_id: number;
  submitted_by_name: string;
  submitted_at: string;
  assigned_to_user_id: number | null;
  assigned_to_name: string | null;
  assigned_shift_id: number | null;
  assigned_shift_name: string | null;
  production_started_at: string | null;
  uploaded_by_user_id: number | null;
  uploaded_by_name: string | null;
  vimeo_url: string;
  vimeo_video_id: string;
  uploaded_at: string | null;
  completed_by_user_id: number | null;
  completed_by_name: string | null;
  completed_at: string | null;
  production_notes: string;
  created_at: string;
  updated_at: string;
}

export interface ProductionCounts {
  total: number;
  pending: number;
  in_progress: number;
  processing?: number;
  editing?: number;
  uploaded_to_vimeo: number;
  needs_attention: number;
  completed: number;
  unfinished: number;
  delayed: number;
}

export interface ProductionActivityItem {
  id: number;
  action: string;
  action_label?: string;
  from_status: string | null;
  to_status: string | null;
  previous_values?: Record<string, unknown> | null;
  new_values?: Record<string, unknown> | null;
  user_id?: number | null;
  user_name: string;
  shift_name: string;
  assigned_from_name: string | null;
  assigned_to_name: string | null;
  vimeo_url: string | null;
  notes: string | null;
  is_reversed?: boolean;
  reversed_at?: string | null;
  reversed_by_name?: string | null;
  reversal_reason?: string | null;
  reversed_activity_id?: number | null;
  is_reported?: boolean;
  reported_in_shift_report_id?: number | null;
  can_undo?: boolean;
  undo_blocked_reason?: string | null;
  created_at: string;
}

export interface HandoverSummary {
  total_received: number;
  total_assigned: number;
  total_completed: number;
  total_uploaded_to_vimeo: number;
  total_pending: number;
  total_in_progress: number;
  total_processing?: number;
  total_editing?: number;
  total_needs_attention: number;
  total_unfinished: number;
  new_mxc_imports_count?: number;
  zoom_created_count?: number;
  zoom_sent_count?: number;
  zoom_not_sent_count?: number;
  shift_report_id?: number;
  target_shift_id?: number | null;
  target_shift_code?: string | null;
  target_shift_name?: string | null;
  completed_tasks_count?: number;
  total_tasks_count?: number;
  completion_percentage?: number;
  completed_task_titles?: string[];
  pending_task_titles?: string[];
  shift_activities?: ShiftActivityItem[];
  worked_on_lectures?: ProductionReportItem[];
  uploaded_to_vimeo_lectures?: ProductionReportItem[];
  involved_employees?: string[];
  report_content?: string;
  auto_sent_on_report_save?: boolean;
  unfinished_items: Array<{
    production_id: number;
    lecture_id: number;
    course_title: string;
    lecture_number: string;
    instructor_name: string;
    operational_date: string;
    status: ProductionStatus;
    status_label: string;
    assigned_to_name: string;
    assigned_shift_name: string;
    production_notes: string;
  }>;
}

export interface ShiftHandoverRecord {
  id: number;
  shift_id: number;
  shift_name: string;
  shift_code: string;
  user_id: number;
  user_name: string;
  operational_date: string;
  summary_snapshot: HandoverSummary;
  notes: string;
  handed_over_at: string;
}

export interface ProductionReportItem {
  production_id: number;
  course_title: string;
  lecture_number: string;
  instructor_name: string;
  status: ProductionStatus;
  status_label: string;
  employee_name: string;
  vimeo_url: string;
  operational_date: string;
}

export interface ProductionReportData {
  shift_type?: 'night' | 'evening';
  submitted_to_production?: ProductionReportItem[];
  remaining_from_previous?: ProductionReportItem[];
  completed_uploads?: ProductionReportItem[];
  worked_on?: ProductionReportItem[];
  uploaded_to_vimeo?: ProductionReportItem[];
  remaining_for_next_shift?: ProductionReportItem[];
}

export interface MxcCleanupLogItem {
  id: number;
  executed_at: string;
  trigger_source: 'scheduled' | 'manual' | 'cli';
  triggered_by_name: string;
  retention_days: number;
  files_scanned: number;
  files_deleted: number;
  bytes_recovered: number;
  files_skipped: number;
  skipped_reasons: Record<string, number>;
  errors: Array<{ upload_id: number; filename: string; error: string }>;
}

export interface MxcStorageStats {
  retention_days: number;
  timezone: string;
  schedule_description: string;
  total_uploaded: number;
  total_storage_bytes: number;
  scheduled_for_deletion: number;
  already_deleted: number;
  retained_by_safety: number;
  last_cleanup: MxcCleanupLogItem | null;
  next_scheduled_cleanup: string;
  recent_logs: MxcCleanupLogItem[];
}

export interface ExtractedLectureCard {
  temp_id: string;
  course_name: string;
  course_identifier: string;
  badge_number: number | null;
  lecture_number: string;
  instructor_name: string;
  delivery_mode: string;
  start_time: string;
  end_time: string;
  session_status: string;
  lecture_date: string;
  source_image: string;
  screenshot_upload_id: number | null;
  confidence_score: number;
  uncertain_fields: string[];
  needs_review: boolean;
  is_duplicate: boolean;
  duplicate_reason: 'already_imported' | 'duplicate_in_batch' | null;
  fingerprint?: string;
}

export interface MxcScreenshotSummary {
  upload_id: number;
  original_filename: string;
  status: 'processed' | 'failed';
  provider: string | null;
  detected_page_date: string | null;
  detected_cards_count: number;
  visual_layout: {
    image_width: number | null;
    image_height: number | null;
    detected_rows: number;
    detected_max_columns: number;
    visual_cards_detected: number;
  } | null;
  error: string | null;
}

export interface MxcExtractResponse {
  operational_date: string;
  detected_page_date: string | null;
  shift_id: number;
  screenshots: MxcScreenshotSummary[];
  cards: ExtractedLectureCard[];
  summary: {
    total_screenshots: number;
    successful_screenshots: number;
    failed_screenshots: number;
    total_detected_cards: number;
    duplicate_lectures: number;
    requiring_manual_review: number;
    failed_extractions: number;
  };
}

export interface MxcImportSummary {
  total_detected_cards: number;
  successfully_imported: number;
  submitted_to_production?: number;
  duplicate_lectures: number;
  requiring_manual_review: number;
  failed_extractions: number;
}

export interface MxcImportResponse {
  message: string;
  summary: MxcImportSummary;
  imported_lectures: ImportedLecture[];
}

export type ShiftActivityCategory =
  | 'completed_tasks'
  | 'zoom_lectures'
  | 'vimeo_uploads'
  | 'edited_lectures'
  | 'course_management'
  | 'trainee_accounts'
  | 'international_exams'
  | 'instructor_coordination'
  | 'website_updates'
  | 'notes_pending';

export type ShiftActivityStatus = 'completed' | 'in_progress' | 'pending' | 'follow_up';

export interface ShiftActivityItem {
  id: number;
  user_id: number;
  shift_id: number;
  activity_date: string;
  description: string;
  category: ShiftActivityCategory;
  category_label: string;
  related_course: string;
  related_lecture: string;
  zoom_room: string;
  vimeo_url: string;
  status: ShiftActivityStatus;
  notes: string;
  created_at?: string;
}

export type ZoomAssignmentStatus = 'pending' | 'created' | 'needs_update' | 'cancelled';

export interface ZoomRoomAvailability {
  id: number;
  room_number: number;
  name: string;
  account_label: string | null;
  is_occupied: boolean;
  assignments_count: number;
  assignments: Array<{
    assignment_id: number;
    lecture_id: number;
    course_title: string;
    lecture_number: string;
    instructor_name: string;
    start_time: string;
    end_time: string;
    meeting_url: string;
    status: ZoomAssignmentStatus;
    created_by_name: string;
    is_merged?: boolean;
    merged_count?: number;
    merged_courses?: string[];
  }>;
}

export interface ZoomLectureRow {
  lecture_id: number;
  course_name: string;
  course_identifier: string;
  display_course_title: string;
  lecture_number: string;
  instructor_name: string;
  lecture_date: string;
  operational_date: string;
  start_time: string;
  end_time: string;
  assignment_id: number | null;
  status: ZoomAssignmentStatus;
  status_label: string;
  zoom_room_number: number | null;
  meeting_url: string;
  instructor_contact?: string;
  link_sent_to_instructor?: boolean;
  link_sent_at?: string | null;
  link_sent_by_name?: string;
  notification_state?: 'not_created' | 'created_not_sent' | 'sent_to_instructor';
  notes: string;
  created_by_name: string;
  updated_by_name: string;
  created_at: string | null;
  updated_at: string | null;
  cancelled_at: string | null;
}

export interface ZoomDashboardResponse {
  operational_date: string;
  can_manage: boolean;
  summary: {
    total_lectures: number;
    created: number;
    sent_to_instructor?: number;
    created_not_sent?: number;
    pending: number;
    needs_update: number;
    cancelled: number;
    rooms_total: number;
    rooms_occupied: number;
    rooms_available: number;
  };
  rooms: ZoomRoomAvailability[];
  lectures: ZoomLectureRow[];
}

export interface ZoomActivityItem {
  id: number;
  action: string;
  action_label: string;
  from_status: string | null;
  to_status: string | null;
  user_name: string;
  notes: string | null;
  is_reversed: boolean;
  reversed_at: string | null;
  reversed_by_name: string | null;
  reversal_reason: string | null;
  can_undo: boolean;
  undo_blocked_reason: string | null;
  created_at: string;
}

export interface ZoomReportData {
  confirmed_links?: Array<{
    lecture_id: number;
    zoom_room_number: number;
    course_title: string;
    lecture_number: string;
    instructor_name?: string;
    meeting_url: string;
    link_sent_to_instructor?: boolean;
  }>;
  sent_links?: Array<{
    lecture_id: number;
    zoom_room_number: number;
    course_title: string;
    lecture_number: string;
    instructor_name?: string;
    meeting_url: string;
  }>;
  unsent_links?: Array<{
    lecture_id: number;
    zoom_room_number: number;
    course_title: string;
    lecture_number: string;
  }>;
  pending_links?: Array<{
    lecture_id: number;
    course_title: string;
    lecture_number: string;
  }>;
}

export interface ShiftLockState {
  is_locked: boolean;
  locked_at: string | null;
  locked_by_name: string | null;
  report_id: number | null;
  report_content: string | null;
  report_status: 'saved' | 'shared_whatsapp' | null;
  whatsapp_url: string | null;
  handed_over_to_shift_name: string | null;
}

export interface DashboardResponse {
  operational_date: string;
  formatted_date: string;
  shift: ShiftSummary | null;
  shift_lock?: ShiftLockState;
  incoming_handover?: ShiftHandoverRecord | null;
  summary: DashboardSummary;
  tasks: ChecklistTask[];
  imported_lectures?: ImportedLecture[];
  production_report_data?: ProductionReportData;
  zoom_report_data?: ZoomReportData;
  shift_activities?: ShiftActivityItem[];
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
  imported_lectures?: Array<{
    id?: number;
    course_name: string;
    course_identifier?: string;
    display_course_title?: string;
    lecture_number?: string;
    instructor_name?: string;
  }>;
  completed_count: number;
  total_tasks_count: number;
  imported_lectures_count?: number;
  pending_count: number;
  additional_notes: string | null;
  report_content: string;
  completion_percentage: number;
  include_pending: boolean;
  status: 'saved' | 'shared_whatsapp';
  shared_via_whatsapp_at: string | null;
  is_shift_locked?: boolean;
  unlocked_at?: string | null;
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
    is_locked?: boolean;
    locked_at?: string | null;
    locked_by_name?: string | null;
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

export interface DailyClosureRemainingLecture {
  lecture_id: number;
  production_id: number | null;
  operational_date: string;
  course_name: string;
  course_identifier: string;
  display_course_title: string;
  lecture_number: string;
  instructor_name: string;
  status: ProductionStatus | 'not_in_production';
  status_label: string;
  responsible_user_id: number | null;
  responsible_user_name: string;
  vimeo_url: string;
  production_notes: string;
}

export interface DailyClosureStatus {
  target_operational_date: string;
  previous_operational_date: string;
  unclosed_dates: string[];
  total_lectures_count: number;
  completed_lectures_count: number;
  uncompleted_lectures_count: number;
  total_blocking_uncompleted_count: number;
  is_closed: boolean;
  can_import: boolean;
  blocking_reason: string | null;
  status_breakdown: {
    not_in_production: number;
    pending: number;
    in_progress: number;
    processing: number;
    editing: number;
    uploaded_to_vimeo: number;
    needs_attention: number;
  };
  remaining_lectures: DailyClosureRemainingLecture[];
}
