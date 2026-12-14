<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('daily_task_completions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('task_id')->constrained('tasks')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('shift_id')->constrained('shifts')->cascadeOnDelete();
            $table->date('completion_date');
            $table->boolean('is_completed')->default(false);
            $table->timestamp('completed_at')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->unique(['task_id', 'user_id', 'completion_date'], 'dtc_task_user_date_unique');
            $table->index(['user_id', 'shift_id', 'completion_date'], 'dtc_user_shift_date_idx');
            $table->index(['completion_date', 'shift_id', 'is_completed'], 'dtc_date_shift_done_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('daily_task_completions');
    }
};
