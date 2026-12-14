<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shift_reports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('shift_id')->constrained('shifts')->cascadeOnDelete();
            $table->date('report_date');
            $table->json('completed_tasks');
            $table->json('pending_tasks');
            $table->unsignedInteger('completed_count')->default(0);
            $table->unsignedInteger('total_tasks_count')->default(0);
            $table->text('additional_notes')->nullable();
            $table->longText('report_content');
            $table->decimal('completion_percentage', 5, 2)->default(0);
            $table->boolean('include_pending')->default(false);
            $table->string('status', 32)->default('saved');
            $table->timestamp('shared_via_whatsapp_at')->nullable();
            $table->timestamps();

            $table->index(['report_date', 'shift_id']);
            $table->index(['user_id', 'report_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shift_reports');
    }
};
