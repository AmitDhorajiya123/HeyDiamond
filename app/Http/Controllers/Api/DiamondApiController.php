<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\StoreDiamondRequest;
use App\Http\Requests\Api\UpdateDiamondRequest;
use App\Http\Resources\DiamondResource;
use App\Models\ApiClient;
use App\Models\Diamond;
use App\Models\DiamondReservationLog;
use App\Models\User;
use App\Traits\EncryptedId;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Http;

class DiamondApiController extends Controller
{
    use EncryptedId;

    /**
     * Display a listing of diamonds with pagination and filters.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        // Validate the request payload (filters are sent in the POST body).
        // Everything is bound with placeholders below, this is an extra guard
        // against malformed / tampered values.
        $request->validate([
            'search' => ['nullable', 'max:120'],
            'api_client_encrypted_id' => ['nullable', 'string', 'max:500'],
            'customer_encrypted_id' => ['nullable', 'string', 'max:500'],
            'search_field' => ['nullable', 'in:stock_no,report_no'],
            'colorMode' => ['nullable', 'in:white,fancy'],
            'symbolMode' => ['nullable', 'in:contains,not_contains,only_contains'],
            'symbols' => ['nullable'],
            'sort_by' => ['nullable', 'string', 'max:50'],
            'sort_order' => ['nullable', 'in:asc,desc'],
            'sizeRanges' => ['nullable', 'array', 'max:8'],
            'sizeRanges.*' => ['array'],
            'sizeRanges.*.min' => ['nullable', 'numeric'],
            'sizeRanges.*.max' => ['nullable', 'numeric'],
        ]);

        // Resolve the customer whose markup should be applied to the listing.
        // The admin can preview any customer; otherwise the logged-in user's
        // own markup is used.
        $markupCustomer = $request->user();
        $customerEncryptedId = $request->input('customer_encrypted_id');

        if (! empty($customerEncryptedId)) {
            abort_unless(
                $request->user()?->hasAnyRole(['admin', 'super_admin']),
                403,
                'Only administrators can preview another customer.'
            );

            $customerId = $this->decryptId($customerEncryptedId);
            $customer = $customerId !== null ? User::query()->find($customerId) : null;

            if (! $customer) {
                abort(404, 'Customer not found.');
            }

            $markupCustomer = $customer;
        }

        $markupCustomer?->loadMissing('markups');
        $request->attributes->set('markup_customer', $markupCustomer);

        $numericFilterFields = [
            'weight', 'pricePerCt', 'totalPrice', 'depth', 'table', 'ratio',
            'length', 'width', 'height', 'crownAngle', 'crownHeight',
            'pavilionAngle', 'pavilionDepth',
        ];

        foreach ($numericFilterFields as $numericField) {
            foreach (['Min', 'Max'] as $suffix) {
                $value = $request->input($numericField.$suffix);

                if ($value !== null && $value !== '' && ! is_numeric($value)) {
                    abort(422, "Invalid numeric value for {$numericField}{$suffix}.");
                }
            }
        }

        $query = Diamond::with('source');

        $isAdmin = $request->user()?->hasAnyRole(['admin', 'super_admin']) ?? false;

        if (! $isAdmin) {
            // Hide active reservations using both persisted status fields. Expired
            // Memo/Hold rows become visible before the scheduler clears old locks.
            $query->where(function ($visibleDiamonds) {
                $visibleDiamonds->where(function ($visibleMainStatus) {
                    $visibleMainStatus->whereNull('status')
                        ->orWhereRaw('LOWER(TRIM(status)) NOT IN (?, ?, ?)', ['memo', 'hold', 'confirm'])
                        ->orWhere(function ($expiredMainStatus) {
                            $expiredMainStatus->whereRaw('LOWER(TRIM(status)) IN (?, ?, ?)', ['memo', 'hold', 'confirm'])
                                ->whereNotNull('lock_expires_at')
                                ->where('lock_expires_at', '<=', now());
                        });
                })->where(function ($visibleLockStatus) {
                    $visibleLockStatus->whereNull('lock_status')
                        ->orWhereRaw('LOWER(TRIM(lock_status)) NOT IN (?, ?, ?)', ['memo', 'hold', 'confirm'])
                        ->orWhere(function ($expiredLock) {
                            $expiredLock->whereRaw('LOWER(TRIM(lock_status)) IN (?, ?, ?)', ['memo', 'hold', 'confirm'])
                                ->whereNotNull('lock_expires_at')
                                ->where('lock_expires_at', '<=', now());
                        });
                });
            });
        }
        // Filter page "Stock ID / Certificate #" search (stockNo OR reportNo only)
        $stockSearch = $request->input('stockSearch');

        if (is_string($stockSearch) && ($stockSearch = trim(mb_substr($stockSearch, 0, 120))) !== '') {
            $query->where(function ($q) use ($stockSearch) {
                $q->where('stockNo', 'like', "%{$stockSearch}%")
                    ->orWhere('reportNo', 'like', "%{$stockSearch}%");
            });
        }

        // Global search across every diamond column (supports multi-word queries)
        $search = $request->input('search');

        // Accept both ?search=term and Yajra's ?search[value]=term
        if (is_array($search)) {
            $search = $search['value'] ?? '';
        }

        $search = is_string($search) ? trim(mb_substr($search, 0, 120)) : '';

        $searchField = $request->input('search_field');
        $searchField = in_array($searchField, ['stock_no', 'report_no'], true) ? $searchField : null;

        if ($search !== '' && $searchField !== null) {
            // Format-aware search: restrict the lookup to one column and allow
            // several fixed-width values pasted back-to-back.
            // e.g. report no "854644177854644171" => 854644177 + 854644171
            //      stock no  "106263103431"         => 106263 + 103431
            $column = $searchField === 'stock_no' ? 'stockNo' : 'reportNo';
            $chunkSize = $searchField === 'stock_no' ? 6 : 9;

            // Split on whitespace/commas first, then split long digit strings
            // into chunks of the selected format.
            $tokens = preg_split('/[\s,;]+/', $search, -1, PREG_SPLIT_NO_EMPTY) ?: [];
            $chunks = [];

            foreach ($tokens as $token) {
                $token = trim($token);

                if ($token === '') {
                    continue;
                }

                if (preg_match('/^\d+$/', $token) && strlen($token) > $chunkSize) {
                    foreach (str_split($token, $chunkSize) as $piece) {
                        if ($piece !== '') {
                            $chunks[] = $piece;
                        }
                    }
                } else {
                    $chunks[] = $token;
                }
            }

            $chunks = array_slice(array_values(array_unique($chunks)), 0, 50);

            if (! empty($chunks)) {
                $query->where(function ($q) use ($column, $chunks) {
                    foreach ($chunks as $chunk) {
                        $q->orWhere($column, 'like', '%'.$chunk.'%');
                    }
                });
            }
        } elseif ($search !== '') {
            $searchColumns = [
                'id', 'stockNo', 'status', 'shape', 'Diamond_Type', 'weight', 'color',
                'clarity', 'cut', 'polish', 'symmetry', 'fluorescenceIntensity',
                'fluorescenceColor', 'measurements', 'shade', 'BGM', 'milky', 'eyeClean',
                'lab', 'reportNo', 'reportDate', 'location', 'treatment', 'ratio',
                'growthType', 'rapPricePerCt', 'depth', 'table', 'girdleThin',
                'girdleThick', 'gridlePer', 'girdleCondition', 'culetSize',
                'ciletCondition', 'crownHeight', 'crownAngle', 'pavilionDepth',
                'pavilionAngle', 'starLength', 'inscription', 'laserInscription',
                'certiComment', 'keyToSymbole', 'inclusion', 'whiteInclusion',
                'blackInclusion', 'openInclusion', 'fancyColor', 'fancyColorIntensity',
                'fancyColorOvertone', 'country', 'state', 'city', 'certiFile',
                'videoLink', 'vdbVideo', 'imageLink', 'heartImage', 'arrowImage',
                'assetImage', 'heartAndArrow', 'luster', 'brand', 'origin', 'COP',
                'DNA', 'handyVideo', 'supplierComment', 'tinge', 'memberComment',
                'isPair', 'pairStock', 'tweezerVideo', 'length', 'height', 'width',
                'pricePerCt', 'totalPrice', 'discount', 'exclusive', 'created_at',
                'updated_at',
            ];

            $terms = preg_split('/\s+/', $search, -1, PREG_SPLIT_NO_EMPTY) ?: [];
            $terms = array_slice($terms, 0, 5);

            if (! empty($terms)) {
                // Every term must match at least one column (e.g. "round vs1")
                $query->where(function ($q) use ($searchColumns, $terms) {
                    foreach ($terms as $term) {
                        $q->where(function ($subQuery) use ($searchColumns, $term) {
                            foreach ($searchColumns as $column) {
                                $subQuery->orWhere($column, 'like', '%'.$term.'%');
                            }
                        });
                    }
                });
            }
        }

        // Color mode: "white" grades (D-Z) or "fancy" named colors.
        // The filter page sends this alongside the selected color values.
        $colorMode = $request->input('colorMode');
        $colorMode = in_array($colorMode, ['white', 'fancy'], true) ? $colorMode : null;

        $colorInput = $request->input('color');
        $colorValues = is_array($colorInput)
            ? $colorInput
            : ($colorInput !== null && $colorInput !== '' ? explode(',', (string) $colorInput) : []);
        $colorValues = array_filter($colorValues, 'is_string');
        $colorValues = array_slice($colorValues, 0, 50);
        $colorValues = array_values(array_filter(array_map(function ($item) {
            return trim(mb_substr($item, 0, 120));
        }, $colorValues), function ($item) {
            return $item !== '';
        }));
        $colorValues = array_map('strtoupper', $colorValues);

        // Filters - supports both single values and comma separated / array values
        $multiValueFilters = [
            'shape',
            'color',
            'clarity',
            'cut',
            'polish',
            'symmetry',
            'fluorescenceIntensity',
            'fluorescenceColor',
            'fancyColorIntensity',
            'location',
            'status',
            'heartAndArrow',
            'shade',
            'milky',
            'blackInclusion',
            'whiteInclusion',
        ];

        $fancyIntensityValues = [];

        foreach ($multiValueFilters as $field) {
            if ($field === 'color' && $colorMode !== null) {
                continue;
            }

            $value = $request->input($field);

            if ($value === null || $value === '') {
                continue;
            }

            $values = is_array($value) ? $value : explode(',', (string) $value);
            $values = array_filter($values, 'is_string');
            $values = array_slice($values, 0, 50);
            $values = array_values(array_filter(array_map(function ($item) {
                return trim(mb_substr($item, 0, 120));
            }, $values), function ($item) {
                return $item !== '';
            }));

            if (empty($values)) {
                continue;
            }

            // Cut / Polish / Symmetry: the filter page shows friendly grades
            // (8X, Ideal, Excellent, ...) while the diamonds table stores short
            // codes (IDEAL, ID, EX, VG, ...). Expand each selection so both the
            // friendly label and its stored codes are matched.
            if (in_array($field, ['cut', 'polish', 'symmetry'], true)) {
                $finishGradeMap = [
                    '8X' => ['8X'],
                    'IDEAL' => ['IDEAL', 'ID'],
                    'EXCELLENT' => ['EX', 'EXCELLENT'],
                    'VERY GOOD' => ['VG', 'VERY GOOD'],
                    'GOOD' => ['GD', 'GOOD'],
                    'FAIR' => ['FR', 'FAIR'],
                    'POOR' => ['PR', 'POOR'],
                ];

                $expanded = [];

                foreach ($values as $grade) {
                    $expanded[] = $grade;
                    $key = strtoupper(trim($grade));

                    if (isset($finishGradeMap[$key])) {
                        $expanded = array_merge($expanded, $finishGradeMap[$key]);
                    }
                }

                $values = array_values(array_unique($expanded));
            }

            if ($field === 'fancyColorIntensity') {
                $fancyIntensityValues = $values;
            }

            // Memo, Hold and Confirm are temporary reservation states stored
            // in lock_status; the other inventory statuses live in status.
            if ($field === 'status') {
                $temporaryStatuses = array_values(array_intersect(
                    array_map('strtolower', $values),
                    ['memo', 'hold', 'confirm']
                ));
                $inventoryStatuses = array_values(array_filter(
                    $values,
                    fn ($status) => ! in_array(strtolower($status), ['memo', 'hold', 'confirm'], true)
                ));
                $inventoryStatuses = array_map('strtolower', $inventoryStatuses);

                $query->where(function ($statusQuery) use ($temporaryStatuses, $inventoryStatuses) {
                    if (! empty($temporaryStatuses)) {
                        $placeholders = implode(',', array_fill(0, count($temporaryStatuses), '?'));
                        $statusQuery->where(function ($activeLockQuery) use ($placeholders, $temporaryStatuses) {
                            $activeLockQuery->whereRaw('LOWER(TRIM(status)) IN ('.$placeholders.')', $temporaryStatuses)
                                ->where(function ($expiryQuery) {
                                    $expiryQuery->whereNull('lock_expires_at')
                                        ->orWhere('lock_expires_at', '>', now());
                                });
                        });
                    }

                    if (! empty($inventoryStatuses)) {
                        $placeholders = implode(',', array_fill(0, count($inventoryStatuses), '?'));
                        $method = ! empty($temporaryStatuses) ? 'orWhereRaw' : 'whereRaw';
                        $statusQuery->{$method}('LOWER(TRIM(status)) IN ('.$placeholders.')', $inventoryStatuses);
                    }
                });

                continue;
            }

            if (count($values) === 1) {
                $query->where($field, $values[0]);
            } else {
                $query->whereIn($field, $values);
            }
        }

        // API source filter (encrypted API client ID)
        $apiClientEncryptedId = $request->input('api_client_encrypted_id');

        if ($apiClientEncryptedId) {
            $apiClientId = $this->decryptId($apiClientEncryptedId);

            if ($apiClientId === null) {
                abort(422, 'Invalid API client reference.');
            }

            $query->where('source_type', ApiClient::class)
                ->where('source_id', $apiClientId);
        }

        // Country / state / city are single location values and may contain commas.
        foreach (['country', 'state', 'city'] as $locationField) {
            $value = $request->input($locationField);

            if (is_array($value)) {
                $values = array_values(array_filter($value, 'is_string'));
                $values = array_slice($values, 0, 50);
                $values = array_values(array_filter(array_map(function ($item) {
                    return trim(mb_substr($item, 0, 120));
                }, $values), function ($item) {
                    return $item !== '';
                }));

                if (! empty($values)) {
                    $query->whereIn($locationField, $values);
                }

                continue;
            }

            if ($value !== null && $value !== '') {
                $normalized = trim(mb_substr((string) $value, 0, 120));

                if ($normalized !== '') {
                    $query->where($locationField, $normalized);
                }
            }
        }

        // White color grades (D-Z) vs. named fancy colors.
        if ($colorMode === 'white') {
            $whiteColors = [
                'D', 'E', 'F', 'G', 'H', 'I', 'J', 'K', 'L', 'M',
                'N', 'O', 'P', 'Q', 'R', 'S', 'T', 'U', 'V',
                'W', 'X', 'Y', 'Z',
            ];

            $selectedColors = array_values(array_intersect(
                $colorValues,
                array_merge($whiteColors, ['W-Z'])
            ));

            if (in_array('W-Z', $selectedColors, true)) {
                $selectedColors = array_merge(
                    array_diff($selectedColors, ['W-Z']),
                    ['W', 'X', 'Y', 'Z']
                );
            }

            $selectedColors = array_values(array_unique($selectedColors));

            // No color selected in White mode = no color restriction, so
            // location / shape / clarity / cut filters also return fancy-color
            // stones. Selecting specific white grades still filters D-Z.
            if (! empty($selectedColors)) {
                $query->whereIn('color', $selectedColors);
            }
        } elseif ($colorMode === 'fancy') {
            $fancyColors = [
                'YELLOW', 'ORANGE', 'PINK', 'BLUE', 'GREEN', 'CHAMPAGNE',
                'BROWN', 'RED', 'WHITE', 'VIOLET', 'PURPLE', 'GRAY',
                'OLIVE', 'BLACK', 'ORANGY YELLOW', 'ORANGE BROWN',
                'PINK BROWN', 'GREEN YELLOW', 'BROWN YELLOW', 'COGNAC',
                'CHAMELEON',
            ];

            $selectedColors = array_values(array_intersect(
                $colorValues,
                array_merge($fancyColors, ['OTHER'])
            ));

            if (empty($selectedColors)) {
                // All fancy colors: a named fancy color, or a FANCY* color value.
                $query->where(function ($q) use ($fancyColors) {
                    $q->where(function ($sub) {
                        $sub->whereNotNull('fancyColor')
                            ->where('fancyColor', '!=', '');
                    })
                        ->orWhereIn('color', $fancyColors)
                        ->orWhere('color', 'like', 'FANCY%');
                });
            } else {
                $query->where(function ($q) use ($selectedColors, $fancyColors) {
                    foreach ($selectedColors as $color) {
                        if ($color === 'OTHER') {
                            $q->orWhere(function ($sub) use ($fancyColors) {
                                $sub->where(function ($fancy) use ($fancyColors) {
                                    $fancy->whereNotNull('fancyColor')
                                        ->where('fancyColor', '!=', '')
                                        ->whereNotIn('fancyColor', $fancyColors);
                                })->orWhere(function ($fancy) use ($fancyColors) {
                                    $fancy->where(function ($emptyFancy) {
                                        $emptyFancy->whereNull('fancyColor')
                                            ->orWhere('fancyColor', '');
                                    })->where('color', 'like', 'FANCY%');
                                    foreach ($fancyColors as $knownColor) {
                                        $fancy->where('color', 'not like', '%'.$knownColor.'%');
                                    }
                                });
                            });
                        } else {
                            $q->orWhere(function ($sub) use ($color) {
                                $sub->where('fancyColor', $color)
                                    ->orWhere('color', 'like', '%'.$color.'%');
                            });
                        }
                    }
                });
            }
        }

        // Lab: known labs, "None" for empty, "Other" for anything else.
        $labInput = $request->input('lab');
        $labValues = is_array($labInput)
            ? $labInput
            : ($labInput !== null && $labInput !== '' ? explode(',', (string) $labInput) : []);
        $labValues = array_filter($labValues, 'is_string');
        $labValues = array_slice($labValues, 0, 50);
        $labValues = array_values(array_filter(array_map(function ($item) {
            return trim(mb_substr($item, 0, 120));
        }, $labValues), function ($item) {
            return $item !== '';
        }));

        if (! empty($labValues)) {
            $knownLabs = ['IGI', 'GIA', 'GCAL', 'SGL'];
            $labLookup = array_map('strtoupper', $labValues);
            $exactLabs = array_values(array_diff($labLookup, ['NONE', 'OTHER']));
            $selectedKnownLabs = array_values(array_intersect($exactLabs, $knownLabs));
            $selectedExactLabs = array_values(array_diff($exactLabs, $knownLabs));
            $hasNoneLab = in_array('NONE', $labLookup, true);
            $hasOtherLab = in_array('OTHER', $labLookup, true);

            $query->where(function ($q) use (
                $selectedKnownLabs,
                $selectedExactLabs,
                $hasNoneLab,
                $hasOtherLab,
                $knownLabs
            ) {
                if (! empty($selectedKnownLabs)) {
                    $q->orWhereIn('lab', $selectedKnownLabs);
                }

                if (! empty($selectedExactLabs)) {
                    $q->orWhereIn('lab', $selectedExactLabs);
                }

                if ($hasNoneLab) {
                    $q->orWhere(function ($sub) {
                        $sub->whereNull('lab')->orWhere('lab', '');
                    });
                }

                if ($hasOtherLab) {
                    $q->orWhere(function ($sub) use ($knownLabs) {
                        $sub->whereNotNull('lab')
                            ->where('lab', '!=', '')
                            ->whereNotIn('lab', $knownLabs);
                    });
                }
            });
        }

        // Numeric range filters (columns are stored as text, so cast them)
        $rangeFilters = [
            'weight', 'pricePerCt', 'totalPrice', 'depth', 'table', 'ratio',
            'length', 'width', 'height',
            'crownAngle', 'crownHeight', 'pavilionAngle', 'pavilionDepth',
        ];

        // Manual size ranges: up to 8 From/To pairs. A diamond matches when it
        // falls inside ANY of the ranges; all other filters still apply.
        $sizeRanges = $request->input('sizeRanges');
        $hasSizeRanges = false;

        if (is_array($sizeRanges) && count($sizeRanges) > 0) {
            $normalizedRanges = [];

            foreach (array_slice($sizeRanges, 0, 8) as $range) {
                if (! is_array($range)) {
                    continue;
                }

                $min = (isset($range['min']) && $range['min'] !== '') ? (float) $range['min'] : null;
                $max = (isset($range['max']) && $range['max'] !== '') ? (float) $range['max'] : null;

                if ($min === null && $max === null) {
                    continue;
                }

                if ($min !== null && $max !== null && $min > $max) {
                    abort(422, 'Size range From must be less than or equal to To.');
                }

                $normalizedRanges[] = [$min, $max];
            }

            if (! empty($normalizedRanges)) {
                $hasSizeRanges = true;

                $query->where(function ($q) use ($normalizedRanges) {
                    foreach ($normalizedRanges as [$min, $max]) {
                        $q->orWhere(function ($sub) use ($min, $max) {
                            if ($min !== null) {
                                $sub->whereRaw('CAST(`weight` AS DECIMAL(12,3)) >= ?', [$min]);
                            }

                            if ($max !== null) {
                                $sub->whereRaw('CAST(`weight` AS DECIMAL(12,3)) <= ?', [$max]);
                            }
                        });
                    }
                });
            }
        }

        foreach ($rangeFilters as $field) {
            // Manual size ranges replace the single weight range.
            if ($field === 'weight' && $hasSizeRanges) {
                continue;
            }

            $min = $request->input($field.'Min');
            $max = $request->input($field.'Max');

            if ($min !== null && $min !== '') {
                $query->whereRaw("CAST(`{$field}` AS DECIMAL(12,3)) >= ?", [(float) $min]);
            }

            if ($max !== null && $max !== '') {
                $query->whereRaw("CAST(`{$field}` AS DECIMAL(12,3)) <= ?", [(float) $max]);
            }
        }

        // Key to Symbols (comma separated inclusion list, so use a LIKE search)
        $keyToSymbole = $request->input('keyToSymbole');

        if (is_string($keyToSymbole) && ($keyToSymbole = trim(mb_substr($keyToSymbole, 0, 120))) !== '') {
            $query->where('keyToSymbole', 'like', '%'.$keyToSymbole.'%');
        }

        // Stone availability flags
        if ($request->boolean('availableOnly')) {
            $query->where('status', 'Available');
        }
        if ($request->boolean('newOnly')) {
            $query->where('status', 'New');
        }
        if ($request->boolean('offerOnly')) {
            $query->where('status', 'Offer');
        }
        if ($request->boolean('upcomingOnly')) {
            $query->where('status', 'Upcoming');
        }
        if ($request->boolean('noBgm')) {
            $query->where(function ($q) {
                $q->whereNull('BGM')
                    ->orWhere('BGM', '')
                    ->orWhere('BGM', 'NO BGM');
            });
        }
        if ($request->boolean('noBlack')) {
            $query->where(function ($q) {
                $q->whereNull('blackInclusion')
                    ->orWhere('blackInclusion', '')
                    ->orWhere('blackInclusion', 'NO');
            });
        }

        // Key to Symbols checkboxes (contains / does not contain / only contains)
        $symbols = $request->input('symbols');
        $symbols = is_array($symbols) ? $symbols : ($symbols ? explode(',', (string) $symbols) : []);
        $symbols = array_filter($symbols, 'is_string');
        $symbols = array_slice($symbols, 0, 50);
        $symbols = array_values(array_filter(array_map(function ($symbol) {
            return trim(mb_substr($symbol, 0, 120));
        }, $symbols), function ($symbol) {
            return $symbol !== '';
        }));

        if (! empty($symbols)) {
            $symbolMode = $request->input('symbolMode', 'contains');

            if ($symbolMode === 'not_contains') {
                foreach ($symbols as $symbol) {
                    $query->whereRaw("COALESCE(`keyToSymbole`, '') NOT LIKE ?", ['%'.$symbol.'%']);
                }
            } elseif ($symbolMode === 'only_contains') {
                // Keep rows whose symbol list is made up of the selected symbols only
                $expression = "COALESCE(`keyToSymbole`, '')";
                $bindings = [];
                foreach ($symbols as $symbol) {
                    $expression = "REPLACE($expression, ?, '')";
                    $bindings[] = $symbol;
                }
                $query->whereNotNull('keyToSymbole')
                    ->where('keyToSymbole', '<>', '')
                    ->whereRaw("TRIM(BOTH ',' FROM TRIM(BOTH ' ' FROM $expression)) = ''", $bindings);
            } else {
                $query->where(function ($q) use ($symbols) {
                    foreach ($symbols as $symbol) {
                        $q->orWhere('keyToSymbole', 'like', '%'.$symbol.'%');
                    }
                });
            }
        }

        // Sorting
        $sortBy = $request->input('sort_by', 'id');
        $sortOrder = strtolower($request->input('sort_order', 'desc')) === 'asc' ? 'asc' : 'desc';
        $allowedSorts = ['id', 'stockNo', 'weight', 'pricePerCt', 'totalPrice', 'created_at'];

        if (in_array($sortBy, $allowedSorts, true)) {
            $query->orderBy($sortBy, $sortOrder);
        } else {
            $query->orderBy('id', 'desc');
        }

        $perPage = (int) $request->input('per_page', 15);
        $perPage = ($perPage > 0 && $perPage <= 100) ? $perPage : 15;

        return DiamondResource::collection($query->paginate($perPage));
    }

    /** Reservation and automatic expiry history visible to the current user. */
    public function transactions(Request $request): JsonResponse
    {
        $query = DiamondReservationLog::query()
            ->addSelect([
                'previous_status' => DB::table('diamond_reservation_logs as previous_logs')
                    ->select('previous_logs.status')
                    ->whereColumn('previous_logs.diamond_id', 'diamond_reservation_logs.diamond_id')
                    ->whereColumn('previous_logs.id', '<', 'diamond_reservation_logs.id')
                    ->orderByDesc('previous_logs.id')
                    ->limit(1),
            ])
            ->with(['diamond.source', 'user:id,name,email'])
            ->latest('id');

        $request->validate(['search' => ['nullable', 'string', 'max:120']]);
        $search = trim((string) $request->query('search', ''));

        if ($search !== '') {
            $like = '%'.$search.'%';
            $logColumns = Schema::getColumnListing((new DiamondReservationLog())->getTable());
            $diamondColumns = Schema::getColumnListing((new Diamond())->getTable());

            $query->where(function (Builder $searchQuery) use ($like, $search, $logColumns, $diamondColumns) {
                foreach ($logColumns as $column) {
                    $searchQuery->orWhere('diamond_reservation_logs.'.$column, 'like', $like);
                }

                $searchQuery->orWhereRaw(
                    "COALESCE((SELECT previous_logs.status
                        FROM diamond_reservation_logs AS previous_logs
                        WHERE previous_logs.diamond_id = diamond_reservation_logs.diamond_id
                            AND previous_logs.id < diamond_reservation_logs.id
                        ORDER BY previous_logs.id DESC
                        LIMIT 1), 'available') LIKE ?",
                    [$like]
                );

                $searchQuery->orWhereHas('user', function (Builder $userQuery) use ($like) {
                    $userQuery->where('name', 'like', $like)
                        ->orWhere('email', 'like', $like);
                });

                $searchQuery->orWhereHas('diamond', function (Builder $diamondQuery) use ($like, $diamondColumns) {
                    $diamondQuery->where(function (Builder $diamondFields) use ($like, $diamondColumns) {
                        foreach ($diamondColumns as $column) {
                            $diamondFields->orWhere('diamonds.'.$column, 'like', $like);
                        }
                    })->orWhereHasMorph('source', [ApiClient::class, User::class], function (Builder $sourceQuery) use ($like) {
                        $sourceQuery->where('name', 'like', $like);
                    });
                });

                if (stripos('System', $search) !== false) {
                    $searchQuery->orWhereNull('diamond_reservation_logs.user_id');
                }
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

        $perPage = min(max((int) $request->input('per_page', 25), 1), 100);
        $logs = $query->paginate($perPage);

        $logs->getCollection()->transform(function (DiamondReservationLog $log) {
            $diamond = $log->diamond
                ? (new DiamondResource($log->diamond))->toArray(request())
                : [];

            return [
                'id' => $log->id,
                'diamond' => $diamond,
                'diamond_encrypted_id' => $log->diamond ? $this->encryptId($log->diamond->id) : null,
                'stock_no' => $log->diamond?->stockNo,
                'report_no' => $log->diamond?->reportNo,
                'previous_status' => $log->previous_status ?: 'available',
                'action' => $log->action,
                'status' => $log->status,
                'user_name' => $log->user?->name,
                'user_email' => $log->user?->email,
                'locked_at' => $log->locked_at?->toIso8601String(),
                'expires_at' => $log->expires_at?->toIso8601String(),
                'unlocked_at' => $log->unlocked_at?->toIso8601String(),
                'unlock_reason' => $log->unlock_reason,
                'created_at' => $log->created_at?->toIso8601String(),
            ];
        });

        return response()->json($logs);
    }

    /** Build the active reservation scope shared by the management list and counts. */
    private function reservationManagementQuery(Request $request): Builder
    {
        $query = Diamond::query()
            ->with(['source', 'lockedByUser:id,name,email'])
            ->whereRaw('LOWER(TRIM(status)) IN (?, ?, ?)', ['memo', 'hold', 'confirm'])
            ->where(function ($activeReservations) {
                $activeReservations->whereNull('lock_expires_at')
                    ->orWhere('lock_expires_at', '>', now());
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

        return $query;
    }

    /** Return current Memo, Hold and Confirm records for the management tabs. */
    public function reservations(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['required', 'in:memo,hold,confirm'],
            'search' => ['nullable', 'string', 'max:120'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = $this->reservationManagementQuery($request);
        $search = trim((string) ($validated['search'] ?? ''));

        if ($search !== '') {
            $query->where(function ($searchQuery) use ($search) {
                $searchQuery->where('stockNo', 'like', '%'.$search.'%')
                    ->orWhere('reportNo', 'like', '%'.$search.'%');
            });
        }

        $counts = [];
        foreach (['memo', 'hold', 'confirm'] as $status) {
            $counts[$status] = (clone $query)
                ->whereRaw('LOWER(TRIM(status)) = ?', [$status])
                ->count();
        }

        $perPage = (int) ($validated['per_page'] ?? 25);
        $reservations = $query
            ->whereRaw('LOWER(TRIM(status)) = ?', [$validated['status']])
            ->orderByDesc('locked_at')
            ->orderByDesc('id')
            ->paginate($perPage);

        $data = $reservations->getCollection()->map(function (Diamond $diamond) use ($request) {
            return array_merge(
                (new DiamondResource($diamond))->toArray($request),
                ['locked_by_user_name' => $diamond->lockedByUser?->name]
            );
        })->values();

        return response()->json([
            'data' => $data,
            'meta' => [
                'current_page' => $reservations->currentPage(),
                'last_page' => $reservations->lastPage(),
                'per_page' => $reservations->perPage(),
                'total' => $reservations->total(),
            ],
            'counts' => $counts,
        ]);
    }

    /**
     * Promote one or more of the current user's Memo/Hold reservations to Confirm.
     * Administrators may perform the transition for any active reservation.
     */
    public function confirmReservations(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'diamond_ids' => ['required', 'array', 'min:1', 'max:100'],
            'diamond_ids.*' => ['required', 'string', 'max:500'],
        ]);

        $ids = [];
        foreach (array_unique($validated['diamond_ids']) as $encryptedId) {
            $id = $this->decryptId($encryptedId);
            if ($id === null) {
                return response()->json([
                    'success' => false,
                    'message' => 'One or more selected diamonds are invalid.',
                ], 422);
            }
            $ids[] = $id;
        }

        $ids = array_values(array_unique($ids));
        $now = now();
        $isAdmin = $request->user()->hasAnyRole(['admin', 'super_admin']);

        $result = DB::transaction(function () use ($ids, $now, $isAdmin, $request) {
            $diamonds = Diamond::query()
                ->whereIn('id', $ids)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $targets = [];
            $expired = [];
            $conflicts = [];
            $forbidden = false;

            foreach ($ids as $id) {
                $diamond = $diamonds->get($id);
                if (! $diamond) {
                    $conflicts[] = ['id' => $id, 'reason' => 'not_found'];
                    continue;
                }

                $ownsDiamond = $diamond->source_type === User::class
                    && (int) $diamond->source_id === (int) $request->user()->id;

                if (! $isAdmin
                    && (int) $diamond->locked_by_user_id !== (int) $request->user()->id
                    && ! $ownsDiamond) {
                    $forbidden = true;
                    continue;
                }

                $status = strtolower(trim((string) $diamond->status));
                if (! in_array($status, ['memo', 'hold'], true)) {
                    $conflicts[] = ['stock_no' => $diamond->stockNo, 'reason' => 'status_changed'];
                    continue;
                }

                if ($diamond->lock_expires_at !== null && $diamond->lock_expires_at->lte($now)) {
                    $expired[] = $diamond;
                    $conflicts[] = ['stock_no' => $diamond->stockNo, 'reason' => 'expired'];
                    continue;
                }

                $targets[] = $diamond;
            }

            if ($forbidden) {
                return ['forbidden' => true];
            }

            foreach ($expired as $diamond) {
                $this->expireReservation($diamond, $now);
            }

            if ($conflicts !== []) {
                return ['conflicts' => $conflicts];
            }

            foreach ($targets as $diamond) {
                DiamondReservationLog::query()
                    ->where('diamond_id', $diamond->id)
                    ->whereIn('action', ['memo', 'hold'])
                    ->whereNull('unlocked_at')
                    ->update([
                        'unlocked_at' => $now,
                        'unlock_reason' => 'confirmed',
                        'updated_at' => $now,
                    ]);

                $diamond->update([
                    'status' => 'confirm',
                    'lock_status' => 'confirm',
                    'locked_at' => $now,
                    'lock_expires_at' => null,
                ]);

                DiamondReservationLog::create([
                    'diamond_id' => $diamond->id,
                    'user_id' => $request->user()->id,
                    'action' => 'confirm',
                    'status' => 'confirm',
                    'locked_at' => $now,
                ]);
            }

            return ['confirmed' => count($targets)];
        }, 3);

        if (! empty($result['forbidden'])) {
            return response()->json([
                'success' => false,
                'message' => 'You can only confirm reservations made by your account or for diamonds supplied by your account.',
            ], 403);
        }

        if (! empty($result['conflicts'])) {
            return response()->json([
                'success' => false,
                'message' => 'Some diamonds are no longer in an active Memo or Hold status.',
                'conflicts' => $result['conflicts'],
            ], 409);
        }

        return response()->json([
            'success' => true,
            'message' => 'Confirmed '.$result['confirmed'].' diamond(s).',
            'confirmed' => $result['confirmed'],
            'status' => 'confirm',
        ]);
    }
    /**
     * Distinct country / state / city values used by the filter page.
     */
    public function locationOptions(): JsonResponse
    {
        $distinctValues = function (string $column) {
            return Diamond::query()
                ->whereNotNull($column)
                ->where($column, '!=', '')
                ->distinct()
                ->orderBy($column)
                ->pluck($column)
                ->values();
        };

        return response()->json([
            'success' => true,
            'data' => [
                'countries' => $distinctValues('country'),
                'states' => $distinctValues('state'),
                'cities' => $distinctValues('city'),
            ],
        ]);
    }

    /**
     * Store a newly created diamond in storage.
     */
    public function store(StoreDiamondRequest $request): JsonResponse
    {
        $diamond = Diamond::create($request->validated());

        return (new DiamondResource($diamond))
            ->additional([
                'success' => true,
                'message' => 'Diamond created successfully.',
            ])
            ->response()
            ->setStatusCode(201);
    }

    /**
     * Display the specified diamond.
     */
    public function show(string $encrypted_id): JsonResponse
    {
        $diamond = $this->findByEncryptedId(Diamond::class, $encrypted_id);

        if (! $diamond) {
            return response()->json([
                'success' => false,
                'message' => 'Diamond not found.',
            ], 404);
        }

        return (new DiamondResource($diamond))
            ->additional([
                'success' => true,
                'message' => 'Diamond retrieved successfully.',
            ])
            ->response();
    }

    /**
     * Update the specified diamond in storage.
     */
    public function update(UpdateDiamondRequest $request, string $encrypted_id): JsonResponse
    {
        $diamond = $this->findByEncryptedId(Diamond::class, $encrypted_id);

        if (! $diamond) {
            return response()->json([
                'success' => false,
                'message' => 'Diamond not found.',
            ], 404);
        }

        $diamond->update($request->validated());

        return (new DiamondResource($diamond))
            ->additional([
                'success' => true,
                'message' => 'Diamond updated successfully.',
            ])
            ->response();
    }

    /**
     * Atomically reserve a group of available diamonds for the authenticated
     * user. Memo expires in 12h, Hold in 6h, and Confirm stays blocked until
     * it is explicitly released by a future order/cancellation workflow.
     */
    public function reserve(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'action' => ['required', 'in:memo,hold,confirm'],
            'diamond_ids' => ['required', 'array', 'min:1', 'max:100'],
            'diamond_ids.*' => ['required', 'string', 'max:500'],
        ]);

        $ids = [];
        foreach (array_unique($validated['diamond_ids']) as $encryptedId) {
            $id = $this->decryptId($encryptedId);
            if ($id === null) {
                return response()->json(['success' => false, 'message' => 'One or more selected diamonds are invalid.'], 422);
            }
            $ids[] = $id;
        }

        $ids = array_values(array_unique($ids));
        $action = $validated['action'];
        $now = now();
        $expiresAt = match ($action) {
            'memo' => $now->copy()->addHours(12),
            'hold' => $now->copy()->addHours(6),
            default => null,
        };

        $result = DB::transaction(function () use ($ids, $action, $now, $expiresAt, $request) {
            $diamonds = Diamond::query()
                ->whereIn('id', $ids)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $conflicts = [];
            foreach ($ids as $id) {
                $diamond = $diamonds->get($id);
                if (! $diamond) {
                    $conflicts[] = ['id' => $id, 'reason' => 'not_found'];

                    continue;
                }

                if ($diamond->lock_status !== null) {
                    if ($diamond->lock_expires_at !== null && $diamond->lock_expires_at->lte($now)) {
                        $this->expireReservation($diamond, $now);
                    } else {
                        $conflicts[] = ['stock_no' => $diamond->stockNo, 'status' => $diamond->lock_status];
                    }
                }
            }

            if ($conflicts !== []) {
                return ['conflicts' => $conflicts];
            }

            foreach ($diamonds as $diamond) {
                $diamond->update([
                    'status' => $action,
                    'lock_status' => $action,
                    'locked_by_user_id' => $request->user()->id,
                    'locked_at' => $now,
                    'lock_expires_at' => $expiresAt,
                ]);

                DiamondReservationLog::create([
                    'diamond_id' => $diamond->id,
                    'user_id' => $request->user()->id,
                    'action' => $action,
                    'status' => $action,
                    'locked_at' => $now,
                    'expires_at' => $expiresAt,
                ]);
            }

            return ['locked' => $diamonds->count()];
        }, 3);

        if (isset($result['conflicts'])) {
            return response()->json([
                'success' => false,
                'message' => 'None of the selected diamonds were reserved because one or more are already locked.',
                'conflicts' => $result['conflicts'],
            ], 409);
        }

        return response()->json([
            'success' => true,
            'message' => ucfirst($action).' applied to '.$result['locked'].' diamond(s).',
            'expires_at' => $expiresAt?->toIso8601String(),
        ]);
    }

