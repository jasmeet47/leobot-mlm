<?php

return [
    // Add only the actual trusted TLS-terminating proxy CIDRs for the Beta service.
    'trusted_proxy_cidrs' => array_filter(explode(',', (string) env('MT5_TRUSTED_PROXY_CIDRS', ''))),
    'beta_tls_diagnostics' => env('MT5_BETA_TLS_DIAGNOSTICS', false),
    'max_body_bytes' => 524288,
];
