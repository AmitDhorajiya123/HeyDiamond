<?php

namespace App\Services;

use App\Models\Diamond;
use App\Models\ImportLog;
use App\Models\User;
use DateTimeInterface;
use Generator;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use OpenSpout\Reader\XLSX\Reader as XlsxReader;
use RuntimeException;
use Throwable;

/**
 * Two-stage CSV/XLSX import pipeline.
 *
 * Stage 1 (parse): stream CSV/XLSX rows into import_items, where each field
 *                  has its own real, indexed column.
 * Stage 2 (process): walk pending import_items one by one and upsert them
 *                    into the diamonds table.
 *
 * The supplier format is fixed, so no JSON blob is used — wide rows are
 * cheaper to insert, index, inspect and process that way.
 */
class CsvImportService
{
    public const CHUNK_INSERT = 1000;

    public const CHUNK_PROCESS = 200;

    /** CSV header (normalised) → import_items column. */
    private const HEADER_TO_COLUMN = [
        'STOCK ID' => 'stock_no',
        'STOCK NO' => 'stock_no',
        'STOCK#' => 'stock_no',
        'STOCKNO' => 'stock_no',
        'MFGID' => 'stock_no',
        'LAB' => 'lab',
        'STATUS' => 'status_value',
        'CITY' => 'city',
        'COUNTRY' => 'country',
        'REPORT#' => 'report_no',
        'REPORT #' => 'report_no',
        'REPORT NO' => 'report_no',
        'REPORTNO' => 'report_no',
        'SHAPE' => 'shape',
        'CARAT' => 'carat',
        'CTS' => 'carat',
        'WEIGHT' => 'carat',
        'COLOR' => 'color',
        'FANCY COLOR' => 'fancy_color',
        'FANCYCOLOR' => 'fancy_color',
        'FANCY COLOR INTENSITY' => 'fancy_color_intensity',
        'FANCYCOLORINTENSITY' => 'fancy_color_intensity',
        'CLARITY' => 'clarity',
        'PR/CT' => 'price_per_ct',
        'PR / CT' => 'price_per_ct',
        'PRICE/CT' => 'price_per_ct',
        'AMOUNT' => 'amount',
        'TOTAL PRICE' => 'amount',
        'TOTALPRICE' => 'amount',
        'CUT' => 'cut',
        'POLISH' => 'polish',
        'SYMMETRY' => 'symmetry',
        'FLUORESCENCE' => 'fluorescence',
        'FLUORESCENCE INTENSITY' => 'fluorescence',
        'MEASUREMENT' => 'measurement',
        'MEASUREMENTS' => 'measurement',
        'RATIO' => 'ratio',
        'DEPTH%' => 'depth',
        'DEPTH' => 'depth',
        'TABLE%' => 'table_percentage',
        'TABLE' => 'table_percentage',
        'LASER SCRIBE' => 'laser_scribe',
        'LASERSCRIBE' => 'laser_scribe',
        'GROWTH TYPE' => 'growth_type',
        'GROWTHTYPE' => 'growth_type',
        'IMAGE LINK' => 'image_link',
        'IMAGELINK' => 'image_link',
        'VIDEO LINK' => 'video_link',
        'VIDEOLINK' => 'video_link',
        'CERTIFICATE LINK' => 'certificate_link',
        'CERTIFICATELINK' => 'certificate_link',
        'REPORT LINK' => 'certificate_link',
        'REPORTLINK' => 'certificate_link',
        'MEMBER COMMENTS' => 'member_comments',
        'MEMBERCOMMENTS' => 'member_comments',
    ];

    /** Every supplier column required by the fixed import format. */
    private const EXPECTED_COLUMNS = [
        'stock_no', 'lab', 'status_value', 'city', 'country', 'report_no',
        'shape', 'carat', 'color', 'fancy_color', 'fancy_color_intensity',
        'clarity', 'price_per_ct', 'amount', 'cut', 'polish', 'symmetry',
        'fluorescence', 'measurement', 'ratio', 'depth', 'table_percentage',
        'laser_scribe', 'growth_type', 'image_link', 'video_link',
        'certificate_link', 'member_comments',
    ];

