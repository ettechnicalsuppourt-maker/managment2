<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shift_reports', function (Blueprint $table) {
            $table->timestamp('unlocked_at')->nullable()->after('shared_via_whatsapp_at');
            $table->foreignId('unlocked_by_user_id')
                ->nullable()
                ->after('unlocked_at')
                ->constrained('users')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('shift_reports', function (Blueprint $table) {
            $table->dropConstrainedForeignId('unlocked_by_user_id');
            $table->dropColumn('unlocked_at');
        });
    }
};
