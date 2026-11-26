<?php

namespace App\Console\Commands;

use App\Models\ImportLog;
use App\Services\CsvImportService;
use App\Traits\EncryptedId;
use Illuminate\Console\Command;
use Throwable;

class ImportProcessRows extends Command
{
    use EncryptedId;

    protected $signature = 'import:process-rows {encrypted_id}';

    protected $description = 'Upsert staged import_items into the diamonds table.';

    public function handle(CsvImportService $service): int
    {
        $id = $this->decryptId($this->argument('encrypted_id'));
        $import = $id !== null ? ImportLog::query()->find($id) : null;

        if (!$import) {
            $this->error('Import not found for the given encrypted ID.');

            return self::FAILURE;
        }

        try {
            $result = $service->process($import);
        } catch (Throwable $e) {
            $this->error('Processing failed: ' . $e->getMessage());

            return self::FAILURE;
        }

        $this->info(sprintf(
            'Import #%d: %d processed, %d failed, %d skipped.',
            $import->id,
            $result['processed'],
            $result['failed'],
            $result['skipped']
        ));

        return self::SUCCESS;
    }
}
