<?php

namespace App\Services;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use RuntimeException;

final class CopyTradingService
{
    public static function member(User $user): void
    {
        if ($user->role !== 'member' || $user->status !== 'active' || $user->is_blocked || $user->deleted_at) {
            throw new AuthorizationException('Active member required.');
        }
    }

    public static function account(User $member, int $brokerId, array $input): int
    {
        $d = Validator::make($input, ['account_reference' => ['required', 'string', 'regex:/\A[A-Za-z0-9._:-]{3,100}\z/D'], 'account_type' => 'required|in:standard,cent'])->validate();

        return DB::transaction(function () use ($member, $brokerId, $d): int {
            self::member(User::findOrFail($member->id));
            $broker = DB::table('copy_brokers')->where('id', $brokerId)->first();
            if (! $broker) {
                throw new RuntimeException('Broker missing.');
            }
            $hash = hash_hmac('sha256', $brokerId.':'.$d['account_reference'], config('app.key'));
            $old = DB::table('copy_accounts')->where('account_hash', $hash)->first();
            if ($old) {
                if ((int) $old->user_id !== $member->id) {
                    throw new RuntimeException('This broker account is already enrolled.');
                }

                return (int) $old->id;
            }
            $id = DB::table('copy_accounts')->insertGetId(['user_id' => $member->id, 'broker_id' => $brokerId, 'account_reference_encrypted' => Crypt::encryptString($d['account_reference']), 'account_hash' => $hash, 'account_type' => $d['account_type'], 'status' => 'pending_verification', 'created_at' => now(), 'updated_at' => now()]);
            CopyTradingConfigService::audit($member->id, 'account_verification_requested', 'account', $id);

            return $id;
        });
    }

    public static function evidence(User $admin, int $accountId, array $input): int
    {
        $d = Validator::make($input, ['source_url' => 'required|string|max:1000', 'record_reference' => 'required|string|max:150', 'document_digest' => ['required', 'regex:/\A[a-f0-9]{64}\z/D'], 'account_type' => 'required|in:standard,cent', 'country' => 'required|regex:/\A[A-Z]{2}\z/D', 'owner_user_id' => 'required|integer', 'lot_units' => 'required|decimal:0,8|numeric|gt:0|max:1000000', 'currency' => 'required|in:USD', 'ownership_verified' => 'required|accepted', 'ib_verified' => 'required|boolean', 'partner_id' => 'nullable|string|max:100', 'expires_at' => 'required|date|after:now', 'independent_record_confirmed' => 'required|accepted'])->validate();
        if (CarbonImmutable::parse($d['expires_at'])->gt(now()->addDays(config('copy_trading.verification_max_days')))) {
            throw new RuntimeException('Verification expiry exceeds the maximum review interval.');
        }

        return DB::transaction(function () use ($admin, $accountId, $d): int {
            DB::table('copy_trading_settings')->where('id', 1)->lockForUpdate()->first();
            CopyTradingConfigService::admin($admin);
            $a = DB::table('copy_accounts')->where('id', $accountId)->lockForUpdate()->first();
            if (! $a) {
                throw new RuntimeException('Account missing.');
            }
            $b = DB::table('copy_brokers')->where('id', $a->broker_id)->first();
            if ((int) $d['owner_user_id'] !== (int) $a->user_id || ! CopyTradingConfigService::officialUrl($d['source_url'], json_decode($b->official_domains, true))) {
                throw new RuntimeException('Evidence must identify this member/account and an official broker source.');
            }
            $id = DB::table('copy_verifications')->insertGetId(['account_id' => $accountId, 'submitted_by' => $admin->id, 'status' => 'pending', 'source_type' => 'independent_partner_record', 'source_url' => $d['source_url'], 'record_reference' => $d['record_reference'], 'document_digest' => $d['document_digest'], 'account_hash' => $a->account_hash, 'owner_user_id' => $a->user_id, 'partner_id' => $d['partner_id'] ?? null, 'account_type' => $d['account_type'], 'country' => $d['country'], 'currency' => $d['currency'], 'lot_units' => $d['lot_units'], 'ownership_verified' => true, 'ib_verified' => (bool) $d['ib_verified'], 'expires_at' => $d['expires_at'], 'created_at' => now(), 'updated_at' => now()]);
            DB::table('copy_accounts')->where('id', $accountId)->update(['status' => 'pending_verification', 'updated_at' => now()]);
            foreach (DB::table('copy_subscriptions')->where('account_id', $accountId)->pluck('id') as $subId) {
                CopyTradingConfigService::cancelEntries(subscriptionId: (int) $subId);
            }
            DB::table('copy_subscriptions')->where('account_id', $accountId)->whereIn('status', ['active', 'connected'])->update(['status' => 'paused', 'last_error' => 'verification_review_pending', 'updated_at' => now()]);
            CopyTradingConfigService::audit($admin->id, 'partner_record_submitted', 'verification', $id, ['account_id' => $accountId]);

            return $id;
        }, 3);
    }

