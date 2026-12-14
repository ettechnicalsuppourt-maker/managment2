<?php

namespace Database\Seeders;

use App\Models\Shift;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class UserSeeder extends Seeder
{
    public function run(): void
    {
        $morningShift = Shift::where('code', 'morning')->first();
        $eveningShift = Shift::where('code', 'evening')->first();
        $nightShift = Shift::where('code', 'night')->first();

        $users = [
            [
                'name' => 'مدير النظام – Engineering Tracks',
                'username' => 'admin',
                'email' => 'admin@engineeringtracks.com',
                'password' => Hash::make('Admin@123'),
                'role' => User::ROLE_ADMIN,
                'assigned_shift_id' => null,
                'is_active' => true,
            ],
            [
                'name' => 'أحمد محمود',
                'username' => 'morning_lead',
                'email' => 'morning@engineeringtracks.com',
                'password' => Hash::make('Shift@123'),
                'role' => User::ROLE_TEAM_LEADER,
                'assigned_shift_id' => $morningShift?->id,
                'is_active' => true,
            ],
            [
                'name' => 'محمد سمير',
                'username' => 'evening_lead',
                'email' => 'evening@engineeringtracks.com',
                'password' => Hash::make('Shift@123'),
                'role' => User::ROLE_TEAM_LEADER,
                'assigned_shift_id' => $eveningShift?->id,
                'is_active' => true,
            ],
            [
                'name' => 'كريم طارق',
                'username' => 'night_lead',
                'email' => 'night@engineeringtracks.com',
                'password' => Hash::make('Shift@123'),
                'role' => User::ROLE_TEAM_LEADER,
                'assigned_shift_id' => $nightShift?->id,
                'is_active' => true,
            ],
        ];

        foreach ($users as $data) {
            User::updateOrCreate(
                ['email' => $data['email']],
                $data
            );
        }
    }
}
