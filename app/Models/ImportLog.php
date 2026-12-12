<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class ImportLog extends Model
{
    use HasFactory;

    protected $table = 'imports';

    protected $guarded = [];

    protected $casts = [
        'row_count' => 'integer',
        'processed_count' => 'integer',
        'failed_count' => 'integer',
        'size_bytes' => 'integer',
        'completed_at' => 'datetime',
        'header_order' => 'array',
    ];

    public function items()
    {
        return $this->hasMany(ImportItem::class, 'import_id');
    }

    public function apiClient()
    {
        return $this->belongsTo(ApiClient::class, 'api_client_id');
    }

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
