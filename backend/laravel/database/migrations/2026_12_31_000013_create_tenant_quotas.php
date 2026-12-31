<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tenant_quotas', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->unique()->constrained('tenants')->cascadeOnDelete();
            $table->unsignedInteger('max_bots')->nullable();
            $table->unsignedInteger('max_groups')->nullable();
            $table->unsignedInteger('max_admins')->nullable();
            $table->unsignedInteger('max_auto_schedules')->nullable();
            $table->timestamps();
        });

        foreach (DB::table('tenants')->select('id')->cursor() as $tenant) {
            DB::table('tenant_quotas')->insertOrIgnore([
                'tenant_id' => $tenant->id,
                'max_bots' => null,
                'max_groups' => null,
                'max_admins' => null,
                'max_auto_schedules' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('tenant_quotas');
    }
};
