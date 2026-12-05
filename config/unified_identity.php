<?php

return [
    // Expansion-only release. No public protocol endpoints, existing-auth hooks or rollout activation.
    'stage' => 'expansion_only',
    'registration_enabled' => false,
    'sso_enabled' => false,
    'mobile_proof_delivery' => 'unavailable',
];
