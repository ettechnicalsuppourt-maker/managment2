<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('zoom_rooms', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('room_number')->unique();
            $table->string('name', 64);
            $table->string('account_label', 120)->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
        });

        Schema::create('lecture_zoom_assignments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lecture_id')
                ->unique()
                ->constrained('lectures')
                ->cascadeOnDelete();
            $table->unsignedInteger('zoom_room_number')->nullable()->index();
            $table->string('meeting_url', 500)->nullable();
            $table->string('status', 32)->default('pending')->index();
            $table->date('operational_date')->index();
            $table->date('lecture_date')->nullable()->index();
            $table->string('start_time', 32)->nullable();
            $table->string('end_time', 32)->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('created_by_user_id')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();
            $table->foreignId('updated_by_user_id')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();

            $table->index(['zoom_room_number', 'lecture_date', 'status'], 'zoom_room_date_status_idx');
        });

        Schema::create('lecture_zoom_activity', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lecture_zoom_assignment_id')
                ->constrained('lecture_zoom_assignments')
                ->cascadeOnDelete();
            $table->foreignId('lecture_id')
                ->constrained('lectures')
                ->cascadeOnDelete();
            $table->foreignId('user_id')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();
            $table->string('action', 64);
            $table->string('from_status', 32)->nullable();
            $table->string('to_status', 32)->nullable();
            $table->json('previous_values')->nullable();
            $table->json('new_values')->nullable();
            $table->text('notes')->nullable();
            $table->timestamp('reversed_at')->nullable()->index();
            $table->foreignId('reversed_by_user_id')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();
            $table->text('reversal_reason')->nullable();
            $table->foreignId('reversed_activity_id')
                ->nullable()
                ->constrained('lecture_zoom_activity')
                ->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['lecture_zoom_assignment_id', 'created_at'], 'zoom_act_assignment_created_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lecture_zoom_activity');
        Schema::dropIfExists('lecture_zoom_assignments');
        Schema::dropIfExists('zoom_rooms');
    }
};
