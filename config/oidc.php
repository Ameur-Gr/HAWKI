<?php

$idpUrl = trim((string) env('OIDC_IDP', ''));
$idpHost = parse_url($idpUrl, PHP_URL_HOST) ?: '';

// Remove common authentication subdomains.
$providerHost = preg_replace(
    '/^(login|auth|sso|idp)\./i',
    '',
    strtolower($idpHost)
);

$providerName = $providerHost
    ? ucfirst(explode('.', $providerHost)[0])
    : null;

return [
    'enabled' => strtoupper((string) env('AUTHENTICATION_METHOD', 'LDAP')) === 'OIDC',
    'test_user_login' => filter_var(
        env('TEST_USER_LOGIN', false),
        FILTER_VALIDATE_BOOLEAN
    ),
    'idp_url' => $idpUrl,
    'provider_name' => $providerName,
];