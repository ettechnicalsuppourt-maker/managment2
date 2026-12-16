import { clsx, type ClassValue } from 'clsx';
import { twMerge } from 'tailwind-merge';
import type {
  ChecklistTask,
  ImportedLecture,
  ProductionReportData,
  ShiftActivityCategory,
  ShiftActivityItem,
  ShiftSummary,
  ZoomReportData,
} from '../types';

export function cn(...inputs: ClassValue[]) {
  return twMerge(clsx(inputs));
}

export function formatIsoDateToDDMMYYYY(isoDate: string): string {
  const parts = isoDate.split('-');
  if (parts.length !== 3) return isoDate;
  return `${parts[2]}/${parts[1]}/${parts[0]}`;
}

export function formatArabicTime(isoTimestamp: string | null | undefined): string {
  if (!isoTimestamp) return '';
  try {
    return new Intl.DateTimeFormat('ar-EG', {
      hour: '2-digit',
      minute: '2-digit',
      hour12: true,
    }).format(new Date(isoTimestamp));
  } catch {
    return '';
  }
}

export function formatArabicDateTime(isoTimestamp: string | null | undefined): string {
  if (!isoTimestamp) return '—';
  try {
    return new Intl.DateTimeFormat('ar-EG', {
      year: 'numeric',
      month: '2-digit',
      day: '2-digit',
      hour: '2-digit',
      minute: '2-digit',
      hour12: true,
    }).format(new Date(isoTimestamp));
  } catch {
    return isoTimestamp;
  }
}

export function formatArabicWeekdayDate(isoDate: string): string {
  try {
    const [y, m, d] = isoDate.split('-').map(Number);
    const dt = new Date(y, m - 1, d);
    return new Intl.DateTimeFormat('ar-EG', {
      weekday: 'long',
      year: 'numeric',
      month: 'long',
      day: 'numeric',
    }).format(dt);
  } catch {
    return formatIsoDateToDDMMYYYY(isoDate);
  }
}

const RELIGIOUS_INTRO = 'اللَّهُــمَّ صـَلِّ وَسَـــلِّمْ وبارك علـى سيدنا مُحمَّد♥️';

function formatActivityLine(act: ShiftActivityItem): string {
  const desc = act.description.trim();
  const course = act.related_course?.trim() || '';
  const lecture = act.related_lecture?.trim() || '';
  const notes = act.notes?.trim() || '';

  let line = desc;
  if (course && !line.toLowerCase().includes(course.toLowerCase())) {
    const suffix = lecture ? `${course} - ${lecture}` : course;
    line += ` (${suffix})`;
  } else if (lecture && !line.toLowerCase().includes(lecture.toLowerCase())) {
    line += ` (${lecture})`;
  }
  if (notes) {
    line += ` – ${notes}`;
  }
  return line;
}

function formatZoomLine(act: ShiftActivityItem): string {
  const room = act.zoom_room?.trim() || '';
  const course = act.related_course?.trim() || '';
  const lecture = act.related_lecture?.trim() || '';
  const notes = act.notes?.trim() || '';

  let line = act.description.trim();
  if (room && course) {
    const target = lecture ? `${course} - ${lecture}` : course;
    line = `ZOOM (${room}) 👉 ${target}`;
  } else if (course) {
    const target = lecture ? `${course} - ${lecture}` : course;
    line = `ZOOM 👉 ${target}`;
  }
  if (notes) {
    line += ` (${notes})`;
  }
  return line;
}

function formatVimeoActivityLine(act: ShiftActivityItem): string {
  const course = act.related_course?.trim() || '';
  const lecture = act.related_lecture?.trim() || '';
  const url = act.vimeo_url?.trim() || '';
  const notes = act.notes?.trim() || '';

  let line = act.description.trim();
  if (course) {
    const core = lecture ? `${course} - ${lecture} Vimeo` : `${course} Vimeo`;
    line = url ? `${core} (${url})` : core;
  } else if (url && !line.includes(url)) {
    line += ` (${url})`;
  }
  if (notes) {
    line += ` – ${notes}`;
  }
  return line;
}

