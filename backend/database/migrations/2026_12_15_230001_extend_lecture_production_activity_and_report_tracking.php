<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lecture_production_activity', function (Blueprint $table) {
            $table->json('previous_values')->nullable()->after('to_status');
            $table->json('new_values')->nullable()->after('previous_values');
            $table->timestamp('reversed_at')->nullable()->after('metadata')->index();
            $table->foreignId('reversed_by_user_id')
                ->nullable()
                ->after('reversed_at')
                ->constrained('users')
                ->nullOnDelete();
            $table->text('reversal_reason')->nullable()->after('reversed_by_user_id');
            $table->foreignId('reversed_activity_id')
                ->nullable()
                ->after('reversal_reason')
                ->constrained('lecture_production_activity')
                ->nullOnDelete();
            $table->timestamp('reported_at')->nullable()->after('reversed_activity_id')->index();
            $table->foreignId('reported_in_shift_report_id')
                ->nullable()
                ->after('reported_at')
                ->constrained('shift_reports')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('lecture_production_activity', function (Blueprint $table) {
            $table->dropConstrainedForeignId('reported_in_shift_report_id');
            $table->dropConstrainedForeignId('reversed_activity_id');
            $table->dropConstrainedForeignId('reversed_by_user_id');
            $table->dropColumn([
                'previous_values',
                'new_values',
                'reversed_at',
                'reversal_reason',
                'reported_at',
            ]);
        });
    }
};
