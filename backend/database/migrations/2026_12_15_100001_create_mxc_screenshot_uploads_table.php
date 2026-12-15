<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mxc_screenshot_uploads', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('shift_id')->constrained('shifts')->cascadeOnDelete();
            $table->date('operational_date');
            $table->string('original_filename');
            $table->string('stored_path');
            $table->string('disk', 32)->default('local');
            $table->string('mime_type', 64)->nullable();
            $table->unsignedBigInteger('file_size')->default(0);
            $table->unsignedInteger('image_width')->nullable();
            $table->unsignedInteger('image_height')->nullable();
            $table->string('sha256_hash', 64)->index();
            $table->date('detected_page_date')->nullable();
            $table->unsignedInteger('detected_cards_count')->default(0);
            $table->string('extraction_provider', 64)->nullable();
            $table->string('extraction_status', 32)->default('processed');
            $table->text('extraction_error')->nullable();
            $table->timestamp('expires_at')->nullable()->index();
            $table->timestamps();

            $table->index(['operational_date', 'shift_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mxc_screenshot_uploads');
    }
};
