<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shift_activities', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('shift_id')->constrained('shifts')->cascadeOnDelete();
            $table->date('activity_date')->index();
            $table->text('description');
            $table->string('category', 64)->default('completed_tasks')->index();
            $table->string('related_course')->nullable();
            $table->string('related_lecture', 120)->nullable();
            $table->string('zoom_room', 32)->nullable();
            $table->string('vimeo_url', 500)->nullable();
            $table->string('status', 32)->default('completed');
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'shift_id', 'activity_date']);
        });

        Schema::table('shift_reports', function (Blueprint $table) {
            $table->json('shift_activities')->nullable()->after('imported_lectures');
            $table->json('involved_employees')->nullable()->after('shift_activities');
        });
    }

    public function down(): void
    {
        Schema::table('shift_reports', function (Blueprint $table) {
            $table->dropColumn(['shift_activities', 'involved_employees']);
        });

        Schema::dropIfExists('shift_activities');
    }
};
