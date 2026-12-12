<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ImportItem;
use App\Models\ImportLog;
use App\Services\CsvImportService;
use App\Traits\EncryptedId;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class ImportApiController extends Controller
{
    use EncryptedId;

    public function __construct(private readonly CsvImportService $importService) {}

    /**
     * Paginated import log list.
     */
    public function index(Request $request): JsonResponse
    {
        $perPage = max(1, min(100, (int) $request->input('per_page', 10)));

        $query = ImportLog::query()->with(['apiClient', 'user']);

        // Admins see every import; client users only see their own uploads.
        if (! $this->isAdmin($request)) {
            $query->where('user_id', $request->user()?->id);
        }

        $paginator = $query->latest()->paginate($perPage);

        return response()->json([
            'success' => true,
            'data' => $paginator->getCollection()->map(fn (ImportLog $import) => $this->payload($import))->values()->all(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ]);
    }

    /**
     * One import log row plus staged-row and error previews.
     */
    public function show(Request $request, string $encrypted_id): JsonResponse
    {
        $import = $this->findImport($request, $encrypted_id);

        if (! $import) {
            return $this->notFound();
        }

        $errors = ImportItem::query()
            ->where('import_id', $import->id)
            ->where('status', 'failed')
            ->orderBy('row_number')
            ->limit(10)
            ->get(['row_number', 'error_message'])
            ->map(fn (ImportItem $item) => [
                'row_number' => (int) $item->row_number,
                'error' => $item->error_message,
            ])
            ->all();

        $rows = ImportItem::query()
            ->where('import_id', $import->id)
            ->orderBy('row_number')
            ->limit(10)
            ->get()
            ->map(fn (ImportItem $item) => [
                'row_number' => (int) $item->row_number,
                'stock_no' => $item->stock_no,
                'lab' => $item->lab,
                'shape' => $item->shape,
                'carat' => $item->carat,
                'color' => $item->color,
                'fancy_color' => $item->fancy_color,
                'clarity' => $item->clarity,
                'price_per_ct' => $item->price_per_ct,
                'amount' => $item->amount,
                'certificate_link' => $item->certificate_link,
                'status' => $item->status,
            ])
            ->all();

        return response()->json([
            'success' => true,
            'data' => array_merge($this->payload($import), [
                'recent_errors' => $errors,
                'recent_rows' => $rows,
            ]),
        ]);
    }

    /**
     * Upload a CSV or XLSX file. Only one log row is created; parsing runs later.
     */
    public function store(Request $request): JsonResponse
    {
        if ($this->isAdmin($request)) {
            return response()->json([
                'success' => false,
                'message' => 'File upload is available to client users only.',
            ], 403);
        }

        $validated = $request->validate([
            'file' => ['required', 'file', 'max:102400'],
        ]);

        /** @var UploadedFile $file */
        $file = $validated['file'];

        try {
            $fileType = $this->importService->validateUploadedFile($file);
        } catch (RuntimeException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }

        $import = ImportLog::query()->create([
            'original_filename' => $file->getClientOriginalName(),
            'stored_path' => '',
            'file_type' => $fileType,
            'mime' => $file->getMimeType() ?: ($fileType === 'xlsx'
                ? 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'
                : 'text/csv'),
            'size_bytes' => $file->getSize(),
            'user_id' => $request->user()?->id,
            'status' => 'uploaded',
        ]);

        try {
            $this->importService->storeUploadedFile($import, $file);
        } catch (Throwable $e) {
            $import->delete();

            return response()->json([
                'success' => false,
                'message' => 'Failed to store the uploaded file: '.$e->getMessage(),
            ], 500);
        }

        return response()->json([
            'success' => true,
            'data' => $this->payload($import->fresh()),
            'message' => strtoupper($fileType).' file uploaded. Run the parse command to stage its rows.',
        ], 201);
    }

    /**
     * Delete the log (items cascade) and remove the stored file.
     */
    public function destroy(Request $request, string $encrypted_id): JsonResponse
    {
        $import = $this->findImport($request, $encrypted_id);

        if (! $import) {
            return $this->notFound();
        }

        if ($import->stored_path && Storage::disk('local')->exists($import->stored_path)) {
            Storage::disk('local')->delete($import->stored_path);
        }

        $import->delete();

        return response()->json([
            'success' => true,
            'message' => 'Import deleted.',
        ]);
    }

    /**
     * Download processed or failed rows as a dynamically generated CSV file.
     */
    public function export(Request $request, string $encrypted_id, string $type)
    {
        $import = $this->findImport($request, $encrypted_id);

        if (! $import) {
            return $this->notFound();
        }

        if (! in_array($type, ['processed', 'failed'], true)) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid export type.',
            ], 422);
        }

        $status = $type === 'processed' ? 'processed' : 'failed';

        // Use the original CSV column order if stored, falling back to schema order.
        $internal = ['id', 'import_id', 'row_number', 'status', 'diamond_id', 'error_message', 'action', 'created_at', 'updated_at'];
        if ($import->header_order) {
            $storedOrder = is_array($import->header_order) ? $import->header_order : json_decode($import->header_order, true) ?? [];
            $columns = array_values(array_filter($storedOrder, fn (string $col) => ! in_array($col, $internal, true)));
        } else {
            $columns = collect(Schema::getColumnListing('import_items'))
                ->filter(fn (string $col) => ! in_array($col, $internal, true))
                ->values()
                ->all();
        }

        // Failed exports include the error_message column before the status column
        if ($status === 'failed') {
            $columns[] = 'error_message';
        }

        $baseName = preg_replace('/[^A-Za-z0-9_-]/', '_', pathinfo($import->original_filename, PATHINFO_FILENAME) ?? 'import');
        $fileName = "{$baseName}_{$type}.csv";

        $displayNames = $this->supplierColumnNames();

        // Build header line once
        $headerDisplay = array_map(fn (string $col) => $displayNames[$col] ?? $col, $columns);
        $headerDisplay[] = $displayNames['status'] ?? 'STATUS';
        $headerLine = '"'.implode('","', array_map(fn (string $c) => str_replace('"', '""', $c), $headerDisplay)).'"'."\r\n";

        return new StreamedResponse(function () use ($import, $columns, $status, $headerLine) {
            // Clear any buffered output so the CSV starts cleanly
            while (ob_get_level() > 0) {
                ob_end_clean();
            }

            $handle = fopen('php://output', 'w');
            if (! $handle) {
                return;
            }

            // Header row - first line, no blank row before it
            fwrite($handle, $headerLine);

            // Data rows, streamed in chunks
            ImportItem::query()
                ->where('import_id', $import->id)
                ->where('status', $status)
                ->orderBy('row_number')
                ->chunk(500, function ($rows) use ($handle, $columns, $status) {
                    foreach ($rows as $row) {
                        $rowData = [];
                        foreach ($columns as $col) {
                            $rowData[] = $row->{$col} ?? null;
                        }

                        // Final status column
                        if ($status === 'processed') {
                            $action = $row->action ?? 'added';
                            $rowData[] = $action === 'updated' ? 'successfully updated' : 'successfully added';
                        } else {
                            $rowData[] = 'failed';
                        }

                        fputcsv($handle, $rowData);
                    }
                });

            fclose($handle);
        }, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$fileName.'"',
        ]);
    }

    /**
     * Map database column names back to supplier CSV column names for export headers.
     */
    private function supplierColumnNames(): array
    {
        return [
            'stock_no' => 'STOCK ID',
            'lab' => 'LAB',
            'status_value' => 'STATUS',
            'city' => 'CITY',
            'country' => 'COUNTRY',
            'report_no' => 'REPORT#',
            'shape' => 'SHAPE',
            'carat' => 'CARAT',
            'color' => 'COLOR',
            'fancy_color' => 'FANCY COLOR',
            'fancy_color_intensity' => 'FANCY COLOR INTENSITY',
            'clarity' => 'CLARITY',
            'price_per_ct' => 'PR/CT',
            'amount' => 'AMOUNT',
            'cut' => 'CUT',
            'polish' => 'POLISH',
            'symmetry' => 'SYMMETRY',
            'fluorescence' => 'FLUORESCENCE',
            'measurement' => 'MEASUREMENT',
            'ratio' => 'RATIO',
            'depth' => 'DEPTH',
            'table_percentage' => 'TABLE%',
            'laser_scribe' => 'LASER SCRIBE',
            'growth_type' => 'GROWTH TYPE',
            'image_link' => 'IMAGE LINK',
            'video_link' => 'VIDEO LINK',
            'certificate_link' => 'CERTIFICATE LINK',
            'member_comments' => 'MEMBER COMMENTS',
            'error_message' => 'ERROR MESSAGE',
        ];
    }

    private function findImport(Request $request, string $encryptedId): ?ImportLog
    {
        $id = $this->decryptId($encryptedId);

        if ($id === null) {
            return null;
        }

        $import = ImportLog::query()->find($id);

        if (! $import) {
            return null;
        }

        // Admins may manage any import; client users may only touch their own.
        $userId = (int) ($request->user()?->id ?? 0);

        if (! $this->isAdmin($request) && (int) $import->user_id !== $userId) {
            return null;
        }

        return $import;
    }

    private function isAdmin(Request $request): bool
    {
        return $request->user()?->hasAnyRole(['admin', 'super_admin']) ?? false;
    }

    private function notFound(): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => 'Import not found.',
        ], 404);
    }

    private function payload(ImportLog $import): array
    {
        return [
            'encrypted_id' => $this->encryptId($import->id),
            'original_filename' => $import->original_filename,
            'file_type' => $import->file_type,
            'size_bytes' => (int) $import->size_bytes,
            'status' => $import->status,
            'row_count' => (int) $import->row_count,
            'processed_count' => (int) $import->processed_count,
            'failed_count' => (int) $import->failed_count,
            'error_message' => $import->error_message,
            'api_client_name' => $import->apiClient?->name,
            'user_name' => $import->user?->name,
            'uploaded_by_name' => $import->user?->name,
            'created_at' => $import->created_at?->toIso8601String(),
            'updated_at' => $import->updated_at?->toIso8601String(),
            'completed_at' => $import->completed_at?->toIso8601String(),
        ];
    }
}