    /** import_items column → diamonds column. */
    private const COLUMN_TO_DIAMOND = [
        'stock_no' => 'stockNo',
        'lab' => 'lab',
        'status_value' => 'status',
        'city' => 'city',
        'country' => 'country',
        'report_no' => 'reportNo',
        'shape' => 'shape',
        'carat' => 'weight',
        'color' => 'color',
        'fancy_color' => 'fancyColor',
        'fancy_color_intensity' => 'fancyColorIntensity',
        'clarity' => 'clarity',
        'price_per_ct' => 'pricePerCt',
        'amount' => 'totalPrice',
        'cut' => 'cut',
        'polish' => 'polish',
        'symmetry' => 'symmetry',
        'fluorescence' => 'fluorescenceIntensity',
        'measurement' => 'measurements',
        'ratio' => 'ratio',
        'depth' => 'depth',
        'table_percentage' => 'table',
        'laser_scribe' => 'laserInscription',
        'growth_type' => 'growthType',
        'image_link' => 'imageLink',
        'video_link' => 'videoLink',
        'certificate_link' => 'certiFile',
        'member_comments' => 'memberComment',
    ];

    /**
     * Validate the extension and file signature before creating an import.
     */
    public function validateUploadedFile(UploadedFile $file): string
    {
        $fileType = strtolower($file->getClientOriginalExtension());

        if ($fileType === 'xls') {
            throw new RuntimeException('Legacy Excel (.xls) files are not supported. Save the workbook as .xlsx or CSV and upload it again.');
        }

        if (! in_array($fileType, ['csv', 'xlsx'], true)) {
            throw new RuntimeException('Only CSV (.csv) and Excel (.xlsx) files are allowed.');
        }

        $handle = fopen($file->getRealPath(), 'rb');

        if (! $handle) {
            throw new RuntimeException('Unable to open the uploaded file.');
        }

        try {
            $signature = fread($handle, 8);
        } finally {
            fclose($handle);
        }

        if ($fileType === 'xlsx') {
            if (! str_starts_with((string) $signature, "PK\x03\x04")) {
                throw new RuntimeException('The .xlsx file is invalid or corrupted.');
            }

            $archive = new \ZipArchive();
            if ($archive->open($file->getRealPath()) !== true) {
                throw new RuntimeException('The .xlsx file is invalid or corrupted.');
            }

            $isWorkbook = $archive->locateName('[Content_Types].xml') !== false
                && $archive->locateName('xl/workbook.xml') !== false;
            $archive->close();

            if (! $isWorkbook) {
                throw new RuntimeException('The uploaded .xlsx file is not a valid Excel workbook.');
            }
        } else {
            if (str_starts_with((string) $signature, "PK\x03\x04")) {
                throw new RuntimeException('This is an Excel workbook. Please upload it with the .xlsx extension.');
            }

            if (str_starts_with((string) $signature, "\xD0\xCF\x11\xE0")) {
                throw new RuntimeException('Legacy Excel (.xls) files are not supported. Save the workbook as .xlsx or CSV.');
            }

            if ($signature === '' || str_contains((string) $signature, "\x00")) {
                throw new RuntimeException('The uploaded CSV file is empty or is not a valid text CSV.');
            }
        }

        return $fileType;
    }

    /**
     * Move the uploaded file into storage and record its path on the log row.
     */
    public function storeUploadedFile(ImportLog $import, UploadedFile $file): void
    {
        Storage::disk('local')->makeDirectory('imports');

        $filename = sprintf('import_%d_%s', $import->id, $file->getClientOriginalName());
        $path = 'imports/'.$filename;

        Storage::disk('local')->putFileAs('imports', $file, $filename);

        $import->update([
            'stored_path' => $path,
            'size_bytes' => $file->getSize(),
            'mime' => $file->getMimeType() ?: ($this->fileTypeFor($file) === 'xlsx'
                ? 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'
                : 'text/csv'),
            'file_type' => $this->fileTypeFor($file),
        ]);
    }

    private function fileTypeFor(UploadedFile $file): string
    {
        return strtolower($file->getClientOriginalExtension());
    }

