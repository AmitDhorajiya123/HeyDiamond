<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ApiClient;
use App\Models\ImportItem;
use App\Models\ImportLog;
use App\Services\CsvImportService;
use App\Traits\EncryptedId;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

class ImportApiController extends Controller
{
    use EncryptedId;

    public function __construct(private readonly CsvImportService $importService)
    {
    }

    /**
     * Paginated import log list.
     */
    public function index(Request $request): JsonResponse
    {
        $perPage = max(1, min(100, (int) $request->input('per_page', 10)));

        $paginator = ImportLog::query()
            ->with(['apiClient', 'user'])
            ->latest()
            ->paginate($perPage);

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
    public function show(string $encrypted_id): JsonResponse
    {
        $import = $this->findImport($encrypted_id);

        if (!$import) {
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
     * Upload a CSV file. Only one log row is created; parsing runs later.
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'file' => ['required', 'file', 'max:102400'],
            'api_client_encrypted_id' => ['nullable', 'string', 'max:500'],
        ]);

        /** @var UploadedFile $file */
        $file = $validated['file'];

        try {
            $this->importService->validateUploadedFile($file);
        } catch (RuntimeException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }

        $apiClientId = null;

        if (!empty($validated['api_client_encrypted_id'])) {
            $clientId = $this->decryptId($validated['api_client_encrypted_id']);
            $client = $clientId !== null ? ApiClient::query()->find($clientId) : null;

            if (!$client) {
                return response()->json([
                    'success' => false,
                    'message' => 'API client not found.',
                ], 404);
            }

            $apiClientId = $client->id;
        }

        $import = ImportLog::query()->create([
            'api_client_id' => $apiClientId,
            'original_filename' => $file->getClientOriginalName(),
            'stored_path' => '',
            'file_type' => 'csv',
            'mime' => $file->getMimeType() ?: 'text/csv',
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
                'message' => 'Failed to store the uploaded file: ' . $e->getMessage(),
            ], 500);
        }

        return response()->json([
            'success' => true,
            'data' => $this->payload($import->fresh()),
            'message' => 'CSV uploaded. Run the parse command to stage its rows.',
        ], 201);
    }

    /**
     * Stage 1: parse the stored CSV into import_items.
     */
    public function parse(string $encrypted_id): JsonResponse
    {
        $import = $this->findImport($encrypted_id);

        if (!$import) {
            return $this->notFound();
        }

        if (!in_array($import->status, ['uploaded', 'parsed', 'failed'], true)) {
            return response()->json([
                'success' => false,
                'message' => 'This import cannot be parsed while its status is "' . $import->status . '".',
            ], 422);
        }

        try {
            $result = $this->importService->parse($import);
        } catch (Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 500);
        }

        return response()->json([
            'success' => true,
            'data' => $this->payload($import->fresh()),
            'result' => $result,
            'message' => $result['rows'] . ' rows staged successfully.',
        ]);
    }

    /**
     * Stage 2: push staged rows into the diamonds table.
     */
    public function process(string $encrypted_id): JsonResponse
    {
        $import = $this->findImport($encrypted_id);

        if (!$import) {
            return $this->notFound();
        }

        if (!in_array($import->status, ['parsed', 'processing', 'completed', 'failed'], true)) {
            return response()->json([
                'success' => false,
                'message' => 'Parse the CSV before processing it.',
            ], 422);
        }

        try {
            $result = $this->importService->process($import);
        } catch (Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 500);
        }

        return response()->json([
            'success' => true,
            'data' => $this->payload($import->fresh()),
            'result' => $result,
            'message' => sprintf(
                '%d processed, %d failed, %d skipped.',
                $result['processed'],
                $result['failed'],
                $result['skipped']
            ),
        ]);
    }

    /**
     * Delete the log (items cascade) and remove the stored file.
     */
    public function destroy(string $encrypted_id): JsonResponse
    {
        $import = $this->findImport($encrypted_id);

        if (!$import) {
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

    private function findImport(string $encryptedId): ?ImportLog
    {
        $id = $this->decryptId($encryptedId);

        return $id !== null ? ImportLog::query()->find($id) : null;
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
        ];
    }
}


