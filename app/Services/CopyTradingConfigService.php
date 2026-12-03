<?php

namespace App\Services;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use RuntimeException;

final class CopyTradingConfigService
{
    public static function admin(User $user): void
    {
        $actor = User::findOrFail($user->id);
        if (! in_array($actor->role, ['admin', 'super_admin'], true) || $actor->status !== 'active' || $actor->is_blocked || $actor->deleted_at) {
            throw new AuthorizationException('Active administrator required.');
        }
    }

    public static function audit(?int $actor, string $action, string $type, ?int $id, array $details = []): void
    {
        // Callers pass explicit non-secret metadata, never raw request/adapter objects.
        DB::table('copy_audits')->insert(['actor_id' => $actor, 'action' => $action, 'subject_type' => $type, 'subject_id' => $id, 'details' => json_encode($details, JSON_THROW_ON_ERROR), 'created_at' => now()]);
    }

    public static function settings(User $admin, bool $enabled, bool $mandatoryIb, bool $emergency): void
    {
        DB::transaction(function () use ($admin, $enabled, $mandatoryIb, $emergency): void {
            $old = DB::table('copy_trading_settings')->where('id', 1)->lockForUpdate()->first();
            self::admin($admin);
            if (! $old) {
                throw new RuntimeException('Copy settings unavailable.');
            }
            DB::table('copy_trading_settings')->where('id', 1)->update(['enabled' => $enabled, 'mandatory_ib' => $mandatoryIb, 'emergency_paused' => $emergency, 'updated_at' => now()]);
            if (! $enabled || $emergency || (bool) $old->mandatory_ib !== $mandatoryIb) {
                self::cancelEntries();
            }
            if ($emergency) {
                DB::table('copy_subscriptions')->whereIn('status', ['active', 'connected'])->update(['status' => 'paused', 'last_error' => 'emergency_pause', 'updated_at' => now()]);
            }
            self::audit($admin->id, 'global_controls_updated', 'settings', 1, ['enabled' => $enabled, 'mandatory_ib' => $mandatoryIb, 'emergency_paused' => $emergency]);
        }, 3);
    }

    /** Cancel submission, not reconciliation: an uncertain fill still needs broker readback. */
    public static function cancelEntries(?int $subscriptionId = null, ?int $brokerId = null, ?int $masterId = null): void
    {
        if (DB::transactionLevel() < 1) {
            throw new RuntimeException('Entry cancellation requires a controls transaction.');
        }
        $query = DB::table('copy_operations')->whereIn('action', ['open', 'pending', 'trigger'])->whereIn('status', ['queued', 'uncertain', 'failed']);
        if ($subscriptionId !== null) {
            $query->where('subscription_id', $subscriptionId);
        }
        if ($brokerId !== null) {
            $query->whereIn('subscription_id', DB::table('copy_subscriptions as s')->join('copy_accounts as a', 'a.id', '=', 's.account_id')->where('a.broker_id', $brokerId)->select('s.id'));
        }
        if ($masterId !== null) {
            $query->where('master_id', $masterId);
        }
        $query->update(['entry_cancelled' => true, 'updated_at' => now()]);
        $positions = DB::table('copy_positions')->where('status', 'pending');
        if ($subscriptionId !== null) {
            $positions->where('subscription_id', $subscriptionId);
        }
        if ($masterId !== null) {
            $positions->where('master_id', $masterId);
        }
        if ($brokerId !== null) {
            $positions->whereIn('subscription_id', DB::table('copy_subscriptions as s')->join('copy_accounts as a', 'a.id', '=', 's.account_id')->where('a.broker_id', $brokerId)->select('s.id'));
        }
        $positions->update(['status' => 'cancelled', 'updated_at' => now()]);
    }