    /**
     * Yield rows from a CSV or the first worksheet of an XLSX workbook.
     * Both readers stream rows so large workbooks are not loaded into memory.
     *
     * @return Generator<int, array<int, mixed>>
     */
    private function readRows(string $path, string $fileType): Generator
    {
        if ($fileType === 'xlsx') {
            $reader = new XlsxReader();
            $reader->open($path);

            try {
                foreach ($reader->getSheetIterator() as $sheet) {
                    foreach ($sheet->getRowIterator() as $row) {
                        yield $row->toArray();
                    }

                    // Import the first worksheet only, which is the standard
                    // sheet used by supplier inventory workbooks.
                    break;
                }
            } finally {
                $reader->close();
            }

            return;
        }

        $handle = fopen($path, 'rb');
        if (! $handle) {
            throw new RuntimeException('Unable to read the uploaded CSV.');
        }

        try {
            // Preserve support for old Mac CR-only CSV exports without
            // holding large files in memory. Normal LF/CRLF files stay direct.
            $probe = fread($handle, 8192);
            $firstCr = $probe === false ? false : strpos($probe, "\r");
            $firstLf = $probe === false ? false : strpos($probe, "\n");
            $crOnly = $firstCr !== false
                && ($firstLf === false || $firstCr < $firstLf)
                && substr($probe, $firstCr, 2) !== "\r\n";

            if ($probe !== false && $crOnly) {
                $normalized = tmpfile();
                if (! $normalized) {
                    throw new RuntimeException('Unable to prepare the uploaded CSV for parsing.');
                }

                rewind($handle);
                $pendingCarriageReturn = false;
                while (! feof($handle)) {
                    $chunk = fread($handle, 1024 * 1024);
                    if ($chunk === false) {
                        fclose($normalized);
                        throw new RuntimeException('Unable to read the uploaded CSV.');
                    }

                    if ($pendingCarriageReturn) {
                        $chunk = "\r".$chunk;
                        $pendingCarriageReturn = false;
                    }

                    if (! feof($handle) && str_ends_with($chunk, "\r")) {
                        $chunk = substr($chunk, 0, -1);
                        $pendingCarriageReturn = true;
                    }

                    fwrite($normalized, str_replace(["\r\n", "\r"], "\n", $chunk));
                }

                if ($pendingCarriageReturn) {
                    fwrite($normalized, "\n");
                }

                fclose($handle);
                $handle = $normalized;
                rewind($handle);
            } else {
                rewind($handle);
            }

            $bom = fread($handle, 3);
            if ($bom !== "\xEF\xBB\xBF") {
                rewind($handle);
            }

            while (($row = fgetcsv($handle)) !== false) {
                yield $row;
            }
        } finally {
            if (is_resource($handle)) {
                fclose($handle);
            }
        }
    }

    private function cellToString(mixed $value): string
    {
        if ($value instanceof DateTimeInterface) {
            return $value->format('Y-m-d H:i:s');
        }

        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        if (is_scalar($value) || $value === null) {
            return (string) $value;
        }

        return '';
    }

