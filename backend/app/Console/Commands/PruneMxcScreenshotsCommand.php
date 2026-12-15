<?php

namespace App\Console\Commands;

use App\Services\Mxc\MxcScreenshotCleanupService;
use Illuminate\Console\Command;

class PruneMxcScreenshotsCommand extends Command
{
    protected $signature = 'mxc:prune-screenshots {--source=scheduled : Trigger source (scheduled or cli)}';

    protected $description = 'Safely delete original MXC screenshot files older than the configured retention period while preserving all database and lecture records.';

    public function handle(MxcScreenshotCleanupService $cleanupService): int
    {
        $source = (string) ($this->option('source') ?: 'scheduled');
        if (! in_array($source, ['scheduled', 'cli'], true)) {
            $source = 'cli';
        }

        $log = $cleanupService->runCleanup(triggerSource: $source);

        $kbRecovered = round($log->bytes_recovered / 1024, 2);

        $this->info(
            "MXC screenshot cleanup completed (retention: {$log->retention_days} days): "
            ."scanned={$log->files_scanned}, deleted={$log->files_deleted}, "
            ."skipped={$log->files_skipped}, recovered={$kbRecovered} KB."
        );

        return self::SUCCESS;
    }
}
