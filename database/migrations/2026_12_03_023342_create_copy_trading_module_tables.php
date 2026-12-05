<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('copy_trading_settings', function (Blueprint $t): void {
            $t->id();
            $t->boolean('enabled')->default(false);
            $t->boolean('mandatory_ib')->default(true);
            $t->boolean('emergency_paused')->default(false);
            $t->timestamps();
        });
        DB::table('copy_trading_settings')->insert(['id' => 1, 'enabled' => false, 'mandatory_ib' => true, 'emergency_paused' => false, 'created_at' => now(), 'updated_at' => now()]);
        Schema::create('copy_brokers', function (Blueprint $t): void {
            $t->id();
            $t->string('code', 40)->unique();
            $t->string('name', 80);
            $t->boolean('enabled')->default(false);
            $t->string('ib_policy', 12)->default('inherit');
            $t->string('partner_id', 100)->nullable();
            $t->string('referral_url', 1000)->nullable();
            $t->json('official_domains');
            $t->json('platforms');
            $t->string('adapter_key', 40)->default('unavailable_native');
            $t->text('api_secret_encrypted')->nullable();
            $t->json('symbol_map');
            $t->text('fee_disclosure');
            $t->json('allowed_countries');
            $t->boolean('compliance_approved')->default(false);
            $t->string('compliance_reference', 255)->nullable();
            $t->timestamp('compliance_expires_at')->nullable();
            $t->timestamps();
        });
        foreach ([['exness', 'Exness', 'exness.com'], ['roboforex', 'RoboForex', 'roboforex.com'], ['ic-markets', 'IC Markets', 'icmarkets.com']] as [$code,$name,$domain]) {
            DB::table('copy_brokers')->insert(['code' => $code, 'name' => $name, 'enabled' => false, 'ib_policy' => 'inherit', 'official_domains' => json_encode([$domain]), 'platforms' => json_encode(['MT5']), 'symbol_map' => '{}', 'fee_disclosure' => 'Fees have not been configured. Activation is unavailable.', 'allowed_countries' => '[]', 'adapter_key' => 'unavailable_native', 'created_at' => now(), 'updated_at' => now()]);
        }
        Schema::create('copy_masters', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('broker_id')->constrained('copy_brokers');
            $t->string('name', 80);
            $t->text('account_reference_encrypted');
            $t->string('strategy_id', 100);
            $t->string('account_type', 12);
            $t->decimal('lot_units', 24, 8)->nullable();
            $t->boolean('enabled')->default(false);
            $t->timestamps();
        });
        Schema::create('copy_accounts', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('user_id')->constrained();
            $t->foreignId('broker_id')->constrained('copy_brokers');
            $t->text('account_reference_encrypted');
            $t->string('account_hash', 64)->unique();
            $t->string('account_type', 12);
            $t->decimal('lot_units', 24, 8)->nullable();
            $t->string('status', 30)->default('pending_verification');
            $t->json('snapshot')->nullable();
            $t->timestamp('heartbeat_at')->nullable();
            $t->timestamps();
        });
        Schema::create('copy_verifications', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('account_id')->constrained('copy_accounts');
            $t->foreignId('submitted_by')->constrained('users');
            $t->foreignId('reviewed_by')->nullable()->constrained('users');
            $t->string('status', 20)->default('pending');
            $t->string('source_type', 30);
            $t->string('source_url', 1000);
            $t->string('record_reference', 150);
            $t->string('document_digest', 64);
            $t->string('account_hash', 64);
            $t->foreignId('owner_user_id')->constrained('users');
            $t->string('partner_id', 100)->nullable();
            $t->string('account_type', 12);
            $t->decimal('lot_units', 24, 8)->nullable();
            $t->string('country', 2);
            $t->string('currency', 3)->default('USD');
            $t->boolean('ownership_verified');
            $t->boolean('ib_verified');
            $t->timestamp('expires_at');
            $t->timestamp('reviewed_at')->nullable();
            $t->timestamps();
        });
        Schema::create('copy_subscriptions', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('account_id')->unique()->constrained('copy_accounts');
            $t->foreignId('master_id')->constrained('copy_masters');
            $t->string('status', 30)->default('verified');
            $t->string('mode', 20);
            $t->decimal('fixed_lot', 16, 8);
            $t->decimal('max_lot', 16, 8);
            $t->decimal('max_drawdown_percent', 8, 4);
            $t->decimal('daily_loss_percent', 8, 4);
            $t->decimal('peak_equity_base', 24, 8)->default(0);
            $t->string('policy_hash', 64);
            $t->string('last_error', 50)->nullable();
            $t->timestamps();
        });
        Schema::create('copy_consents', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('subscription_id')->constrained('copy_subscriptions');
            $t->foreignId('user_id')->constrained();
            $t->string('request_key', 100)->unique();
            $t->string('policy_hash', 64);
            $t->string('country', 2);
            $t->text('risk_disclosure');
            $t->text('fee_disclosure');
            $t->string('disclosure_version', 40);
            $t->timestamp('accepted_at');
        });
        Schema::create('copy_operations', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('subscription_id')->constrained('copy_subscriptions');
            $t->foreignId('master_id')->constrained('copy_masters');
            $t->foreignId('consent_id')->nullable()->constrained('copy_consents');
            $t->boolean('entry_cancelled')->default(false);
            $t->string('external_key', 100);
            $t->string('payload_hash', 64);
            $t->json('payload');
            $t->string('action', 10);
            $t->string('status', 20)->default('queued');
            $t->unsignedInteger('attempts')->default(0);
            $t->string('last_error', 50)->nullable();
            $t->timestamps();
            $t->unique(['subscription_id', 'master_id', 'external_key'], 'copy_operation_source_event_unique');
        });
        Schema::create('copy_positions', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('subscription_id')->constrained('copy_subscriptions');
            $t->foreignId('master_id')->constrained('copy_masters');
            $t->foreignId('open_operation_id')->unique()->constrained('copy_operations');
            $t->string('master_position_key', 100);
            $t->string('broker_reference', 100)->unique();
            $t->string('symbol', 40);
            $t->string('direction', 4);
            $t->decimal('lot', 16, 8);
            $t->string('status', 12)->default('open');
            $t->timestamps();
            $t->unique(['subscription_id', 'master_id', 'master_position_key'], 'copy_position_source_key_unique');
        });
        Schema::create('copy_sandbox_orders', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('operation_id')->unique()->constrained('copy_operations');
            $t->string('broker_reference', 100)->unique();
            $t->json('result');
            $t->timestamps();
        });
        Schema::create('copy_broker_commissions', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('broker_id')->constrained('copy_brokers');
            $t->string('external_reference', 150);
            $t->decimal('amount', 24, 8);
            $t->string('currency', 10);
            $t->string('source', 30);
            $t->timestamps();
            $t->unique(['broker_id', 'external_reference']);
        });
        Schema::create('copy_audits', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('actor_id')->nullable()->constrained('users');
            $t->string('action', 70);
            $t->string('subject_type', 30);
            $t->unsignedBigInteger('subject_id')->nullable();
            $t->json('details');
            $t->timestamp('created_at');
        });
    }

    public function down(): void
    {
        foreach (['copy_audits', 'copy_broker_commissions', 'copy_sandbox_orders', 'copy_positions', 'copy_operations', 'copy_consents', 'copy_subscriptions', 'copy_verifications', 'copy_accounts', 'copy_masters', 'copy_brokers', 'copy_trading_settings'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
