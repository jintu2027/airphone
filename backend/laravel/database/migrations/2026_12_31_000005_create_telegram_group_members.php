<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('telegram_group_members')) {
            return;
        }

        Schema::create('telegram_group_members', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('group_id');
            $table->string('chat_id', 32);
            $table->string('telegram_user_id', 32);
            $table->string('username', 64)->nullable();
            $table->string('first_name', 255)->nullable();
            $table->string('last_name', 255)->nullable();
            $table->boolean('is_bot')->default(false);
            $table->dateTime('first_seen_at');
            $table->dateTime('last_seen_at');
            $table->unsignedBigInteger('last_update_id')->nullable();
            $table->unique(['tenant_id', 'chat_id', 'telegram_user_id'], 'uq_group_member_seen');
            $table->index(['group_id', 'last_seen_at'], 'idx_group_member_seen');
            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
            $table->foreign('group_id')->references('id')->on('telegram_groups')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('telegram_group_members');
    }
};
