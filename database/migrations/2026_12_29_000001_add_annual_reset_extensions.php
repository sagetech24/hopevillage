<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('point_wallet_reset_extensions', function (Blueprint $table) {
            $table->id();
            $table->unsignedSmallInteger('reset_year')->unique();
            // Last calendar day (in the reset timezone) members can spend prior-year points.
            $table->date('extended_until');
            $table->text('reason');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::table('point_wallet_reset_runs', function (Blueprint $table) {
            $table->timestamp('cutoff_at')->nullable()->after('status');
            $table->timestamp('scheduled_at')->nullable()->after('cutoff_at');
            $table->boolean('is_extended')->default(false)->after('scheduled_at');
        });

        Schema::table('point_logs', function (Blueprint $table) {
            $table->foreignId('source_point_log_id')
                ->nullable()
                ->after('activity_type_id')
                ->constrained('point_logs')
                ->nullOnDelete();
            $table->index(['user_id', 'created_at'], 'point_logs_user_created_idx');
        });
    }

    public function down(): void
    {
        Schema::table('point_logs', function (Blueprint $table) {
            $table->dropIndex('point_logs_user_created_idx');
            $table->dropConstrainedForeignId('source_point_log_id');
        });

        Schema::table('point_wallet_reset_runs', function (Blueprint $table) {
            $table->dropColumn(['cutoff_at', 'scheduled_at', 'is_extended']);
        });

        Schema::dropIfExists('point_wallet_reset_extensions');
    }
};
