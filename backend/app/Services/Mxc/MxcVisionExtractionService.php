<?php

namespace App\Services\Mxc;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class MxcVisionExtractionService
{
    public function __construct(
        private readonly MxcCardDetectorService $cardDetector
    ) {}

    /**
     * Extract structured lecture cards from an MXC dashboard screenshot.
     *
     * Runs dynamic visual card detection first (layout-independent), then invokes
     * the configured AI Vision model (Gemini / OpenAI) or local bilingual OCR fallback.
     *
     * @return array{
     *   provider: string,
     *   page_date: ?string,
     *   detected_cards_count: int,
     *   visual_layout: array,
     *   cards: array<int, array<string, mixed>>
     * }
     */
    public function extractFromImage(string $absoluteImagePath, string $mimeType = 'image/png'): array
    {
        $driver = (string) config('mxc.driver', 'auto');
        $resolvedDriver = $this->resolveDriver($driver);

        // Stage 1: Dynamic Visual Card Detection (always runs, layout-independent)
        $needLocalOcr = $resolvedDriver === 'local_ocr';
        $visual = $this->cardDetector->detect($absoluteImagePath, $needLocalOcr);

        if ($resolvedDriver === 'gemini') {
            try {
                return $this->extractWithGemini($absoluteImagePath, $mimeType, $visual);
            } catch (\Throwable $e) {
                Log::warning('Gemini MXC extraction failed, checking fallback: '.$e->getMessage());
                if ($driver === 'gemini') {
                    throw $e;
                }
                // Fall back to OpenAI if available, else local OCR
                if (! empty(config('mxc.openai.api_key'))) {
                    return $this->extractWithOpenAi($absoluteImagePath, $mimeType, $visual);
                }
                $visualWithOcr = $this->cardDetector->detect($absoluteImagePath, true);

                return $this->extractFromLocalOcr($visualWithOcr);
            }
        }

        if ($resolvedDriver === 'openai') {
            try {
                return $this->extractWithOpenAi($absoluteImagePath, $mimeType, $visual);
            } catch (\Throwable $e) {
                Log::warning('OpenAI MXC extraction failed, checking fallback: '.$e->getMessage());
                if ($driver === 'openai') {
                    throw $e;
                }
                $visualWithOcr = $this->cardDetector->detect($absoluteImagePath, true);

                return $this->extractFromLocalOcr($visualWithOcr);
            }
        }

        return $this->extractFromLocalOcr($visual);
    }

    private function resolveDriver(string $driver): string
    {
        if (in_array($driver, ['gemini', 'openai', 'local_ocr'], true)) {
            return $driver;
        }

        if (! empty(config('mxc.gemini.api_key'))) {
            return 'gemini';
        }

        if (! empty(config('mxc.openai.api_key'))) {
            return 'openai';
        }

        return 'local_ocr';
    }

