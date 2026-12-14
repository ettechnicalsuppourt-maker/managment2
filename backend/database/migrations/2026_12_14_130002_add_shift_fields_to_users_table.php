<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('username')->unique()->after('name');
            $table->string('role', 32)->default('team_leader')->after('password');
            $table->foreignId('assigned_shift_id')
                ->nullable()
                ->after('role')
                ->constrained('shifts')
                ->nullOnDelete();
            $table->boolean('is_active')->default(true)->after('assigned_shift_id');

            $table->index(['role', 'is_active']);
            $table->index('assigned_shift_id');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropForeign(['assigned_shift_id']);
            $table->dropIndex(['role', 'is_active']);
            $table->dropIndex(['assigned_shift_id']);
            $table->dropColumn(['username', 'role', 'assigned_shift_id', 'is_active']);
        });
    }
};
