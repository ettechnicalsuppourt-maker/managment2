<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->call([
            ShiftSeeder::class,
            TaskSeeder::class,
            UserSeeder::class,
            ZoomRoomSeeder::class,
        ]);
    }
}