    private function buildExtractionPrompt(array $visual): string
    {
        $detectedCount = (int) ($visual['detected_cards_count'] ?? 0);
        $detectedRows = (int) ($visual['detected_rows'] ?? 0);
        $detectedCols = (int) ($visual['detected_max_columns'] ?? 0);

        $layoutHint = $detectedCount > 0
            ? "Visual pre-detection found approximately {$detectedCount} lecture cards arranged across {$detectedRows} rows (up to {$detectedCols} columns). Verify every single card independently on the image—do not skip any card and do not invent cards that are not visible."
            : 'Detect every visible lecture card independently across all rows and columns (reading order: right-to-left within each row, top-to-bottom).';

        return <<<PROMPT
You are a precision document-vision extraction engine for the Engineering Tracks MXC Server "محاضرات اليوم" (Today's Lectures) dashboard.

Analyze the attached screenshot and extract ALL visible lecture cards with 100% fidelity.
{$layoutHint}

CRITICAL RULES:
1. NEVER invent, guess, or hallucinate missing values. If any field is illegible or missing, return "" (or null for badge_number) and include that field name in "uncertain_fields".
2. Preserve English course names EXACTLY as displayed (capitalization, spelling, spacing). Split trailing numeric batch/course code into "course_identifier" (for example: "PMP 595" -> course_name: "PMP", course_identifier: "595"; "OSHA 45 98" -> course_name: "OSHA 45", course_identifier: "98"; "Advanced Power Bi data analysis 23" -> course_name: "Advanced Power Bi data analysis", course_identifier: "23").
3. Preserve Arabic instructor names accurately (including prefixes like "د.", "م", "د /"), AND preserve English instructor names accurately (e.g., "Moataz Abd El Salam", "Ahmed Ellabban").
4. Correctly handle mixed Arabic RTL and English LTR text in the bottom metadata line (typically formatted as: "<Instructor> - <Online> - <Lecture Number>").
5. Extract the page-level date from the header (e.g. "محاضرات اليوم 15/12/2026" -> "2026-12-15") into "page_date" (ISO YYYY-MM-DD), and associate it with every card's "lecture_date" unless an individual card explicitly shows a different date.
6. NEVER confuse "badge_number" with "lecture_number":
   - "badge_number" is the integer inside the colored circular badge on the left of the card (yellow, green, or red circle), e.g. 4, 1, 10.
   - "lecture_number" is the text phrase from the card's bottom line, e.g. "محاضرة رقم 4", "أول محاضرة", "آخر محاضرة".
7. Extract "start_time" and "end_time" exactly as displayed (including AM/PM if present, e.g. "05:30 PM" and "09:30 PM", or "06:00" and "09:00" if AM/PM is not shown).
8. Extract "delivery_mode" (e.g. "Online") and "session_status" (e.g. "مباشرة").
9. Provide a realistic "confidence_score" (0 to 100) for each card and list any uncertain field names in "uncertain_fields".

Return ONLY a valid JSON object matching this exact structure:
{
  "page_date": "YYYY-MM-DD or null",
  "cards": [
    {
      "course_name": "",
      "course_identifier": "",
      "badge_number": 1,
      "lecture_number": "",
      "instructor_name": "",
      "delivery_mode": "",
      "start_time": "",
      "end_time": "",
      "session_status": "",
      "lecture_date": "YYYY-MM-DD or empty string",
      "confidence_score": 95,
      "uncertain_fields": []
    }
  ]
}
PROMPT;
    }

    private function httpClient(int $timeout): \Illuminate\Http\Client\PendingRequest
    {
        $client = Http::timeout($timeout)
            ->acceptJson()
            ->retry(
                times: 2,
                sleepMilliseconds: 1500,
                when: function (\Exception $exception): bool {
                    if ($exception instanceof \Illuminate\Http\Client\RequestException) {
                        $status = $exception->response?->status();

                        return in_array($status, [429, 500, 502, 503, 504], true);
                    }

                    return $exception instanceof \Illuminate\Http\Client\ConnectionException;
                },
                throw: false
            );

        $caBundle = $this->resolveCaBundle();
        if ($caBundle !== null) {
            $client = $client->withOptions(['verify' => $caBundle]);
        }

        return $client;
    }

    private function resolveCaBundle(): ?string
    {
        $candidates = [
            config('mxc.ca_bundle'),
            ini_get('curl.cainfo') ?: null,
            ini_get('openssl.cafile') ?: null,
            'D:\\laragon\\etc\\ssl\\cacert.pem',
            'C:\\laragon\\etc\\ssl\\cacert.pem',
        ];

        foreach ($candidates as $path) {
            if (is_string($path) && $path !== '' && is_file($path)) {
                return $path;
            }
        }

        return null;
    }

    private function extractWithGemini(string $absoluteImagePath, string $mimeType, array $visual): array
    {
        $apiKey = (string) config('mxc.gemini.api_key');
        $model = (string) config('mxc.gemini.model', 'gemini-3.5-flash-lite');
        $endpoint = rtrim((string) config('mxc.gemini.endpoint'), '/');
        $timeout = (int) config('mxc.gemini.timeout', 60);

        $imageData = base64_encode((string) file_get_contents($absoluteImagePath));
        $url = "{$endpoint}/models/{$model}:generateContent";

        $response = $this->httpClient($timeout)
            ->withHeaders(['x-goog-api-key' => $apiKey])
            ->post($url, [
                'contents' => [
                    [
                        'parts' => [
                            ['text' => $this->buildExtractionPrompt($visual)],
                            [
                                'inline_data' => [
                                    'mime_type' => $mimeType,
                                    'data' => $imageData,
                                ],
                            ],
                        ],
                    ],
                ],
                'generationConfig' => [
                    'temperature' => 0.0,
                    'responseMimeType' => 'application/json',
                ],
            ]);

        if (! $response->successful()) {
            throw new RuntimeException('Gemini Vision API error (HTTP '.$response->status().'): '.$response->body());
        }

        $text = data_get($response->json(), 'candidates.0.content.parts.0.text');
        if (! is_string($text) || trim($text) === '') {
            throw new RuntimeException('Gemini Vision API returned empty extraction payload.');
        }

        $parsed = $this->decodeJsonPayload($text);
        $cards = $this->attachBoundingBoxes($parsed['cards'] ?? [], $visual['cards'] ?? []);

        return [
            'provider' => "gemini:{$model}",
            'page_date' => is_string($parsed['page_date'] ?? null) ? $parsed['page_date'] : null,
            'detected_cards_count' => max(count($cards), (int) ($visual['detected_cards_count'] ?? 0)),
            'visual_layout' => [
                'image_width' => $visual['image_width'] ?? null,
                'image_height' => $visual['image_height'] ?? null,
                'detected_rows' => $visual['detected_rows'] ?? 0,
                'detected_max_columns' => $visual['detected_max_columns'] ?? 0,
                'visual_cards_detected' => (int) ($visual['detected_cards_count'] ?? 0),
            ],
            'cards' => $cards,
        ];
    }

    private function extractWithOpenAi(string $absoluteImagePath, string $mimeType, array $visual): array
    {
        $apiKey = (string) config('mxc.openai.api_key');
        $model = (string) config('mxc.openai.model', 'gpt-4o-mini');
        $endpoint = (string) config('mxc.openai.endpoint', 'https://api.openai.com/v1/chat/completions');
        $timeout = (int) config('mxc.openai.timeout', 60);

        $imageData = base64_encode((string) file_get_contents($absoluteImagePath));
        $dataUri = "data:{$mimeType};base64,{$imageData}";

        $response = $this->httpClient($timeout)
            ->withToken($apiKey)
            ->post($endpoint, [
                'model' => $model,
                'temperature' => 0.0,
                'response_format' => ['type' => 'json_object'],
                'messages' => [
                    [
                        'role' => 'user',
                        'content' => [
                            ['type' => 'text', 'text' => $this->buildExtractionPrompt($visual)],
                            ['type' => 'image_url', 'image_url' => ['url' => $dataUri, 'detail' => 'high']],
                        ],
                    ],
                ],
            ]);

        if (! $response->successful()) {
            throw new RuntimeException('OpenAI Vision API error (HTTP '.$response->status().'): '.$response->body());
        }

        $text = data_get($response->json(), 'choices.0.message.content');
        if (! is_string($text) || trim($text) === '') {
            throw new RuntimeException('OpenAI Vision API returned empty extraction payload.');
        }

        $parsed = $this->decodeJsonPayload($text);
        $cards = $this->attachBoundingBoxes($parsed['cards'] ?? [], $visual['cards'] ?? []);

        return [
            'provider' => "openai:{$model}",
            'page_date' => is_string($parsed['page_date'] ?? null) ? $parsed['page_date'] : null,
            'detected_cards_count' => max(count($cards), (int) ($visual['detected_cards_count'] ?? 0)),
            'visual_layout' => [
                'image_width' => $visual['image_width'] ?? null,
                'image_height' => $visual['image_height'] ?? null,
                'detected_rows' => $visual['detected_rows'] ?? 0,
                'detected_max_columns' => $visual['detected_max_columns'] ?? 0,
                'visual_cards_detected' => (int) ($visual['detected_cards_count'] ?? 0),
            ],
            'cards' => $cards,
        ];
    }

    /**
     * Local visual-card + bilingual Windows OCR fallback parser when no cloud Vision API is configured.
     */
    private function extractFromLocalOcr(array $visual): array
    {
        $ocr = $visual['ocr'] ?? [];
        $headerLines = array_merge(
            $ocr['header_ocr']['ar'] ?? [],
            $ocr['header_ocr']['en'] ?? []
        );
        $headerText = implode(' ', $headerLines);

        $pageDate = null;
        if (preg_match('/(\d{1,2}\/\d{1,2}\/\d{4})/', $headerText, $dm)) {
            $pageDate = $dm[1];
        }

        $visualCards = $visual['cards'] ?? [];
        $ocrByIndex = [];
        foreach (($ocr['cards_ocr'] ?? []) as $item) {
            $ocrByIndex[(int) ($item['card_index'] ?? 0)] = $item;
        }

        $cards = [];
        foreach ($visualCards as $vCard) {
            $idx = (int) ($vCard['card_index'] ?? 0);
            $cardOcr = $ocrByIndex[$idx]['card_ocr'] ?? ['ar' => [], 'en' => []];
            $badgeOcr = $ocrByIndex[$idx]['badge_ocr'] ?? ['ar' => [], 'en' => []];

            $cards[] = $this->parseLocalOcrCard($cardOcr, $badgeOcr, $vCard, $pageDate);
        }

        return [
            'provider' => 'local_ocr',
            'page_date' => $pageDate,
            'detected_cards_count' => count($cards),
            'visual_layout' => [
                'image_width' => $visual['image_width'] ?? null,
                'image_height' => $visual['image_height'] ?? null,
                'detected_rows' => $visual['detected_rows'] ?? 0,
                'detected_max_columns' => $visual['detected_max_columns'] ?? 0,
                'visual_cards_detected' => count($visualCards),
            ],
            'cards' => $cards,
        ];
    }

    private function parseLocalOcrCard(array $cardOcr, array $badgeOcr, array $vCard, ?string $pageDate): array
    {
        $enLines = array_values(array_filter(array_map('trim', $cardOcr['en'] ?? [])));
        $arLines = array_values(array_filter(array_map('trim', $cardOcr['ar'] ?? [])));

        $badgeNumber = null;
        $badgeText = implode(' ', array_merge($badgeOcr['en'] ?? [], $badgeOcr['ar'] ?? []));
        if (preg_match('/(\d{1,2})/', $badgeText, $bm)) {
            $badgeNumber = (int) $bm[1];
        }

        // Line 1 (English): Course title + identifier
        $courseLine = $enLines[0] ?? '';
        // Strip leading badge digit if OCR picked it up on the left
        if ($badgeNumber !== null) {
            $courseLine = preg_replace('/^'.preg_quote((string) $badgeNumber, '/').'\s+/', '', $courseLine) ?? $courseLine;
        }
        $courseName = trim($courseLine);
        $courseIdentifier = '';
        if (preg_match('/^(.+?)\s+(\d{1,5})$/', $courseName, $cm)) {
            $courseName = trim($cm[1]);
            $courseIdentifier = trim($cm[2]);
        }

        // Schedule line: times and status
        $allText = implode(' | ', array_merge($arLines, $enLines));
        $startTime = '';
        $endTime = '';
        if (preg_match_all('/\b(\d{1,2}:\d{2}(?:\s*[AP]M)?)\b/i', $allText, $tm) && count($tm[1]) >= 2) {
            $startTime = trim($tm[1][0]);
            $endTime = trim($tm[1][1]);
        }

        $sessionStatus = str_contains($allText, 'مباشر') ? 'مباشرة' : '';
        $deliveryMode = stripos($allText, 'online') !== false ? 'Online' : '';

        // Lecture number & instructor from bottom line
        $lectureNumber = '';
        $bottomAr = count($arLines) > 0 ? $arLines[count($arLines) - 1] : '';
        if (preg_match('/(محاضرة\s*رقم\s*\d+|أول\s*محاضرة|اول\s*محاضرة|آخر\s*محاضرة|اخر\s*محاضرة)/u', $allText, $lm)) {
            $lectureNumber = trim($lm[1]);
        } elseif (($vCard['badge']['color'] ?? '') === 'green') {
            $lectureNumber = 'أول محاضرة';
        } elseif (($vCard['badge']['color'] ?? '') === 'red') {
            $lectureNumber = 'آخر محاضرة';
        }

        // Extract instructor by removing Online, lecture_number, and dashes from bottom line
        $instructorCandidate = $bottomAr;
        $instructorCandidate = preg_replace('/(محاضرة\s*رقم\s*\d+|أول\s*محاضرة|اول\s*محاضرة|آخر\s*محاضرة|اخر\s*محاضرة)/u', '', $instructorCandidate) ?? $instructorCandidate;
        $instructorCandidate = preg_replace('/\bOnline\b/i', '', $instructorCandidate) ?? $instructorCandidate;
        $instructorCandidate = trim((string) preg_replace('/[\-\–—|]+/', ' ', $instructorCandidate));

        return [
            'course_name' => $courseName,
            'course_identifier' => $courseIdentifier,
            'badge_number' => $badgeNumber,
            'lecture_number' => $lectureNumber,
            'instructor_name' => $instructorCandidate,
            'delivery_mode' => $deliveryMode,
            'start_time' => $startTime,
            'end_time' => $endTime,
            'session_status' => $sessionStatus,
            'lecture_date' => $pageDate ?? '',
            'confidence_score' => 74.0,
            'uncertain_fields' => ['instructor_name'],
            'card_bbox' => $vCard['bbox'] ?? null,
        ];
    }

    private function decodeJsonPayload(string $raw): array
    {
        $trimmed = trim($raw);
        // Strip markdown code fences if present
        if (preg_match('/```(?:json)?\s*([\s\S]*?)```/i', $trimmed, $m)) {
            $trimmed = trim($m[1]);
        }

        $decoded = json_decode($trimmed, true);
        if (! is_array($decoded)) {
            throw new RuntimeException('Failed to parse JSON from AI vision response.');
        }

        return $decoded;
    }

    private function attachBoundingBoxes(array $cards, array $visualCards): array
    {
        $result = [];
        foreach (array_values($cards) as $idx => $card) {
            if (! is_array($card)) {
                continue;
            }
            if (isset($visualCards[$idx]['bbox'])) {
                $card['card_bbox'] = $visualCards[$idx]['bbox'];
            }
            $result[] = $card;
        }

        return $result;
    }
}