    public static function review(User $admin, int $evidenceId, bool $approve): void
    {
        DB::transaction(function () use ($admin, $evidenceId, $approve): void {
            DB::table('copy_trading_settings')->where('id', 1)->lockForUpdate()->first();
            CopyTradingConfigService::admin($admin);
            $e = DB::table('copy_verifications')->where('id', $evidenceId)->lockForUpdate()->first();
            if (! $e || $e->status !== 'pending' || (int) $e->submitted_by === $admin->id) {
                throw new RuntimeException('A different authorized reviewer must review a pending record.');
            }
            $account = DB::table('copy_accounts')->where('id', $e->account_id)->lockForUpdate()->first();
            if ((int) DB::table('copy_verifications')->where('account_id', $account->id)->max('id') !== $evidenceId) {
                throw new RuntimeException('A newer verification record exists.');
            }
            if ($approve && CarbonImmutable::parse($e->expires_at)->lte(now())) {
                throw new RuntimeException('Evidence expired.');
            }
            $broker = DB::table('copy_brokers')->where('id', $account->broker_id)->first();
            if ($approve && ($e->account_hash !== $account->account_hash || (int) $e->owner_user_id !== (int) $account->user_id
                || $e->account_type !== $account->account_type || $e->currency !== 'USD' || bccomp((string) $e->lot_units, '0', 8) <= 0
                || ! CopyTradingConfigService::officialUrl($e->source_url, json_decode($broker->official_domains, true)))) {
                throw new RuntimeException('Broker record does not match the current account and official source.');
            }
            DB::table('copy_verifications')->where('id', $evidenceId)->update(['reviewed_by' => $admin->id, 'status' => $approve ? 'verified' : 'rejected', 'reviewed_at' => now(), 'updated_at' => now()]);
            DB::table('copy_accounts')->where('id', $account->id)->update(['status' => $approve ? 'verified' : 'rejected', 'lot_units' => $approve ? $e->lot_units : null, 'updated_at' => now()]);
            if (! $approve) {
                DB::table('copy_subscriptions')->where('account_id', $account->id)->whereIn('status', ['active', 'connected'])->update(['status' => 'paused', 'last_error' => 'verification_rejected', 'updated_at' => now()]);
            }
            CopyTradingConfigService::audit($admin->id, $approve ? 'partner_record_verified' : 'partner_record_rejected', 'verification', $evidenceId);
        }, 3);
    }

    public static function verification(object $account, object $broker, object $settings): object
    {
        $e = DB::table('copy_verifications')->where('account_id', $account->id)->orderByDesc('id')->first();
        if ($account->status !== 'verified' || ! $e || $e->status !== 'verified' || $e->source_type !== 'independent_partner_record'
            || ! $e->reviewed_at || ! $e->ownership_verified || ! $e->reviewed_by || (int) $e->reviewed_by === (int) $e->submitted_by
            || $e->account_hash !== $account->account_hash || $e->account_type !== $account->account_type || $e->currency !== 'USD'
            || $e->lot_units === null || $account->lot_units === null || bccomp((string) $e->lot_units, '0', 8) <= 0
            || bccomp((string) $e->lot_units, (string) $account->lot_units, 8) !== 0 || (int) $e->owner_user_id !== (int) $account->user_id
            || ! CopyTradingConfigService::officialUrl($e->source_url, json_decode($broker->official_domains, true)) || CarbonImmutable::parse($e->expires_at)->lte(now())) {
            throw new RuntimeException('Fresh independently verified account ownership is required.');
        }
        if (($settings->mandatory_ib || $broker->ib_policy === 'required') && (! $e->ib_verified || ! $broker->partner_id || $e->partner_id !== $broker->partner_id)) {
            throw new RuntimeException('Mandatory company IB affiliation verification failed or is unavailable.');
        }

        return $e;
    }

