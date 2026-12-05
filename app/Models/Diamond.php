<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Diamond extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'locked_at' => 'datetime',
            'lock_expires_at' => 'datetime',
        ];
    }

    /**
     * Keep the portal-managed diamond statuses canonical in storage, even
     * when they arrive in a different case from an API or CSV source.
     */
    public function setStatusAttribute($value): void
    {
        if (is_string($value)) {
            $normalized = strtolower(trim($value));

            if (in_array($normalized, ['available', 'memo', 'hold', 'confirm'], true)) {
                $value = $normalized;
            }
        }

        $this->attributes['status'] = $value;
    }

    /** Keep reservation lock values lowercase through every model write path. */
    public function setLockStatusAttribute($value): void
    {
        if (is_string($value)) {
            $normalized = strtolower(trim($value));

            if (in_array($normalized, ['memo', 'hold', 'confirm'], true)) {
                $value = $normalized;
            }
        }

        $this->attributes['lock_status'] = $value;
    }

    public function lockedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'locked_by_user_id');
    }

    public function reservationLogs()
    {
        return $this->hasMany(DiamondReservationLog::class);
    }

    /**
     * Named fancy colours, matching the Inventory filter's Fancy Color palette.
     * "WHITE" here is a fancy colour grade, distinct from the D-Z white grades.
     */
    public const FANCY_COLORS = [
        'YELLOW', 'ORANGE', 'PINK', 'BLUE', 'GREEN', 'CHAMPAGNE',
        'BROWN', 'RED', 'WHITE', 'VIOLET', 'PURPLE', 'GRAY',
        'OLIVE', 'BLACK', 'ORANGY YELLOW', 'ORANGE BROWN',
        'PINK BROWN', 'GREEN YELLOW', 'BROWN YELLOW', 'COGNAC',
        'CHAMELEON',
    ];

    /**
     * True when this stone should use the "color_markup" slab rather than the
     * "white_markup" slab. Mirrors the Fancy Color logic used by the filter.
     */
    public function isFancyColor(): bool
    {
        $fancyColor = strtoupper(trim((string) $this->fancyColor));

        if ($fancyColor !== '') {
            return true;
        }

        $intensity = strtoupper(trim((string) $this->fancyColorIntensity));

        if ($intensity !== '') {
            return true;
        }

        $color = strtoupper(trim((string) $this->color));

        if ($color === '') {
            return false;
        }

        return str_starts_with($color, 'FANCY') || in_array($color, self::FANCY_COLORS, true);
    }

    /**
     * Owning source: a User for CSV imports, or an ApiClient for API syncs.
     */
    public function source()
    {
        return $this->morphTo();
    }
}
