<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MxcCleanupLog extends Model
{
    protected $fillable = [
        'executed_at',
        'triggered_by_user_id',
        'trigger_source',
        'retention_days',
        'files_scanned',
        'files_deleted',
        'bytes_recovered',
        'files_skipped',
        'skipped_reasons',
        'errors',
    ];

    protected function casts(): array
    {
        return [
            'executed_at' => 'datetime',
            'retention_days' => 'integer',
            'files_scanned' => 'integer',
            'files_deleted' => 'integer',
            'bytes_recovered' => 'integer',
            'files_skipped' => 'integer',
            'skipped_reasons' => 'array',
            'errors' => 'array',
        ];
    }

    public function triggeredBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'triggered_by_user_id');
    }
}