    public static function risk(array $input): array
    {
        $d = Validator::make($input, ['mode' => 'required|in:equity,fixed', 'fixed_lot' => 'required|decimal:0,8|numeric|min:0.01|max:100', 'max_lot' => 'required|decimal:0,8|numeric|min:0.01|max:100', 'max_drawdown_percent' => 'required|decimal:0,4|numeric|min:0.1|max:50', 'daily_loss_percent' => 'required|decimal:0,4|numeric|min:0.1|max:20'])->validate();
        if (bccomp((string) $d['fixed_lot'], (string) $d['max_lot'], 8) > 0) {
            throw new RuntimeException('Fixed lot exceeds maximum lot.');
        }

        return ['mode' => $d['mode'], 'fixed_lot' => bcadd((string) $d['fixed_lot'], '0', 8), 'max_lot' => bcadd((string) $d['max_lot'], '0', 8), 'max_drawdown_percent' => bcadd((string) $d['max_drawdown_percent'], '0', 4), 'daily_loss_percent' => bcadd((string) $d['daily_loss_percent'], '0', 4)];
    }

    public static function prepare(User $member, int $accountId, int $masterId, array $risk): int
    {
        $risk = self::risk($risk);

        return DB::transaction(function () use ($member, $accountId, $masterId, $risk): int {
            $g = DB::table('copy_trading_settings')->where('id', 1)->lockForUpdate()->first();
            self::member(User::findOrFail($member->id));
            $a = DB::table('copy_accounts')->where('id', $accountId)->where('user_id', $member->id)->lockForUpdate()->first();
            if (! $a) {
                throw new AuthorizationException('Account ownership required.');
            }
            $b = DB::table('copy_brokers')->where('id', $a->broker_id)->first();
            $m = DB::table('copy_masters')->where('id', $masterId)->first();
            if (! $m) {
                throw new RuntimeException('Matching master required.');
            }
            CompanyCopyTradingService::assertPolicy($g, $m, $b, $risk);
            self::verification($a, $b, $g);
            $old = DB::table('copy_subscriptions')->where('account_id', $accountId)->lockForUpdate()->first();
            if ($old && in_array($old->status, ['active', 'connected'], true)) {
                throw new RuntimeException('Pause or stop copying before changing risk settings.');
            }
            if ($old && DB::table('copy_positions')->where('subscription_id', $old->id)->where('status', 'open')->exists()) {
                throw new RuntimeException('Resolve existing positions before changing strategy or risk.');
            }
            if ($old && DB::table('copy_operations')->where('subscription_id', $old->id)->where('action', 'open')->whereIn('status', ['queued', 'uncertain', 'failed'])->exists()) {
                throw new RuntimeException('Reconcile pending entries before changing strategy or risk.');
            }
            $values = $risk + ['master_id' => $masterId, 'status' => 'verified', 'policy_hash' => CopyTradingConfigService::policyHash($g, $b, $m, $risk, $a), 'last_error' => null, 'updated_at' => now()];
            if ($old) {
                DB::table('copy_subscriptions')->where('id', $old->id)->update($values);
                $id = (int) $old->id;
            } else {
                $id = DB::table('copy_subscriptions')->insertGetId($values + ['account_id' => $accountId, 'created_at' => now()]);
            }
            CopyTradingConfigService::audit($member->id, 'strategy_risk_prepared', 'subscription', $id);

            return $id;
        }, 3);
    }

    public static function gates(object $sub, object $account, object $broker, object $master, object $settings): void
    {
        if (! $settings->enabled || $settings->emergency_paused || ! $broker->enabled || ! $master->enabled) {
            throw new RuntimeException('Copy trading, broker or master is OFF/paused.');
        }
        self::member(User::findOrFail($account->user_id));
        self::verification($account, $broker, $settings);
        if (! $broker->compliance_approved || ! $broker->compliance_expires_at || CarbonImmutable::parse($broker->compliance_expires_at)->lte(now())) {
            throw new RuntimeException('Current jurisdiction/compliance approval is required.');
        }
        if (strlen(trim($broker->fee_disclosure)) < 10 || str_starts_with($broker->fee_disclosure, 'Fees have not been configured.')) {
            throw new RuntimeException('An actual fee disclosure must be configured before activation.');
        }
        $risk = self::risk((array) $sub);
        CompanyCopyTradingService::assertPolicy($settings, $master, $broker, $risk);
        $hash = CopyTradingConfigService::policyHash($settings, $broker, $master, $risk, $account);
        if (! hash_equals($sub->policy_hash, $hash)) {
            throw new RuntimeException('Policy changed; review settings and consent again.');
        }
        if (! (new CopyTradingAdapterRegistry)->adapter($broker)->ready()) {
            throw new RuntimeException('Authorized broker adapter is unavailable.');
        }
    }

