<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mt5_accounts', function (Blueprint $t): void {
            $t->id();
            $t->string('display_name', 80);
            $t->text('login_encrypted');
            $t->text('password_encrypted');
            $t->string('broker_server', 100);
            $t->string('visibility', 20)->default('hidden');
            $t->unsignedSmallInteger('refresh_seconds')->default(15);
            $t->json('display_fields');
            $t->boolean('desired_connected')->default(false);
            $t->unsignedInteger('revision')->default(1);
            $t->uuid('connector_id')->nullable()->unique();
            $t->text('connector_secret_encrypted')->nullable();
            $t->unsignedBigInteger('last_sequence')->default(0);
            $t->timestamp('last_seen_at')->nullable();
            $t->timestamp('last_synced_at')->nullable();
            $t->timestamp('read_only_verified_at')->nullable();
            $t->timestamp('test_requested_at')->nullable();
            $t->string('test_status', 20)->default('not_tested');
            $t->string('last_error', 40)->nullable();
            $t->timestamps();
        });
        Schema::table('mt5_display_settings', function (Blueprint $t): void {
            $t->foreignId('selected_account_id')->nullable()->constrained('mt5_accounts')->nullOnDelete();
        });
        DB::table('mt5_display_settings')->where('id', 1)->update(['enabled' => false, 'selected_account_id' => null]);
        Schema::create('mt5_snapshots', function (Blueprint $t): void {
            $t->foreignId('account_id')->primary()->constrained('mt5_accounts')->cascadeOnDelete();
            $t->json('payload');
            $t->timestamp('captured_at');
            $t->timestamp('received_at');
        });
        Schema::create('mt5_bridge_nonces', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('account_id')->constrained('mt5_accounts')->cascadeOnDelete();
            $t->string('nonce', 64);
            $t->timestamp('expires_at')->index();
            $t->unique(['account_id', 'nonce']);
        });
        Schema::create('mt5_admin_audits', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('actor_id')->nullable();
            $t->unsignedBigInteger('account_id')->nullable();
            $t->string('action', 50);
            $t->timestamp('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mt5_admin_audits');
        Schema::dropIfExists('mt5_bridge_nonces');
        Schema::dropIfExists('mt5_snapshots');
        Schema::table('mt5_display_settings', fn (Blueprint $t) => $t->dropConstrainedForeignId('selected_account_id'));
        Schema::dropIfExists('mt5_accounts');
    }
};
