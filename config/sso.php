<?php

// Single sign-on through the NC3 auth adapter. It runs next to the local
// email and password login. The OIDC_* and SESSION_TTL_SECONDS names are fixed
// by the auth adapter contract so every product is configured the same way.
return [
    'enabled' => (bool) env('SSO_ENABLED', false),

    'issuer' => env('OIDC_ISSUER'),
    'client_id' => env('OIDC_CLIENT_ID'),
    'client_secret' => env('OIDC_CLIENT_SECRET'),
    'redirect_uri' => env('OIDC_REDIRECT_URI'),
    'post_logout_redirect_uri' => env('OIDC_POST_LOGOUT_REDIRECT_URI'),

    // Sliding idle timeout of a single sign-on session.
    'session_ttl_seconds' => env('SESSION_TTL_SECONDS', 1200),
    'extra_scopes' => array_values(array_filter(explode(' ', (string) env('OIDC_EXTRA_SCOPES', 'urn:zitadel:iam:user:resourceowner')))),
    'allowed_tenants' => array_values(array_filter(preg_split('/[\s,]+/', (string) env('OIDC_ALLOWED_TENANTS', '')))),
    'http_timeout' => (int) env('OIDC_HTTP_TIMEOUT', 5),
];