    /** Release an expired reservation and close its audit record. */
    private function expireReservation(Diamond $diamond, $now): void
    {
        DiamondReservationLog::query()
            ->where('diamond_id', $diamond->id)
            ->whereNull('unlocked_at')
            ->latest('id')
            ->first()
            ?->update(['unlocked_at' => $now, 'unlock_reason' => 'expired']);

        DiamondReservationLog::create([
            'diamond_id' => $diamond->id,
            'user_id' => $diamond->locked_by_user_id,
            'action' => 'expired',
            'status' => 'available',
            'locked_at' => $diamond->locked_at,
            'expires_at' => $diamond->lock_expires_at,
            'unlocked_at' => $now,
            'unlock_reason' => 'expired',
        ]);

        $diamond->update([
            'status' => 'available',
            'lock_status' => null,
            'locked_by_user_id' => null,
            'locked_at' => null,
            'lock_expires_at' => null,
        ]);
    }

    /**
     * Remove the specified diamond from storage.
     */
    public function destroy(string $encrypted_id): JsonResponse
    {
        $diamond = $this->findByEncryptedId(Diamond::class, $encrypted_id);

        if (! $diamond) {
            return response()->json([
                'success' => false,
                'message' => 'Diamond not found.',
            ], 404);
        }

        $diamond->delete();

        return response()->json([
            'success' => true,
            'message' => 'Diamond deleted successfully.',
        ], 200);
    }

