<?php

namespace App\Services;

use App\Models\Diamond;
use App\Models\ImportLog;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

/**
 * Two-stage CSV import pipeline.
 *
 * Stage 1 (parse): stream the CSV and insert each row into import_items,
 *                  where every CSV field has its own real, indexed column.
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
     * Reject anything that is not a real CSV. Some suppliers send XLSX files
     * with a .csv extension — detect that from the file signature.
     */
    public function validateUploadedFile(UploadedFile $file): void
    {
        if (strtolower($file->getClientOriginalExtension()) !== 'csv') {
            throw new RuntimeException('Only .csv files are allowed.');
        }

        $handle = fopen($file->getRealPath(), 'rb');

        if (! $handle) {
            throw new RuntimeException('Unable to open the uploaded file.');
        }

        $signature = fread($handle, 8);
        fclose($handle);

        if (str_starts_with($signature, "PK\x03\x04")) {
            throw new RuntimeException(
                'This file is an Excel workbook (.xlsx), not a CSV. Please export it as CSV and upload again.'
            );
        }

        if (str_starts_with($signature, "\xD0\xCF\x11\xE0")) {
            throw new RuntimeException('Legacy Excel (.xls) files are not supported. Please export as CSV.');
        }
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
            'mime' => $file->getMimeType() ?: 'text/csv',
            'file_type' => 'csv',
        ]);
    }

    /**
     * Stage 1 — stream the CSV into real import_items columns.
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

        $handle = fopen($path, 'rb');

        if (! $handle) {
            throw new RuntimeException('Unable to read the uploaded CSV.');
        }

        // Excel exports from some systems use old Mac-style CR-only line
        // endings. PHP's fgetcsv expects LF/CRLF and otherwise joins the
        // header with the first data row (for example, Member Comments +
        // PG-PV-1). Normalize only when the file is clearly CR-only.
        $probe = fread($handle, 8192);
        $firstCr = $probe === false ? false : strpos($probe, "\r");
        $firstLf = $probe === false ? false : strpos($probe, "\n");
        $crOnly = $firstCr !== false
            && ($firstLf === false || $firstCr < $firstLf)
            && substr($probe, $firstCr, 2) !== "\r\n";

        if ($probe !== false && $crOnly) {
            $contents = $probe.(stream_get_contents($handle) ?: '');
            $contents = str_replace(["\r\n", "\r"], "\n", $contents);
            fclose($handle);
            $handle = fopen('php://temp', 'w+b');
            fwrite($handle, $contents);
            rewind($handle);
        } else {
            rewind($handle);
        }

        // Strip UTF-8 BOM from the first header cell.
        $bom = fread($handle, 3);
        if ($bom !== "\xEF\xBB\xBF") {
            rewind($handle);
        }

        $headers = fgetcsv($handle);
        if (! $headers) {
            fclose($handle);
            throw new RuntimeException('The CSV file has no header row.');
        }

        // Some spreadsheet exports append empty columns after the final
        // supplier header. They carry no data and should not make an otherwise
        // valid 28-column supplier file fail validation.
        while ($headers && trim((string) end($headers)) === '') {
            array_pop($headers);
        }

        $columnIndexes = [];
        $seenColumns = [];

        foreach ($headers as $index => $header) {
            $key = $this->normaliseHeader((string) $header);
            $column = self::HEADER_TO_COLUMN[$key] ?? null;

            if (! $column) {
                fclose($handle);
                throw new RuntimeException(sprintf(
                    'Unsupported CSV column "%s" at position %d. The column names and count must match the supplier format exactly.',
                    trim((string) $header) ?: '(blank)',
                    $index + 1
                ));
            }

            if (isset($seenColumns[$column])) {
                fclose($handle);
                throw new RuntimeException(sprintf(
                    'Duplicate CSV column "%s" found at positions %d and %d. The column names and count must match the supplier format exactly.',
                    $key,
                    $seenColumns[$column] + 1,
                    $index + 1
                ));
            }

            $seenColumns[$column] = $index;
            $columnIndexes[$column] = $index;
        }

        if (! array_key_exists('stock_no', $columnIndexes)) {
            fclose($handle);
            throw new RuntimeException('The CSV header must contain a Stock ID / Stock No column.');
        }

        $missingColumns = array_values(array_diff(self::EXPECTED_COLUMNS, array_keys($columnIndexes)));
        if ($missingColumns) {
            fclose($handle);
            throw new RuntimeException(sprintf(
                'CSV format is incomplete. Missing required column(s): %s. The column names and count must match the supplier format exactly.',
                implode(', ', $missingColumns)
            ));
        }

        $staged = 0;
        $buffer = [];
        $rowNumber = 1; // header is row 1
        $timestamp = now()->toDateTimeString();

        try {
            while (($row = fgetcsv($handle)) !== false) {
                $rowNumber++;

                if ($this->isEmptyRow($row)) {
                    continue;
                }

                while (count($row) > count($headers) && trim((string) end($row)) === '') {
                    array_pop($row);
                }

                if (count($row) !== count($headers)) {
                    throw new RuntimeException(sprintf(
                        'CSV row %d has %d columns; expected exactly %d columns to match the header.',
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
                    $record[$column] = $value === null ? null : (string) $value;
                }

                $buffer[] = $record;

                if (count($buffer) >= self::CHUNK_INSERT) {
                    DB::table('import_items')->insert($buffer);
                    $staged += count($buffer);
                    $buffer = [];
                }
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
            fclose($handle);
        }

        // Store the original CSV column order (DB column names) so exports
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

                        // CSV imports are always "against" the authenticated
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
            if ($cell !== null && trim((string) $cell) !== '') {
                return false;
            }
        }

        return true;
    }
}
