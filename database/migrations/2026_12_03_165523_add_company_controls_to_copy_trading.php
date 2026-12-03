<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('copy_trading_settings', function (Blueprint $t): void {
            $t->foreignId('company_master_id')->nullable()->constrained('copy_masters');
            $t->json('company_risk')->nullable();
            $t->boolean('cross_broker')->default(false);
            $t->unsignedInteger('company_revision')->default(1);
            $t->decimal('slippage_bps', 10, 4)->default(5);
        });
        Schema::table('copy_brokers', function (Blueprint $t): void {
            $t->json('instrument_specs')->nullable();
        });
        Schema::table('copy_positions', function (Blueprint $t): void {
            $t->decimal('stop_loss', 24, 8)->nullable();
            $t->decimal('take_profit', 24, 8)->nullable();
            $t->decimal('initial_lot', 16, 8)->nullable();
            $t->string('pending_type', 12)->nullable();
            $t->decimal('pending_price', 24, 8)->nullable();
            $t->timestamp('expires_at')->nullable();
        });
        Schema::create('copy_master_publications', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('master_id')->constrained('copy_masters');
            $t->unsignedBigInteger('sequence');
            $t->string('event_key', 100);
            $t->string('payload_hash', 64);
            $t->json('operation_ids');
            $t->timestamps();
            $t->unique(['master_id', 'sequence']);
            $t->unique(['master_id', 'event_key']);
        });
        // Require a company policy and new member consent before any existing review subscription resumes.
        DB::table('copy_trading_settings')->where('id', 1)->update(['enabled' => false]);
        DB::table('copy_operations')->whereIn('action', ['open'])->whereIn('status', ['queued', 'uncertain', 'failed'])->update(['entry_cancelled' => true]);
        DB::table('copy_subscriptions')->whereIn('status', ['active', 'connected'])->update(['status' => 'paused', 'last_error' => 'company_policy_required']);
    }

    public function down(): void
    {
        Schema::dropIfExists('copy_master_publications');
        Schema::table('copy_positions', fn (Blueprint $t) => $t->dropColumn(['stop_loss', 'take_profit', 'initial_lot', 'pending_type', 'pending_price', 'expires_at']));
        Schema::table('copy_brokers', fn (Blueprint $t) => $t->dropColumn('instrument_specs'));
        Schema::table('copy_trading_settings', function (Blueprint $t): void {
            $t->dropConstrainedForeignId('company_master_id');
            $t->dropColumn(['company_risk', 'cross_broker', 'company_revision', 'slippage_bps']);
        });
    }
};