    /**
     * Helper to sync diamonds from a single client URL.
     */
    private function syncFromUrl(string $url, ?int $apiClientId = null): int
    {
        $http = Http::timeout(120);
        if (app()->environment('local', 'development')) {
            $http->withoutVerifying();
        }

        // Try GET first, fallback to POST if 405 or unsuccessful
        $response = $http->get($url);
        if (! $response->successful()) {
            $response = $http->post($url);
        }

        if (! $response->successful()) {
            throw new \Exception("Failed to fetch data from API ({$url}). Status: ".$response->status());
        }

        $diamonds = $response->json();
        if (! is_array($diamonds)) {
            throw new \Exception("Invalid data format received from API ({$url}).");
        }

        if (isset($diamonds['api_response']) && is_array($diamonds['api_response'])) {
            $data = $diamonds['api_response'];
        } elseif (isset($diamonds['data']) && is_array($diamonds['data'])) {
            $data = $diamonds['data'];
        } else {
            $data = $diamonds;
        }

        $fillableColumns = [
            'stockNo', 'status', 'shape', 'Diamond_Type', 'weight', 'color', 'clarity',
            'cut', 'polish', 'symmetry', 'fluorescenceIntensity', 'fluorescenceColor',
            'measurements', 'shade', 'BGM', 'milky', 'eyeClean', 'lab', 'reportNo',
            'reportDate', 'location', 'treatment', 'ratio', 'growthType', 'rapPricePerCt',
            'depth', 'table', 'girdleThin', 'girdleThick', 'gridlePer', 'girdleCondition',
            'culetSize', 'ciletCondition', 'crownHeight', 'crownAngle', 'pavilionDepth',
            'pavilionAngle', 'starLength', 'inscription', 'laserInscription', 'certiComment',
            'keyToSymbole', 'inclusion', 'whiteInclusion', 'blackInclusion', 'openInclusion',
            'fancyColor', 'fancyColorIntensity', 'fancyColorOvertone', 'country', 'state',
            'city', 'certiFile', 'videoLink', 'vdbVideo', 'imageLink', 'heartImage',
            'arrowImage', 'assetImage', 'heartAndArrow', 'luster', 'brand', 'origin',
            'COP', 'DNA', 'handyVideo', 'supplierComment', 'tinge', 'memberComment',
            'isPair', 'pairStock', 'tweezerVideo', 'length', 'height', 'width',
            'pricePerCt', 'totalPrice', 'discount', 'exclusive',
        ];

        $count = 0;
        foreach ($data as $item) {
            if (! is_array($item)) {
                continue;
            }

            $stockNo = $item['stockNo'] ?? $item['MFGID'] ?? $item['ReportNo'] ?? null;
            if (! $stockNo) {
                continue;
            }

            if (! isset($item['stockNo'])) {
                $mappedData = [
                    'stockNo' => (string) $stockNo,
                    'status' => $item['StnStatus'] ?? null,
                    'shape' => $item['Shape'] ?? null,
                    'weight' => isset($item['Cts']) ? (string) $item['Cts'] : null,
                    'color' => $item['Color'] ?? null,
                    'clarity' => $item['Purity'] ?? null,
                    'cut' => $item['Cut'] ?? null,
                    'polish' => $item['Polish'] ?? null,
                    'symmetry' => $item['Symm'] ?? null,
                    'fluorescenceIntensity' => $item['Fls'] ?? null,
                    'measurements' => $item['Measurements'] ?? null,
                    'BGM' => $item['BGM'] ?? null,
                    'eyeClean' => $item['EyeClean'] ?? null,
                    'lab' => $item['Lab'] ?? null,
                    'reportNo' => isset($item['ReportNo']) ? (string) $item['ReportNo'] : null,
                    'country' => $item['Country'] ?? null,
                    'treatment' => $item['Treatment_value'] ?? $item['Treatment value'] ?? null,
                    'ratio' => isset($item['RATIO']) ? (string) $item['RATIO'] : null,
                    'rapPricePerCt' => isset($item['RapValue']) ? (string) $item['RapValue'] : null,
                    'depth' => isset($item['Depth']) ? (string) $item['Depth'] : null,
                    'table' => isset($item['TablePer']) ? (string) $item['TablePer'] : null,
                    'gridlePer' => isset($item['DepthPer']) ? (string) $item['DepthPer'] : null,
                    'girdleCondition' => $item['Girdle'] ?? null,
                    'culetSize' => $item['Culet'] ?? null,
                    'crownHeight' => isset($item['CH']) ? (string) $item['CH'] : null,
                    'crownAngle' => isset($item['CA']) ? (string) $item['CA'] : null,
                    'pavilionDepth' => isset($item['PH']) ? (string) $item['PH'] : null,
                    'pavilionAngle' => isset($item['PA']) ? (string) $item['PA'] : null,
                    'certiFile' => $item['ReportLink'] ?? null,
                    'videoLink' => $item['VideoLink'] ?? null,
                    'imageLink' => $item['ImageLink'] ?? null,
                    'heartAndArrow' => $item['H&A'] ?? null,
                    'length' => isset($item['Length']) ? (string) $item['Length'] : null,
                    'width' => isset($item['Width']) ? (string) $item['Width'] : null,
                    'pricePerCt' => isset($item['PartyRate']) ? (string) $item['PartyRate'] : null,
                    'totalPrice' => isset($item['PartyValue']) ? (string) $item['PartyValue'] : null,
                    'discount' => isset($item['PartyDisc']) ? (string) $item['PartyDisc'] : null,
                ];
            } else {
                $mappedData = array_intersect_key($item, array_flip($fillableColumns));
            }

            if (isset($mappedData['status']) && is_string($mappedData['status'])) {
                $normalizedStatus = strtolower(trim($mappedData['status']));
                if (in_array($normalizedStatus, ['available', 'memo', 'hold', 'confirm'], true)) {
                    $mappedData['status'] = $normalizedStatus;
                }
            }

            if ($apiClientId !== null) {
                $mappedData['source_type'] = ApiClient::class;
                $mappedData['source_id'] = $apiClientId;
            } else {
                $mappedData['source_type'] = null;
                $mappedData['source_id'] = null;
            }

            $reportNo = isset($mappedData['reportNo']) ? trim((string) $mappedData['reportNo']) : '';
            $identityStockNo = trim((string) $stockNo);

            // Report No is the primary identity; fall back to Stock No when
            // the provider does not send a report number.
            $diamond = $reportNo !== ''
                ? Diamond::query()->where('reportNo', $reportNo)->first()
                : null;

            if (! $diamond && $identityStockNo !== '') {
                $diamond = Diamond::query()->where('stockNo', $identityStockNo)->first();
            }

            if ($diamond) {
                $lockIsActive = $diamond->lock_status !== null
                    && ($diamond->lock_expires_at === null || $diamond->lock_expires_at->isFuture());

                if ($lockIsActive) {
                    unset($mappedData['status']);
                }

                $diamond->fill($mappedData)->save();
            } else {
                Diamond::query()->create($mappedData);
            }
            $count++;
        }

        return $count;
    }

