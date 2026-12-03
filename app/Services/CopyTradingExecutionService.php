<?php

namespace App\Services;

use App\Jobs\ProcessCopyTradingOperation;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use RuntimeException;
use Throwable;

final class CopyTradingExecutionService
{
    public static function signal(User $admin, int $masterId, string $key, array $input): array
    {
        $d = Validator::make($input, ['action' => 'required|in:open,close', 'position_key' => ['required', 'regex:/\A[A-Za-z0-9._:-]{1,100}\z/D'], 'symbol' => ['required_if:action,open', 'nullable', 'regex:/\A[A-Za-z0-9._-]{1,40}\z/D'], 'direction' => 'required_if:action,open|nullable|in:buy,sell', 'master_lot' => 'required_if:action,open|nullable|decimal:0,8|numeric|min:0.01|max:100'])->validate();
        if (! preg_match('/\A[A-Za-z0-9._:-]{1,100}\z/D', $key)) {
            throw new RuntimeException('Invalid signal reference.');
        }
        // This release cannot receive signals from an unverified member or an invented live API.
        CopyTradingConfigService::admin($admin);
        (new CopyTradingAdapterRegistry)->adapter((object) ['adapter_key' => 'sandbox_mt5']);

        return DB::transaction(function () use ($admin, $masterId, $key, $d): array {
            DB::table('copy_trading_settings')->where('id', 1)->lockForUpdate()->first();
            CopyTradingConfigService::admin($admin);
            $m = DB::table('copy_masters')->where('id', $masterId)->first();
            if (! $m) {
                throw new RuntimeException('Master missing.');
            }
            $b = DB::table('copy_brokers')->where('id', $m->broker_id)->first();
            if ($b->adapter_key !== 'sandbox_mt5') {
                throw new RuntimeException('Only authorized sandbox master signals are implemented.');
            }
            $query = DB::table('copy_subscriptions')->where('master_id', $masterId);
            if ($d['action'] === 'open') {
                $query->where('status', 'active');
            }
            $ids = [];
            $hash = hash('sha256', json_encode($d, JSON_THROW_ON_ERROR));
            foreach ($query->orderBy('id')->get() as $s) {
                $old = DB::table('copy_operations')->where('subscription_id', $s->id)->where('master_id', $masterId)->where('external_key', $key)->first();
                if ($old) {
                    if (! hash_equals($old->payload_hash, $hash)) {
                        throw new RuntimeException('Conflicting duplicate signal.');
                    }$ids[] = (int) $old->id;

                    continue;
                }
                $consentId = $d['action'] === 'open' ? DB::table('copy_consents')->where('subscription_id', $s->id)->orderByDesc('id')->value('id') : null;
                $id = DB::table('copy_operations')->insertGetId(['subscription_id' => $s->id, 'master_id' => $masterId, 'consent_id' => $consentId, 'external_key' => $key, 'payload_hash' => $hash, 'payload' => json_encode($d, JSON_THROW_ON_ERROR), 'action' => $d['action'], 'status' => 'queued', 'created_at' => now(), 'updated_at' => now()]);
                $ids[] = $id;
                ProcessCopyTradingOperation::dispatch($id)->afterCommit();
            }
            CopyTradingConfigService::audit($admin->id, 'sandbox_signal_received', 'master', $masterId, ['action' => $d['action'], 'operations' => count($ids), 'simulated' => true]);

            return $ids;
        }, 3);
    }

    public static function base(string $value, string $type): string
    {
        return $type === 'cent' ? bcdiv($value, '100', 8) : bcadd($value, '0', 8);
    }

