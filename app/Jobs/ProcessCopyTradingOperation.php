<?php

namespace App\Jobs;

use App\Services\CopyTradingConfigService;
use App\Services\CopyTradingExecutionService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

final class ProcessCopyTradingOperation implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public int $timeout = 30;

    public function __construct(public int $operationId)
    {
        $this->onQueue(config('copy_trading.queue'));
    }

    public function backoff(): array
    {
        return [5, 15, 60, 120];
    }

    public function handle(): void
    {
        $status = CopyTradingExecutionService::process($this->operationId);
        if ($status === 'uncertain') {
            throw new RuntimeException('Copy operation awaits broker reconciliation.');
        }
    }

    public function failed(?Throwable $error): void
    {
        DB::transaction(function (): void {
            DB::table('copy_trading_settings')->where('id', 1)->lockForUpdate()->first();
            $op = DB::table('copy_operations')->where('id', $this->operationId)->lockForUpdate()->first();
            if (! $op || in_array($op->status, ['completed', 'blocked'], true)) {
                return;
            }
            DB::table('copy_operations')->where('id', $op->id)->update(['status' => 'failed', 'last_error' => 'queue_recovery_required', 'updated_at' => now()]);
            DB::table('copy_subscriptions')->where('id', $op->subscription_id)->where('status', 'active')->update(['status' => 'paused', 'last_error' => 'queue_recovery_required', 'updated_at' => now()]);
            CopyTradingConfigService::cancelEntries(subscriptionId: (int) $op->subscription_id);
            CopyTradingConfigService::audit(null, 'queue_exhausted_requires_reconciliation', 'operation', $op->id);
        }, 3);
    }
}
