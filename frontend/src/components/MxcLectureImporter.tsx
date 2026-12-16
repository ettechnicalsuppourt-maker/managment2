import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import {
  AlertTriangle,
  Calendar,
  Check,
  CheckCircle2,
  Eye,
  FileImage,
  ImagePlus,
  Loader2,
  Pencil,
  Plus,
  RefreshCw,
  Send,
  Sparkles,
  Trash2,
  Upload,
  X,
} from 'lucide-react';
import { api, ApiError } from '../api/client';
import { useToast } from '../context/ToastContext';
import { cn, formatArabicTime } from '../lib/utils';
import { DailyClosureDashboard } from './DailyClosureDashboard';
import type {
  DailyClosureStatus,
  ExtractedLectureCard,
  ImportedLecture,
  MxcImportSummary,
  MxcScreenshotSummary,
} from '../types';

interface QueuedScreenshot {
  id: string;
  file: File;
  previewUrl: string;
}

interface ReviewRow extends ExtractedLectureCard {
  selected: boolean;
  isEditing: boolean;
  review_status: 'confirmed' | 'manually_edited' | 'manually_added';
}

interface MxcLectureImporterProps {
  shiftId: number;
  operationalDate: string;
  isAdmin: boolean;
  importedLectures: ImportedLecture[];
  refreshSignal?: number;
  onLecturesChanged: (lectures: ImportedLecture[]) => void;
  onProductionChanged?: () => void;
}

