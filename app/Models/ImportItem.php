<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class ImportItem extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected $casts = [
        'row_number' => 'integer',
    ];

    public function import()
    {
        return $this->belongsTo(ImportLog::class, 'import_id');
    }

    public function diamond()
    {
        return $this->belongsTo(Diamond::class, 'diamond_id');
    }
}
