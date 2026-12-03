<?php

return [
    // No production execution adapter ships with this review module.
    'sandbox_enabled' => env('COPY_TRADING_SANDBOX_ENABLED', false),
    'heartbeat_seconds' => 60,
    'entry_signal_ttl_seconds' => 60,
    'verification_max_days' => 30,
    'queue' => 'copy-trading',
    'risk_disclosure' => 'Copy trading can lose all allocated trading capital. Leverage, slippage, outages and broker differences can increase losses. Past performance does not guarantee future results. Funds remain with your broker. Stopping copying does not automatically close existing positions.',
    'disclosure_version' => '2026-12-03-v2-company',
];