    /**
     * Stage 1 — stream CSV/XLSX rows into real import_items columns.
     *
     * @return array{rows:int, headers:array<int,string>}
     */
    public function parse(ImportLog $import): array
    {
        $path = Storage::disk('local')->path($import->stored_path);

        if (! is_file($path)) {
            throw new RuntimeException('The uploaded file is missing from storage.');
        }

        // A fresh parse replaces any previously staged rows.
        DB::table('import_items')->where('import_id', $import->id)->delete();

        $import->update([
            'status' => 'parsing',
            'row_count' => 0,
            'processed_count' => 0,
            'failed_count' => 0,
            'error_message' => null,
            'completed_at' => null,
        ]);

        $rows = $this->readRows($path, $import->file_type ?: 'csv');
        $rows->rewind();
        $headers = $rows->valid() ? $rows->current() : null;

        if (! is_array($headers) || $headers === []) {
            throw new RuntimeException('The spreadsheet file has no header row.');
        }

        // Some spreadsheet exports append empty columns after the final
        // supplier header. They carry no data and should not make an otherwise
        // valid 28-column supplier file fail validation.
        while ($headers && trim($this->cellToString(end($headers))) === '') {
            array_pop($headers);
        }

        $columnIndexes = [];
        $seenColumns = [];

        foreach ($headers as $index => $header) {
            $key = $this->normaliseHeader($this->cellToString($header));
            $column = self::HEADER_TO_COLUMN[$key] ?? null;

            if (! $column) {
                throw new RuntimeException(sprintf(
                    'Unsupported spreadsheet column "%s" at position %d. The column names and count must match the supplier format exactly.',
                    $this->cellToString($header) ?: '(blank)',
                    $index + 1
                ));
            }

            if (isset($seenColumns[$column])) {
                throw new RuntimeException(sprintf(
                    'Duplicate spreadsheet column "%s" found at positions %d and %d. The column names and count must match the supplier format exactly.',
                    $key,
                    $seenColumns[$column] + 1,
                    $index + 1
                ));
            }

            $seenColumns[$column] = $index;
            $columnIndexes[$column] = $index;
        }

        if (! array_key_exists('stock_no', $columnIndexes)) {
            throw new RuntimeException('The spreadsheet header must contain a Stock ID / Stock No column.');
        }

        $missingColumns = array_values(array_diff(self::EXPECTED_COLUMNS, array_keys($columnIndexes)));
        if ($missingColumns) {
            throw new RuntimeException(sprintf(
                'Spreadsheet format is incomplete. Missing required column(s): %s. The column names and count must match the supplier format exactly.',
                implode(', ', $missingColumns)
            ));
        }

        $staged = 0;
        $buffer = [];
        $rowNumber = 1; // header is row 1
        $timestamp = now()->toDateTimeString();

        try {
            $rows->next(); // the first row contains headers
            while ($rows->valid()) {
                $row = $rows->current();
                $rowNumber++;

                if ($this->isEmptyRow($row)) {
                    $rows->next();
                    continue;
                }

                while (count($row) > count($headers) && trim($this->cellToString(end($row))) === '') {
                    array_pop($row);
                }

                if (count($row) !== count($headers)) {
                    throw new RuntimeException(sprintf(
                        'Spreadsheet row %d has %d columns; expected exactly %d columns to match the header.',
                        $rowNumber,
                        count($row),
                        count($headers)
                    ));
                }

                $record = [
                    'import_id' => $import->id,
                    'row_number' => $rowNumber,
                    'status' => 'pending',
                    'created_at' => $timestamp,
                    'updated_at' => $timestamp,
                ];

                foreach ($columnIndexes as $column => $index) {
                    $value = $row[$index] ?? '';
                    $record[$column] = $value === null ? null : $this->cellToString($value);
                }

                $buffer[] = $record;

                if (count($buffer) >= self::CHUNK_INSERT) {
                    DB::table('import_items')->insert($buffer);
                    $staged += count($buffer);
                    $buffer = [];
                }

                $rows->next();
            }

            if ($buffer) {
                DB::table('import_items')->insert($buffer);
                $staged += count($buffer);
            }
        } catch (Throwable $e) {
            // Never leave partially staged data from an invalid file.
            DB::table('import_items')->where('import_id', $import->id)->delete();
            throw $e;
        } finally {
            unset($rows);
        }

        // Store the original spreadsheet column order (DB column names) so exports
        // reproduce the same sequence as the uploaded file.
        $headerOrder = [];
        foreach ($columnIndexes as $column => $index) {
            $headerOrder[$index] = $column;
        }
        ksort($headerOrder);
        $headerOrder = array_values($headerOrder);

        $import->update([
            'status' => 'parsed',
            'row_count' => $staged,
            'processed_count' => 0,
            'failed_count' => 0,
            'header_order' => $headerOrder,
        ]);

        return ['rows' => $staged, 'headers' => $headers];
    }