    private static function order(object $s, object $a, object $b, object $m, array $signal): array
    {
        $snap = CopyTradingService::freshSnapshot($a);
        if (($snap['master_account_type'] ?? '') !== $m->account_type || ($snap['currency'] ?? 'USD') !== 'USD') {
            throw new RuntimeException('Account normalization/currency is unverified.');
        }
        $equity = self::base((string) $snap['equity'], $a->account_type);
        $balance = self::base((string) $snap['balance'], $a->account_type);
        $start = self::base((string) $snap['day_start_equity'], $a->account_type);
        $daily = self::base((string) $snap['daily_pnl'], $a->account_type);
        $masterEquity = self::base((string) $snap['master_equity'], $m->account_type);
        if (bccomp($equity, '0', 8) <= 0 || bccomp($masterEquity, '0', 8) <= 0 || bccomp($start, '0', 8) <= 0) {
            throw new RuntimeException('Positive verified equity required.');
        }
        $peak = (string) $s->peak_equity_base;
        if (bccomp($balance, $peak, 8) > 0) {
            $peak = $balance;
        }if (bccomp($equity, $peak, 8) > 0) {
            $peak = $equity;
        }
        DB::table('copy_subscriptions')->where('id', $s->id)->update(['peak_equity_base' => $peak, 'updated_at' => now()]);
        $drawdown = bcdiv(bcmul(bcsub($peak, $equity, 8), '100', 16), $peak, 8);
        $loss = bccomp($daily, '0', 8) < 0 ? bcdiv(bcmul(bcsub('0', $daily, 8), '100', 16), $start, 8) : '0';
        if (bccomp($drawdown, (string) $s->max_drawdown_percent, 8) >= 0 || bccomp($loss, (string) $s->daily_loss_percent, 8) >= 0) {
            throw new RuntimeException('Loss limit breached.');
        }
        $mapping = json_decode($b->symbol_map, true, 512, JSON_THROW_ON_ERROR);
        $symbol = $mapping[$signal['symbol']] ?? null;
        if (! $symbol) {
            throw new RuntimeException('Verified symbol mapping unavailable.');
        }
        $volumeRatio = bcdiv((string) $m->lot_units, (string) $a->lot_units, 16);
        $lot = $s->mode === 'fixed' ? (string) $s->fixed_lot : bcmul(bcdiv(bcmul((string) $signal['master_lot'], $equity, 16), $masterEquity, 16), $volumeRatio, 8);
        if (bccomp($lot, (string) $s->max_lot, 8) > 0) {
            $lot = (string) $s->max_lot;
        }
        // Sandbox volume step; live adapters must supply actual broker instrument constraints.
        $lot = bcmul(bcdiv($lot, '0.01', 0), '0.01', 8);
        if (bccomp($lot, '0.01', 8) < 0) {
            throw new RuntimeException('Order is below sandbox volume step.');
        }

        return ['symbol' => $symbol, 'direction' => $signal['direction'], 'lot' => $lot, 'master_position_key' => $signal['position_key'], 'simulated' => true];
    }

    private static function finish(object $op, object $s, array $result): void
    {
        if (($result['simulated'] ?? null) !== true || ($result['action'] ?? null) !== $op->action || ($result['broker_reference'] ?? '') !== 'SANDBOX-'.$op->id) {
            throw new RuntimeException('Unverifiable execution result.');
        }
        $signal = json_decode($op->payload, true, 512, JSON_THROW_ON_ERROR);
        if ($op->action === 'open') {
            $order = $result['order'];
            $old = DB::table('copy_positions')->where('open_operation_id', $op->id)->first();
            if (! $old) {
                DB::table('copy_positions')->insert(['subscription_id' => $s->id, 'master_id' => $op->master_id, 'open_operation_id' => $op->id, 'master_position_key' => $signal['position_key'], 'broker_reference' => $result['broker_reference'], 'symbol' => $order['symbol'], 'direction' => $order['direction'], 'lot' => $order['lot'], 'status' => 'open', 'created_at' => now(), 'updated_at' => now()]);
            }
        } else {
            DB::table('copy_positions')->where('subscription_id', $s->id)->where('master_id', $op->master_id)->where('master_position_key', $signal['position_key'])->where('status', 'open')->update(['status' => 'closed', 'updated_at' => now()]);
        }
        DB::table('copy_operations')->where('id', $op->id)->update(['status' => 'completed', 'last_error' => null, 'updated_at' => now()]);
        CopyTradingConfigService::audit(null, 'sandbox_execution_reconciled', 'operation', $op->id, ['action' => $op->action, 'simulated' => true]);
    }

