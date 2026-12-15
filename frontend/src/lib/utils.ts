import { clsx, type ClassValue } from 'clsx';
import { twMerge } from 'tailwind-merge';
import type { ChecklistTask, ImportedLecture, ShiftSummary } from '../types';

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

/**
 * Generates live Arabic report preview matching the server-side ShiftReportGeneratorService.
 * Strictly includes ONLY completed tasks under "المهام التي تم تنفيذها".
 */
export function buildLiveArabicReport(params: {
  shift: ShiftSummary;
  teamLeaderName: string;
  reportDate: string;
  tasks: ChecklistTask[];
  includePending: boolean;
  additionalNotes: string;
  importedLectures?: ImportedLecture[];
}): string {
  const {
    shift,
    teamLeaderName,
    reportDate,
    tasks,
    includePending,
    additionalNotes,
    importedLectures = [],
  } = params;
  const formattedDate = formatIsoDateToDDMMYYYY(reportDate);

  const completedTasks = tasks.filter((t) => t.is_completed);
  const pendingTasks = tasks.filter((t) => !t.is_completed);

  const lines: string[] = [
    'تقرير العمل اليومي – Engineering Tracks',
    '',
    `التاريخ: ${formattedDate}`,
    '',
    `الشيفت: ${shift.name}`,
    `الوقت: ${shift.display_hours}`,
    '',
    `اسم المسؤول: ${teamLeaderName}`,
    '',
    'المهام التي تم تنفيذها:',
    '',
  ];

  if (completedTasks.length === 0) {
    lines.push('- لا توجد مهام مكتملة حتى الآن.');
  } else {
    completedTasks.forEach((task, idx) => {
      const trimmedNote = task.notes?.trim();
      const line = trimmedNote
        ? `${idx + 1}. ${task.title} (ملاحظة: ${trimmedNote})`
        : `${idx + 1}. ${task.title}`;
      lines.push(line);
    });
  }

  if (includePending && pendingTasks.length > 0) {
    lines.push('');
    lines.push('المهام غير المكتملة:');
    lines.push('');
    pendingTasks.forEach((task) => {
      const trimmedNote = task.notes?.trim();
      const line = trimmedNote
        ? `- ${task.title} (ملاحظة: ${trimmedNote})`
        : `- ${task.title}`;
      lines.push(line);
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

  const trimmedNotes = additionalNotes.trim();
  if (trimmedNotes) {
    lines.push('');
    lines.push('ملاحظات إضافية:');
    lines.push(trimmedNotes);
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
