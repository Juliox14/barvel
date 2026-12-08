<?php

$trustedProxies = env('TRUSTED_PROXIES');
$defaultTrustedProxies = env('APP_ENV', 'production') === 'production' ? [] : '*';

return [
    'trusted_proxies' => is_string($trustedProxies) && trim($trustedProxies) !== ''
        ? array_values(array_filter(array_map('trim', explode(',', $trustedProxies)), static fn (string $proxy): bool => $proxy !== ''))
        : $defaultTrustedProxies,
];
