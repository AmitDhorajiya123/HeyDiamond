<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\HandlesImportQueue;
use App\Services\CsvImportService;
use Illuminate\Console\Command;
use Throwable;

class ImportParsePending extends Command
{
    use HandlesImportQueue;

    protected $signature = 'import:parse-pending';

    protected $description = 'Stage the oldest uploaded CSV or XLSX file into import_items.';

    public function handle(CsvImportService $service): int
    {
        $this->retireStaleImports('parsing');

        if ($this->hasActiveImport()) {
            $this->line('An import is already in progress; skipping this run.');

            return self::SUCCESS;
        }

        $import = $this->pickOldest('uploaded');

        if (! $import) {
            $this->line('No uploaded file waiting to be staged.');

            return self::SUCCESS;
        }

        $this->line(sprintf('Staging import #%d: %s', $import->id, $import->original_filename));

        try {
            $result = $service->parse($import);
            $this->line(sprintf('Staged %d row(s).', $result['rows']));
        } catch (Throwable $e) {
            $this->markFailed($import, 'Parse', $e);
        }

        return self::SUCCESS;
    }
}