    public static function officialUrl(string $url, array $domains): bool
    {
        $p = parse_url($url);
        if (! $p || ($p['scheme'] ?? '') !== 'https' || isset($p['user']) || isset($p['pass']) || isset($p['port']) || ! isset($p['host'])) {
            return false;
        }
        $host = strtolower($p['host']);
        foreach ($domains as $domain) {
            if ($host === $domain || str_ends_with($host, '.'.$domain)) {
                return true;
            }
        }

        return false;
    }

    public static function broker(User $admin, ?int $id, array $input): int
    {
        $data = Validator::make($input, [
            'code' => ['required', 'regex:/\A[a-z][a-z0-9-]{1,39}\z/D', Rule::unique('copy_brokers', 'code')->ignore($id)], 'name' => 'required|string|max:80', 'enabled' => 'required|boolean', 'ib_policy' => 'required|in:inherit,required,optional', 'partner_id' => 'nullable|string|max:100', 'referral_url' => 'nullable|string|max:1000', 'official_domains' => 'required|array|min:1|max:5', 'official_domains.*' => ['required', 'string', 'regex:/\A(?=.{4,200}\z)(?:[a-z0-9](?:[a-z0-9-]*[a-z0-9])?\.)+[a-z]{2,20}\z/D'],
            'platforms' => 'required|array|min:1', 'platforms.*' => 'in:MT5,MT4,native', 'adapter_key' => 'required|in:unavailable_native,sandbox_mt5', 'api_token' => 'nullable|string|max:4000', 'symbol_map' => 'required|array|max:100', 'symbol_map.*' => ['string', 'regex:/\A[A-Za-z0-9._-]{1,40}\z/D'], 'fee_disclosure' => 'required|string|min:10|max:3000', 'allowed_countries' => 'present|array|max:250', 'allowed_countries.*' => 'regex:/\A[A-Z]{2}\z/D', 'compliance_approved' => 'required|boolean', 'compliance_reference' => 'nullable|string|max:255', 'compliance_expires_at' => 'nullable|date',
        ])->validate();
        foreach (array_keys($data['symbol_map']) as $symbol) {
            if (! preg_match('/\A[A-Za-z0-9._-]{1,40}\z/D', (string) $symbol)) {
                throw new RuntimeException('Invalid master symbol.');
            }
        }
        if (! empty($data['referral_url']) && ! self::officialUrl($data['referral_url'], $data['official_domains'])) {
            throw new RuntimeException('Referral URL must use an official HTTPS broker domain.');
        }
        if ($data['compliance_approved'] && (empty($data['compliance_reference']) || empty($data['compliance_expires_at']) || empty($data['allowed_countries']))) {
            throw new RuntimeException('Documented jurisdiction approval, expiry and countries are required.');
        }
        if ($data['enabled'] && $data['compliance_approved'] && CarbonImmutable::parse($data['compliance_expires_at'])->lte(now())) {
            throw new RuntimeException('Renew jurisdiction approval before enabling this broker.');
        }
        if ($data['adapter_key'] === 'sandbox_mt5') {
            (new CopyTradingAdapterRegistry)->adapter((object) ['adapter_key' => 'sandbox_mt5']);
        }

        return DB::transaction(function () use ($admin, $id, $data): int {
            DB::table('copy_trading_settings')->where('id', 1)->lockForUpdate()->first();
            self::admin($admin);
            $values = $data;
            unset($values['api_token']);
            foreach (['official_domains', 'platforms', 'symbol_map', 'allowed_countries'] as $key) {
                $values[$key] = json_encode($data[$key], JSON_THROW_ON_ERROR);
            }
            if (! empty($data['api_token'])) {
                $values['api_secret_encrypted'] = Crypt::encryptString($data['api_token']);
            }
            $values['updated_at'] = now();
            if ($id) {
                $old = DB::table('copy_brokers')->where('id', $id)->lockForUpdate()->first();
                if (! $old) {
                    throw new RuntimeException('Broker missing.');
                }
                DB::table('copy_brokers')->where('id', $id)->update($values);
                self::cancelEntries();
                DB::table('copy_trading_settings')->where('id', 1)->increment('company_revision');
                DB::table('copy_subscriptions')->whereIn('account_id', DB::table('copy_accounts')->where('broker_id', $id)->select('id'))->whereIn('status', ['active', 'connected'])->update(['status' => 'paused', 'last_error' => 'broker_policy_changed', 'updated_at' => now()]);
            } else {
                $values['created_at'] = now();
                $id = DB::table('copy_brokers')->insertGetId($values);
            }
            self::audit($admin->id, 'broker_configured', 'broker', $id, ['enabled' => (bool) $data['enabled'], 'adapter' => $data['adapter_key']]);

            return $id;
        }, 3);
    }

