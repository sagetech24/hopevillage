<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('point_wallet_reset_runs')) {
            Schema::create('point_wallet_reset_runs', function (Blueprint $table) {
                $table->id();
                $table->unsignedSmallInteger('reset_year')->unique();
                $table->string('status', 20)->default('running');
                $table->string('triggered_by', 20)->default('schedule');
                $table->foreignId('triggered_by_user_id')
                    ->nullable()
                    ->constrained('users')
                    ->nullOnDelete();
                $table->unsignedInteger('members_reset_count')->default(0);
                $table->unsignedBigInteger('total_points_expired')->default(0);
                $table->timestamp('started_at')->nullable();
                $table->timestamp('completed_at')->nullable();
                $table->text('error_message')->nullable();
                $table->timestamps();

                $table->index(['status', 'started_at']);
            });
        }

        Schema::table('users', function (Blueprint $table) {
            $table->index(
                ['user_type', 'deleted_at', 'total_points'],
                'users_type_deleted_points_idx'
            );
        });

        Schema::table('member_activities', function (Blueprint $table) {
            $table->index(
                ['activity_type_id', 'user_id', 'activity_time'],
                'member_activities_type_user_time_idx'
            );
        });
    }

    public function down(): void
    {
        Schema::table('member_activities', function (Blueprint $table) {
            $table->dropIndex('member_activities_type_user_time_idx');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropIndex('users_type_deleted_points_idx');
        });

        Schema::dropIfExists('point_wallet_reset_runs');
    }
};
