<?php

namespace Database\Seeders;

use App\Models\Shift;
use App\Models\Task;
use Illuminate\Database\Seeder;

class TaskSeeder extends Seeder
{
    public function run(): void
    {
        $tasksByShift = [
            'morning' => [
                [
                    'title' => 'مراجعة جميع روابط Zoom التي تم إنشاؤها خلال الشيفت المسائي السابق.',
                    'description' => 'Review all Zoom links created during the previous evening shift.',
                ],
                [
                    'title' => 'التحقق من صلاحية روابط Zoom وسلامة إعداداتها.',
                    'description' => 'Verify the validity and correct configuration of Zoom links.',
                ],
                [
                    'title' => 'مراجعة المحاضرات المرفوعة على الموقع والتأكد من عرضها بشكل صحيح.',
                    'description' => 'Review uploaded lectures on the website and verify that they are displayed correctly.',
                ],
                [
                    'title' => 'مراجعة جروبات المحاضرات والتأكد من ربط كل جروب بالمحاضرة الصحيحة.',
                    'description' => 'Review lecture groups and ensure each group is linked to the correct lecture.',
                ],
                [
                    'title' => 'مراجعة الكورسات الجديدة والتأكد من دقة واكتمال بياناتها.',
                    'description' => 'Review newly created courses and verify their information.',
                ],
                [
                    'title' => 'إنشاء روابط Google Drive للكورسات الجديدة وتجهيز الملفات ومشاركتها.',
                    'description' => 'Create Google Drive links for new courses and prepare/share the files.',
                ],
                [
                    'title' => 'متابعة جروب Launch والتنسيق مع المهندس حاتم.',
                    'description' => 'Follow up on the Launch group and coordinate with Engineer Hatem.',
                ],
                [
                    'title' => 'تجهيز وإصدار الشهادات للمحاضرات التي تقترب من الانتهاء.',
                    'description' => 'Prepare and issue certificates for lectures approaching completion.',
                ],
                [
                    'title' => 'متابعة رسائل WhatsApp والرد على استفسارات العملاء وتقديم الدعم اللازم.',
                    'description' => 'Monitor WhatsApp messages, respond to customer inquiries, and provide support.',
                ],
            ],
            'evening' => [
                [
                    'title' => 'إرسال تنبيه للمتدربين قبل بداية المحاضرة بعشر دقائق.',
                    'description' => 'Send a notification to trainees 10 minutes before each lecture starts.',
                ],
                [
                    'title' => 'إرسال تنبيه يحتوي على رابط البث المباشر (Live Streaming) فور بداية المحاضرة.',
                    'description' => 'Once the lecture starts, send a notification containing the Live streaming link.',
                ],
                [
                    'title' => 'متابعة المحاضرات على منصة Zoom والتأكد من عدم وجود مشكلات تقنية.',
                    'description' => 'Monitor Zoom lectures and ensure there are no technical issues.',
                ],
                [
                    'title' => 'متابعة المتدربين والتأكد من سهولة دخولهم للمحاضرات التفاعلية على Zoom.',
                    'description' => 'Follow up with trainees to ensure they can easily access their interactive Zoom lectures.',
                ],
                [
                    'title' => 'التعامل مع المشكلات التقنية التي يبلغ عنها المتدربون وحلها.',
                    'description' => 'Handle and resolve technical issues reported by trainees.',
                ],
                [
                    'title' => 'مونتاج المحاضرات المسجلة وتجهيزها.',
                    'description' => 'Edit and process recorded lectures.',
                ],
                [
                    'title' => 'رفع المحاضرات المعالجة على السيرفر.',
                    'description' => 'Upload processed lectures to the server.',
                ],
                [
                    'title' => 'مراجعة منصة Pearson VUE لمعرفة عدد المتدربين المجدولين للاختبارات في اليوم التالي.',
                    'description' => 'Check Pearson VUE to identify the number of trainees scheduled for exams the following day.',
                ],
                [
                    'title' => 'تصدير وتجهيز كشوف حضور Zoom (Attendance Sheets).',
                    'description' => 'Export and prepare Zoom Attendance Sheets.',
                ],
                [
                    'title' => 'إرسال كشوف الحضور (Attendance Sheets) إلى قسم العمليات (Operations Department).',
                    'description' => 'Send Attendance Sheets to the Operations Department.',
                ],
            ],
            'night' => [
                [
                    'title' => 'استكمال مونتاج المحاضرات المتبقية من الشيفت السابق.',
                    'description' => 'Complete editing the remaining lectures from the previous shift.',
                ],
                [
                    'title' => 'رفع المحاضرات المعدّلة على موقع Engineering Tracks.',
                    'description' => 'Upload edited lectures to the Engineering Tracks website.',
                ],
                [
                    'title' => 'متابعة جروبات المحاضرات ونشر الإعلانات والتحديثات المطلوبة.',
                    'description' => 'Follow up on lecture groups and publish required announcements and updates.',
                ],
                [
                    'title' => 'إنشاء وتجهيز روابط Zoom لمحاضرات اليوم التالي.',
                    'description' => 'Create and prepare Zoom links for the following day\'s lectures.',
                ],
                [
                    'title' => 'مراجعة الـ Banners والـ Sliders على الموقع والتأكد من عرضها بشكل صحيح.',
                    'description' => 'Review website Banners and Sliders and ensure they are displayed correctly.',
                ],
                [
                    'title' => 'إضافة الكورسات الجديدة على الموقع وتحديث بياناتها.',
                    'description' => 'Add new courses to the website and update their information.',
                ],
                [
                    'title' => 'رفع ملف بيانات المحاضرين الجدد على الموقع عند إنشاء كورس جديد.',
                    'description' => 'When a new course is created, upload the new instructors\' data sheet to the website.',
                ],
                [
                    'title' => 'رفع ملف بيانات المحاضرين عند فتح كورس على المنصة.',
                    'description' => 'When a course is opened on the platform, upload the instructors\' data sheet.',
                ],
                [
                    'title' => 'متابعة الكورسات المجدول بدايتها أو نهايتها.',
                    'description' => 'Follow up on courses scheduled to start or end.',
                ],
                [
                    'title' => 'متابعة الاختبارات الدولية وإرسال تذكيرات للمتدربين قبل موعد الاختبار بيومين.',
                    'description' => 'Monitor international exams and send reminders to trainees two days before their exam dates.',
                ],
            ],
        ];

        foreach ($tasksByShift as $shiftCode => $tasks) {
            $shift = Shift::where('code', $shiftCode)->first();
            if (! $shift) {
                continue;
            }

            foreach ($tasks as $index => $taskData) {
                Task::updateOrCreate(
                    [
                        'shift_id' => $shift->id,
                        'sort_order' => $index + 1,
                    ],
                    [
                        'title' => $taskData['title'],
                        'description' => $taskData['description'],
                        'is_active' => true,
                    ]
                );
            }
        }
    }
}
