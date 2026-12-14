<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Shift extends Model
{
    protected $fillable = [
        'name',
        'code',
        'start_time',
        'end_time',
        'display_hours',
        'display_hours_en',
        'description',
        'is_overnight',
        'is_active',
        'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'is_overnight' => 'boolean',
            'is_active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    public function tasks(): HasMany
    {
        return $this->hasMany(Task::class)->orderBy('sort_order')->orderBy('id');
    }

    public function activeTasks(): HasMany
    {
        return $this->hasMany(Task::class)
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('id');
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class, 'assigned_shift_id');
    }

    public function reports(): HasMany
    {
        return $this->hasMany(ShiftReport::class);
    }
}
