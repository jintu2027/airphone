<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('telegram_outbox_manual_resends', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->unsignedBigInteger('source_outbox_id')->unique();
            $table->unsignedBigInteger('new_outbox_id')->unique();
            $table->foreignId('requested_by')->constrained('admin_users');
            $table->text('reason');
            $table->boolean('confirmed_not_delivered')->default(false);
            $table->dateTime('created_at');
            $table->foreign('source_outbox_id')->references('id')->on('telegram_outbox');
            $table->foreign('new_outbox_id')->references('id')->on('telegram_outbox');
            $table->index(['tenant_id', 'created_at'], 'idx_outbox_manual_resends_tenant');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('telegram_outbox_manual_resends');
    }
};
