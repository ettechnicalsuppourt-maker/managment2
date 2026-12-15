<?php

namespace App\Console\Commands;

use App\Models\MxcScreenshotUpload;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

class PruneMxcScreenshotsCommand extends Command
{
    protected $signature = 'mxc:prune-screenshots';

    protected $description = 'Prune expired MXC audit screenshots according to the configured storage retention policy.';

    public function handle(): int
    {
        $expired = MxcScreenshotUpload::whereNotNull('expires_at')
            ->where('expires_at', '<=', now())
            ->where('extraction_status', '!=', MxcScreenshotUpload::STATUS_PRUNED)
            ->get();

        $prunedCount = 0;

        foreach ($expired as $upload) {
            if (Storage::disk($upload->disk)->exists($upload->stored_path)) {
                Storage::disk($upload->disk)->delete($upload->stored_path);
            }
            $upload->update(['extraction_status' => MxcScreenshotUpload::STATUS_PRUNED]);
            $prunedCount++;
        }

        $this->info("Pruned {$prunedCount} expired MXC audit screenshot(s).");

        return self::SUCCESS;
    }
}
