<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Existing Pilot installations already own this table.
        if (Schema::hasTable('telegram_bots')) {
            return;
        }

        Schema::create('telegram_bots', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->string('bot_username', 64)->unique();
            $table->text('bot_token_encrypted');
            $table->string('webhook_path_secret', 128)->unique();
            $table->char('webhook_secret_hash', 64);
            $table->enum('status', ['active', 'disabled'])->default('active');
            $table->dateTime('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('telegram_bots');
    }
};
