<?php

namespace App\Services;

use App\Contracts\CopyTradingAdapter;
use RuntimeException;

final class CopyTradingAdapterRegistry
{
    public function adapter(object $broker): CopyTradingAdapter
    {
        if ($broker->adapter_key === 'sandbox_mt5') {
            if (! config('copy_trading.sandbox_enabled', false) || ! app()->environment(['local', 'testing'])) {
                throw new RuntimeException('Sandbox adapter is restricted to explicit local/testing environments.');
            }

            return new SandboxCopyTradingAdapter;
        }

        return new UnavailableNativeCopyTradingAdapter;
    }
}
