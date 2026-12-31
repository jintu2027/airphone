<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('payment_orders', 'checkout_url')) {
            Schema::table('payment_orders', function (Blueprint $table): void {
                $table->text('checkout_url')->nullable()->after('provider_reference');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('payment_orders', 'checkout_url')) {
            Schema::table('payment_orders', function (Blueprint $table): void {
                $table->dropColumn('checkout_url');
            });
        }
    }
};
