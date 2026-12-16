<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shift_admin_overrides', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shift_id')->constrained('shifts')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->date('operational_date');
            $table->foreignId('opened_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->boolean('allow_new_day_import')->default(true);
            $table->text('reason')->nullable();
            $table->timestamp('opened_at');
            $table->timestamps();

            $table->index(['operational_date', 'shift_id']);
            $table->index(['operational_date', 'allow_new_day_import']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shift_admin_overrides');
    }
};
