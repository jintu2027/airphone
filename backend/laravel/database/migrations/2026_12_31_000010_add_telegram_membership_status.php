<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('telegram_group_members', function (Blueprint $table): void {
            $table->string('member_status', 24)->default('observed');
            $table->boolean('is_member')->default(false);
            $table->boolean('is_admin')->default(false);
            $table->boolean('membership_verified')->default(false);
            $table->dateTime('joined_at')->nullable();
            $table->dateTime('left_at')->nullable();
            $table->dateTime('membership_updated_at')->nullable();
        });

        Schema::table('telegram_groups', function (Blueprint $table): void {
            $table->string('bot_member_status', 24)->default('unknown');
            $table->dateTime('bot_status_updated_at')->nullable();
        });

        DB::table('telegram_group_members')->update([
            'member_status' => 'observed',
            'is_member' => true,
            'membership_verified' => false,
        ]);
        DB::table('telegram_group_members')->update([
            'joined_at' => DB::raw('first_seen_at'),
        ]);
    }

    public function down(): void
    {
        Schema::table('telegram_groups', function (Blueprint $table): void {
            $table->dropColumn(['bot_member_status', 'bot_status_updated_at']);
        });

        Schema::table('telegram_group_members', function (Blueprint $table): void {
            $table->dropColumn([
                'member_status',
                'is_member',
                'is_admin',
                'membership_verified',
                'joined_at',
                'left_at',
                'membership_updated_at',
            ]);
        });
    }
};