    public static function master(User $admin, int $brokerId, array $input): int
    {
        $d = Validator::make($input, ['name' => 'required|string|max:80', 'account_reference' => ['required', 'string', 'regex:/\A[A-Za-z0-9._:-]{3,100}\z/D'], 'strategy_id' => 'required|string|max:100', 'account_type' => 'required|in:standard,cent', 'lot_units' => 'required|decimal:0,8|numeric|gt:0|max:1000000', 'enabled' => 'required|boolean'])->validate();

        return DB::transaction(function () use ($admin, $brokerId, $d): int {
            DB::table('copy_trading_settings')->where('id', 1)->lockForUpdate()->first();
            self::admin($admin);
            if (! DB::table('copy_brokers')->where('id', $brokerId)->exists()) {
                throw new RuntimeException('Broker missing.');
            }
            $id = DB::table('copy_masters')->insertGetId(['broker_id' => $brokerId, 'name' => $d['name'], 'account_reference_encrypted' => Crypt::encryptString($d['account_reference']), 'strategy_id' => $d['strategy_id'], 'account_type' => $d['account_type'], 'lot_units' => $d['lot_units'], 'enabled' => $d['enabled'], 'created_at' => now(), 'updated_at' => now()]);
            self::audit($admin->id, 'master_configured', 'master', $id);

            return $id;
        });
    }

    public static function masterEnabled(User $admin, int $masterId, bool $enabled): void
    {
        DB::transaction(function () use ($admin, $masterId, $enabled): void {
            DB::table('copy_trading_settings')->where('id', 1)->lockForUpdate()->first();
            self::admin($admin);
            $m = DB::table('copy_masters')->where('id', $masterId)->lockForUpdate()->first();
            if (! $m) {
                throw new RuntimeException('Master missing.');
            }
            DB::table('copy_masters')->where('id', $masterId)->update(['enabled' => $enabled, 'updated_at' => now()]);
            self::cancelEntries(masterId: $masterId);
            DB::table('copy_subscriptions')->where('master_id', $masterId)->whereIn('status', ['active', 'connected'])->update(['status' => 'paused', 'last_error' => 'master_policy_changed', 'updated_at' => now()]);
            self::audit($admin->id, 'master_status_updated', 'master', $masterId, ['enabled' => $enabled]);
        }, 3);
    }

    public static function policyHash(object $settings, object $broker, object $master, array $risk, object $account): string
    {
        return hash('sha256', json_encode(['company_revision' => $settings->company_revision, 'company_master' => $settings->company_master_id, 'company_risk' => $settings->company_risk, 'cross_broker' => $settings->cross_broker, 'slippage_bps' => $settings->slippage_bps, 'mandatory_ib' => (bool) $settings->mandatory_ib, 'broker' => [$broker->id, $broker->ib_policy, $broker->partner_id, $broker->adapter_key, $broker->fee_disclosure, $broker->allowed_countries, $broker->compliance_reference, $broker->compliance_expires_at, $broker->symbol_map], 'master' => [$master->id, $master->strategy_id, $master->account_type, $master->lot_units, $master->updated_at], 'account_units' => [$account->id, $account->account_type, $account->lot_units], 'risk' => $risk, 'risk_disclosure' => config('copy_trading.risk_disclosure'), 'disclosure_version' => config('copy_trading.disclosure_version')], JSON_THROW_ON_ERROR));
    }
}
