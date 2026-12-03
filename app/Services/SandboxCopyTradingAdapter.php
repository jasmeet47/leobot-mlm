<?php

namespace App\Services;

use App\Contracts\CopyTradingAdapter;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** No sockets, MT5 terminal calls or real orders. Synthetic fills are sandbox-only. */
final class SandboxCopyTradingAdapter implements CopyTradingAdapter
{
    public function ready(): bool
    {
        return true;
    }

    public function connect(object $account, object $broker): array
    {
        if (! $account->snapshot) {
            throw new RuntimeException('Sandbox snapshot must be supplied by the authorized simulator.');
        }

        return json_decode($account->snapshot, true, 512, JSON_THROW_ON_ERROR);
    }

    public function reconcile(object $operation): ?array
    {
        $order = DB::table('copy_sandbox_orders')->where('operation_id', $operation->id)->first();

        return $order ? json_decode($order->result, true, 512, JSON_THROW_ON_ERROR) : null;
    }

    public function execute(object $operation, array $order): array
    {
        $existing = $this->reconcile($operation);
        if ($existing) {
            return $existing;
        }
        $result = ['broker_reference' => 'SANDBOX-'.$operation->id, 'simulated' => true, 'action' => $operation->action, 'order' => $order];
        DB::table('copy_sandbox_orders')->insert(['operation_id' => $operation->id, 'broker_reference' => $result['broker_reference'], 'result' => json_encode($result, JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now()]);

        return $result;
    }
}
