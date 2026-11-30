<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class DiamondReservationLog extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'locked_at' => 'datetime',
            'expires_at' => 'datetime',
            'unlocked_at' => 'datetime',
        ];
    }

    public function diamond()
    {
        return $this->belongsTo(Diamond::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
