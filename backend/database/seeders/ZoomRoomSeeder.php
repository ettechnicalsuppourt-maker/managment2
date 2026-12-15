<?php

namespace Database\Seeders;

use App\Models\ZoomRoom;
use Illuminate\Database\Seeder;

class ZoomRoomSeeder extends Seeder
{
    public function run(): void
    {
        ZoomRoom::ensureDefaultRooms();
    }
}
