<?php

use Illuminate\\Database\\Migrations\\Migration;
use Illuminate\\Database\\Schema\\Blueprint;
use Illuminate\\Support\\Facades\\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('telegram_command_rate_limits', function (Blueprint $table): void {
            $table->foreignId('bot_id')->constrained('telegram_bots')->cascadeOnDelete();
            $table->string('chat_id', 32);
            $table->string('telegram_user_id', 32);
            $table->dateTime('window_started_at');
            $table->unsignedInteger('hit_count')->default(0);
            $table->timestamps();
            $table->primary(['bot_id', 'chat_id', 'telegram_user_id'], 'pk_telegram_command_rate_limit');
            $table->index('window_started_at', 'idx_telegram_command_rate_window');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('telegram_command_rate_limits');
    }
};
