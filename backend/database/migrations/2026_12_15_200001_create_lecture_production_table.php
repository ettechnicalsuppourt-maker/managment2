<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lecture_production', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lecture_id')
                ->unique()
                ->constrained('lectures')
                ->cascadeOnDelete();
            $table->date('operational_date')->index();
            $table->foreignId('source_shift_id')
                ->nullable()
                ->constrained('shifts')
                ->nullOnDelete();
            $table->string('status', 32)->default('pending')->index();
            $table->foreignId('submitted_by_user_id')
                ->constrained('users')
                ->cascadeOnDelete();
            $table->timestamp('submitted_at');
            $table->foreignId('assigned_to_user_id')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();
            $table->foreignId('assigned_shift_id')
                ->nullable()
                ->constrained('shifts')
                ->nullOnDelete();
            $table->timestamp('production_started_at')->nullable();
            $table->foreignId('uploaded_by_user_id')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();
            $table->string('vimeo_url', 500)->nullable();
            $table->string('vimeo_video_id', 64)->nullable();
            $table->timestamp('uploaded_at')->nullable();
            $table->foreignId('completed_by_user_id')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();
            $table->timestamp('completed_at')->nullable();
            $table->text('production_notes')->nullable();
            $table->timestamps();

            $table->index(['status', 'operational_date']);
            $table->index(['assigned_to_user_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lecture_production');
    }
};
