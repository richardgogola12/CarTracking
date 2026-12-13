<?php
// Upravte podľa svojho servera. Hodnoty môžu prísť aj z premenných prostredia.
return [
    'db_host'     => getenv('CT_DB_HOST') ?: '127.0.0.1',
    'db_port'     => getenv('CT_DB_PORT') ?: '3306',
    'db_name'     => getenv('CT_DB_NAME') ?: 'car_tracking',
    'db_user'     => getenv('CT_DB_USER') ?: 'car_tracking',
    'db_pass'     => getenv('CT_DB_PASS') ?: 'zmen_ma',
    'token_days'  => 90,     // platnosť prihlasovacieho tokenu
    'max_points_per_request' => 2000,

    // Spoločné prihlásenie (SSO) – prázdne client_id = vypnuté. Údaje: SSO → Administrácia → Aplikácie.
    // Redirect URI v SSO: https://<server>/<cesta>/api/sso_web.php
    'sso' => [
        'auth_url'      => getenv('CT_SSO_URL') ?: '',
        'client_id'     => getenv('CT_SSO_CLIENT') ?: '',
        'client_secret' => getenv('CT_SSO_SECRET') ?: '',
        'web_path'      => null,   // cesta k webovému prehľadu; null = priečinok web vedľa api
    ],

    // Aktualizácie servera z GitHub Releases – stránka api/admin.php (iba SSO admin)
    'update' => [
        'repo'         => 'richardgogola12/CarTracking',
        'github_token' => getenv('CT_GITHUB_TOKEN') ?: '',   // iba pre súkromné repo
    ],
];
