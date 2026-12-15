<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lectures', function (Blueprint $table) {
            $table->id();
            $table->string('course_name');
            $table->string('course_identifier', 64)->nullable();
            $table->unsignedInteger('badge_number')->nullable();
            $table->string('lecture_number', 120)->nullable();
            $table->string('instructor_name')->nullable();
            $table->string('delivery_mode', 64)->nullable();
            $table->string('start_time', 32)->nullable();
            $table->string('end_time', 32)->nullable();
            $table->string('session_status', 64)->nullable();
            $table->date('lecture_date')->nullable();
            $table->date('operational_date');
            $table->foreignId('imported_by_user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('shift_id')->constrained('shifts')->cascadeOnDelete();
            $table->foreignId('screenshot_upload_id')
                ->nullable()
                ->constrained('mxc_screenshot_uploads')
                ->nullOnDelete();
            $table->string('source_image')->nullable();
            $table->timestamp('imported_at');
            $table->string('review_status', 32)->default('confirmed');
            $table->decimal('confidence_score', 5, 2)->nullable();
            $table->json('uncertain_fields')->nullable();
            $table->string('fingerprint', 64)->index();
            $table->timestamps();

            $table->index(['operational_date', 'shift_id']);
            $table->index(['lecture_date', 'shift_id']);
            $table->index(['fingerprint', 'operational_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lectures');
    }
};
