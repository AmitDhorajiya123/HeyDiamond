<?php

namespace App\Console\Commands;

use App\Models\ImportLog;
use App\Services\CsvImportService;
use App\Traits\EncryptedId;
use Illuminate\Console\Command;
use Throwable;

class ImportParseFile extends Command
{
    use EncryptedId;

    protected $signature = 'import:parse-file {encrypted_id}';

    protected $description = 'Stage every row of an uploaded CSV into import_items.';

    public function handle(CsvImportService $service): int
    {
        $id = $this->decryptId($this->argument('encrypted_id'));
        $import = $id !== null ? ImportLog::query()->find($id) : null;

        if (!$import) {
            $this->error('Import not found for the given encrypted ID.');

            return self::FAILURE;
        }

        try {
            $result = $service->parse($import);
        } catch (Throwable $e) {
            $this->error('Parse failed: ' . $e->getMessage());

            return self::FAILURE;
        }

        $this->info(sprintf(
            'Import #%d: %d rows staged from %s.',
            $import->id,
            $result['rows'],
            $import->original_filename
        ));

        return self::SUCCESS;
    }
}
