<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('merchant_admin_voucher_invoices', function (Blueprint $table) {
            $table->decimal('gst_rate', 5, 2)->default(0)->after('amount');
            $table->decimal('gst_amount', 10, 2)->default(0)->after('gst_rate');
        });
    }

    public function down(): void
    {
        Schema::table('merchant_admin_voucher_invoices', function (Blueprint $table) {
            $table->dropColumn(['gst_rate', 'gst_amount']);
        });
    }
};
