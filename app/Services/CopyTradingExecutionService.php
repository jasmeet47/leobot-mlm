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
        $d = Validator::make($input, ['action' => 'required|in:open,close,modify,partial,pending,trigger', 'position_key' => ['required', 'regex:/\A[A-Za-z0-9._:-]{1,100}\z/D'], 'symbol' => ['required_if:action,open,pending,trigger,modify', 'nullable', 'regex:/\A[A-Za-z0-9._-]{1,40}\z/D'], 'direction' => 'required_if:action,open,pending,trigger|nullable|in:buy,sell', 'master_lot' => 'required_if:action,open,pending,trigger|nullable|decimal:0,8|numeric|gt:0|max:100', 'stop_loss' => 'nullable|numeric|decimal:0,8|gt:0|max:100000000', 'take_profit' => 'nullable|numeric|decimal:0,8|gt:0|max:100000000', 'close_fraction' => 'required_if:action,partial|nullable|numeric|decimal:0,8|gt:0|lt:1', 'observed_at' => 'nullable|date', 'pending_type' => 'required_if:action,pending|nullable|in:buy_limit,sell_limit,buy_stop,sell_stop', 'pending_price' => 'required_if:action,pending|nullable|numeric|decimal:0,8|gt:0', 'expires_at' => 'required_if:action,pending|nullable|date|after:now'])->validate();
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
            if (isset($d['observed_at']) && (CarbonImmutable::parse($d['observed_at'])->lt(now()->subSeconds(config('copy_trading.entry_signal_ttl_seconds'))) || CarbonImmutable::parse($d['observed_at'])->gt(now()->addSeconds(5)))) {
                throw new RuntimeException('Expired or future publisher event.');
            }
            $query = DB::table('copy_subscriptions')->where('master_id', $masterId);
            if (in_array($d['action'], ['open', 'pending', 'trigger'], true)) {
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
                $consentId = in_array($d['action'], ['open', 'pending', 'trigger'], true) ? DB::table('copy_consents')->where('subscription_id', $s->id)->orderByDesc('id')->value('id') : null;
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
        $sourceBroker = DB::table('copy_brokers')->where('id', $m->broker_id)->first();
        $sourceSpec = CompanyCopyTradingService::instrument($sourceBroker, $signal['symbol']);
        $spec = CompanyCopyTradingService::instrument($b, $symbol);
        if ($sourceSpec['currency'] !== 'USD' || $spec['currency'] !== 'USD') {
            throw new RuntimeException('Currency conversion is unavailable; skip rather than invent FX rates.');
        }
        $volumeRatio = bcdiv(bcmul((string) $m->lot_units, (string) $sourceSpec['contract_size'], 16), bcmul((string) $a->lot_units, (string) $spec['contract_size'], 16), 16);
        $lot = $s->mode === 'fixed' ? (string) $s->fixed_lot : bcmul(bcdiv(bcmul((string) $signal['master_lot'], $equity, 16), $masterEquity, 16), $volumeRatio, 16);
        foreach ([(string) $s->max_lot, (string) $spec['max_lot']] as $cap) {
            if (bccomp($lot, $cap, 16) > 0) {
                $lot = $cap;
            }
        }
        $lot = bcmul(bcdiv($lot, (string) $spec['step'], 0), (string) $spec['step'], 8);
        if (bccomp($lot, (string) $spec['min_lot'], 8) < 0) {
            throw new RuntimeException('Order below instrument minimum; never round up.');
        }
        $quote = $snap['quotes'][$signal['symbol']] ?? null;
        if (! $quote || bccomp((string) $quote['ask'], (string) $quote['bid'], 8) < 0) {
            throw new RuntimeException('Fresh executable quote unavailable.');
        }
        $expected = bcmul((string) $quote['master_price'], (string) $spec['price_scale'], 8);
        $current = (string) $quote[$signal['direction'] === 'buy' ? 'ask' : 'bid'];
        $delta = bcsub($current, $expected, 8);
        if (bccomp($delta, '0', 8) < 0) {
            $delta = bcsub('0', $delta, 8);
        }
        $g = DB::table('copy_trading_settings')->where('id', 1)->first();
        if (bccomp(bcdiv(bcmul($delta, '10000', 16), $expected, 8), (string) $g->slippage_bps, 8) > 0) {
            throw new RuntimeException('Slippage protection blocked this entry.');
        }
        $extra = [];
        if (($signal['action'] ?? '') === 'pending') {
            if (! str_starts_with($signal['pending_type'], $signal['direction'].'_') || CarbonImmutable::parse($signal['expires_at'])->lte(now())) {
                throw new RuntimeException('Invalid pending direction or expiry.');
            }
            $pendingPrice = bcmul((string) $signal['pending_price'], (string) $spec['price_scale'], 8);
            $below = in_array($signal['pending_type'], ['buy_limit', 'sell_stop'], true);
            if (($below && bccomp($pendingPrice, $current, 8) >= 0) || (! $below && bccomp($pendingPrice, $current, 8) <= 0)) {
                throw new RuntimeException('Invalid pending price.');
            }
            $extra = ['pending_type' => $signal['pending_type'], 'pending_price' => $pendingPrice, 'expires_at' => CarbonImmutable::parse($signal['expires_at'])->toDateTimeString()];
        }
        $levels = self::levels($signal, $spec, $signal['direction'], $extra['pending_price'] ?? $current);

        return $extra + $levels + ['symbol' => $symbol, 'direction' => $signal['direction'], 'lot' => $lot, 'master_position_key' => $signal['position_key'], 'simulated' => true];
    }

    private static function levels(array $signal, array $spec, string $direction, string $price): array
    {
        $levels = [];
        foreach (['stop_loss', 'take_profit'] as $field) {
            $value = isset($signal[$field]) ? bcmul((string) $signal[$field], (string) $spec['price_scale'], 8) : null;
            if ($value !== null) {
                $below = ($direction === 'buy') === ($field === 'stop_loss');
                if (($below && bccomp($value, $price, 8) >= 0) || (! $below && bccomp($value, $price, 8) <= 0)) {
                    throw new RuntimeException('Invalid protective price level.');
                }
            }
            $levels[$field] = $value;
        }

        return $levels;
    }

    private static function finish(object $op, object $s, array $result): void
    {
        if (($result['simulated'] ?? null) !== true || ($result['action'] ?? null) !== $op->action || ($result['broker_reference'] ?? '') !== 'SANDBOX-'.$op->id) {
            throw new RuntimeException('Unverifiable execution result.');
        }
        $signal = json_decode($op->payload, true, 512, JSON_THROW_ON_ERROR);
        if (in_array($op->action, ['open', 'pending'], true)) {
            $order = $result['order'];
            $old = DB::table('copy_positions')->where('open_operation_id', $op->id)->first();
            if (! $old) {
                DB::table('copy_positions')->insert(['subscription_id' => $s->id, 'master_id' => $op->master_id, 'open_operation_id' => $op->id, 'master_position_key' => $signal['position_key'], 'broker_reference' => $result['broker_reference'], 'symbol' => $order['symbol'], 'direction' => $order['direction'], 'lot' => $order['lot'], 'stop_loss' => $order['stop_loss'] ?? null, 'take_profit' => $order['take_profit'] ?? null, 'initial_lot' => $order['lot'], 'pending_type' => $order['pending_type'] ?? null, 'pending_price' => $order['pending_price'] ?? null, 'expires_at' => $order['expires_at'] ?? null, 'status' => $op->action === 'pending' ? 'pending' : 'open', 'created_at' => now(), 'updated_at' => now()]);
            }
        } elseif ($op->action === 'trigger') {
            DB::table('copy_positions')->where('subscription_id', $s->id)->where('master_id', $op->master_id)->where('master_position_key', $signal['position_key'])->whereIn('status', ['pending', 'cancelled', 'expired'])->update(['status' => 'open', 'broker_reference' => $result['broker_reference'], 'lot' => $result['order']['lot'], 'stop_loss' => $result['order']['stop_loss'], 'take_profit' => $result['order']['take_profit'], 'updated_at' => now()]);
        } elseif (in_array($op->action, ['partial', 'modify'], true)) {
            $order = $result['order'];
            $values = $op->action === 'partial' ? ['lot' => $order['remaining_lot']] : ['stop_loss' => $order['stop_loss'], 'take_profit' => $order['take_profit']];
            DB::table('copy_positions')->where('subscription_id', $s->id)->where('master_id', $op->master_id)->where('master_position_key', $signal['position_key'])->where('status', 'open')->update($values + ['updated_at' => now()]);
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
            if (in_array($op->action, ['open', 'pending', 'trigger'], true)) {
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
                    if (DB::table('copy_positions')->where('subscription_id', $s->id)->where('master_id', $op->master_id)->where('master_position_key', $signal['position_key'])->exists() && $op->action !== 'trigger') {
                        throw new RuntimeException('Master position already copied.');
                    }
                    if ($op->action === 'trigger') {
                        $pending = DB::table('copy_positions')->where('subscription_id', $s->id)->where('master_id', $op->master_id)->where('master_position_key', $signal['position_key'])->where('status', 'pending')->lockForUpdate()->first();
                        if (! $pending || ! $pending->expires_at || CarbonImmutable::parse($pending->expires_at)->lte(now())) {
                            throw new RuntimeException('Pending order cancelled or expired.');
                        }
                    }
                    $order = self::order($s, $a, $b, $m, $signal);
                    if ($op->action === 'trigger') {
                        $snap = CopyTradingService::freshSnapshot($a);
                        $quote = $snap['quotes'][$signal['symbol']];
                        $price = (string) $quote[$pending->direction === 'buy' ? 'ask' : 'bid'];
                        $comparison = bccomp($price, (string) $pending->pending_price, 8);
                        $below = in_array($pending->pending_type, ['buy_limit', 'sell_stop'], true);
                        if (($below && $comparison > 0) || (! $below && $comparison < 0)) {
                            throw new RuntimeException('Pending trigger price not crossed.');
                        }
                        if (bccomp($order['lot'], (string) $pending->lot, 8) > 0) {
                            $order['lot'] = (string) $pending->lot;
                        }
                        if ($order['symbol'] !== $pending->symbol || $order['direction'] !== $pending->direction) {
                            throw new RuntimeException('Pending trigger identity mismatch.');
                        }
                    }
                } catch (Throwable) {
                    DB::table('copy_operations')->where('id', $op->id)->update(['status' => 'blocked', 'last_error' => 'entry_gate_or_risk_blocked', 'updated_at' => now()]);
                    DB::table('copy_subscriptions')->where('id', $s->id)->where('status', 'active')->update(['status' => 'paused', 'last_error' => 'entry_gate_or_risk_blocked', 'updated_at' => now()]);
                    CopyTradingConfigService::cancelEntries(subscriptionId: (int) $s->id);
                    CopyTradingConfigService::audit(null, 'entry_blocked_and_paused', 'operation', $op->id);

                    return 'blocked';
                }
            } elseif (in_array($op->action, ['modify', 'partial'], true)) {
                try {
                    $order = self::adjustment($op, $s, $a, $b, $g, $signal);
                } catch (Throwable) {
                    CopyTradingConfigService::cancelEntries(subscriptionId: (int) $s->id);
                    DB::table('copy_subscriptions')->where('id', $s->id)->where('status', 'active')->update(['status' => 'paused', 'last_error' => 'adjustment_blocked']);

                    return self::blockEntry($op, 'adjustment_risk_or_ordering_blocked');
                }
            } else {
                // A close may arrive before an open worker or its lost acknowledgement.
                // Read back uncertain opens; cancel absent entries, never submit them here.
                DB::table('copy_positions')->where('subscription_id', $s->id)->where('master_id', $op->master_id)->where('master_position_key', $signal['position_key'])->where('status', 'pending')->update(['status' => 'cancelled', 'updated_at' => now()]);
                $pending = DB::table('copy_operations')->where('subscription_id', $s->id)->where('master_id', $op->master_id)
                    ->whereIn('action', ['open', 'pending', 'trigger'])->where('payload->position_key', $signal['position_key'])->whereIn('status', ['queued', 'uncertain', 'failed'])->lockForUpdate()->get();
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
                DB::table('copy_positions')->where('subscription_id', $s->id)->where('master_id', $op->master_id)->where('master_position_key', $signal['position_key'])->where('status', 'pending')->update(['status' => 'cancelled', 'updated_at' => now()]);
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

    private static function adjustment(object $op, object $s, object $a, object $b, object $g, array $signal): array
    {
        if (CarbonImmutable::parse($op->created_at)->lt(now()->subSeconds(config('copy_trading.entry_signal_ttl_seconds')))) {
            throw new RuntimeException('Expired adjustment.');
        }
        $p = DB::table('copy_positions')->where('subscription_id', $s->id)->where('master_id', $op->master_id)->where('master_position_key', $signal['position_key'])->where('status', 'open')->lockForUpdate()->first();
        if (! $p || DB::table('copy_operations')->where('subscription_id', $s->id)->where('master_id', $op->master_id)->where('payload->position_key', $signal['position_key'])->where('id', '>', $op->id)->where('status', 'completed')->exists()) {
            throw new RuntimeException('Missing position or stale adjustment ordering.');
        }
        $spec = CompanyCopyTradingService::instrument($b, $p->symbol);
        $order = ['broker_reference' => $p->broker_reference, 'symbol' => $p->symbol, 'simulated' => true];
        if ($op->action === 'partial') {
            $lot = bcmul(bcdiv(bcmul((string) $p->lot, (string) $signal['close_fraction'], 16), (string) $spec['step'], 0), (string) $spec['step'], 8);
            $remaining = bcsub((string) $p->lot, $lot, 8);
            if (bccomp($lot, (string) $spec['min_lot'], 8) < 0 || bccomp($remaining, (string) $spec['min_lot'], 8) < 0) {
                throw new RuntimeException('Unsupported partial volume; do not increase or silently full-close.');
            }

            return $order + ['lot' => $lot, 'remaining_lot' => $remaining];
        }
        $snap = CopyTradingService::freshSnapshot($a);
        $quote = $snap['quotes'][$signal['symbol'] ?? ''] ?? null;
        if (! $quote) {
            throw new RuntimeException('Fresh modification quote required.');
        }
        $map = json_decode($b->symbol_map, true, 512, JSON_THROW_ON_ERROR);
        if (($map[$signal['symbol']] ?? null) !== $p->symbol) {
            throw new RuntimeException('Modification instrument mismatch.');
        }
        $levels = self::levels($signal, $spec, $p->direction, (string) $quote[$p->direction === 'buy' ? 'bid' : 'ask']);
        $tightening = $levels['stop_loss'] !== null && $levels['take_profit'] === $p->take_profit
            && ($p->stop_loss === null || ($p->direction === 'buy' ? bccomp($levels['stop_loss'], $p->stop_loss, 8) >= 0 : bccomp($levels['stop_loss'], $p->stop_loss, 8) <= 0));
        if (! $tightening) {
            if ($s->status !== 'active') {
                throw new RuntimeException('Only risk-reducing protection remains supported.');
            }
            $master = DB::table('copy_masters')->where('id', $op->master_id)->first();
            CopyTradingService::gates($s, $a, $b, $master, $g);
        }

        return $order + $levels;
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
            } elseif (in_array($op->action, ['open', 'pending', 'trigger'], true) && $op->entry_cancelled && $b->adapter_key === 'sandbox_mt5') {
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
