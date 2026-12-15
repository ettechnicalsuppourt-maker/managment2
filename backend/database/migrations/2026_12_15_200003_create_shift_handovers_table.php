<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shift_handovers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shift_id')
                ->constrained('shifts')
                ->cascadeOnDelete();
            $table->foreignId('user_id')
                ->constrained('users')
                ->cascadeOnDelete();
            $table->date('operational_date');
            $table->json('summary_snapshot');
            $table->text('notes')->nullable();
            $table->timestamp('handed_over_at');
            $table->timestamps();

            $table->index(['operational_date', 'shift_id']);
            $table->index(['handed_over_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shift_handovers');
    }
};
