<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MxcScreenshotUpload extends Model
{
    public const STATUS_PROCESSED = 'processed';
    public const STATUS_PENDING = 'pending';
    public const STATUS_FAILED = 'failed';
    public const STATUS_PRUNED = 'pruned';
    public const STATUS_DELETED_BY_RETENTION = 'deleted_by_retention_policy';

    protected $fillable = [
        'user_id',
        'shift_id',
        'operational_date',
        'original_filename',
        'stored_path',
        'disk',
        'mime_type',
        'file_size',
        'image_width',
        'image_height',
        'sha256_hash',
        'detected_page_date',
        'detected_cards_count',
        'extraction_provider',
        'extraction_status',
        'extraction_error',
        'expires_at',
        'file_deleted_at',
    ];

    protected function casts(): array
    {
        return [
            'operational_date' => 'date:Y-m-d',
            'detected_page_date' => 'date:Y-m-d',
            'file_size' => 'integer',
            'image_width' => 'integer',
            'image_height' => 'integer',
            'detected_cards_count' => 'integer',
            'expires_at' => 'datetime',
            'file_deleted_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function shift(): BelongsTo
    {
        return $this->belongsTo(Shift::class);
    }

    public function lectures(): HasMany
    {
        return $this->hasMany(Lecture::class, 'screenshot_upload_id');
    }
}