    /**
     * Stage 2 — map and upsert staged rows into diamonds, one at a time.
     *
     * @return array{processed:int, failed:int, skipped:int}
     */
    public function process(ImportLog $import): array
    {
        if ($import->status === 'completed') {
            return [
                'processed' => (int) $import->processed_count,
                'failed' => (int) $import->failed_count,
                'skipped' => 0,
            ];
        }

        $import->update(['status' => 'processing', 'error_message' => null]);

        $processed = (int) $import->processed_count;
        $failed = (int) $import->failed_count;

        $columns = array_merge(
            ['id', 'status', 'diamond_id'],
            array_keys(self::COLUMN_TO_DIAMOND)
        );

        DB::table('import_items')
            ->select($columns)
            ->where('import_id', $import->id)
            ->where('status', 'pending')
            ->chunkById(self::CHUNK_PROCESS, function ($items) use (&$processed, &$failed, $import) {
                foreach ($items as $item) {
                    try {
                        $data = $this->mapItem($item);

                        // File imports are always "against" the authenticated
                        // user who uploaded the file. API-synced diamonds use
                        // the same morph column with ApiClient as the source.
                        if ($import->user_id !== null) {
                            $data['source_type'] = User::class;
                            $data['source_id'] = (int) $import->user_id;
                        }

                        $reportNo = trim((string) ($data['reportNo'] ?? ''));
                        $stockNo = trim((string) ($data['stockNo'] ?? ''));

                        if ($reportNo === '' && $stockNo === '') {
                            DB::table('import_items')->where('id', $item->id)->update([
                                'status' => 'failed',
                                'error_message' => 'Missing Report No / Stock ID.',
                                'updated_at' => now()->toDateTimeString(),
                            ]);
                            $failed++;

                            continue;
                        }

                        // Report No is the primary identity; Stock No is only
                        // used when the supplier file has no report number.
                        $diamond = $reportNo !== ''
                            ? Diamond::query()->where('reportNo', $reportNo)->first()
                            : null;

                        if (! $diamond && $stockNo !== '') {
                            $diamond = Diamond::query()->where('stockNo', $stockNo)->first();
                        }

                        if ($diamond) {
                            // A supplier refresh must not overwrite an active reservation.
                            if ($diamond->lock_status !== null
                                && ($diamond->lock_expires_at === null || $diamond->lock_expires_at->isFuture())) {
                                unset($data['status']);
                            }

                            $diamond->fill($data)->save();
                            $action = 'updated';
                        } else {
                            $diamond = Diamond::query()->create($data);
                            $action = 'added';
                        }

                        DB::table('import_items')->where('id', $item->id)->update([
                            'status' => 'processed',
                            'diamond_id' => $diamond->id,
                            'action' => $action,
                            'error_message' => null,
                            'updated_at' => now()->toDateTimeString(),
                        ]);
                        $processed++;
                    } catch (Throwable $e) {
                        DB::table('import_items')->where('id', $item->id)->update([
                            'status' => 'failed',
                            'error_message' => mb_substr($e->getMessage(), 0, 500),
                            'updated_at' => now()->toDateTimeString(),
                        ]);
                        $failed++;
                    }
                }

                // Publish progress so the UI poll can show it on large files.
                $import->update([
                    'processed_count' => $processed,
                    'failed_count' => $failed,
                ]);
            });

        $pending = DB::table('import_items')
            ->where('import_id', $import->id)
            ->where('status', 'pending')
            ->count();

        $import->update([
            'status' => $pending === 0 ? 'completed' : 'parsed',
            'processed_count' => $processed,
            'failed_count' => $failed,
            'completed_at' => $pending === 0 ? now() : null,
        ]);

        return [
            'processed' => $processed,
            'failed' => $failed,
            'skipped' => $pending,
        ];
    }

    /**
     * Map one staged row (already split into columns) to diamond fields.
     * Empty cells are skipped so they never wipe existing diamond data.
     */
    private function mapItem(object $item): array
    {
        $data = [];

        foreach (self::COLUMN_TO_DIAMOND as $source => $destination) {
            $value = $item->{$source} ?? null;

            if ($value !== null && trim((string) $value) !== '') {
                $data[$destination] = trim((string) $value);
            }
        }

        return $data;
    }

    private function normaliseHeader(string $header): string
    {
        $header = preg_replace('/^\x{EF}\x{BB}\x{BF}/u', '', $header);
        $header = strtoupper(trim($header));
        $header = preg_replace('/\s+/', ' ', $header) ?? $header;

        return $header;
    }

    private function isEmptyRow(array $row): bool
    {
        foreach ($row as $cell) {
            if (trim($this->cellToString($cell)) !== '') {
                return false;
            }
        }

        return true;
    }
}
