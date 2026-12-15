<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shift_reports', function (Blueprint $table) {
            $table->json('imported_lectures')->nullable()->after('pending_tasks');
            $table->unsignedInteger('imported_lectures_count')->default(0)->after('total_tasks_count');
        });
    }

    public function down(): void
    {
        Schema::table('shift_reports', function (Blueprint $table) {
            $table->dropColumn(['imported_lectures', 'imported_lectures_count']);
        });
    }
};