    public static function process(int $operationId): string
    {
        return DB::transaction(function () use ($operationId): string {
            // Serialize OFF/emergency controls with actual sandbox execution, not just enqueue time.
            DB::table('copy_trading_settings')->where('id', 1)->lockForUpdate()->first();
            $op = DB::table('copy_operations')->where('id', $operationId)->lockForUpdate()->first();
            if (! $op) {
                throw new RuntimeException('Operation missing.');
            }
            if (in_array($op->status, ['completed', 'blocked', 'failed'], true)) {
                return $op->status;
            }
            [$s,$a,$b,$m,$g] = CopyTradingService::locked((int) $op->subscription_id);
            DB::table('copy_operations')->where('id', $op->id)->update(['attempts' => $op->attempts + 1, 'updated_at' => now()]);
            try {
                $adapter = (new CopyTradingAdapterRegistry)->adapter($b);
                if (! $adapter->ready()) {
                    throw new RuntimeException('Unavailable adapter.');
                }$prior = $adapter->reconcile($op);
            } catch (Throwable) {
                return self::retry($op, $s, 'adapter_unavailable');
            }
            if ($prior) {
                self::finish($op, $s, $prior);

                return 'completed';
            }
            $signal = json_decode($op->payload, true, 512, JSON_THROW_ON_ERROR);
            if ($op->action === 'open') {
                $consent = DB::table('copy_consents')->where('subscription_id', $s->id)->orderByDesc('id')->first();
                if ($op->entry_cancelled || (int) $op->master_id !== (int) $s->master_id || ! $consent || (int) $op->consent_id !== (int) $consent->id
                    || CarbonImmutable::parse($op->created_at)->lt(now()->subSeconds(config('copy_trading.entry_signal_ttl_seconds')))) {
                    return self::blockEntry($op, 'cancelled_or_stale_entry_intent');
                }
                try {
                    if ($s->status !== 'active') {
                        throw new RuntimeException('Subscription not active.');
                    }
                    CopyTradingService::gates($s, $a, $b, $m, $g);
                    $evidence = CopyTradingService::verification($a, $b, $g);
                    if ((int) $consent->user_id !== (int) $a->user_id || $consent->policy_hash !== $s->policy_hash
                        || $consent->country !== $evidence->country || ! in_array($consent->country, json_decode($b->allowed_countries, true), true)) {
                        throw new RuntimeException('Current member consent required.');
                    }
                    if (DB::table('copy_positions')->where('subscription_id', $s->id)->where('master_id', $op->master_id)->where('master_position_key', $signal['position_key'])->exists()) {
                        throw new RuntimeException('Master position already copied.');
                    }
                    $order = self::order($s, $a, $b, $m, $signal);
                } catch (Throwable) {
                    DB::table('copy_operations')->where('id', $op->id)->update(['status' => 'blocked', 'last_error' => 'entry_gate_or_risk_blocked', 'updated_at' => now()]);
                    DB::table('copy_subscriptions')->where('id', $s->id)->where('status', 'active')->update(['status' => 'paused', 'last_error' => 'entry_gate_or_risk_blocked', 'updated_at' => now()]);
                    CopyTradingConfigService::cancelEntries(subscriptionId: (int) $s->id);
                    CopyTradingConfigService::audit(null, 'entry_blocked_and_paused', 'operation', $op->id);

                    return 'blocked';
                }
            } else {
                // A close may arrive before an open worker or its lost acknowledgement.
                // Read back uncertain opens; cancel absent entries, never submit them here.
                $pending = DB::table('copy_operations')->where('subscription_id', $s->id)->where('master_id', $op->master_id)
                    ->where('action', 'open')->where('payload->position_key', $signal['position_key'])->whereIn('status', ['queued', 'uncertain', 'failed'])->lockForUpdate()->get();
                foreach ($pending as $entry) {
                    DB::table('copy_operations')->where('id', $entry->id)->update(['entry_cancelled' => true, 'updated_at' => now()]);
                    try {
                        $filled = $adapter->reconcile($entry);
                        if ($filled) {
                            self::finish($entry, $s, $filled);
                        } else {
                            self::blockEntry($entry, 'cancelled_by_master_close');
                        }
                    } catch (Throwable) {
                        return self::retry($op, $s, 'exit_reconciliation_required');
                    }
                }
                $p = DB::table('copy_positions')->where('subscription_id', $s->id)->where('master_id', $op->master_id)->where('master_position_key', $signal['position_key'])->where('status', 'open')->lockForUpdate()->first();
                if (! $p) {
                    DB::table('copy_operations')->where('id', $op->id)->update(['status' => 'completed', 'last_error' => null, 'updated_at' => now()]);

                    return 'completed';
                }
                $order = ['broker_reference' => $p->broker_reference, 'symbol' => $p->symbol, 'lot' => $p->lot, 'master_position_key' => $p->master_position_key, 'simulated' => true];
            }
            try {
                $result = $adapter->execute($op, $order);
                self::finish($op, $s, $result);

                return 'completed';
            } catch (Throwable) {
                return self::retry($op, $s, 'execution_uncertain');
            }
        }, 3);
    }

