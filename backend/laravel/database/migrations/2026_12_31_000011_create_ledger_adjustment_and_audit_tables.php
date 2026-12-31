<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ledger_adjustment_requests', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->string('wallet_type', 24);
            $table->unsignedBigInteger('wallet_id');
            $table->decimal('amount_delta', 20, 4)->nullable();
            $table->decimal('available_delta', 20, 4)->nullable();
            $table->decimal('frozen_delta', 20, 4)->nullable();
            $table->string('reason', 1000);
            $table->string('evidence_ref', 255)->nullable();
            $table->string('idempotency_key', 160);
            $table->string('status', 24)->default('pending');
            $table->foreignId('requested_by')->nullable()->constrained('admin_users')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('admin_users')->nullOnDelete();
            $table->dateTime('approved_at')->nullable();
            $table->dateTime('rejected_at')->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'idempotency_key'], 'uq_ledger_adjustment_idempotency');
            $table->index(['tenant_id', 'status', 'created_at'], 'idx_ledger_adjustment_status');
        });

        Schema::create('admin_audit_chain_heads', function (Blueprint $table): void {
            $table->unsignedTinyInteger('id')->primary();
            $table->string('last_hash', 64);
            $table->dateTime('updated_at');
        });

        Schema::create('admin_audit_events', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->nullable();
            $table->unsignedBigInteger('actor_admin_id')->nullable();
            $table->string('action', 80);
            $table->string('subject_type', 80);
            $table->string('subject_id', 100);
            $table->json('details');
            $table->string('previous_hash', 64);
            $table->string('event_hash', 64)->unique();
            $table->dateTime('created_at');
            $table->index(['tenant_id', 'created_at'], 'idx_admin_audit_tenant_time');
            $table->index(['subject_type', 'subject_id'], 'idx_admin_audit_subject');
        });

        DB::table('admin_audit_chain_heads')->insert([
            'id' => 1,
            'last_hash' => str_repeat('0', 64),
            'updated_at' => now(),
        ]);

        if (DB::getDriverName() === 'mysql') {
            DB::unprepared("CREATE TRIGGER admin_audit_events_no_update BEFORE UPDATE ON admin_audit_events FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'admin_audit_events is append-only'");
            DB::unprepared("CREATE TRIGGER admin_audit_events_no_delete BEFORE DELETE ON admin_audit_events FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'admin_audit_events is append-only'");
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::unprepared('DROP TRIGGER IF EXISTS admin_audit_events_no_update');
            DB::unprepared('DROP TRIGGER IF EXISTS admin_audit_events_no_delete');
        }
        Schema::dropIfExists('admin_audit_events');
        Schema::dropIfExists('admin_audit_chain_heads');
        Schema::dropIfExists('ledger_adjustment_requests');
    }
};