    /**
     * Sync diamonds from external API.
     */
    public function sync(Request $request): JsonResponse
    {
        $request->validate([
            'api_client_encrypted_id' => ['nullable', 'string', 'max:500'],
            'source_url' => ['nullable', 'string', 'max:2048'],
        ]);

        $apiClientEncryptedId = $request->input('api_client_encrypted_id');
        $url = $request->input('source_url');

        try {
            // Case 1: Specific API client requested
            if (! empty($apiClientEncryptedId)) {
                $apiClientId = $this->decryptId($apiClientEncryptedId);
                $apiClient = $apiClientId !== null ? ApiClient::find($apiClientId) : null;
                if (! $apiClient) {
                    return response()->json([
                        'success' => false,
                        'message' => 'API client not found.',
                    ], 404);
                }

                $count = $this->syncFromUrl($apiClient->url, (int) $apiClient->id);

                return response()->json([
                    'success' => true,
                    'message' => "Successfully synced {$count} diamonds from {$apiClient->name}.",
                    'data' => ['synced_count' => $count],
                ]);
            }

            // Case 2: Specific source_url provided
            if (! empty($url)) {
                if (! filter_var($url, FILTER_VALIDATE_URL)) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Invalid API URL provided.',
                    ], 422);
                }

                $apiClient = ApiClient::where('url', $url)->first();
                $count = $this->syncFromUrl($url, $apiClient?->id);

