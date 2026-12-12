<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\DiamondResource;
use App\Models\ApiClient;
use App\Models\Diamond;
use App\Models\DiamondReservationLog;
use App\Models\User;
use App\Services\StreamingExcelExport;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class ReservationExportController extends Controller
{
    private const ALIASES = [
        'sourceName', 'status', 'supplier_status', 'lock_status', 'lock_expires_at', 'locked_at',
        'locked_by_me', 'locked_by_user_name', 'markup_percent', 'pricePerCtMarkup', 'totalPriceMarkup',
        'DNA', 'previous_status', 'status_after_action', 'transaction_user', 'expires_at',
        'unlocked_at', 'transaction_created_at', 'unlock_reason',
    ];

    public function reservations(Request $request, StreamingExcelExport $export): StreamedResponse
    {
        $validated = $request->validate([
            'status' => ['required', 'in:memo,hold,confirm'],
            'search' => ['nullable', 'string', 'max:120'],
            'columns' => ['required', 'array', 'min:1', 'max:100'],
            'columns.*.key' => ['required', 'string', 'max:80'],
            'columns.*.label' => ['required', 'string', 'max:100'],
        ]);
        $columns = $this->columns($validated['columns'], ['locked_by_user_name']);
        $query = Diamond::query()->with(['source', 'lockedByUser:id,name,email'])
            ->whereRaw('LOWER(TRIM(status)) = ?', [$validated['status']])
            ->where(function (Builder $active) {
                $active->whereNull('lock_expires_at')->orWhere('lock_expires_at', '>', now());
            });
        if (! $request->user()->hasAnyRole(['admin', 'super_admin'])) {
            $userId = (int) $request->user()->id;
            $query->where(function (Builder $visible) use ($userId) {
                $visible->where('locked_by_user_id', $userId)
                    ->orWhere(function (Builder $supplierInventory) use ($userId) {
                        $supplierInventory->where('source_type', User::class)
                            ->where('source_id', $userId);
                    });
            });
        }
        $this->applyReservationSearch($query, $validated['search'] ?? '');
        $query->orderByDesc('locked_at')->orderByDesc('id');
        $request->user()->loadMissing('markups');
        $request->attributes->set('export_is_admin', $request->user()->hasAnyRole(['admin', 'super_admin']));
        $rows = $this->reservationRows($query, $request, $columns);
        return $export->download($validated['status'].'-diamonds.xlsx', ucfirst($validated['status']), $columns, $rows);
    }

    public function transactions(Request $request, StreamingExcelExport $export): StreamedResponse
    {
        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:120'],
            'columns' => ['required', 'array', 'min:1', 'max:100'],
            'columns.*.key' => ['required', 'string', 'max:80'],
            'columns.*.label' => ['required', 'string', 'max:100'],
        ]);
        $columns = $this->columns($validated['columns'], ['previous_status', 'status_after_action', 'transaction_user', 'locked_at', 'expires_at', 'unlocked_at', 'transaction_created_at', 'unlock_reason']);
        $query = $this->historyQuery($request, trim((string) ($validated['search'] ?? '')));
        $request->user()->loadMissing('markups');
        $request->attributes->set('export_is_admin', $request->user()->hasAnyRole(['admin', 'super_admin']));
        $rows = $this->historyRows($query, $request, $columns);
        return $export->download('activity-history.xlsx', 'Activity History', $columns, $rows);
    }

    private function columns(array $requested, array $extraKeys): array
    {
        $allowed = array_fill_keys(array_merge(Schema::getColumnListing('diamonds'), self::ALIASES, $extraKeys), true);
        foreach ($requested as $column) {
            if (! isset($allowed[$column['key']])) {
                abort(422, 'An export column is not supported.');
            }
        }
        return array_values($requested);
    }

    private function applyReservationSearch(Builder $query, string $search): void
    {
        $search = trim($search);
        if ($search !== '') {
            $query->where(function (Builder $filter) use ($search) {
                $filter->where('stockNo', 'like', '%'.$search.'%')->orWhere('reportNo', 'like', '%'.$search.'%');
            });
        }
    }

    private function historyQuery(Request $request, string $search): Builder
    {
        $query = DiamondReservationLog::query()
            ->addSelect(['previous_status' => DB::table('diamond_reservation_logs as previous_logs')
                ->select('previous_logs.status')->whereColumn('previous_logs.diamond_id', 'diamond_reservation_logs.diamond_id')
                ->whereColumn('previous_logs.id', '<', 'diamond_reservation_logs.id')->orderByDesc('previous_logs.id')->limit(1)])
            ->with(['diamond.source', 'user:id,name,email'])->latest('id');
        if ($search !== '') {
            $like = '%'.$search.'%';
            $logColumns = Schema::getColumnListing((new DiamondReservationLog())->getTable());
            $diamondColumns = Schema::getColumnListing((new Diamond())->getTable());
            $query->where(function (Builder $filter) use ($like, $search, $logColumns, $diamondColumns) {
                foreach ($logColumns as $column) $filter->orWhere('diamond_reservation_logs.'.$column, 'like', $like);
                $filter->orWhereRaw("COALESCE((SELECT previous_logs.status FROM diamond_reservation_logs AS previous_logs WHERE previous_logs.diamond_id = diamond_reservation_logs.diamond_id AND previous_logs.id < diamond_reservation_logs.id ORDER BY previous_logs.id DESC LIMIT 1), 'available') LIKE ?", [$like]);
                $filter->orWhereHas('user', fn (Builder $user) => $user->where('name', 'like', $like)->orWhere('email', 'like', $like));
                $filter->orWhereHas('diamond', function (Builder $diamond) use ($like, $diamondColumns) {
                    $diamond->where(function (Builder $fields) use ($like, $diamondColumns) {
                        foreach ($diamondColumns as $column) $fields->orWhere('diamonds.'.$column, 'like', $like);
                    })->orWhereHasMorph('source', [ApiClient::class, User::class], fn (Builder $source) => $source->where('name', 'like', $like));
                });
                if (stripos('System', $search) !== false) $filter->orWhereNull('diamond_reservation_logs.user_id');
            });
        }
        if (! $request->user()->hasAnyRole(['admin', 'super_admin'])) {
            $userId = (int) $request->user()->id;
            $query->where(function (Builder $visible) use ($userId) {
                $visible->where('diamond_reservation_logs.user_id', $userId)
                    ->orWhereHas('diamond', function (Builder $diamond) use ($userId) {
                        $diamond->where('source_type', User::class)
                            ->where('source_id', $userId);
                    });
            });
        }
        return $query;
    }

    private function reservationRows(Builder $query, Request $request, array $columns): iterable
    {
        for ($offset = 0; ; $offset += 500) {
            $batch = (clone $query)->offset($offset)->limit(500)->get();
            if ($batch->isEmpty()) break;
            foreach ($batch as $diamond) {
                $data = array_merge((new DiamondResource($diamond))->toArray($request), ['locked_by_user_name' => $diamond->lockedByUser?->name]);
                yield array_map(fn ($column) => $this->value($data, $column['key'], $request), $columns);
            }
        }
    }

    private function historyRows(Builder $query, Request $request, array $columns): iterable
    {
        for ($offset = 0; ; $offset += 500) {
            $batch = (clone $query)->offset($offset)->limit(500)->get();
            if ($batch->isEmpty()) break;
            foreach ($batch as $log) {
                $data = $log->diamond ? (new DiamondResource($log->diamond))->toArray($request) : [];
                $data = array_merge($data, [
                    'previous_status' => $log->previous_status ?: 'available',
                    'status_after_action' => in_array(strtolower((string) $log->action), ['memo', 'hold', 'confirm'], true) ? $log->action : (strtolower((string) $log->action) === 'expired' ? 'Available' : $log->status),
                    'transaction_user' => $log->user?->name ?: 'System',
                    'locked_at' => $log->locked_at,
                    'expires_at' => $log->expires_at,
                    'unlocked_at' => $log->unlocked_at,
                    'transaction_created_at' => $log->created_at,
                    'unlock_reason' => $log->unlock_reason,
                ]);
                yield array_map(fn ($column) => $this->value($data, $column['key'], $request), $columns);
            }
        }
    }
    private function value(array $row, string $key, Request $request): string|int|float|bool|null
    {
        $value = $row[$key] ?? null;
        if ($key === 'sourceName') $value = $row['source_name'] ?? $row['api_client_name'] ?? null;
        if ($key === 'status') $value = $this->statusLabel($value);
        if (in_array($key, ['previous_status', 'status_after_action', 'unlock_reason'], true)) $value = $this->statusLabel($value);
        if ($key === 'DNA') $value = $row['encrypted_id'] ?? null;
        if (in_array($key, ['pricePerCtMarkup', 'totalPriceMarkup'], true)) {
            $base = $row[$key === 'pricePerCtMarkup' ? 'pricePerCt' : 'totalPrice'] ?? null;
            $value = is_numeric($base) ? (float) $base * (1 + (float) ($row['markup_percent'] ?? 0) / 100) : null;
        } elseif (! $request->attributes->get('export_is_admin') && in_array($key, ['pricePerCt', 'totalPrice'], true) && is_numeric($value)) {
            $value = (float) $value * (1 + (float) ($row['markup_percent'] ?? 0) / 100);
        }
        if ($key === 'weight' && is_numeric($value)) return number_format((float) $value, 2).' ct';
        if (in_array($key, ['pricePerCt', 'totalPrice', 'rapPricePerCt', 'pricePerCtMarkup', 'totalPriceMarkup'], true) && is_numeric($value)) return '$'.number_format((float) $value, 2);
        if ($value instanceof \DateTimeInterface) return $value->format('d/m/Y H:i:s');
        if (is_string($value) && $value !== '' && in_array($key, ['locked_at', 'lock_expires_at', 'reportDate', 'expires_at', 'unlocked_at', 'transaction_created_at'], true)) {
            try {
                return Carbon::parse($value)->format('d/m/Y H:i:s');
            } catch (\Throwable) {
                // Keep non-date source values as supplied.
            }
        }
        if ($value === null || $value === '') return '-';
        if (is_bool($value)) return $value ? 'Yes' : 'No';
        return is_scalar($value) ? (string) $value : json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    private function statusLabel(mixed $value): string
    {
        $value = trim((string) $value);
        if ($value === '') return '-';
        return match (strtolower($value)) {
            'memo' => 'Memo', 'hold' => 'Hold', 'confirm' => 'Confirm', 'available', 'expired' => 'Available',
            default => ucfirst($value),
        };
    }
}

