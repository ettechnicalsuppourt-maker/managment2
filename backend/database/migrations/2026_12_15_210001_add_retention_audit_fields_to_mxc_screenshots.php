<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mxc_screenshot_uploads', function (Blueprint $table) {
            $table->timestamp('file_deleted_at')->nullable()->after('expires_at')->index();
        });

        Schema::create('mxc_cleanup_logs', function (Blueprint $table) {
            $table->id();
            $table->timestamp('executed_at')->index();
            $table->foreignId('triggered_by_user_id')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();
            $table->string('trigger_source', 32)->default('scheduled');
            $table->unsignedInteger('retention_days')->default(7);
            $table->unsignedInteger('files_scanned')->default(0);
            $table->unsignedInteger('files_deleted')->default(0);
            $table->unsignedBigInteger('bytes_recovered')->default(0);
            $table->unsignedInteger('files_skipped')->default(0);
            $table->json('skipped_reasons')->nullable();
            $table->json('errors')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mxc_cleanup_logs');

        Schema::table('mxc_screenshot_uploads', function (Blueprint $table) {
            $table->dropColumn('file_deleted_at');
        });
    }
};