                return response()->json([
                    'success' => true,
                    'message' => "Successfully synced {$count} diamonds.",
                    'data' => ['synced_count' => $count],
                ]);
            }

            // Case 3: No specific API requested -> sync ALL registered api_clients
            $clients = ApiClient::all();
            if ($clients->isNotEmpty()) {
                $totalCount = 0;
                $syncedClients = [];
                $errors = [];

                foreach ($clients as $client) {
                    if (empty($client->url)) {
                        continue;
                    }
                    try {
                        $c = $this->syncFromUrl($client->url, (int) $client->id);
                        $totalCount += $c;
                        $syncedClients[] = "{$client->name} ({$c})";
                    } catch (\Exception $ex) {
                        $errors[] = "{$client->name}: {$ex->getMessage()}";
                    }
                }

                $message = "Successfully synced {$totalCount} diamonds (".implode(', ', $syncedClients).').';
                if (! empty($errors)) {
                    $message .= ' Warnings: '.implode('; ', $errors);
                }

                return response()->json([
                    'success' => true,
                    'message' => $message,
                    'data' => ['synced_count' => $totalCount],
                ]);
            }

            // Default fallback if no clients in DB
            $defaultUrl = 'https://noamdiamonds.com/apis/api/getStockN?auth_key=h3hqs2oimfnl';
            $count = $this->syncFromUrl($defaultUrl, null);

            return response()->json([
                'success' => true,
                'message' => "Successfully fetched and stored {$count} diamonds.",
                'data' => ['synced_count' => $count],
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'An error occurred: '.$e->getMessage(),
            ], 500);
        }
    }

    /**
     * List all configured external API clients (DB driven source list).
     */
    public function apiClients(Request $request): JsonResponse
    {
        $includeUrl = $request->user()?->hasAnyRole(['admin', 'super_admin']) ?? false;

        $apiClients = ApiClient::query()
            ->orderBy('id')
            ->get();

        return response()->json([
            'success' => true,
            'data' => $apiClients->map(function (ApiClient $client) use ($includeUrl) {
                return $this->apiClientPayload($client, $includeUrl);
            })->values(),
        ]);
    }

    /**
     * Store a newly created external API client.
     */
    public function storeApiClient(Request $request): JsonResponse
    {
        $validated = $this->validateApiClientRequest($request);
        $apiClient = ApiClient::create($validated);

        return response()->json([
            'success' => true,
            'message' => 'API client created successfully.',
            'data' => $this->apiClientPayload($apiClient),
        ], 201);
    }

    /**
     * Update an existing external API client.
     */
    public function updateApiClient(Request $request, string $encrypted_id): JsonResponse
    {
        $apiClientId = $this->decryptId($encrypted_id);
        $apiClient = $apiClientId !== null ? ApiClient::query()->find($apiClientId) : null;

        if (! $apiClient) {
            return response()->json([
                'success' => false,
                'message' => 'API client not found.',
            ], 404);
        }

        $validated = $this->validateApiClientRequest($request);
        $apiClient->update($validated);

        return response()->json([
            'success' => true,
            'message' => 'API client updated successfully.',
            'data' => $this->apiClientPayload($apiClient),
        ]);
    }

    /**
     * Remove an external API client and its markup ranges.
     */
    public function destroyApiClient(string $encrypted_id): JsonResponse
    {
        $apiClientId = $this->decryptId($encrypted_id);
        $apiClient = $apiClientId !== null ? ApiClient::query()->find($apiClientId) : null;

        if (! $apiClient) {
            return response()->json([
                'success' => false,
                'message' => 'API client not found.',
            ], 404);
        }

        $apiClient->markups()->delete();
        $apiClient->delete();

        return response()->json([
            'success' => true,
            'message' => 'API client deleted successfully.',
        ]);
    }

    /**
     * Shared validation rules for API client create/update.
     */
    private function validateApiClientRequest(Request $request): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'url' => ['required', 'string', 'max:255', 'url'],
        ]);
    }

    /**
     * Shape an API client for the frontend.
     */
    private function apiClientPayload(ApiClient $apiClient, bool $includeUrl = true): array
    {
        $payload = [
            'encrypted_id' => $this->encryptId($apiClient->id),
            'name' => $apiClient->name,
        ];

        if ($includeUrl) {
            $payload['url'] = $apiClient->url;
        }

        return $payload;
    }
}