    public static function reconcileOnly(User $admin, int $operationId): bool
    {
        CopyTradingConfigService::admin($admin);

        return DB::transaction(function () use ($admin, $operationId): bool {
            DB::table('copy_trading_settings')->where('id', 1)->lockForUpdate()->first();
            CopyTradingConfigService::admin($admin);
            $op = DB::table('copy_operations')->where('id', $operationId)->lockForUpdate()->first();
            if (! $op) {
                throw new RuntimeException('Operation missing.');
            }
            [$s,$a,$b] = CopyTradingService::locked((int) $op->subscription_id);
            $prior = (new CopyTradingAdapterRegistry)->adapter($b)->reconcile($op);
            if ($prior) {
                self::finish($op, $s, $prior);
            } elseif ($op->action === 'open' && $op->entry_cancelled && $b->adapter_key === 'sandbox_mt5') {
                self::blockEntry($op, 'sandbox_absence_reconciled');
            }
            CopyTradingConfigService::audit($admin->id, 'manual_reconciliation_only', 'operation', $operationId, ['found' => $prior !== null]);

            return $prior !== null;
        }, 3);
    }

    private static function retry(object $op, object $s, string $code): string
    {
        $state = $op->attempts + 1 >= 5 ? 'failed' : 'uncertain';
        DB::table('copy_operations')->where('id', $op->id)->update(['status' => $state, 'last_error' => $code, 'updated_at' => now()]);
        if ($state === 'failed') {
            DB::table('copy_subscriptions')->where('id', $s->id)->whereIn('status', ['active', 'connected'])->update(['status' => 'paused', 'last_error' => 'adapter_unavailable', 'updated_at' => now()]);
            CopyTradingConfigService::cancelEntries(subscriptionId: (int) $s->id);
        }
        CopyTradingConfigService::audit(null, 'operation_reconciliation_required', 'operation', $op->id, ['reason' => $code]);

        return $state;
    }

    private static function blockEntry(object $op, string $reason): string
    {
        DB::table('copy_operations')->where('id', $op->id)->update(['status' => 'blocked', 'entry_cancelled' => true, 'last_error' => $reason, 'updated_at' => now()]);
        CopyTradingConfigService::audit(null, 'stale_entry_cancelled', 'operation', (int) $op->id, ['reason' => $reason]);

        return 'blocked';
    }
}
