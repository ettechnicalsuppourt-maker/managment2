<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Lecture;
use App\Models\MxcScreenshotUpload;
use App\Models\Shift;
use App\Services\Mxc\MxcLecturePostProcessor;
use App\Services\Mxc\MxcVisionExtractionService;
use App\Services\OperationalDateService;
use App\Services\Production\DailyClosureService;
use App\Services\Production\LectureProductionService;
use App\Services\ShiftLockService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

class MxcLectureController extends Controller
{
    public function __construct(
        private readonly OperationalDateService $operationalDateService,
        private readonly MxcVisionExtractionService $visionExtractor,
        private readonly MxcLecturePostProcessor $postProcessor,
        private readonly LectureProductionService $productionService,
        private readonly DailyClosureService $dailyClosureService,
        private readonly ShiftLockService $shiftLockService
    ) {}

    /**
     * Return strict Daily Lecture Closure status for the target operational date.
     */
    public function closureStatus(Request $request): JsonResponse
    {
        [$shift, $errorResponse] = $this->resolveAuthorizedNightShift($request);
        if ($errorResponse !== null) {
            return $errorResponse;
        }

        $dateParam = $request->query('date');
        $operationalDate = ($dateParam && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateParam))
            ? $dateParam
            : $this->operationalDateService->resolveForShift($shift);