function formatEditingActivityLine(act: ShiftActivityItem): string {
  const course = act.related_course?.trim() || '';
  const lecture = act.related_lecture?.trim() || '';
  const notes = act.notes?.trim() || '';

  let line = act.description.trim();
  if (course) {
    line = lecture ? `${course} - ${lecture} مونتاج` : `${course} مونتاج`;
  } else if (!line.includes('مونتاج')) {
    line = `${line} (مونتاج)`;
  }
  if (notes) {
    line += ` – ${notes}`;
  }
  return line;
}

/**
 * Generates live Reference-Based Arabic WhatsApp report preview matching ShiftReportGeneratorService.
 */
export function buildLiveArabicReport(params: {
  shift: ShiftSummary;
  teamLeaderName: string;
  reportDate: string;
  tasks: ChecklistTask[];
  includePending: boolean;
  additionalNotes: string;
  importedLectures?: ImportedLecture[];
  productionReportData?: ProductionReportData;
  zoomReportData?: ZoomReportData;
  shiftActivities?: ShiftActivityItem[];
  involvedEmployees?: string[];
}): string {
  const {
    shift,
    teamLeaderName,
    reportDate,
    tasks,
    includePending,
    additionalNotes,
    importedLectures = [],
    productionReportData,
    zoomReportData,
    shiftActivities = [],
    involvedEmployees = [],
  } = params;
  const formattedDate = formatIsoDateToDDMMYYYY(reportDate);

  const completedTasks = tasks.filter((t) => t.is_completed);
  const pendingTasks = tasks.filter((t) => !t.is_completed);

  const grouped: Record<ShiftActivityCategory, ShiftActivityItem[]> = {
    completed_tasks: [],
    zoom_lectures: [],
    vimeo_uploads: [],
    edited_lectures: [],
    course_management: [],
    trainee_accounts: [],
    international_exams: [],
    instructor_coordination: [],
    website_updates: [],
    notes_pending: [],
  };

  shiftActivities.forEach((act) => {
    if (act.status === 'pending' || act.status === 'follow_up') {
      grouped.notes_pending.push(act);
    } else if (grouped[act.category]) {
      grouped[act.category].push(act);
    } else {
      grouped.completed_tasks.push(act);
    }
  });

  const lines: string[] = [
    RELIGIOUS_INTRO,
    '',
    '*تقرير العمل اليومي – Engineering Tracks*',
    `📅 التاريخ: ${formattedDate}`,
    `⏰ الشيفت: ${shift.name} (${shift.display_hours})`,
    `اسم المسؤول: ${teamLeaderName}`,
    '',
    '*المهام التي تم تنفيذها:*',
    '',
  ];

  let bulletCount = 0;
  completedTasks.forEach((task) => {
    bulletCount += 1;
    const trimmedNote = task.notes?.trim();
    lines.push(
      trimmedNote
        ? `${bulletCount}. ${task.title} (ملاحظة: ${trimmedNote})`
        : `${bulletCount}. ${task.title}`
    );
  });
  grouped.completed_tasks.forEach((act) => {
    bulletCount += 1;
    lines.push(`${bulletCount}. ${formatActivityLine(act)}`);
  });

  if (bulletCount === 0) {
    lines.push('- لا توجد مهام مكتملة مسجّلة حتى الآن.');
  }

  if (grouped.zoom_lectures.length > 0) {
    lines.push('');
    lines.push('*محاضرات Zoom:*');
    lines.push('');
    grouped.zoom_lectures.forEach((act) => lines.push(formatZoomLine(act)));
  }

  if (grouped.vimeo_uploads.length > 0) {
    lines.push('');
    lines.push('*الرفع على Vimeo:*');
    lines.push('');
    grouped.vimeo_uploads.forEach((act) => lines.push(formatVimeoActivityLine(act)));
  }

  if (grouped.edited_lectures.length > 0) {
    lines.push('');
    lines.push('*المونتاج:*');
    lines.push('');
    grouped.edited_lectures.forEach((act) => lines.push(formatEditingActivityLine(act)));
  }

  const platformActivities = [
    ...grouped.course_management,
    ...grouped.trainee_accounts,
    ...grouped.website_updates,
    ...grouped.instructor_coordination,
  ];
  if (platformActivities.length > 0) {
    lines.push('');
    lines.push('*تحديثات الكورسات والمنصة:*');
    lines.push('');
    platformActivities.forEach((act) => lines.push(`- ${formatActivityLine(act)}`));
  }

  if (grouped.international_exams.length > 0) {
    lines.push('');
    lines.push('*الاختبارات الدولية:*');
    lines.push('');
    grouped.international_exams.forEach((act) => lines.push(`- ${formatActivityLine(act)}`));
  }

  if (includePending && pendingTasks.length > 0) {
    lines.push('');
    lines.push('*المهام غير المكتملة:*');
    lines.push('');
    pendingTasks.forEach((task) => {
      const trimmedNote = task.notes?.trim();
      lines.push(trimmedNote ? `- ${task.title} (ملاحظة: ${trimmedNote})` : `- ${task.title}`);
    });
  }

  if (importedLectures.length > 0) {
    lines.push('');
    lines.push('المحاضرات التي تمت إضافتها من MXC Server:');
    lines.push('');
    importedLectures.forEach((lecture) => {
      const courseTitle =
        lecture.display_course_title?.trim() ||
        [lecture.course_name?.trim(), lecture.course_identifier?.trim()].filter(Boolean).join(' ');
      const parts = [
        courseTitle,
        lecture.lecture_number?.trim(),
        lecture.instructor_name?.trim(),
      ].filter(Boolean);
      lines.push(`- ${parts.join(' – ')}`);
    });
    lines.push('');
    lines.push(`إجمالي المحاضرات التي تمت إضافتها بنجاح: ${importedLectures.length}`);
  }

  // Night Shift Confirmed, Sent, Unsent & Pending Zoom Links
  const confirmedZoom = zoomReportData?.confirmed_links ?? [];
  if (confirmedZoom.length > 0) {
    lines.push('');
    lines.push('*ZOOM LINKS*');
    lines.push('');
    confirmedZoom.forEach((z) => {
      const label = z.lecture_number ? `${z.course_title} - ${z.lecture_number}` : z.course_title;
      lines.push(`ZOOM (${z.zoom_room_number}) 👉 ${label}`);
    });
  }

  const sentZoom = zoomReportData?.sent_links ?? [];
  if (sentZoom.length > 0) {
    lines.push('');
    lines.push('*روابط Zoom التي تم إرسالها للمحاضرين:*');
    lines.push('');
    sentZoom.forEach((z) => {
      const label = [z.course_title, z.lecture_number, z.instructor_name].filter(Boolean).join(' – ');
      lines.push(`- ZOOM (${z.zoom_room_number}) – ${label}`);
    });
  }

  const unsentZoom = zoomReportData?.unsent_links ?? [];
  if (unsentZoom.length > 0) {
    lines.push('');
    lines.push('*روابط Zoom التي لم يتم إرسالها بعد:*');
    lines.push('');
    unsentZoom.forEach((z) => {
      const label = z.lecture_number ? `${z.course_title} - ${z.lecture_number}` : z.course_title;
      lines.push(`- ZOOM (${z.zoom_room_number}) – ${label}`);
    });
  }

  const pendingZoom = zoomReportData?.pending_links ?? [];
  if (pendingZoom.length > 0) {
    lines.push('');
    lines.push('*محاضرات لم يتم إنشاء Zoom Links لها:*');
    lines.push('');
    pendingZoom.forEach((z) => {
      const label = z.lecture_number ? `${z.course_title} - ${z.lecture_number}` : z.course_title;
      lines.push(`- ${label}`);
    });
  }

  // Cross-Shift Production Report sections
  if (productionReportData?.shift_type === 'night') {
    const submitted = productionReportData.submitted_to_production ?? [];
    if (submitted.length > 0) {
      lines.push('');
      lines.push('المحاضرات التي تم رفعها على قائمة الإنتاج من MXC Server:');
      lines.push('');
      submitted.forEach((item) => {
        const parts = [item.course_title, item.lecture_number, item.instructor_name].filter(Boolean);
        lines.push(`- ${parts.join(' – ')}`);
      });
    }

    const nightWorkedOn = productionReportData.worked_on ?? [];
    if (nightWorkedOn.length > 0) {
      lines.push('');
      lines.push('المحاضرات التي تم العمل عليها:');
      lines.push('');
      nightWorkedOn.forEach((item) => {
        const tag =
          item.status === 'editing' ? '(مونتاج)' : item.status === 'processing' ? '(معالجة)' : '';
        const parts = [item.course_title, item.lecture_number, tag].filter(Boolean);
        lines.push(`- ${parts.join(' – ')}`);
      });
    }

    const completedUploads = productionReportData.completed_uploads ?? [];
    if (completedUploads.length > 0) {
      lines.push('');
      lines.push('المحاضرات التي تم رفعها على Vimeo:');
      lines.push('');
      completedUploads.forEach((item) => {
        const vimeoDetail = item.vimeo_url?.trim() || 'تم الرفع على Vimeo';
        const parts = [item.course_title, item.lecture_number, vimeoDetail].filter(Boolean);
        lines.push(`- ${parts.join(' – ')}`);
      });
    }

    const remaining = productionReportData.remaining_from_previous ?? [];
    if (remaining.length > 0) {
      lines.push('');
      lines.push('المحاضرات المتبقية من الشيفت السابق:');
      lines.push('');
      remaining.forEach((item) => {
        const parts = [item.course_title, item.lecture_number, item.status_label || item.status].filter(Boolean);
        lines.push(`- ${parts.join(' – ')}`);
      });
    }
  } else if (productionReportData?.shift_type === 'evening') {
    const workedOn = productionReportData.worked_on ?? [];
    if (workedOn.length > 0) {
      lines.push('');
      lines.push('المحاضرات التي تم العمل عليها:');
      lines.push('');
      workedOn.forEach((item) => {
        const tag =
          item.status === 'editing' ? '(مونتاج)' : item.status === 'processing' ? '(معالجة)' : '';
        const parts = [item.course_title, item.lecture_number, tag, item.employee_name].filter(
          Boolean
        );
        lines.push(`- ${parts.join(' – ')}`);
      });
    }

    const uploadedVimeo = productionReportData.uploaded_to_vimeo ?? [];
    if (uploadedVimeo.length > 0) {
      lines.push('');
      lines.push('المحاضرات التي تم رفعها على Vimeo:');
      lines.push('');
      uploadedVimeo.forEach((item) => {
        const vimeoDetail = item.vimeo_url?.trim() || 'تم الرفع على Vimeo';
        const parts = [item.course_title, item.lecture_number, vimeoDetail].filter(Boolean);
        lines.push(`- ${parts.join(' – ')}`);
      });
    }

    const remainingNext = productionReportData.remaining_for_next_shift ?? [];
    if (remainingNext.length > 0) {
      lines.push('');
      lines.push('المحاضرات المتبقية للشيفت التالي:');
      lines.push('');
      remainingNext.forEach((item) => {
        const parts = [item.course_title, item.lecture_number, item.status_label || item.status].filter(Boolean);
        lines.push(`- ${parts.join(' – ')}`);
      });
    }
  }

  const trimmedNotes = additionalNotes.trim();
  if (grouped.notes_pending.length > 0 || trimmedNotes) {
    lines.push('');
    lines.push('*ملاحظات ومتابعات:*');
    lines.push('');
    grouped.notes_pending.forEach((act) => lines.push(`- ${formatActivityLine(act)}`));
    if (trimmedNotes) {
      lines.push(trimmedNotes);
    }
  }

  const cleanEmployees = Array.from(
    new Set([teamLeaderName, ...involvedEmployees].map((e) => e.trim()).filter(Boolean))
  );
  if (cleanEmployees.length > 0) {
    lines.push('');
    lines.push(`*فريق الشيفت:* ${cleanEmployees.join(' – ')}`);
  }

  return lines.join('\n');
}

export function buildWhatsAppUrl(reportText: string): string {
  return `https://wa.me/?text=${encodeURIComponent(reportText)}`;
}

export async function copyTextToClipboard(text: string): Promise<boolean> {
  if (navigator.clipboard && window.isSecureContext) {
    try {
      await navigator.clipboard.writeText(text);
      return true;
    } catch {
      // Fallback below
    }
  }
  try {
    const textarea = document.createElement('textarea');
    textarea.value = text;
    textarea.style.position = 'fixed';
    textarea.style.opacity = '0';
    document.body.appendChild(textarea);
    textarea.focus();
    textarea.select();
    const ok = document.execCommand('copy');
    document.body.removeChild(textarea);
    return ok;
  } catch {
    return false;
  }
}
