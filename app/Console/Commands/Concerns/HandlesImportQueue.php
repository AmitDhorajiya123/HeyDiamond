<?php

namespace App\Console\Commands\Concerns;

use App\Models\ImportLog;
use Throwable;

trait HandlesImportQueue
{
    private const STALE_MINUTES = 60;

    protected function hasActiveImport(): bool
    {
        return ImportLog::query()
            ->whereIn('status', ['parsing', 'processing'])
            ->exists();
    }

    protected function retireStaleImports(string $status): void
    {
        ImportLog::query()
            ->where('status', $status)
            ->where('updated_at', '<=', now()->subMinutes(self::STALE_MINUTES))
            ->orderBy('id')
            ->each(function (ImportLog $import) use ($status) {
                $import->update([
                    'status' => 'failed',
                    'error_message' => mb_substr(sprintf(
                        'Stale "%s" state; auto-marked failed after %d minutes.',
                        $status,
                        self::STALE_MINUTES
                    ), 0, 500),
                ]);

                $this->warn(sprintf(
                    'Import #%d was stuck in "%s" and is now failed.',
                    $import->id,
                    $status
                ));
            });
    }

    protected function pickOldest(string $status): ?ImportLog
    {
        return ImportLog::query()
            ->where('status', $status)
            ->orderBy('created_at')
            ->orderBy('id')
            ->first();
    }

    protected function markFailed(ImportLog $import, string $stage, Throwable $e): void
    {
        $import->update([
            'status' => 'failed',
            'error_message' => mb_substr($stage.' failed: '.$e->getMessage(), 0, 500),
        ]);

        $this->error(sprintf(
            'Import #%d marked failed: %s',
            $import->id,
            $e->getMessage()
        ));
    }
}
