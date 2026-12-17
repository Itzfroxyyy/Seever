<?php

namespace DriveBackups\Support;

use DriveBackups\Models\DriveLog;
use DriveBackups\Models\DriveUpload;
use Throwable;

/** Housekeeping for the logs and the history, driven by the two retention settings on the admin page. */
class Retention
{
    /**
     * Deletes log lines and archived history rows older than the configured number of days (0 = keep forever).
     * Backups that are still on Drive are never touched here: only rows that were already removed.
     *
     * @return array{logs_deleted: int, history_deleted: int}
     */
    public function run(): array
    {
        $settings = Settings::make();
        $logs = 0;
        $history = 0;

        try {
            $days = $settings->logRetentionDays();
            if ($days > 0 && DriveLog::available()) {
                $logs = DriveLog::query()->where('created_at', '<', now()->subDays($days))->delete();
            }

            $days = $settings->historyRetentionDays();
            if ($days > 0 && DriveUpload::hasHistoryColumns()) {
                $old = DriveUpload::withArchived()->whereNotNull('deleted_at')->where('deleted_at', '<', now()->subDays($days));
                $ids = (clone $old)->pluck('id');
                $history = $old->delete();

                if ($ids->isNotEmpty() && DriveLog::available()) {
                    foreach ($ids->chunk(500) as $chunk) {
                        DriveLog::query()->whereIn('upload_id', $chunk->all())->delete();
                    }
                }
            }
        } catch (Throwable $exception) {
            report($exception);
        }

        return ['logs_deleted' => (int) $logs, 'history_deleted' => (int) $history];
    }
}