        return response()->json([
            'closure' => $this->dailyClosureService->evaluateForImport($operationalDate),
        ]);
    }

    /**
     * List confirmed imported lectures for the Night Shift and operational date.
     */
    public function index(Request $request): JsonResponse
    {
        [$shift, $errorResponse] = $this->resolveAuthorizedNightShift($request);
        if ($errorResponse !== null) {
            return $errorResponse;
        }

        $dateParam = $request->query('date');
        $operationalDate = ($dateParam && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateParam))
            ? $dateParam
            : $this->operationalDateService->resolveForShift($shift);

        $lectures = Lecture::with(['importedBy:id,name,username', 'screenshotUpload:id,original_filename,extraction_provider', 'production:id,lecture_id,status'])
            ->where('shift_id', $shift->id)
            ->whereDate('operational_date', $operationalDate)
            ->orderBy('id')
            ->get()
            ->map(fn (Lecture $lecture) => $this->serializeLecture($lecture))
            ->values();

        return response()->json([
            'operational_date' => $operationalDate,
            'shift_id' => $shift->id,
            'total_imported' => $lectures->count(),
            'lectures' => $lectures,
            'closure' => $this->dailyClosureService->evaluateForImport($operationalDate),
        ]);
    }

    /**
     * Upload one or more MXC screenshots, preserve them for audit, and run AI Vision / OCR extraction.
     *
     * IMPORTANT: Does NOT save confirmed lectures into the lectures table.
     * Returns staged extraction results for mandatory employee review.
     */
    public function extract(Request $request): JsonResponse
    {
        [$shift, $errorResponse] = $this->resolveAuthorizedNightShift($request);
        if ($errorResponse !== null) {
            return $errorResponse;
        }

        $maxSizeKb = (int) config('mxc.storage.max_upload_size_kb', 10240);
        $maxFiles = (int) config('mxc.storage.max_files_per_batch', 10);

        $validated = $request->validate([
            'screenshots' => ['required', 'array', 'min:1', "max:{$maxFiles}"],
            'screenshots.*' => [
                'required',
                'file',
                'image',
                'mimes:png,jpg,jpeg,webp',
                "max:{$maxSizeKb}",
                'dimensions:min_width=50,min_height=50,max_width=8000,max_height=8000',
            ],
            'operational_date' => ['nullable', 'date_format:Y-m-d'],
            'shift_id' => ['nullable', 'integer', 'exists:shifts,id'],
        ]);

        $user = $request->user();
        $operationalDate = $validated['operational_date']
            ?? $this->operationalDateService->resolveForShift($shift);

        if ($lockError = $this->shiftLockService->lockErrorResponse($user, $shift, $operationalDate)) {
            return $lockError;
        }

        // Strict Daily Lecture Closure Gate: block uploading/extracting new screenshots
        // until 100% of previous operational day's lectures are explicitly completed.
        $closure = $this->dailyClosureService->evaluateForImport($operationalDate);
        if (! $closure['can_import']) {
            return response()->json([
                'message' => $closure['blocking_reason'],
                'code' => 'DAILY_CLOSURE_REQUIRED',
                'closure' => $closure,
            ], 409);
        }

        $disk = (string) config('mxc.storage.disk', 'local');
        $baseDir = trim((string) config('mxc.storage.directory', 'mxc-screenshots'), '/');
        $retentionDays = max(1, (int) config('mxc.storage.retention_days', 7));

        // Load existing DB fingerprints for this operational date & shift to flag already-imported duplicates
        $existingDbFingerprints = Lecture::where('shift_id', $shift->id)
            ->whereDate('operational_date', $operationalDate)
            ->pluck('fingerprint')
            ->flip()
            ->map(fn () => true)
            ->all();

        $seenBatchFingerprints = [];
        $allExtractedCards = [];
        $screenshotSummaries = [];
        $failedExtractions = 0;
        $detectedPageDates = [];

        foreach ($request->file('screenshots') as $file) {
            $rawName = basename((string) $file->getClientOriginalName());
            $originalName = trim((string) preg_replace('/[\x00-\x1F\x7F"\\\\\/]+/', '_', $rawName)) ?: 'screenshot.png';
            $mimeType = $file->getMimeType() ?: 'image/png';
            $extension = strtolower($file->getClientOriginalExtension() ?: 'png');
            $storedFilename = now()->format('His').'_'.Str::random(10).'.'.$extension;
            $relativePath = "{$baseDir}/{$operationalDate}/{$storedFilename}";

            $fileContents = (string) file_get_contents($file->getRealPath());
            $sha256 = hash('sha256', $fileContents);
            $imageSize = @getimagesize($file->getRealPath());

            // Preserve original screenshot for audit purposes
            Storage::disk($disk)->put($relativePath, $fileContents);
            $absoluteStoredPath = Storage::disk($disk)->path($relativePath);

            $upload = MxcScreenshotUpload::create([
                'user_id' => $user->id,
                'shift_id' => $shift->id,
                'operational_date' => $operationalDate,
                'original_filename' => $originalName,
                'stored_path' => $relativePath,
                'disk' => $disk,
                'mime_type' => $mimeType,
                'file_size' => (int) $file->getSize(),
                'image_width' => $imageSize ? (int) $imageSize[0] : null,
                'image_height' => $imageSize ? (int) $imageSize[1] : null,
                'sha256_hash' => $sha256,
                'extraction_status' => MxcScreenshotUpload::STATUS_PROCESSED,
                'expires_at' => now()->addDays($retentionDays),
            ]);

            try {
                $extraction = $this->visionExtractor->extractFromImage($absoluteStoredPath, $mimeType);

                $normalizedPageDate = $this->postProcessor->normalizeDate($extraction['page_date'] ?? null);
                if ($normalizedPageDate !== null) {
                    $detectedPageDates[] = $normalizedPageDate;
                    // Also check DB duplicates by detected lecture_date for cross-batch protection
                    $dateFingerprints = Lecture::where('shift_id', $shift->id)
                        ->whereDate('lecture_date', $normalizedPageDate)
                        ->pluck('fingerprint')
                        ->all();
                    foreach ($dateFingerprints as $fp) {
                        $existingDbFingerprints[$fp] = true;
                    }
                }

                $processedCards = $this->postProcessor->processCards(
                    rawCards: $extraction['cards'] ?? [],
                    pageLevelDate: $normalizedPageDate,
                    fallbackOperationalDate: $operationalDate,
                    sourceImageName: $originalName,
                    screenshotUploadId: $upload->id,
                    seenBatchFingerprints: $seenBatchFingerprints,
                    existingDbFingerprints: $existingDbFingerprints
                );

                $upload->update([
                    'detected_page_date' => $normalizedPageDate,
                    'detected_cards_count' => count($processedCards),
                    'extraction_provider' => $extraction['provider'] ?? null,
                    'extraction_status' => MxcScreenshotUpload::STATUS_PROCESSED,
                ]);

                $allExtractedCards = array_merge($allExtractedCards, $processedCards);

                $screenshotSummaries[] = [
                    'upload_id' => $upload->id,
                    'original_filename' => $originalName,
                    'status' => 'processed',
                    'provider' => $extraction['provider'] ?? 'unknown',
                    'detected_page_date' => $normalizedPageDate,
                    'detected_cards_count' => count($processedCards),
                    'visual_layout' => $extraction['visual_layout'] ?? null,
                    'error' => null,
                ];
            } catch (\Throwable $e) {
                $failedExtractions++;
                Log::error('MXC screenshot extraction failed', [
                    'upload_id' => $upload->id,
                    'user_id' => $user->id,
                    'shift_id' => $shift->id,
                    'error' => $e->getMessage(),
                ]);
                $upload->update([
                    'extraction_status' => MxcScreenshotUpload::STATUS_FAILED,
                    'extraction_error' => Str::limit($e->getMessage(), 500),
                ]);

                $screenshotSummaries[] = [
                    'upload_id' => $upload->id,
                    'original_filename' => $originalName,
                    'status' => 'failed',
                    'provider' => null,
                    'detected_page_date' => null,
                    'detected_cards_count' => 0,
                    'visual_layout' => null,
                    'error' => 'تعذر تحليل لقطة الشاشة تلقائياً. يمكنك إعادة المحاولة أو إدخال المحاضرات يدوياً.',
                ];
            }
        }

        $duplicateCount = count(array_filter($allExtractedCards, fn ($c) => (bool) ($c['is_duplicate'] ?? false)));
        $manualReviewCount = count(array_filter($allExtractedCards, fn ($c) => (bool) ($c['needs_review'] ?? false)));

        return response()->json([
            'operational_date' => $operationalDate,
            'detected_page_date' => $detectedPageDates[0] ?? null,
            'shift_id' => $shift->id,
            'screenshots' => $screenshotSummaries,
            'cards' => $allExtractedCards,
            'summary' => [
                'total_screenshots' => count($screenshotSummaries),
                'successful_screenshots' => count($screenshotSummaries) - $failedExtractions,
                'failed_screenshots' => $failedExtractions,
                'total_detected_cards' => count($allExtractedCards),
                'duplicate_lectures' => $duplicateCount,
                'requiring_manual_review' => $manualReviewCount,
                'failed_extractions' => $failedExtractions,
            ],
        ]);
    }

    /**
     * Save employee-reviewed and confirmed lectures into the dedicated lectures table.
     */
    public function import(Request $request): JsonResponse
    {
        [$shift, $errorResponse] = $this->resolveAuthorizedNightShift($request);
        if ($errorResponse !== null) {
            return $errorResponse;
        }

        $validated = $request->validate([
            'operational_date' => ['required', 'date_format:Y-m-d'],
            'shift_id' => ['nullable', 'integer', 'exists:shifts,id'],
            'total_detected_cards' => ['nullable', 'integer', 'min:0'],
            'failed_extractions' => ['nullable', 'integer', 'min:0'],
            'submit_to_production' => ['sometimes', 'boolean'],
            'lectures' => ['required', 'array', 'min:1'],
            'lectures.*.course_name' => ['required', 'string', 'max:255'],
            'lectures.*.course_identifier' => ['nullable', 'string', 'max:64'],
            'lectures.*.badge_number' => ['nullable', 'integer', 'min:0', 'max:999'],
            'lectures.*.lecture_number' => ['nullable', 'string', 'max:120'],
            'lectures.*.instructor_name' => ['nullable', 'string', 'max:255'],
            'lectures.*.delivery_mode' => ['nullable', 'string', 'max:64'],
            'lectures.*.start_time' => ['nullable', 'string', 'max:32'],
            'lectures.*.end_time' => ['nullable', 'string', 'max:32'],
            'lectures.*.session_status' => ['nullable', 'string', 'max:64'],
            'lectures.*.lecture_date' => ['nullable', 'date_format:Y-m-d'],
            'lectures.*.source_image' => ['nullable', 'string', 'max:255'],
            'lectures.*.screenshot_upload_id' => ['nullable', 'integer', 'exists:mxc_screenshot_uploads,id'],
            'lectures.*.confidence_score' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'lectures.*.uncertain_fields' => ['nullable', 'array'],
            'lectures.*.uncertain_fields.*' => ['string', 'max:64'],
            'lectures.*.review_status' => ['nullable', 'in:confirmed,manually_edited,manually_added'],
            'lectures.*.needs_review' => ['nullable', 'boolean'],
        ]);

        $user = $request->user();
        $operationalDate = $validated['operational_date'];

        if ($lockError = $this->shiftLockService->lockErrorResponse($user, $shift, $operationalDate)) {
            return $lockError;
        }

        // Strict Daily Lecture Closure Gate: block confirming/importing new lectures
        // until 100% of previous operational day's lectures are explicitly completed.
        $closure = $this->dailyClosureService->evaluateForImport($operationalDate);
        if (! $closure['can_import']) {
            return response()->json([
                'message' => $closure['blocking_reason'],
                'code' => 'DAILY_CLOSURE_REQUIRED',
                'closure' => $closure,
            ], 409);
        }

        $existingFingerprints = Lecture::where('shift_id', $shift->id)
            ->whereDate('operational_date', $operationalDate)
            ->pluck('fingerprint')
            ->flip()
            ->map(fn () => true)
            ->all();

        $importedLectures = [];
        $submittedToProductionCount = 0;
        $submitToProduction = (bool) ($validated['submit_to_production'] ?? false);
        $duplicateCount = 0;
        $manualReviewCount = 0;
        $now = now();

        DB::transaction(function () use (
            $validated,
            $user,
            $shift,
            $operationalDate,
            $submitToProduction,
            &$existingFingerprints,
            &$importedLectures,
            &$submittedToProductionCount,
            &$duplicateCount,
            &$manualReviewCount,
            $now
        ) {
            foreach ($validated['lectures'] as $item) {
                $lectureDate = $item['lecture_date'] ?? $operationalDate;

                $fingerprint = Lecture::computeFingerprint([
                    'course_name' => $item['course_name'] ?? '',
                    'course_identifier' => $item['course_identifier'] ?? '',
                    'lecture_number' => $item['lecture_number'] ?? '',
                    'instructor_name' => $item['instructor_name'] ?? '',
                    'lecture_date' => $lectureDate,
                    'start_time' => $item['start_time'] ?? '',
                    'end_time' => $item['end_time'] ?? '',
                ]);

                if (isset($existingFingerprints[$fingerprint])) {
                    $duplicateCount++;
                    continue;
                }

                $existingFingerprints[$fingerprint] = true;

                $uncertainFields = $item['uncertain_fields'] ?? [];
                if (! empty($uncertainFields) || ! empty($item['needs_review'])) {
                    $manualReviewCount++;
                }

                // Verify screenshot_upload_id ownership (prevent cross-user/cross-shift IDOR)
                $verifiedUploadId = null;
                if (! empty($item['screenshot_upload_id'])) {
                    $uploadQuery = MxcScreenshotUpload::where('id', (int) $item['screenshot_upload_id'])
                        ->where('shift_id', $shift->id);
                    if (! $user->isAdmin()) {
                        $uploadQuery->where('user_id', $user->id);
                    }
                    if ($uploadQuery->exists()) {
                        $verifiedUploadId = (int) $item['screenshot_upload_id'];
                    }
                }

                $lecture = Lecture::create([
                    'course_name' => trim($item['course_name']),
                    'course_identifier' => isset($item['course_identifier']) && trim((string) $item['course_identifier']) !== ''
                        ? trim((string) $item['course_identifier'])
                        : null,
                    'badge_number' => $item['badge_number'] ?? null,
                    'lecture_number' => isset($item['lecture_number']) && trim((string) $item['lecture_number']) !== ''
                        ? trim((string) $item['lecture_number'])
                        : null,
                    'instructor_name' => isset($item['instructor_name']) && trim((string) $item['instructor_name']) !== ''
                        ? trim((string) $item['instructor_name'])
                        : null,
                    'delivery_mode' => isset($item['delivery_mode']) && trim((string) $item['delivery_mode']) !== ''
                        ? trim((string) $item['delivery_mode'])
                        : null,
                    'start_time' => isset($item['start_time']) && trim((string) $item['start_time']) !== ''
                        ? trim((string) $item['start_time'])
                        : null,
                    'end_time' => isset($item['end_time']) && trim((string) $item['end_time']) !== ''
                        ? trim((string) $item['end_time'])
                        : null,
                    'session_status' => isset($item['session_status']) && trim((string) $item['session_status']) !== ''
                        ? trim((string) $item['session_status'])
                        : null,
                    'lecture_date' => $lectureDate,
                    'operational_date' => $operationalDate,
                    'imported_by_user_id' => $user->id,
                    'shift_id' => $shift->id,
                    'screenshot_upload_id' => $verifiedUploadId,
                    'source_image' => $item['source_image'] ?? null,
                    'imported_at' => $now,
                    'review_status' => $item['review_status'] ?? Lecture::REVIEW_CONFIRMED,
                    'confidence_score' => $item['confidence_score'] ?? 100.0,
                    'uncertain_fields' => $uncertainFields,
                    'fingerprint' => $fingerprint,
                ]);

                if ($submitToProduction) {
                    $prodResult = $this->productionService->submitLectureToQueue($lecture, $user, $shift);
                    if ($prodResult['created']) {
                        $submittedToProductionCount++;
                    }
                }

                $lecture->load(['importedBy:id,name,username', 'screenshotUpload:id,original_filename,extraction_provider', 'production:id,lecture_id,status']);
                $importedLectures[] = $this->serializeLecture($lecture);
            }
        });

        $totalDetected = (int) ($validated['total_detected_cards'] ?? count($validated['lectures']));
        $failedExtractions = (int) ($validated['failed_extractions'] ?? 0);

        return response()->json([
            'message' => count($importedLectures) > 0
                ? ($submitToProduction
                    ? 'تم حفظ المحاضرات المؤكدة وإرسالها إلى قائمة الإنتاج المشتركة بنجاح.'
                    : 'تم استيراد المحاضرات المؤكدة بنجاح وربطها بتقرير الشيفت الليلي.')
                : 'لم يتم استيراد محاضرات جديدة (جميع السجلات المحددة مكررة مسبقاً).',
            'summary' => [
                'total_detected_cards' => $totalDetected,
                'successfully_imported' => count($importedLectures),
                'submitted_to_production' => $submittedToProductionCount,
                'duplicate_lectures' => $duplicateCount,
                'requiring_manual_review' => $manualReviewCount,
                'failed_extractions' => $failedExtractions,
            ],
            'imported_lectures' => $importedLectures,
        ], 201);
    }

    /**
     * Delete a previously imported lecture record.
     */
    public function destroy(Request $request, Lecture $lecture): JsonResponse
    {
        $user = $request->user();
        if (! $user->isAdmin() && (int) $lecture->imported_by_user_id !== (int) $user->id) {
            return response()->json([
                'message' => 'غير مصرح لك بحذف هذه المحاضرة.',
            ], 403);
        }

        if ($lockError = $this->shiftLockService->lockErrorResponse($user, $lecture->shift_id, $lecture->operational_date?->format('Y-m-d'))) {
            return $lockError;
        }

        $lecture->delete();

        return response()->json([
            'message' => 'تم حذف المحاضرة من السجل.',
        ]);
    }

    /**
     * Serve a preserved audit screenshot to authorized users.
     */
    public function showScreenshot(Request $request, MxcScreenshotUpload $upload): StreamedResponse|JsonResponse
    {
        $user = $request->user();
        if (! $user->isAdmin() && (int) $upload->user_id !== (int) $user->id) {
            return response()->json(['message' => 'غير مصرح لك بعرض هذه الصورة.'], 403);
        }

        if (! Storage::disk($upload->disk)->exists($upload->stored_path)) {
            return response()->json(['message' => 'ملف الصورة غير متوفر (قد يكون تم حذفه وفق سياسة الاحتفاظ).'], 404);
        }

        return Storage::disk($upload->disk)->response($upload->stored_path, $upload->original_filename);
    }

    /**
     * Ensure the current user is acting on the Night Shift (or Admin previewing Night Shift).
     *
     * @return array{0: ?Shift, 1: ?JsonResponse}
     */
    private function resolveAuthorizedNightShift(Request $request): array
    {
        $user = $request->user();
        $requestedShiftId = $request->input('shift_id') ?? $request->query('shift_id');

        if ($user->isAdmin()) {
            $shift = $requestedShiftId
                ? Shift::find($requestedShiftId)
                : Shift::where('code', 'night')->orWhere('is_overnight', true)->first();
        } else {
            if ($requestedShiftId && (int) $requestedShiftId !== (int) $user->assigned_shift_id) {
                return [null, response()->json([
                    'message' => 'غير مصرح لك بالوصول إلى شيفت غير مخصص لك.',
                ], 403)];
            }
            $shift = $user->assignedShift;
        }

        if (! $shift) {
            return [null, response()->json([
                'message' => 'لم يتم العثور على الشيفت الليلي.',
            ], 422)];
        }

        if (! $shift->is_overnight && $shift->code !== 'night') {
            return [null, response()->json([
                'message' => 'ميزة استيراد محاضرات MXC مخصصة للشيفت الليلي فقط.',
            ], 403)];
        }

        return [$shift, null];
    }

    public static function serializeLecture(Lecture $lecture): array
    {
        return [
            'id' => $lecture->id,
            'course_name' => $lecture->course_name,
            'course_identifier' => $lecture->course_identifier ?? '',
            'display_course_title' => $lecture->displayCourseTitle(),
            'badge_number' => $lecture->badge_number,
            'lecture_number' => $lecture->lecture_number ?? '',
            'instructor_name' => $lecture->instructor_name ?? '',
            'delivery_mode' => $lecture->delivery_mode ?? '',
            'start_time' => $lecture->start_time ?? '',
            'end_time' => $lecture->end_time ?? '',
            'session_status' => $lecture->session_status ?? '',
            'lecture_date' => $lecture->lecture_date?->format('Y-m-d') ?? '',
            'operational_date' => $lecture->operational_date?->format('Y-m-d') ?? '',
            'source_image' => $lecture->source_image ?? '',
            'screenshot_upload_id' => $lecture->screenshot_upload_id,
            'imported_by_user_id' => $lecture->imported_by_user_id,
            'imported_by_name' => $lecture->importedBy?->name ?? '',
            'shift_id' => $lecture->shift_id,
            'imported_at' => $lecture->imported_at?->toIso8601String(),
            'review_status' => $lecture->review_status,
            'confidence_score' => $lecture->confidence_score !== null ? (float) $lecture->confidence_score : null,
            'uncertain_fields' => $lecture->uncertain_fields ?? [],
            'production_id' => $lecture->production?->id,
            'production_status' => $lecture->production?->status,
        ];
    }
}
