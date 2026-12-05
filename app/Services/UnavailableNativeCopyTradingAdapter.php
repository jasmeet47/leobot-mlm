<?php

namespace App\Services;

use App\Contracts\CopyTradingAdapter;
use RuntimeException;

final class UnavailableNativeCopyTradingAdapter implements CopyTradingAdapter
{
    public function ready(): bool
    {
        return false;
    }

    public function connect(object $account, object $broker): array
    {
        throw new RuntimeException('Authorized broker-native API integration is unavailable.');
    }

    public function reconcile(object $operation): ?array
    {
        throw new RuntimeException('Broker reconciliation unavailable.');
    }

    public function execute(object $operation, array $order): array
    {
        throw new RuntimeException('Live execution is not implemented or authorized.');
    }
}