    public static function connect(User $member, int $subId): void
    {
        DB::transaction(function () use ($member, $subId): void {
            [$s,$a,$b,$m,$g] = self::locked($subId);
            if ((int) $a->user_id !== $member->id) {
                throw new AuthorizationException('Account ownership required.');
            }
            if (! in_array($s->status, ['verified', 'paused', 'stopped', 'connected'], true)) {
                throw new RuntimeException('Review verification and risk before connecting.');
            }
            self::gates($s, $a, $b, $m, $g);
            self::freshSnapshot($a);
            (new CopyTradingAdapterRegistry)->adapter($b)->connect($a, $b);
            DB::table('copy_subscriptions')->where('id', $subId)->update(['status' => 'connected', 'last_error' => null, 'updated_at' => now()]);
            CopyTradingConfigService::audit($member->id, 'sandbox_connected', 'subscription', $subId, ['simulated' => true]);
        }, 3);
    }

    /** Lock order shared by worker/admin/member operations; all broker changes lock global controls first. */
    public static function locked(int $subId): array
    {
        $g = DB::table('copy_trading_settings')->where('id', 1)->lockForUpdate()->first();
        $s = DB::table('copy_subscriptions')->where('id', $subId)->lockForUpdate()->first();
        if (! $s) {
            throw new RuntimeException('Subscription missing.');
        }
        $a = DB::table('copy_accounts')->where('id', $s->account_id)->lockForUpdate()->first();
        $b = DB::table('copy_brokers')->where('id', $a->broker_id)->first();
        $m = DB::table('copy_masters')->where('id', $s->master_id)->first();

        return [$s, $a, $b, $m, $g];
    }

    public static function freshSnapshot(object $account): array
    {
        if (! $account->heartbeat_at || CarbonImmutable::parse($account->heartbeat_at)->lt(now()->subSeconds(config('copy_trading.heartbeat_seconds')))
            || CarbonImmutable::parse($account->heartbeat_at)->gt(now()->addSeconds(5))) {
            throw new RuntimeException('Broker heartbeat is stale or unavailable.');
        }
        $data = json_decode($account->snapshot ?? '{}', true, 512, JSON_THROW_ON_ERROR);
        foreach (['equity', 'balance', 'day_start_equity', 'daily_pnl', 'master_equity', 'master_account_type', 'captured_at'] as $key) {
            if (! array_key_exists($key, $data)) {
                throw new RuntimeException('Verified account metrics unavailable.');
            }
        }
        if (($data['simulated'] ?? null) !== true || ($data['currency'] ?? null) !== 'USD'
            || CarbonImmutable::parse($data['captured_at'])->lt(now()->subSeconds(config('copy_trading.heartbeat_seconds')))
            || CarbonImmutable::parse($data['captured_at'])->gt(now()->addSeconds(5))) {
            throw new RuntimeException('Account metrics are stale.');
        }

        return $data;
    }

    public static function activate(User $member, int $subId, array $input): void
    {
        $d = Validator::make($input, ['account_id' => 'required|integer|min:1', 'request_key' => ['required', 'regex:/\A[A-Za-z0-9_-]{16,100}\z/D'], 'policy_hash' => ['required', 'regex:/\A[a-f0-9]{64}\z/D'], 'consent' => 'required|accepted', 'risk_accepted' => 'required|accepted', 'fees_accepted' => 'required|accepted', 'jurisdiction_eligible' => 'required|accepted', 'country' => 'required|regex:/\A[A-Z]{2}\z/D'])->validate();
        DB::transaction(function () use ($member, $subId, $d): void {
            [$s,$a,$b,$m,$g] = self::locked($subId);
            if ((int) $a->user_id !== $member->id) {
                throw new AuthorizationException('Account ownership required.');
            }
            if ((int) $d['account_id'] !== (int) $a->id) {
                throw new RuntimeException('Activation account does not match this subscription.');
            }
            self::gates($s, $a, $b, $m, $g);
            self::freshSnapshot($a);
            $e = self::verification($a, $b, $g);
            if ($e->country !== $d['country'] || ! hash_equals($s->policy_hash, $d['policy_hash']) || ! in_array($d['country'], json_decode($b->allowed_countries, true), true)) {
                throw new RuntimeException('Policy or jurisdiction eligibility does not match.');
            }
            $old = DB::table('copy_consents')->where('request_key', $d['request_key'])->first();
            if ($old) {
                if ((int) $old->user_id !== $member->id || (int) $old->subscription_id !== $subId || $old->policy_hash !== $d['policy_hash'] || $old->country !== $d['country']) {
                    throw new RuntimeException('Activation request conflict.');
                }if ($s->status === 'active') {
                    return;
                }throw new RuntimeException('Use a new explicit consent when restarting.');
            }
            if ($s->status !== 'connected') {
                throw new RuntimeException('Connect and verify before activation.');
            }
            DB::table('copy_consents')->insert(['subscription_id' => $subId, 'user_id' => $member->id, 'request_key' => $d['request_key'], 'policy_hash' => $s->policy_hash, 'country' => $d['country'], 'risk_disclosure' => config('copy_trading.risk_disclosure'), 'fee_disclosure' => $b->fee_disclosure, 'disclosure_version' => config('copy_trading.disclosure_version'), 'accepted_at' => now()]);
            DB::table('copy_subscriptions')->where('id', $subId)->update(['status' => 'active', 'last_error' => null, 'updated_at' => now()]);
            CopyTradingConfigService::audit($member->id, 'explicit_copy_consent_accepted', 'subscription', $subId, ['country' => $d['country'], 'policy_hash' => $s->policy_hash]);
        }, 3);
    }