export function MxcLectureImporter({
  shiftId,
  operationalDate,
  isAdmin,
  importedLectures,
  refreshSignal = 0,
  onLecturesChanged,
  onProductionChanged,
}: MxcLectureImporterProps) {
  const { toast } = useToast();

  // Strict Daily Lecture Closure gate state
  const [closureStatus, setClosureStatus] = useState<DailyClosureStatus | null>(null);
  const [loadingClosure, setLoadingClosure] = useState(true);

  // Screenshot upload queue
  const [screenshots, setScreenshots] = useState<QueuedScreenshot[]>([]);
  const [fallbackDate, setFallbackDate] = useState<string>(operationalDate);
  const [isDragging, setIsDragging] = useState(false);
  const [lightboxImage, setLightboxImage] = useState<{ url: string; name: string } | null>(null);

  const fileInputRef = useRef<HTMLInputElement | null>(null);
  const replaceInputRef = useRef<HTMLInputElement | null>(null);
  const [replacingId, setReplacingId] = useState<string | null>(null);

  // Extraction state
  const [extracting, setExtracting] = useState(false);
  const [extractionMeta, setExtractionMeta] = useState<{
    detectedPageDate: string | null;
    screenshots: MxcScreenshotSummary[];
    totalDetectedCards: number;
    failedExtractions: number;
  } | null>(null);

  // Review table state
  const [reviewRows, setReviewRows] = useState<ReviewRow[]>([]);
  const [importing, setImporting] = useState(false);
  const [submittingQueue, setSubmittingQueue] = useState(false);
  const [importSummary, setImportSummary] = useState<MxcImportSummary | null>(null);
  const [deletingLectureId, setDeletingLectureId] = useState<number | null>(null);

  useEffect(() => {
    setFallbackDate(operationalDate);
  }, [operationalDate]);

  const fetchClosureStatus = useCallback(async () => {
    setLoadingClosure(true);
    try {
      const res = await api.getMxcClosureStatus(operationalDate, isAdmin ? shiftId : undefined);
      setClosureStatus(res.closure);
    } catch {
      // Keep previous closure state if transient error
    } finally {
      setLoadingClosure(false);
    }
  }, [operationalDate, isAdmin, shiftId]);

  useEffect(() => {
    void fetchClosureStatus();
  }, [fetchClosureStatus, refreshSignal]);

  const isImportLocked = closureStatus !== null && !closureStatus.can_import;

  // Clean up object URLs on unmount
  useEffect(() => {
    return () => {
      screenshots.forEach((s) => URL.revokeObjectURL(s.previewUrl));
    };
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  const addFilesToQueue = (files: FileList | File[]) => {
    if (isImportLocked) {
      toast(
        closureStatus?.blocking_reason ||
          'استيراد محاضرات يوم جديد محجوب حتى إغلاق 100% من محاضرات اليوم التشغيلي السابق.',
        'error'
      );
      return;
    }

    const validFiles = Array.from(files).filter((f) =>
      ['image/png', 'image/jpeg', 'image/webp'].includes(f.type) ||
      /\.(png|jpe?g|webp)$/i.test(f.name)
    );

    if (validFiles.length === 0) {
      toast('يرجى اختيار صور بصيغة PNG أو JPG أو WEBP فقط.', 'error');
      return;
    }

    const newItems: QueuedScreenshot[] = validFiles.map((file) => ({
      id: `${Date.now()}_${Math.random().toString(36).slice(2, 8)}`,
      file,
      previewUrl: URL.createObjectURL(file),
    }));

    setScreenshots((prev) => [...prev, ...newItems]);
  };

  const handleRemoveScreenshot = (id: string) => {
    setScreenshots((prev) => {
      const target = prev.find((item) => item.id === id);
      if (target) URL.revokeObjectURL(target.previewUrl);
      return prev.filter((item) => item.id !== id);
    });
  };

  const handleStartReplace = (id: string) => {
    setReplacingId(id);
    replaceInputRef.current?.click();
  };

  const handleReplaceFileChange = (files: FileList | null) => {
    if (!replacingId || !files || files.length === 0) return;
    const file = files[0];
    setScreenshots((prev) =>
      prev.map((item) => {
        if (item.id !== replacingId) return item;
        URL.revokeObjectURL(item.previewUrl);
        return {
          ...item,
          file,
          previewUrl: URL.createObjectURL(file),
        };
      })
    );
    setReplacingId(null);
  };

  const handleExtractLectures = async () => {
    if (isImportLocked) {
      toast(
        closureStatus?.blocking_reason ||
          'استيراد محاضرات يوم جديد محجوب حتى إغلاق 100% من محاضرات اليوم التشغيلي السابق.',
        'error'
      );
      return;
    }

    if (screenshots.length === 0) {
      toast('يرجى رفع لقطة شاشة واحدة على الأقل قبل الاستخراج.', 'error');
      return;
    }

    setExtracting(true);
    setImportSummary(null);

    try {
      const formData = new FormData();
      screenshots.forEach((item) => {
        formData.append('screenshots[]', item.file);
      });
      formData.append('operational_date', fallbackDate || operationalDate);
      if (isAdmin) {
        formData.append('shift_id', String(shiftId));
      }

      const res = await api.extractMxcScreenshots(formData);

      setExtractionMeta({
        detectedPageDate: res.detected_page_date,
        screenshots: res.screenshots,
        totalDetectedCards: res.summary.total_detected_cards,
        failedExtractions: res.summary.failed_extractions,
      });

      const rows: ReviewRow[] = res.cards.map((card) => ({
        ...card,
        // Pre-select non-duplicate cards; keep duplicates unchecked by default
        selected: !card.is_duplicate,
        isEditing: false,
        review_status: 'confirmed',
      }));

      setReviewRows(rows);

      if (rows.length > 0) {
        toast(
          `تم اكتشاف ${rows.length} محاضرة بنجاح. يرجى مراجعة الجدول قبل الاستيراد النهائي.`,
          'success'
        );
      } else {
        toast(
          'لم يتم اكتشاف كروت محاضرات في الصور المرفوعة. يمكنك إضافة المحاضرات يدوياً.',
          'info'
        );
      }
    } catch (err) {
      toast(
        err instanceof ApiError ? err.message : 'تعذر تحليل لقطات شاشة MXC.',
        'error'
      );
      if (err instanceof ApiError && err.status === 409) {
        void fetchClosureStatus();
      }
    } finally {
      setExtracting(false);
    }
  };

  // Review table selection & CRUD helpers
  const selectedRows = useMemo(() => reviewRows.filter((r) => r.selected), [reviewRows]);
  const allSelected = reviewRows.length > 0 && selectedRows.length === reviewRows.length;

  const handleToggleSelectAll = () => {
    const next = !allSelected;
    setReviewRows((prev) => prev.map((row) => ({ ...row, selected: next })));
  };

  const handleToggleRowSelect = (tempId: string) => {
    setReviewRows((prev) =>
      prev.map((row) => (row.temp_id === tempId ? { ...row, selected: !row.selected } : row))
    );
  };

  const handleToggleRowEdit = (tempId: string) => {
    setReviewRows((prev) =>
      prev.map((row) => (row.temp_id === tempId ? { ...row, isEditing: !row.isEditing } : row))
    );
  };

  const handleUpdateField = (
    tempId: string,
    field: keyof ExtractedLectureCard,
    value: string | number | null
  ) => {
    setReviewRows((prev) =>
      prev.map((row) => {
        if (row.temp_id !== tempId) return row;
        const nextUncertain = row.uncertain_fields.filter((f) => f !== field);
        return {
          ...row,
          [field]: value,
          uncertain_fields: nextUncertain,
          needs_review: nextUncertain.length > 0,
          review_status: row.review_status === 'manually_added' ? 'manually_added' : 'manually_edited',
        };
      })
    );
  };

  const handleDeleteReviewRow = (tempId: string) => {
    setReviewRows((prev) => prev.filter((row) => row.temp_id !== tempId));
  };

  const handleManualAddRow = () => {
    const newRow: ReviewRow = {
      temp_id: `manual_${Date.now()}_${Math.random().toString(36).slice(2, 6)}`,
      course_name: '',
      course_identifier: '',
      badge_number: null,
      lecture_number: '',
      instructor_name: '',
      delivery_mode: 'Online',
      start_time: '',
      end_time: '',
      session_status: 'مباشرة',
      lecture_date: extractionMeta?.detectedPageDate || fallbackDate || operationalDate,
      source_image: 'إضافة يدوية',
      screenshot_upload_id: null,
      confidence_score: 100,
      uncertain_fields: [],
      needs_review: false,
      is_duplicate: false,
      duplicate_reason: null,
      selected: true,
      isEditing: true,
      review_status: 'manually_added',
    };
    setReviewRows((prev) => [newRow, ...prev]);
  };

  const handleImportSelected = async (submitToProduction = false) => {
    if (isImportLocked) {
      toast(
        closureStatus?.blocking_reason ||
          'استيراد محاضرات يوم جديد محجوب حتى إغلاق 100% من محاضرات اليوم التشغيلي السابق.',
        'error'
      );
      return;
    }

    if (selectedRows.length === 0) {
      toast('يرجى تحديد محاضرة واحدة على الأقل للاستيراد.', 'error');
      return;
    }

    const missingCourse = selectedRows.find((r) => !r.course_name.trim());
    if (missingCourse) {
      toast('يرجى إدخال اسم الكورس لجميع المحاضرات المحددة قبل الاستيراد.', 'error');
      return;
    }

    setImporting(true);
    try {
      const res = await api.importMxcLectures({
        operational_date: operationalDate,
        shift_id: isAdmin ? shiftId : undefined,
        total_detected_cards: extractionMeta?.totalDetectedCards ?? reviewRows.length,
        failed_extractions: extractionMeta?.failedExtractions ?? 0,
        submit_to_production: submitToProduction,
        lectures: selectedRows.map((row) => ({
          course_name: row.course_name.trim(),
          course_identifier: row.course_identifier.trim(),
          badge_number: row.badge_number,
          lecture_number: row.lecture_number.trim(),
          instructor_name: row.instructor_name.trim(),
          delivery_mode: row.delivery_mode.trim(),
          start_time: row.start_time.trim(),
          end_time: row.end_time.trim(),
          session_status: row.session_status.trim(),
          lecture_date: row.lecture_date || fallbackDate || operationalDate,
          source_image: row.source_image,
          screenshot_upload_id: row.screenshot_upload_id,
          confidence_score: row.confidence_score,
          uncertain_fields: row.uncertain_fields,
          review_status: row.review_status,
          needs_review: row.needs_review,
        })),
      });

      setImportSummary(res.summary);
      // Merge newly imported lectures into dashboard state so report preview updates immediately
      if (res.imported_lectures.length > 0) {
        onLecturesChanged([...importedLectures, ...res.imported_lectures]);
      }
      if (submitToProduction && onProductionChanged) {
        onProductionChanged();
      }

      // Remove imported rows from staging review table
      const importedTempIds = new Set(selectedRows.map((r) => r.temp_id));
      setReviewRows((prev) => prev.filter((r) => !importedTempIds.has(r.temp_id)));

      toast(res.message, 'success');
    } catch (err) {
      toast(
        err instanceof ApiError ? err.message : 'تعذر حفظ المحاضرات المحددة في قاعدة البيانات.',
        'error'
      );
      if (err instanceof ApiError && err.status === 409) {
        void fetchClosureStatus();
      }
    } finally {
      setImporting(false);
    }
  };

  const unsubmittedLectures = useMemo(
    () => importedLectures.filter((l) => !l.production_id),
    [importedLectures]
  );

  const handleSubmitExistingToProduction = async () => {
    if (unsubmittedLectures.length === 0) return;
    setSubmittingQueue(true);
    try {
      const res = await api.submitToProductionQueue({
        lecture_ids: unsubmittedLectures.map((l) => l.id),
        shift_id: isAdmin ? shiftId : undefined,
      });
      const submittedMap = new Map(res.items.map((item) => [item.lecture_id, item]));
      onLecturesChanged(
        importedLectures.map((l) => {
          const prod = submittedMap.get(l.id);
          return prod ? { ...l, production_id: prod.id, production_status: prod.status } : l;
        })
      );
      if (onProductionChanged) {
        onProductionChanged();
      }
      toast(res.message, 'success');
    } catch (err) {
      toast(
        err instanceof ApiError ? err.message : 'تعذر إرسال المحاضرات إلى قائمة الإنتاج.',
        'error'
      );
    } finally {
      setSubmittingQueue(false);
    }
  };

  const handleDeleteImportedLecture = async (lectureId: number) => {
    setDeletingLectureId(lectureId);
    try {
      await api.deleteMxcLecture(lectureId);
      onLecturesChanged(importedLectures.filter((l) => l.id !== lectureId));
      toast('تم حذف المحاضرة من سجل اليوم.', 'success');
    } catch (err) {
      toast(err instanceof ApiError ? err.message : 'تعذر حذف المحاضرة.', 'error');
    } finally {
      setDeletingLectureId(null);
    }
  };

  const isFieldUncertain = (row: ReviewRow, field: string) =>
    row.uncertain_fields.includes(field);

  const badgeColorClass = (row: { badge_number: number | null; lecture_number: string }) => {
    if (row.lecture_number.includes('أول') || row.lecture_number.includes('اول') || row.badge_number === 1) {
      return 'bg-emerald-600 text-white';
    }
    if (row.lecture_number.includes('آخر') || row.lecture_number.includes('اخر')) {
      return 'bg-red-600 text-white';
    }
    return 'bg-amber-400 text-slate-900';
  };

  return (
    <section className="rounded-2xl border border-slate-200 bg-white shadow-xs">
      {/* Header */}
      <div className="flex flex-wrap items-center justify-between gap-3 rounded-t-2xl border-b border-slate-200 bg-gradient-to-l from-navy-900 to-navy-800 px-5 py-4 text-white">
        <div className="flex items-center gap-3">
          <div className="flex h-10 w-10 items-center justify-center rounded-xl bg-white/10 text-sky-300">
            <FileImage className="h-5 w-5" />
          </div>
          <div>
            <h2 className="text-base font-extrabold">
              استيراد المحاضرات من لقطات شاشة MXC Server
            </h2>
            <p className="text-xs text-blue-200">
              Import Lectures from MXC Screenshot — ارفع لقطة شاشة أو أكثر لاستخراج المحاضرات ومراجعتها قبل الحفظ
            </p>
          </div>
        </div>

        <div className="flex items-center gap-2">
          <span className="inline-flex items-center gap-1.5 rounded-full bg-white/15 px-3 py-1 text-xs font-bold text-white">
            <CheckCircle2 className="h-3.5 w-3.5 text-emerald-300" />
            <span>المحاضرات المستوردة اليوم: {importedLectures.length}</span>
          </span>
        </div>
      </div>

      <div className="space-y-5 p-5">
        {/* Strict Daily Lecture Closure Dashboard & Gate */}
        <DailyClosureDashboard
          closure={closureStatus}
          loading={loadingClosure}
          shiftId={shiftId}
          onRefresh={() => void fetchClosureStatus()}
          onLectureUpdated={() => {
            void fetchClosureStatus();
            onProductionChanged?.();
          }}
        />

        {/* Upload Controls + Operational Date Fallback */}
        <div className={cn('grid gap-4 lg:grid-cols-12', isImportLocked && 'pointer-events-none opacity-55 select-none')}>
          <div
            onDragOver={(e) => {
              e.preventDefault();
              setIsDragging(true);
            }}
            onDragLeave={() => setIsDragging(false)}
            onDrop={(e) => {
              e.preventDefault();
              setIsDragging(false);
              if (e.dataTransfer.files?.length) {
                addFilesToQueue(e.dataTransfer.files);
              }
            }}
            className={cn(
              'flex flex-col items-center justify-center rounded-2xl border-2 border-dashed p-6 text-center transition lg:col-span-8',
              isDragging
                ? 'border-navy-700 bg-navy-50/60'
                : 'border-slate-300 bg-slate-50/70 hover:border-navy-600'
            )}
          >
            <input
              ref={fileInputRef}
              type="file"
              accept="image/png,image/jpeg,image/webp"
              multiple
              className="hidden"
              onChange={(e) => {
                if (e.target.files?.length) {
                  addFilesToQueue(e.target.files);
                  e.target.value = '';
                }
              }}
            />
            <input
              ref={replaceInputRef}
              type="file"
              accept="image/png,image/jpeg,image/webp"
              className="hidden"
              onChange={(e) => {
                handleReplaceFileChange(e.target.files);
                e.target.value = '';
              }}
            />

            <div className="mb-2 flex h-12 w-12 items-center justify-center rounded-2xl bg-navy-100 text-navy-900">
              <ImagePlus className="h-6 w-6" />
            </div>
            <p className="text-sm font-bold text-slate-800">
              اسحب وأفلت لقطات شاشة لوحة محاضرات MXC هنا
            </p>
            <p className="mt-1 text-xs text-slate-500">
              يدعم رفع صورة واحدة أو عدة صور (PNG, JPG, WEBP) مع اكتشاف تلقائي للكروت ومنع التكرار
            </p>

            <div className="mt-4 flex flex-wrap items-center justify-center gap-2.5">
              <button
                type="button"
                disabled={isImportLocked}
                onClick={() => fileInputRef.current?.click()}
                className="inline-flex items-center gap-2 rounded-xl border border-navy-800 bg-white px-4 py-2 text-xs font-bold text-navy-900 shadow-xs transition hover:bg-navy-50 disabled:cursor-not-allowed disabled:opacity-50"
              >
                <Upload className="h-4 w-4" />
                <span>رفع لقطة شاشة (Upload Screenshot)</span>
              </button>

              <button
                type="button"
                disabled={isImportLocked || extracting || screenshots.length === 0}
                onClick={() => void handleExtractLectures()}
                className="inline-flex items-center gap-2 rounded-xl bg-navy-900 px-5 py-2 text-xs font-bold text-white shadow-xs transition hover:bg-navy-800 disabled:cursor-not-allowed disabled:opacity-50"
              >
                {extracting ? (
                  <Loader2 className="h-4 w-4 animate-spin" />
                ) : (
                  <Sparkles className="h-4 w-4 text-sky-300" />
                )}
                <span>
                  {extracting
                    ? 'جاري استخراج المحاضرات...'
                    : `استخراج المحاضرات (Extract Lectures)${screenshots.length > 0 ? ` (${screenshots.length})` : ''}`}
                </span>
              </button>
            </div>
          </div>

          {/* Operational Lecture Date Fallback & Info */}
          <div className="flex flex-col justify-between rounded-2xl border border-slate-200 bg-slate-50 p-4 lg:col-span-4">
            <div className="space-y-2">
              <label
                htmlFor="mxc-fallback-date"
                className="flex items-center gap-1.5 text-xs font-bold text-navy-900"
              >
                <Calendar className="h-4 w-4 text-navy-700" />
                <span>تاريخ المحاضرات الاحتياطي (Operational Lecture Date)</span>
              </label>
              <input
                id="mxc-fallback-date"
                type="date"
                value={fallbackDate}
                onChange={(e) => setFallbackDate(e.target.value)}
                className="w-full rounded-xl border border-slate-300 bg-white px-3 py-2 text-sm font-bold text-navy-900 outline-none focus:border-navy-700"
              />
              <p className="text-[11px] leading-5 text-slate-500">
                يتم استخراج التاريخ تلقائياً من أعلى صفحة MXC، ويُستخدم هذا التاريخ فقط في حال تعذر قراءة التاريخ من الصورة.
              </p>
            </div>

            <div className="mt-3 rounded-xl border border-amber-200 bg-amber-50/80 px-3 py-2 text-[11px] font-medium text-amber-900">
              لا يتم حفظ أي محاضرة تلقائياً؛ يجب مراجعة الجدول المستخرج والضغط على «استيراد المحدد».
            </div>
          </div>
        </div>

        {/* Uploaded Screenshot Previews */}
        {screenshots.length > 0 && (
          <div className="space-y-2">
            <div className="flex items-center justify-between">
              <h3 className="text-xs font-bold text-slate-700">
                لقطات الشاشة الجاهزة للتحليل ({screenshots.length})
              </h3>
              <button
                type="button"
                onClick={() => {
                  screenshots.forEach((s) => URL.revokeObjectURL(s.previewUrl));
                  setScreenshots([]);
                }}
                className="text-xs font-semibold text-red-600 hover:underline"
              >
                مسح الكل
              </button>
            </div>

            <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
              {screenshots.map((shot) => (
                <div
                  key={shot.id}
                  className="group relative overflow-hidden rounded-xl border border-slate-200 bg-white shadow-xs"
                >
                  <div className="relative h-28 bg-slate-100">
                    <img
                      src={shot.previewUrl}
                      alt={shot.file.name}
                      className="h-full w-full object-cover"
                    />
                    <div className="absolute inset-0 flex items-center justify-center gap-1.5 bg-slate-900/50 opacity-100 transition sm:opacity-0 sm:group-hover:opacity-100">
                      <button
                        type="button"
                        onClick={() =>
                          setLightboxImage({ url: shot.previewUrl, name: shot.file.name })
                        }
                        className="rounded-lg bg-white/95 p-1.5 text-slate-800 hover:bg-white"
                        title="معاينة الصورة بالحجم الكامل"
                      >
                        <Eye className="h-4 w-4" />
                      </button>
                      <button
                        type="button"
                        onClick={() => handleStartReplace(shot.id)}
                        className="rounded-lg bg-white/95 p-1.5 text-navy-900 hover:bg-white"
                        title="استبدال الصورة"
                      >
                        <RefreshCw className="h-4 w-4" />
                      </button>
                      <button
                        type="button"
                        onClick={() => handleRemoveScreenshot(shot.id)}
                        className="rounded-lg bg-red-600 p-1.5 text-white hover:bg-red-700"
                        title="حذف الصورة"
                      >
                        <Trash2 className="h-4 w-4" />
                      </button>
                    </div>
                  </div>
                  <div className="flex items-center justify-between gap-2 px-2.5 py-2">
                    <span className="truncate text-[11px] font-semibold text-slate-700" dir="ltr">
                      {shot.file.name}
                    </span>
                    <span className="shrink-0 text-[10px] text-slate-400">
                      {(shot.file.size / 1024).toFixed(0)} KB
                    </span>
                  </div>
                </div>
              ))}
            </div>
          </div>
        )}

        {/* Import Summary Banner */}
        {importSummary && (
          <div className="rounded-2xl border border-emerald-200 bg-emerald-50/70 p-4">
            <div className="mb-3 flex items-center justify-between">
              <div className="flex items-center gap-2">
                <CheckCircle2 className="h-5 w-5 text-emerald-700" />
                <h3 className="text-sm font-extrabold text-emerald-950">
                  ملخص عملية الاستيراد (Import Summary)
                </h3>
              </div>
              <button
                type="button"
                onClick={() => setImportSummary(null)}
                className="rounded-lg p-1 text-emerald-700 hover:bg-emerald-100"
              >
                <X className="h-4 w-4" />
              </button>
            </div>
            <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-5">
              <div className="rounded-xl bg-white p-3 shadow-xs">
                <p className="text-[11px] font-semibold text-slate-500">إجمالي الكروت المكتشفة</p>
                <p className="mt-1 text-xl font-extrabold text-navy-900">
                  {importSummary.total_detected_cards}
                </p>
              </div>
              <div className="rounded-xl bg-white p-3 shadow-xs">
                <p className="text-[11px] font-semibold text-slate-500">تم استيرادها بنجاح</p>
                <p className="mt-1 text-xl font-extrabold text-emerald-700">
                  {importSummary.successfully_imported}
                </p>
              </div>
              <div className="rounded-xl bg-white p-3 shadow-xs">
                <p className="text-[11px] font-semibold text-slate-500">محاضرات مكررة</p>
                <p className="mt-1 text-xl font-extrabold text-amber-600">
                  {importSummary.duplicate_lectures}
                </p>
              </div>
              <div className="rounded-xl bg-white p-3 shadow-xs">
                <p className="text-[11px] font-semibold text-slate-500">تحتاج مراجعة يدوية</p>
                <p className="mt-1 text-xl font-extrabold text-orange-600">
                  {importSummary.requiring_manual_review}
                </p>
              </div>
              <div className="rounded-xl bg-white p-3 shadow-xs">
                <p className="text-[11px] font-semibold text-slate-500">عمليات استخراج فاشلة</p>
                <p className="mt-1 text-xl font-extrabold text-red-600">
                  {importSummary.failed_extractions}
                </p>
              </div>
            </div>
          </div>
        )}

        {/* Extraction Review Screen */}
        {(reviewRows.length > 0 || extractionMeta !== null) && (
          <div className="space-y-3 rounded-2xl border border-slate-200 bg-slate-50/60 p-4">
            <div className="flex flex-wrap items-center justify-between gap-3">
              <div>
                <h3 className="text-sm font-extrabold text-navy-900">
                  شاشة مراجعة المحاضرات المستخرجة (Extraction Review)
                </h3>
                <p className="text-xs text-slate-500">
                  راجع الكروت وعدّل أي حقل مظلل بالأصفر قبل التأكيد والحفظ.
                  {extractionMeta?.detectedPageDate && (
                    <span className="mr-2 font-bold text-navy-800">
                      • تاريخ الصفحة المكتشف: {extractionMeta.detectedPageDate}
                    </span>
                  )}
                </p>
              </div>

              <div className="flex flex-wrap items-center gap-2">
                <button
                  type="button"
                  onClick={handleToggleSelectAll}
                  className="inline-flex items-center gap-1.5 rounded-xl border border-slate-300 bg-white px-3 py-2 text-xs font-bold text-slate-700 hover:bg-slate-100"
                >
                  <Check className="h-3.5 w-3.5" />
                  <span>{allSelected ? 'إلغاء تحديد الكل' : 'تحديد الكل (Select All)'}</span>
                </button>

                <button
                  type="button"
                  onClick={handleManualAddRow}
                  className="inline-flex items-center gap-1.5 rounded-xl border border-navy-800 bg-white px-3 py-2 text-xs font-bold text-navy-900 hover:bg-navy-50"
                >
                  <Plus className="h-3.5 w-3.5" />
                  <span>إضافة يدوية (Manual Add)</span>
                </button>

                <button
                  type="button"
                  disabled={importing || selectedRows.length === 0}
                  onClick={() => void handleImportSelected(false)}
                  className="inline-flex items-center gap-1.5 rounded-xl border border-emerald-700 bg-white px-3.5 py-2 text-xs font-bold text-emerald-800 shadow-xs transition hover:bg-emerald-50 disabled:opacity-50"
                >
                  {importing ? (
                    <Loader2 className="h-3.5 w-3.5 animate-spin" />
                  ) : (
                    <CheckCircle2 className="h-3.5 w-3.5" />
                  )}
                  <span>استيراد المحدد ({selectedRows.length})</span>
                </button>

                <button
                  type="button"
                  disabled={importing || selectedRows.length === 0}
                  onClick={() => void handleImportSelected(true)}
                  className="inline-flex items-center gap-1.5 rounded-xl bg-emerald-600 px-4 py-2 text-xs font-bold text-white shadow-xs transition hover:bg-emerald-700 disabled:opacity-50"
                >
                  {importing ? (
                    <Loader2 className="h-3.5 w-3.5 animate-spin" />
                  ) : (
                    <Send className="h-3.5 w-3.5" />
                  )}
                  <span>تأكيد وإرسال لقائمة الإنتاج – Submit to Production Queue ({selectedRows.length})</span>
                </button>
              </div>
            </div>

            {reviewRows.length === 0 ? (
              <div className="rounded-xl border border-slate-200 bg-white p-6 text-center text-xs text-slate-500">
                لا توجد صفوف قيد المراجعة حالياً. يمكنك رفع لقطة شاشة جديدة أو الضغط على «إضافة يدوية».
              </div>
            ) : (
              <div className="overflow-x-auto rounded-xl border border-slate-200 bg-white">
                <table className="min-w-[1150px] w-full text-right text-xs">
                  <thead className="border-b border-slate-200 bg-slate-100 text-[11px] font-bold text-slate-700">
                    <tr>
                      <th className="px-2.5 py-3 text-center">
                        <input
                          type="checkbox"
                          checked={allSelected}
                          onChange={handleToggleSelectAll}
                          aria-label="تحديد جميع المحاضرات"
                          className="h-4 w-4 rounded border-slate-300 text-navy-900"
                        />
                      </th>
                      <th className="px-2.5 py-3">Course Name</th>
                      <th className="px-2.5 py-3">Course ID</th>
                      <th className="px-2.5 py-3 text-center">Badge #</th>
                      <th className="px-2.5 py-3">Lecture Number</th>
                      <th className="px-2.5 py-3">Instructor</th>
                      <th className="px-2.5 py-3">Date</th>
                      <th className="px-2.5 py-3">Start Time</th>
                      <th className="px-2.5 py-3">End Time</th>
                      <th className="px-2.5 py-3">Delivery Mode</th>
                      <th className="px-2.5 py-3">Status</th>
                      <th className="px-2.5 py-3 text-center">Confidence</th>
                      <th className="px-2.5 py-3 text-center">إجراءات</th>
                    </tr>
                  </thead>
                  <tbody className="divide-y divide-slate-100">
                    {reviewRows.map((row) => (
                      <tr
                        key={row.temp_id}
                        className={cn(
                          'transition',
                          row.is_duplicate
                            ? 'bg-red-50/40'
                            : row.needs_review
                            ? 'bg-amber-50/40'
                            : 'hover:bg-slate-50/80'
                        )}
                      >
                        <td className="px-2.5 py-2.5 text-center">
                          <input
                            type="checkbox"
                            checked={row.selected}
                            onChange={() => handleToggleRowSelect(row.temp_id)}
                            className="h-4 w-4 rounded border-slate-300 text-navy-900"
                          />
                        </td>

                        {/* Course Name */}
                        <td className="px-2 py-2">
                          <input
                            type="text"
                            dir="ltr"
                            value={row.course_name}
                            onChange={(e) =>
                              handleUpdateField(row.temp_id, 'course_name', e.target.value)
                            }
                            placeholder="Course Name"
                            className={cn(
                              'w-44 rounded-lg border px-2 py-1 text-left text-xs font-bold outline-none focus:border-navy-700',
                              isFieldUncertain(row, 'course_name')
                                ? 'border-amber-400 bg-amber-50 text-amber-950'
                                : row.isEditing
                                ? 'border-navy-400 bg-white'
                                : 'border-transparent bg-transparent hover:border-slate-300'
                            )}
                          />
                          {row.is_duplicate && (
                            <span className="mt-0.5 inline-block rounded bg-red-100 px-1.5 py-0.5 text-[10px] font-bold text-red-700">
                              {row.duplicate_reason === 'already_imported'
                                ? 'مستورد مسبقاً'
                                : 'مكرر في الدفعة'}
                            </span>
                          )}
                        </td>

                        {/* Course ID */}
                        <td className="px-2 py-2">
                          <input
                            type="text"
                            dir="ltr"
                            value={row.course_identifier}
                            onChange={(e) =>
                              handleUpdateField(row.temp_id, 'course_identifier', e.target.value)
                            }
                            placeholder="ID"
                            className={cn(
                              'w-16 rounded-lg border px-2 py-1 text-center text-xs font-semibold outline-none focus:border-navy-700',
                              isFieldUncertain(row, 'course_identifier')
                                ? 'border-amber-400 bg-amber-50'
                                : row.isEditing
                                ? 'border-navy-400 bg-white'
                                : 'border-transparent bg-transparent hover:border-slate-300'
                            )}
                          />
                        </td>

                        {/* Badge Number */}
                        <td className="px-2 py-2 text-center">
                          <div className="inline-flex items-center gap-1.5">
                            {row.badge_number !== null && (
                              <span
                                className={cn(
                                  'inline-flex h-6 w-6 items-center justify-center rounded-full text-[11px] font-extrabold',
                                  badgeColorClass(row)
                                )}
                              >
                                {row.badge_number}
                              </span>
                            )}
                            <input
                              type="number"
                              min={0}
                              max={999}
                              value={row.badge_number ?? ''}
                              onChange={(e) =>
                                handleUpdateField(
                                  row.temp_id,
                                  'badge_number',
                                  e.target.value === '' ? null : Number(e.target.value)
                                )
                              }
                              className={cn(
                                'w-12 rounded-lg border px-1.5 py-1 text-center text-xs outline-none focus:border-navy-700',
                                isFieldUncertain(row, 'badge_number')
                                  ? 'border-amber-400 bg-amber-50'
                                  : row.isEditing
                                  ? 'border-navy-400 bg-white'
                                  : 'border-transparent bg-transparent hover:border-slate-300'
                              )}
                            />
                          </div>
                        </td>

                        {/* Lecture Number */}
                        <td className="px-2 py-2">
                          <input
                            type="text"
                            value={row.lecture_number}
                            onChange={(e) =>
                              handleUpdateField(row.temp_id, 'lecture_number', e.target.value)
                            }
                            placeholder="محاضرة رقم ..."
                            className={cn(
                              'w-28 rounded-lg border px-2 py-1 text-xs font-semibold outline-none focus:border-navy-700',
                              isFieldUncertain(row, 'lecture_number')
                                ? 'border-amber-400 bg-amber-50'
                                : row.isEditing
                                ? 'border-navy-400 bg-white'
                                : 'border-transparent bg-transparent hover:border-slate-300'
                            )}
                          />
                        </td>

                        {/* Instructor */}
                        <td className="px-2 py-2">
                          <input
                            type="text"
                            dir="auto"
                            value={row.instructor_name}
                            onChange={(e) =>
                              handleUpdateField(row.temp_id, 'instructor_name', e.target.value)
                            }
                            placeholder="اسم المحاضر"
                            className={cn(
                              'w-36 rounded-lg border px-2 py-1 text-xs font-semibold outline-none focus:border-navy-700',
                              isFieldUncertain(row, 'instructor_name')
                                ? 'border-amber-400 bg-amber-50'
                                : row.isEditing
                                ? 'border-navy-400 bg-white'
                                : 'border-transparent bg-transparent hover:border-slate-300'
                            )}
                          />
                        </td>

                        {/* Date */}
                        <td className="px-2 py-2">
                          <input
                            type="date"
                            value={row.lecture_date}
                            onChange={(e) =>
                              handleUpdateField(row.temp_id, 'lecture_date', e.target.value)
                            }
                            className={cn(
                              'rounded-lg border px-2 py-1 text-xs outline-none focus:border-navy-700',
                              isFieldUncertain(row, 'lecture_date')
                                ? 'border-amber-400 bg-amber-50'
                                : row.isEditing
                                ? 'border-navy-400 bg-white'
                                : 'border-transparent bg-transparent hover:border-slate-300'
                            )}
                          />
                        </td>

                        {/* Start Time */}
                        <td className="px-2 py-2">
                          <input
                            type="text"
                            dir="ltr"
                            value={row.start_time}
                            onChange={(e) =>
                              handleUpdateField(row.temp_id, 'start_time', e.target.value)
                            }
                            placeholder="06:00 PM"
                            className={cn(
                              'w-20 rounded-lg border px-1.5 py-1 text-center text-xs outline-none focus:border-navy-700',
                              isFieldUncertain(row, 'start_time')
                                ? 'border-amber-400 bg-amber-50'
                                : row.isEditing
                                ? 'border-navy-400 bg-white'
                                : 'border-transparent bg-transparent hover:border-slate-300'
                            )}
                          />
                        </td>

                        {/* End Time */}
                        <td className="px-2 py-2">
                          <input
                            type="text"
                            dir="ltr"
                            value={row.end_time}
                            onChange={(e) =>
                              handleUpdateField(row.temp_id, 'end_time', e.target.value)
                            }
                            placeholder="09:00 PM"
                            className={cn(
                              'w-20 rounded-lg border px-1.5 py-1 text-center text-xs outline-none focus:border-navy-700',
                              isFieldUncertain(row, 'end_time')
                                ? 'border-amber-400 bg-amber-50'
                                : row.isEditing
                                ? 'border-navy-400 bg-white'
                                : 'border-transparent bg-transparent hover:border-slate-300'
                            )}
                          />
                        </td>

                        {/* Delivery Mode */}
                        <td className="px-2 py-2">
                          <input
                            type="text"
                            dir="ltr"
                            value={row.delivery_mode}
                            onChange={(e) =>
                              handleUpdateField(row.temp_id, 'delivery_mode', e.target.value)
                            }
                            placeholder="Online"
                            className={cn(
                              'w-16 rounded-lg border px-1.5 py-1 text-center text-xs outline-none focus:border-navy-700',
                              row.isEditing
                                ? 'border-navy-400 bg-white'
                                : 'border-transparent bg-transparent hover:border-slate-300'
                            )}
                          />
                        </td>

                        {/* Session Status */}
                        <td className="px-2 py-2">
                          <input
                            type="text"
                            value={row.session_status}
                            onChange={(e) =>
                              handleUpdateField(row.temp_id, 'session_status', e.target.value)
                            }
                            placeholder="مباشرة"
                            className={cn(
                              'w-16 rounded-lg border px-1.5 py-1 text-center text-xs outline-none focus:border-navy-700',
                              row.isEditing
                                ? 'border-navy-400 bg-white'
                                : 'border-transparent bg-transparent hover:border-slate-300'
                            )}
                          />
                        </td>

                        {/* Confidence Score */}
                        <td className="px-2 py-2 text-center">
                          <span
                            className={cn(
                              'inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-[11px] font-bold',
                              row.confidence_score >= 85
                                ? 'bg-emerald-100 text-emerald-800'
                                : row.confidence_score >= 65
                                ? 'bg-amber-100 text-amber-800'
                                : 'bg-red-100 text-red-800'
                            )}
                            title={
                              row.uncertain_fields.length > 0
                                ? `حقول تحتاج مراجعة: ${row.uncertain_fields.join(', ')}`
                                : 'دقة عالية'
                            }
                          >
                            {row.needs_review && <AlertTriangle className="h-3 w-3" />}
                            <span>{Math.round(row.confidence_score)}%</span>
                          </span>
                        </td>

                        {/* Row Actions: Edit & Delete */}
                        <td className="px-2 py-2 text-center">
                          <div className="inline-flex items-center gap-1">
                            <button
                              type="button"
                              onClick={() => handleToggleRowEdit(row.temp_id)}
                              className={cn(
                                'rounded-lg p-1.5 transition',
                                row.isEditing
                                  ? 'bg-navy-900 text-white'
                                  : 'text-slate-500 hover:bg-slate-100 hover:text-navy-900'
                              )}
                              title="تعديل الصف"
                            >
                              <Pencil className="h-3.5 w-3.5" />
                            </button>
                            <button
                              type="button"
                              onClick={() => handleDeleteReviewRow(row.temp_id)}
                              className="rounded-lg p-1.5 text-slate-500 transition hover:bg-red-50 hover:text-red-600"
                              title="حذف الصف"
                            >
                              <Trash2 className="h-3.5 w-3.5" />
                            </button>
                          </div>
                        </td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
            )}
          </div>
        )}

        {/* Confirmed Imported Lectures for Operational Date */}
        {importedLectures.length > 0 && (
          <div className="space-y-2.5">
            <div className="flex flex-wrap items-center justify-between gap-2">
              <h3 className="text-xs font-extrabold text-navy-900">
                المحاضرات المؤكدة والمضافة لتقرير الشيفت الليلي ({importedLectures.length})
              </h3>
              <div className="flex items-center gap-2">
                {unsubmittedLectures.length > 0 ? (
                  <button
                    type="button"
                    disabled={submittingQueue}
                    onClick={() => void handleSubmitExistingToProduction()}
                    className="inline-flex items-center gap-1.5 rounded-xl bg-navy-900 px-3.5 py-1.5 text-xs font-bold text-white shadow-xs transition hover:bg-navy-800 disabled:opacity-50"
                  >
                    {submittingQueue ? (
                      <Loader2 className="h-3.5 w-3.5 animate-spin" />
                    ) : (
                      <Send className="h-3.5 w-3.5 text-sky-300" />
                    )}
                    <span>
                      إرسال إلى قائمة الإنتاج – Submit to Production Queue ({unsubmittedLectures.length})
                    </span>
                  </button>
                ) : (
                  <span className="inline-flex items-center gap-1 rounded-full bg-emerald-50 px-2.5 py-1 text-[11px] font-bold text-emerald-700 ring-1 ring-emerald-200">
                    <CheckCircle2 className="h-3.5 w-3.5" />
                    <span>جميع المحاضرات مرسلة لقائمة الإنتاج المشتركة</span>
                  </span>
                )}
              </div>
            </div>

            <div className="grid gap-2.5 sm:grid-cols-2 lg:grid-cols-3">
              {importedLectures.map((lecture) => (
                <div
                  key={lecture.id}
                  className="flex items-start justify-between gap-2.5 rounded-xl border border-slate-200 bg-slate-50/70 p-3"
                >
                  <div className="min-w-0 flex-1 space-y-1">
                    <div className="flex items-center gap-2">
                      {lecture.badge_number !== null && (
                        <span
                          className={cn(
                            'inline-flex h-5 w-5 shrink-0 items-center justify-center rounded-full text-[10px] font-extrabold',
                            badgeColorClass(lecture)
                          )}
                        >
                          {lecture.badge_number}
                        </span>
                      )}
                      <span className="truncate text-xs font-extrabold text-navy-900" dir="ltr">
                        {lecture.display_course_title || lecture.course_name}
                      </span>
                    </div>
                    <p className="text-[11px] font-semibold text-slate-700">
                      {lecture.instructor_name || '—'} • {lecture.lecture_number || '—'}
                    </p>
                    <p className="text-[10px] text-slate-500">
                      {lecture.start_time && lecture.end_time
                        ? `${lecture.start_time} – ${lecture.end_time}`
                        : 'بدون وقت محدد'}
                      {lecture.delivery_mode ? ` • ${lecture.delivery_mode}` : ''}
                      {lecture.imported_at ? ` • ${formatArabicTime(lecture.imported_at)}` : ''}
                    </p>
                  </div>

                  <button
                    type="button"
                    disabled={deletingLectureId === lecture.id}
                    onClick={() => void handleDeleteImportedLecture(lecture.id)}
                    className="rounded-lg p-1 text-slate-400 hover:bg-red-50 hover:text-red-600 disabled:opacity-50"
                    title="حذف المحاضرة"
                  >
                    {deletingLectureId === lecture.id ? (
                      <Loader2 className="h-3.5 w-3.5 animate-spin" />
                    ) : (
                      <Trash2 className="h-3.5 w-3.5" />
                    )}
                  </button>
                </div>
              ))}
            </div>
          </div>
        )}
      </div>

      {/* Screenshot Full-Size Preview Lightbox */}
      {lightboxImage && (
        <div
          className="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/75 p-4"
          onClick={() => setLightboxImage(null)}
        >
          <div
            className="max-h-[90vh] max-w-5xl overflow-hidden rounded-2xl bg-white shadow-2xl"
            onClick={(e) => e.stopPropagation()}
          >
            <div className="flex items-center justify-between border-b border-slate-200 px-4 py-3">
              <span className="text-xs font-bold text-slate-800" dir="ltr">
                {lightboxImage.name}
              </span>
              <button
                type="button"
                onClick={() => setLightboxImage(null)}
                className="rounded-lg p-1 text-slate-500 hover:bg-slate-100"
              >
                <X className="h-4 w-4" />
              </button>
            </div>
            <div className="max-h-[80vh] overflow-auto bg-slate-100 p-2">
              <img
                src={lightboxImage.url}
                alt={lightboxImage.name}
                className="mx-auto max-w-full rounded-lg"
              />
            </div>
          </div>
        </div>
      )}
    </section>
  );
}
