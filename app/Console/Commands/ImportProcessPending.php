<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\HandlesImportQueue;
use App\Services\CsvImportService;
use Illuminate\Console\Command;
use Throwable;

class ImportProcessPending extends Command
{
    use HandlesImportQueue;

    protected $signature = 'import:process-pending';

    protected $description = 'Insert the oldest staged import into the diamonds table.';

    public function handle(CsvImportService $service): int
    {
        $this->retireStaleImports('processing');

        if ($this->hasActiveImport()) {
            $this->line('An import is already in progress; skipping this run.');

            return self::SUCCESS;
        }

        $import = $this->pickOldest('parsed');

        if (! $import) {
            $this->line('No staged import waiting to be processed.');

            return self::SUCCESS;
        }

        $this->line(sprintf('Processing import #%d: %s', $import->id, $import->original_filename));

        try {
            $result = $service->process($import);
            $this->line(sprintf(
                'Processed: %d success, %d failed, %d skipped.',
                $result['processed'],
                $result['failed'],
                $result['skipped']
            ));
        } catch (Throwable $e) {
            $this->markFailed($import, 'Process', $e);
        }

        return self::SUCCESS;
    }
}
