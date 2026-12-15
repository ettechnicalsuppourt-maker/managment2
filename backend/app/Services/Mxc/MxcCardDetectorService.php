<?php

namespace App\Services\Mxc;

use Illuminate\Support\Facades\Log;
use Symfony\Component\Process\Process;

class MxcCardDetectorService
{
    /**
     * Run the dynamic Python visual card detector on a local image file.
     *
     * @return array{
     *   image_width: int|null,
     *   image_height: int|null,
     *   header_bbox: array|null,
     *   detected_cards_count: int,
     *   detected_rows: int,
     *   detected_max_columns: int,
     *   cards: array<int, array>,
     *   ocr?: array
     * }
     */
    public function detect(string $absoluteImagePath, bool $withLocalOcr = false): array
    {
        $python = (string) config('mxc.python_binary', 'python');
        $script = (string) config('mxc.card_detector_script', base_path('scripts/mxc_card_detector.py'));

        if (! is_file($script) || ! is_file($absoluteImagePath)) {
            return $this->emptyResult($absoluteImagePath);
        }

        $command = [$python, $script, $absoluteImagePath];
        if ($withLocalOcr) {
            $command[] = '--ocr';
        }

        try {
            $process = new Process($command);
            $process->setTimeout($withLocalOcr ? 95 : 25);
            $process->run();

            if (! $process->isSuccessful()) {
                Log::warning('MXC visual card detector process failed', [
                    'exit_code' => $process->getExitCode(),
                    'stderr' => $process->getErrorOutput(),
                ]);

                return $this->emptyResult($absoluteImagePath);
            }

            $decoded = json_decode(trim($process->getOutput()), true);
            if (! is_array($decoded) || isset($decoded['error'])) {
                return $this->emptyResult($absoluteImagePath);
            }

            return $decoded;
        } catch (\Throwable $e) {
            Log::warning('MXC visual card detector exception: '.$e->getMessage());

            return $this->emptyResult($absoluteImagePath);
        }
    }

    private function emptyResult(string $absoluteImagePath): array
    {
        $size = is_file($absoluteImagePath) ? @getimagesize($absoluteImagePath) : false;

        return [
            'image_width' => $size ? (int) $size[0] : null,
            'image_height' => $size ? (int) $size[1] : null,
            'header_bbox' => null,
            'detected_cards_count' => 0,
            'detected_rows' => 0,
            'detected_max_columns' => 0,
            'cards' => [],
        ];
    }
}
