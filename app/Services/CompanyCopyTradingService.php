<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use RuntimeException;

/** Company policy only. No terminal connection, bot modification or financial side effects. */
final class CompanyCopyTradingService
{
    public static function configure(User $admin, array $input): void
    {
        CopyTradingConfigService::admin($admin);
        $risk = CopyTradingService::risk($input);
        $d = Validator::make($input, ['master_id' => 'required|integer|min:1', 'cross_broker' => 'required|boolean', 'slippage_bps' => 'required|numeric|decimal:0,4|min:0|max:100'])->validate();
        DB::transaction(function () use ($admin, $risk, $d): void {
            DB::table('copy_trading_settings')->where('id', 1)->lockForUpdate()->first();
            CopyTradingConfigService::admin($admin);
            if (! DB::table('copy_masters')->where('id', $d['master_id'])->where('enabled', true)->exists()) {
                throw new RuntimeException('An enabled company master is required.');
            }
            CopyTradingConfigService::cancelEntries();
            DB::table('copy_trading_settings')->where('id', 1)->update(['company_master_id' => $d['master_id'], 'company_risk' => json_encode($risk, JSON_THROW_ON_ERROR), 'cross_broker' => $d['cross_broker'], 'slippage_bps' => $d['slippage_bps'], 'company_revision' => DB::raw('company_revision + 1'), 'updated_at' => now()]);
            DB::table('copy_subscriptions')->whereIn('status', ['active', 'connected'])->update(['status' => 'paused', 'last_error' => 'company_policy_changed', 'updated_at' => now()]);
            CopyTradingConfigService::audit($admin->id, 'company_policy_updated', 'settings', 1);
        }, 3);
    }

    public static function policy(object $settings): array
    {
        if (! $settings->company_master_id || ! $settings->company_risk) {
            throw new RuntimeException('The company has not configured its master and risk policy.');
        }

        return CopyTradingService::risk(json_decode($settings->company_risk, true, 512, JSON_THROW_ON_ERROR));
    }

    /** The legacy prepare endpoint is now a company-policy acknowledgement, never a member strategy editor. */
    public static function prepare(User $member, int $accountId): int
    {
        return DB::transaction(function () use ($member, $accountId): int {
            $g = DB::table('copy_trading_settings')->where('id', 1)->lockForUpdate()->first();

            CopyTradingService::member($member);
            $account = DB::table('copy_accounts')->where('id', $accountId)->where('user_id', $member->id)->first();
            $sub = DB::table('copy_subscriptions')->where('account_id', $accountId)->first();
            $master = DB::table('copy_masters')->where('id', $g->company_master_id)->first();
            if ($account && $sub && $master && (int) $sub->master_id === (int) $master->id) {
                $broker = DB::table('copy_brokers')->where('id', $account->broker_id)->first();
                $hash = CopyTradingConfigService::policyHash($g, $broker, $master, self::policy($g), $account);
                if (hash_equals($sub->policy_hash, $hash)) {
                    return (int) $sub->id;
                }
            }

            return CopyTradingService::prepare($member, $accountId, (int) $g->company_master_id, self::policy($g));
        }, 3);
    }

    public static function assertPolicy(object $g, object $m, object $b, array $risk): void
    {
        if ((int) $g->company_master_id !== (int) $m->id || $risk !== self::policy($g)
            || ((int) $m->broker_id !== (int) $b->id && ! $g->cross_broker)) {
            throw new RuntimeException('Only the current company master and company sizing policy may be used.');
        }
        $source = DB::table('copy_brokers')->where('id', $m->broker_id)->first();
        if (! $source || ! $source->enabled || $source->adapter_key !== 'sandbox_mt5' || $b->adapter_key !== 'sandbox_mt5') {
            throw new RuntimeException('Authorized company/follower execution adapters are unavailable.');
        }
    }

    public static function specifications(User $admin, int $brokerId, array $specs): void
    {
        CopyTradingConfigService::admin($admin);
        if (count($specs) > 100 || $specs === []) {
            throw new RuntimeException('Instrument specifications required.');
        }
        foreach ($specs as $symbol => $spec) {
            if (! preg_match('/\A[A-Za-z0-9._-]{1,40}\z/D', (string) $symbol) || ! is_array($spec)) {
                throw new RuntimeException('Invalid instrument specification.');
            }
            Validator::make($spec, ['contract_size' => 'required|numeric|decimal:0,8|gt:0|max:1000000000', 'min_lot' => 'required|numeric|decimal:0,8|gt:0|max:100', 'max_lot' => 'required|numeric|decimal:0,8|gt:0|max:100', 'step' => 'required|numeric|decimal:0,8|gt:0|max:100', 'price_scale' => 'required|numeric|decimal:0,8|gt:0|max:1000000', 'currency' => 'required|in:USD'])->validate();
            if (bccomp((string) $spec['min_lot'], (string) $spec['max_lot'], 8) > 0) {
                throw new RuntimeException('Invalid volume range.');
            }
        }
        DB::transaction(function () use ($admin, $brokerId, $specs): void {
            DB::table('copy_trading_settings')->where('id', 1)->lockForUpdate()->first();
            CopyTradingConfigService::admin($admin);
            $b = DB::table('copy_brokers')->where('id', $brokerId)->first();
            if (! $b || $b->adapter_key !== 'sandbox_mt5') {
                throw new RuntimeException('Only synthetic sandbox specifications are supported.');
            }
            DB::table('copy_brokers')->where('id', $brokerId)->update(['instrument_specs' => json_encode($specs, JSON_THROW_ON_ERROR)]);
            DB::table('copy_trading_settings')->where('id', 1)->increment('company_revision');
            CopyTradingConfigService::cancelEntries();
            DB::table('copy_subscriptions')->whereIn('status', ['active', 'connected'])->update(['status' => 'paused', 'last_error' => 'instrument_policy_changed']);
            CopyTradingConfigService::audit($admin->id, 'sandbox_instruments_updated', 'broker', $brokerId);
        }, 3);
    }

    public static function instrument(object $broker, string $symbol): array
    {
        $spec = json_decode($broker->instrument_specs ?? '{}', true, 512, JSON_THROW_ON_ERROR)[$symbol] ?? null;
        if (! $spec) {
            throw new RuntimeException('Verified instrument specifications unavailable.');
        }

        return $spec;
    }
}