    public static function control(User $member, int $subId, string $action): void
    {
        if (! in_array($action, ['paused', 'stopped'], true)) {
            throw new RuntimeException('Unsupported member action.');
        }
        DB::transaction(function () use ($member, $subId, $action): void {
            [$s,$a] = self::locked($subId);
            if ((int) $a->user_id !== $member->id) {
                throw new AuthorizationException('Account ownership required.');
            }
            DB::table('copy_subscriptions')->where('id', $subId)->update(['status' => $action, 'updated_at' => now()]);
            CopyTradingConfigService::cancelEntries(subscriptionId: $subId);
            CopyTradingConfigService::audit($member->id, 'member_'.$action, 'subscription', $subId);
        }, 3);
    }

    /** Authorized simulator only. Never accepts metrics through the member HTTP API. */
    public static function sandboxHeartbeat(User $admin, int $accountId, array $input): void
    {
        CopyTradingConfigService::admin($admin);
        (new CopyTradingAdapterRegistry)->adapter((object) ['adapter_key' => 'sandbox_mt5']);
        $d = Validator::make($input, ['equity' => ['required', 'regex:/\A\d{1,14}(?:\.\d{1,8})?\z/D'], 'balance' => ['required', 'regex:/\A\d{1,14}(?:\.\d{1,8})?\z/D'], 'day_start_equity' => ['required', 'regex:/\A[1-9]\d{0,13}(?:\.\d{1,8})?\z/D'], 'daily_pnl' => ['required', 'regex:/\A-?\d{1,14}(?:\.\d{1,8})?\z/D'], 'master_equity' => ['required', 'regex:/\A[1-9]\d{0,13}(?:\.\d{1,8})?\z/D'], 'master_account_type' => 'required|in:standard,cent', 'quotes' => 'required|array|max:100', 'quotes.*.master_price' => 'required|numeric|decimal:0,8|gt:0', 'quotes.*.bid' => 'required|numeric|decimal:0,8|gt:0', 'quotes.*.ask' => 'required|numeric|decimal:0,8|gt:0'])->validate();
        DB::transaction(function () use ($admin, $accountId, $d): void {
            DB::table('copy_trading_settings')->where('id', 1)->lockForUpdate()->first();
            CopyTradingConfigService::admin($admin);
            $a = DB::table('copy_accounts')->where('id', $accountId)->lockForUpdate()->first();
            if (! $a) {
                throw new RuntimeException('Account missing.');
            }$b = DB::table('copy_brokers')->where('id', $a->broker_id)->first();
            if ($b->adapter_key !== 'sandbox_mt5') {
                throw new RuntimeException('Only sandbox accounts accept simulated heartbeats.');
            }
            DB::table('copy_accounts')->where('id', $accountId)->update(['snapshot' => json_encode($d + ['captured_at' => now()->toIso8601String(), 'currency' => 'USD', 'simulated' => true], JSON_THROW_ON_ERROR), 'heartbeat_at' => now(), 'updated_at' => now()]);
            CopyTradingConfigService::audit($admin->id, 'sandbox_heartbeat', 'account', $accountId, ['simulated' => true]);
        }, 3);
    }
}
