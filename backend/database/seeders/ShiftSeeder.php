<?php

namespace Database\Seeders;

use App\Models\Shift;
use Illuminate\Database\Seeder;

class ShiftSeeder extends Seeder
{
    public function run(): void
    {
        $shifts = [
            [
                'code' => 'morning',
                'name' => 'الشيفت الصباحي',
                'start_time' => '08:00',
                'end_time' => '16:00',
                'display_hours' => '8:00 صباحاً – 4:00 عصراً',
                'display_hours_en' => '08:00 AM – 04:00 PM',
                'description' => 'مراجعة روابط Zoom والمحاضرات المرفوعة وتجهيز الكورسات والشهادات ودعم العملاء.',
                'is_overnight' => false,
                'is_active' => true,
                'sort_order' => 1,
            ],
            [
                'code' => 'evening',
                'name' => 'الشيفت المسائي',
                'start_time' => '16:00',
                'end_time' => '00:00',
                'display_hours' => '4:00 مساءً – 12:00 منتصف الليل',
                'display_hours_en' => '04:00 PM – 12:00 AM',
                'description' => 'إدارة المحاضرات المباشرة على Zoom وحل المشكلات التقنية ومونتاج المحاضرات وتقارير الحضور.',
                'is_overnight' => false,
                'is_active' => true,
                'sort_order' => 2,
            ],
            [
                'code' => 'night',
                'name' => 'الشيفت الليلي',
                'start_time' => '00:00',
                'end_time' => '08:00',
                'display_hours' => '12:00 منتصف الليل – 8:00 صباحاً',
                'display_hours_en' => '12:00 AM – 08:00 AM',
                'description' => 'استكمال المونتاج ورفع المحاضرات وتجهيز روابط Zoom لليوم التالي ومتابعة الموقع والاختبارات الدولية.',
                'is_overnight' => true,
                'is_active' => true,
                'sort_order' => 3,
            ],
        ];

        foreach ($shifts as $data) {
            Shift::updateOrCreate(
                ['code' => $data['code']],
                $data
            );
        }
    }
}
