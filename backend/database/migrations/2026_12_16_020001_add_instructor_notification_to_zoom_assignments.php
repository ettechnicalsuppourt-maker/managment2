<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lecture_zoom_assignments', function (Blueprint $table) {
            $table->string('instructor_name')->nullable()->after('meeting_url');
            $table->string('instructor_contact')->nullable()->after('instructor_name');
            $table->boolean('link_sent_to_instructor')->default(false)->after('instructor_contact')->index();
            $table->timestamp('link_sent_at')->nullable()->after('link_sent_to_instructor');
            $table->foreignId('link_sent_by_user_id')
                ->nullable()
                ->after('link_sent_at')
                ->constrained('users')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('lecture_zoom_assignments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('link_sent_by_user_id');
            $table->dropColumn([
                'instructor_name',
                'instructor_contact',
                'link_sent_to_instructor',
                'link_sent_at',
            ]);
        });
    }
};
