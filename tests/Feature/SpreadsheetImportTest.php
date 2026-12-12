<?php

namespace Tests\Feature;

use App\Models\ImportLog;
use App\Services\CsvImportService;
use Illuminate\Http\UploadedFile;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Schema;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use Tests\TestCase;

class SpreadsheetImportTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::dropIfExists('import_items');
        Schema::dropIfExists('imports');

        Schema::create('imports', function (Blueprint $table) {
            $table->id();
            $table->string('original_filename');
            $table->string('stored_path');
            $table->string('file_type', 10);
            $table->string('mime')->nullable();
            $table->json('header_order')->nullable();
            $table->unsignedBigInteger('size_bytes')->default(0);
            $table->string('status', 20)->default('uploaded');
            $table->unsignedInteger('row_count')->default(0);
            $table->unsignedInteger('processed_count')->default(0);
            $table->unsignedInteger('failed_count')->default(0);
            $table->text('error_message')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
        });

        Schema::create('import_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('import_id');
            $table->unsignedInteger('row_number');
            foreach ([
                'stock_no', 'lab', 'status_value', 'city', 'country', 'report_no', 'shape',
                'carat', 'color', 'fancy_color', 'fancy_color_intensity', 'clarity',
                'price_per_ct', 'amount', 'cut', 'polish', 'symmetry', 'fluorescence',
                'measurement', 'ratio', 'depth', 'table_percentage', 'laser_scribe',
                'growth_type', 'image_link', 'video_link', 'certificate_link', 'member_comments',
                'status', 'action', 'error_message',
            ] as $column) {
                $table->text($column)->nullable();
            }
            $table->unsignedBigInteger('diamond_id')->nullable();
            $table->timestamps();
        });
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('import_items');
        Schema::dropIfExists('imports');

        parent::tearDown();
    }

    private const HEADERS = [
        'STOCK ID', 'LAB', 'STATUS', 'CITY', 'COUNTRY', 'REPORT#', 'SHAPE', 'CARAT',
        'COLOR', 'FANCY COLOR', 'FANCY COLOR INTENSITY', 'CLARITY', 'PR/CT', 'AMOUNT',
        'CUT', 'POLISH', 'SYMMETRY', 'FLUORESCENCE', 'MEASUREMENTS', 'RATIO', 'DEPTH',
        'TABLE%', 'LASER SCRIBE', 'GROWTH TYPE', 'IMAGE LINK', 'VIDEO LINK',
        'CERTIFICATE LINK', 'MEMBER COMMENTS',
    ];

    public function test_csv_file_is_validated_and_streamed_into_staging(): void
    {
        $content = $this->csvContent();
        $path = $this->temporaryFile('csv', $content);

        try {
            $upload = new UploadedFile($path, 'supplier.csv', 'text/csv', UPLOAD_ERR_OK, true);
            $service = app(CsvImportService::class);
            $this->assertSame('csv', $service->validateUploadedFile($upload));

            $result = $this->parseStoredFile($path, 'supplier.csv', 'csv', $content);

            $this->assertSame(1, $result['rows']);
            $this->assertDatabaseHas('import_items', [
                'stock_no' => 'STOCK-CSV-1',
                'report_no' => 'REPORT-CSV-1',
                'status' => 'pending',
            ]);
        } finally {
            @unlink($path);
        }
    }

    public function test_xlsx_file_is_validated_and_streamed_into_staging(): void
    {
        $path = $this->temporaryPath('xlsx');
        $this->writeXlsx($path);
        $content = file_get_contents($path);

        try {
            $upload = new UploadedFile(
                $path,
                'supplier.xlsx',
                'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                UPLOAD_ERR_OK,
                true
            );
            $service = app(CsvImportService::class);
            $this->assertSame('xlsx', $service->validateUploadedFile($upload));

            $result = $this->parseStoredFile($path, 'supplier.xlsx', 'xlsx', $content);

            $this->assertSame(1, $result['rows']);
            $this->assertDatabaseHas('import_items', [
                'stock_no' => 'STOCK-XLSX-1',
                'report_no' => 'REPORT-XLSX-1',
                'status' => 'pending',
            ]);
        } finally {
            @unlink($path);
        }
    }

    private function parseStoredFile(string $sourcePath, string $filename, string $fileType, string $content): array
    {
        Storage::fake('local');
        $storedPath = 'imports/'.$filename;
        Storage::disk('local')->put($storedPath, $content);

        $import = ImportLog::query()->create([
            'original_filename' => $filename,
            'stored_path' => $storedPath,
            'file_type' => $fileType,
            'mime' => $fileType === 'xlsx' ? 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' : 'text/csv',
            'size_bytes' => filesize($sourcePath),
            'status' => 'uploaded',
        ]);

        return app(CsvImportService::class)->parse($import);
    }

    private function csvContent(): string
    {
        $handle = fopen('php://temp', 'w+b');
        fputcsv($handle, self::HEADERS);
        fputcsv($handle, $this->sampleRow('STOCK-CSV-1', 'REPORT-CSV-1'));
        rewind($handle);
        $content = stream_get_contents($handle);
        fclose($handle);

        return $content;
    }

    private function writeXlsx(string $path): void
    {
        $writer = new Writer();
        $writer->openToFile($path);
        $writer->addRow(Row::fromValues(self::HEADERS));
        $writer->addRow(Row::fromValues($this->sampleRow('STOCK-XLSX-1', 'REPORT-XLSX-1')));
        $writer->close();
    }

    private function sampleRow(string $stockNo, string $reportNo): array
    {
        return [
            $stockNo, 'IGI', 'Available', 'Mumbai', 'India', $reportNo, 'Round', '1.00',
            'D', '', '', 'VS1', '100', '100', 'Excellent', 'Excellent', 'Excellent',
            'NONE', '6.50x6.52x3.90', '1.00', '62', '57', '', '', '', '', '', '',
        ];
    }

    private function temporaryFile(string $extension, string $content): string
    {
        $path = $this->temporaryPath($extension);
        file_put_contents($path, $content);

        return $path;
    }

    private function temporaryPath(string $extension): string
    {
        $temporaryPath = tempnam(sys_get_temp_dir(), 'diamond-import-');
        $path = $temporaryPath.'.'.$extension;
        rename($temporaryPath, $path);

        return $path;
    }
}
