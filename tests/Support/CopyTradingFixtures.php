<?php

namespace Tests\Support;

use App\Models\User;
use App\Services\CompanyCopyTradingService;
use App\Services\CopyTradingConfigService as Settings;
use App\Services\CopyTradingService as Copy;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;

trait CopyTradingFixtures
{
    protected User $copyAdmin;

    protected User $copyReviewer;

    protected User $copyMember;

    protected int $brokerId;

    protected int $masterId;

    protected int $accountId;

    protected int $subId;

    protected function sandbox(bool $activate = true, string $type = 'standard'): void
    {
        config(['copy_trading.sandbox_enabled' => true, 'leobot_auth.member_pin_required' => false]);
        Queue::fake();
        $this->copyAdmin = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        $this->copyReviewer = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        $this->copyMember = User::factory()->create(['name' => 'Sandbox Member', 'role' => 'member', 'status' => 'active', 'available_balance' => '19.25000000']);
        $this->brokerId = (int) DB::table('copy_brokers')->where('code', 'exness')->value('id');
        Settings::settings($this->copyAdmin, true, true, false);
        Settings::broker($this->copyAdmin, $this->brokerId, $this->brokerInput());
        $this->masterId = Settings::master($this->copyAdmin, $this->brokerId, ['name' => 'Sandbox strategy · not live', 'account_reference' => 'SANDBOX-MASTER-ACCOUNT', 'strategy_id' => 'SANDBOX-STRATEGY-1', 'account_type' => 'standard', 'lot_units' => '1', 'enabled' => true]);
        $this->accountId = Copy::account($this->copyMember, $this->brokerId, ['account_reference' => 'SANDBOX-FOLLOWER-ACCOUNT', 'account_type' => $type, 'ib_verified' => true]);
        $this->approveEvidence($type);
        $this->companyPolicy($this->masterId, $this->riskInput());
        $this->subId = Copy::prepare($this->copyMember, $this->accountId, $this->masterId, $this->riskInput());
        Copy::sandboxHeartbeat($this->copyAdmin, $this->accountId, $this->snapshot($type));
        Copy::connect($this->copyMember, $this->subId);
        if ($activate) {
            Copy::activate($this->copyMember, $this->subId, $this->consentInput());
        }
    }

    protected function brokerInput(): array
    {
        return ['code' => 'exness', 'name' => 'Exness', 'enabled' => true, 'ib_policy' => 'optional', 'partner_id' => 'SANDBOX-COMPANY-IB', 'referral_url' => 'https://www.exness.com/', 'official_domains' => ['exness.com'], 'platforms' => ['MT5'], 'adapter_key' => 'sandbox_mt5', 'api_token' => 'sandbox-api-token-do-not-render', 'symbol_map' => ['EURUSD' => 'EURUSD.demo'], 'fee_disclosure' => 'Sandbox only: no real fees are charged. Live fees require actual broker disclosure.', 'allowed_countries' => ['GB', 'ZA'], 'compliance_approved' => true, 'compliance_reference' => 'SYNTHETIC-TEST-REVIEW-NOT-A-LICENSE', 'compliance_expires_at' => now()->addDays(7)->toDateTimeString()];
    }

    protected function evidenceInput(string $type = 'standard'): array
    {
        return ['source_url' => 'https://www.exness.com/', 'record_reference' => 'SYNTHETIC-SANDBOX-RECORD-NOT-REAL', 'document_digest' => str_repeat('a', 64), 'owner_user_id' => $this->copyMember->id, 'lot_units' => '1', 'currency' => 'USD', 'account_type' => $type, 'country' => 'GB', 'ownership_verified' => true, 'ib_verified' => true, 'partner_id' => 'SANDBOX-COMPANY-IB', 'expires_at' => now()->addDay()->toDateTimeString(), 'independent_record_confirmed' => true];
    }

    protected function approveEvidence(string $type = 'standard'): int
    {
        $id = Copy::evidence($this->copyAdmin, $this->accountId, $this->evidenceInput($type));
        Copy::review($this->copyReviewer, $id, true);

        return $id;
    }

    protected function riskInput(): array
    {
        return ['mode' => 'equity', 'fixed_lot' => '0.01', 'max_lot' => '0.10', 'max_drawdown_percent' => '10', 'daily_loss_percent' => '3'];
    }

    protected function consentInput(): array
    {
        return ['account_id' => $this->accountId, 'request_key' => 'copy_consent_request_0001', 'policy_hash' => DB::table('copy_subscriptions')->where('id', $this->subId)->value('policy_hash'), 'consent' => true, 'risk_accepted' => true, 'fees_accepted' => true, 'jurisdiction_eligible' => true, 'country' => 'GB'];
    }

    protected function snapshot(string $type = 'standard'): array
    {
        return ['equity' => $type === 'cent' ? '100000' : '1000', 'balance' => $type === 'cent' ? '100000' : '1000', 'day_start_equity' => $type === 'cent' ? '100000' : '1000', 'daily_pnl' => '0', 'master_equity' => '10000', 'master_account_type' => 'standard', 'quotes' => ['EURUSD' => ['master_price' => '1.1', 'bid' => '1.1', 'ask' => '1.1']]];
    }

    protected function companyPolicy(int $master, array $risk, bool $cross = false): void
    {
        $spec = ['contract_size' => '100000', 'min_lot' => '0.01', 'max_lot' => '100', 'step' => '0.01', 'price_scale' => '1', 'currency' => 'USD'];
        CompanyCopyTradingService::specifications($this->copyAdmin, $this->brokerId, ['EURUSD' => $spec, 'EURUSD.demo' => $spec]);
        CompanyCopyTradingService::configure($this->copyAdmin, $risk + ['master_id' => $master, 'cross_broker' => $cross, 'slippage_bps' => '5']);
    }

    protected function failClosed(callable $callback): void
    {
        $rejected = false;
        try {
            $callback();
        } catch (\RuntimeException|AuthorizationException|ValidationException) {
            $rejected = true;
        }
        $this->assertTrue($rejected, 'Unsafe operation accepted');
    }
}
