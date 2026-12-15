<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ZoomRoom extends Model
{
    protected $fillable = [
        'room_number',
        'name',
        'account_label',
        'is_active',
        'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'room_number' => 'integer',
            'is_active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    /**
     * Ensure the 12 predefined Zoom rooms (Zoom 0 through Zoom 11) exist.
     */
    public static function ensureDefaultRooms(): void
    {
        if (self::count() > 0) {
            return;
        }

        for ($i = 0; $i <= 11; $i++) {
            self::firstOrCreate(
                ['room_number' => $i],
                [
                    'name' => "Zoom {$i}",
                    'account_label' => "Engineering Tracks Zoom {$i}",
                    'is_active' => true,
                    'sort_order' => $i,
                ]
            );
        }
    }
}
