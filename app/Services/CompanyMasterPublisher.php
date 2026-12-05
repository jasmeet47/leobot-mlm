<?php

namespace App\Services;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use RuntimeException;

/** Separate publisher boundary; never attaches to, changes or executes the company EA. */
final class CompanyMasterPublisher
{
    /** Pure snapshot comparison for a future separately authorized read-only terminal observer. */
    public static function detect(array $before, array $after): array
    {
        foreach ([$before, $after] as $snapshot) {
            Validator::make($snapshot, [
                'simulated' => 'required|accepted', 'captured_at' => 'required|date', 'positions' => 'present|array|max:1000',
                'positions.*.symbol' => ['required', 'regex:/\A[A-Za-z0-9._-]{1,40}\z/D'],
                'positions.*.direction' => 'required|in:buy,sell', 'positions.*.master_lot' => 'required|numeric|decimal:0,8|gt:0|max:100',
                'positions.*.status' => 'required|in:open,pending', 'positions.*.stop_loss' => 'nullable|numeric|decimal:0,8|gt:0',
                'positions.*.take_profit' => 'nullable|numeric|decimal:0,8|gt:0',
            ])->validate();
            if (($snapshot['simulated'] ?? null) !== true) {
                throw new RuntimeException('Live terminal detection has not been authorized.');
            }
        }
        if (CarbonImmutable::parse($after['captured_at'])->lt(CarbonImmutable::parse($before['captured_at']))) {
            throw new RuntimeException('Out-of-order snapshot.');
        }
        $events = [];
        foreach ($before['positions'] as $key => $position) {
            if (! isset($after['positions'][$key])) {
                $events[] = ['action' => 'close', 'position_key' => (string) $key];
            }
        }
        foreach ($after['positions'] as $key => $position) {
            $old = $before['positions'][$key] ?? null;
            $base = ['position_key' => (string) $key] + $position;
            unset($base['status']);
            if (! $old) {
                $events[] = ['action' => $position['status'] === 'pending' ? 'pending' : 'open'] + $base;

                continue;
            }
            if ($old['symbol'] !== $position['symbol'] || $old['direction'] !== $position['direction'] || bccomp((string) $position['master_lot'], (string) $old['master_lot'], 8) > 0) {
                throw new RuntimeException('Position increase/reversal requires a new immutable source identity.');
            }
            if ($old['status'] === 'pending' && $position['status'] === 'open') {
                $events[] = ['action' => 'trigger'] + $base;
            } elseif ($old['status'] !== $position['status']) {
                throw new RuntimeException('Unsupported lifecycle transition.');
            }
            if (bccomp((string) $position['master_lot'], (string) $old['master_lot'], 8) < 0) {
                $events[] = ['action' => 'partial', 'close_fraction' => bcdiv(bcsub((string) $old['master_lot'], (string) $position['master_lot'], 8), (string) $old['master_lot'], 8)] + $base;
            }
            if (($old['stop_loss'] ?? null) !== ($position['stop_loss'] ?? null) || ($old['take_profit'] ?? null) !== ($position['take_profit'] ?? null)) {
                $events[] = ['action' => 'modify'] + $base;
            }
        }

        return $events;
    }

    public static function publish(User $admin, int $masterId, array $event): array
    {
        CopyTradingConfigService::admin($admin);
        (new CopyTradingAdapterRegistry)->adapter((object) ['adapter_key' => 'sandbox_mt5']);
        $d = Validator::make($event, ['event_key' => ['required', 'regex:/\A[A-Za-z0-9._:-]{1,100}\z/D'], 'sequence' => 'required|integer|min:1', 'observed_at' => 'required|date', 'simulated' => 'required|accepted', 'trade' => 'required|array'])->validate();
        if (($event['simulated'] ?? null) !== true) {
            throw new RuntimeException('Only explicitly synthetic publisher events are implemented.');
        }

        return DB::transaction(function () use ($admin, $masterId, $d): array {
            $g = DB::table('copy_trading_settings')->where('id', 1)->lockForUpdate()->first();
            CopyTradingConfigService::admin($admin);
            if ((int) $g->company_master_id !== $masterId) {
                throw new RuntimeException('Only the selected company Master Bot may publish.');
            }
            $hash = hash('sha256', json_encode($d, JSON_THROW_ON_ERROR));
            $old = DB::table('copy_master_publications')->where('master_id', $masterId)->where('event_key', $d['event_key'])->first();
            if ($old) {
                if (! hash_equals($old->payload_hash, $hash)) {
                    throw new RuntimeException('Conflicting publisher replay.');
                }

                return json_decode($old->operation_ids, true, 512, JSON_THROW_ON_ERROR);
            }
            $last = (int) DB::table('copy_master_publications')->where('master_id', $masterId)->max('sequence');
            if ((int) $d['sequence'] !== $last + 1 || CarbonImmutable::parse($d['observed_at'])->lt(now()->subSeconds(config('copy_trading.entry_signal_ttl_seconds'))) || CarbonImmutable::parse($d['observed_at'])->gt(now()->addSeconds(5))) {
                throw new RuntimeException('Publisher gap, expired event or out-of-order event; reconciliation required.');
            }
            $trade = $d['trade'];
            $trade['observed_at'] = $d['observed_at'];
            $ids = CopyTradingExecutionService::signal($admin, $masterId, $d['event_key'], $trade);
            DB::table('copy_master_publications')->insert(['master_id' => $masterId, 'sequence' => $d['sequence'], 'event_key' => $d['event_key'], 'payload_hash' => $hash, 'operation_ids' => json_encode($ids, JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now()]);

            return $ids;
        }, 3);
    }
}
