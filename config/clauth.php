<?php

return [
    // The issuer is final — every app trusts tokens by this exact value (SPEC §15.1).
    'issuer' => rtrim(env('CLAUTH_ISSUER', env('APP_URL', 'http://localhost')), '/'),
    // Moving the main domain (e.g. auth.old-example.com → auth.example.com):
    //  main_aliases   = extra hostnames for the main app the server job gives their own certificate + nginx block
    //                   (set the new host here BEFORE switching the issuer, so its certificate is ready);
    //  previous_hosts = former main hostnames; every request there is forwarded (308) to the same path on the issuer.
    'main_aliases' => array_values(array_filter(array_map(fn ($h) => strtolower(trim($h)), explode(',', (string) env('CLAUTH_MAIN_ALIASES', ''))))),
    'previous_hosts' => array_values(array_filter(array_map(fn ($h) => strtolower(trim($h)), explode(',', (string) env('CLAUTH_PREVIOUS_HOSTS', ''))))),
    // Link schemes of phone apps whose own server finishes the sign-in and sends the person on to the app (Xpenses:
    // xpenses://auth/clauth). Apps that registered such a link with Clauth don't need to be here. See SecurityHeaders.
    'phone_app_schemes' => array_values(array_filter(array_map(fn ($s) => strtolower(trim($s)), explode(',', (string) env('CLAUTH_PHONE_APP_SCHEMES', 'xpenses'))))),
    'access_token_minutes' => (int) env('CLAUTH_ACCESS_TOKEN_MINUTES', 15),
    'id_token_minutes' => (int) env('CLAUTH_ID_TOKEN_MINUTES', 15),
    'refresh_token_days' => (int) env('CLAUTH_REFRESH_TOKEN_DAYS', 30),
    'client_secret_days' => (int) env('CLAUTH_CLIENT_SECRET_DAYS', 365),
    // Public IPs of this server (custom-domain DNS hints only; reachability is proven over HTTPS).
    // App keys and name words only Clauth owners may use (SPEC-organizations §9, §10.3): William's apps,
    // Clauth's own words, and brands people trust with sign-ins or money.
    'reserved_app_keys' => ['xpenses', 'cebpos', 'cakepricer', 'alab-studio', 'alab-erp', 'studio', 'erp', 'clauth', 'auth', 'admin',
        'api', 'www', 'login', 'account', 'google', 'apple', 'microsoft', 'facebook', 'gcash', 'maya', 'paymaya', 'paypal', 'stripe',
        'bdo', 'bpi', 'metrobank', 'landbank', 'unionbank', 'security-bank', 'rcbc', 'pnb', 'chinabank'],
    // Comma-separated in .env; add your own brands so outside organizations can't use them.
    'reserved_key_prefixes' => array_values(array_filter(array_map('trim', explode(',', (string) env('CLAUTH_RESERVED_KEY_PREFIXES', 'clauth,bank'))))),
    'reserved_name_words' => ['clauth', 'google', 'apple', 'microsoft', 'facebook', 'gcash', 'paymaya', 'paypal', 'bdo', 'bpi',
        'metrobank', 'landbank', 'unionbank', 'xpenses', 'cebpos', 'cakepricer', 'alab', 'cake labs', 'cakesbygrace'],

    // Per-organization limits (SPEC-organizations §10.1). Platform organizations (William's) have none. Per-org
    // overrides live in organizations.limits.
    'limits' => [
        'unverified' => ['apps' => 2, 'people' => 50, 'invites_per_day' => 50, 'domains' => 0, 'installs' => 0, 'token_per_minute' => 30, 'profiles' => 10],
        'verified' => ['apps' => 20, 'people' => 5000, 'invites_per_day' => 1000, 'domains' => 5, 'installs' => 50, 'token_per_minute' => 120, 'profiles' => 50],
    ],
    // Hosts under these parent domains can only be claimed by platform organizations (SPEC-organizations §7.2).
    // Version of the Terms + Data Processing Agreement outside organizations accept (bump to ask everyone again).
    'terms_version' => '2026-11',

    'reserved_parent_domains' => array_values(array_filter(array_map(fn ($d) => strtolower(trim($d)),
        explode(',', (string) env('CLAUTH_RESERVED_PARENT_DOMAINS', 'helloclauth.com'))))),
    // Shown on Help, legal pages and organization emails; can be changed in Admin › Settings.
    'support_email' => env('CLAUTH_SUPPORT_EMAIL', env('MAIL_FROM_ADDRESS', 'support@example.com')),
    // Custom-domain certificates: "san" = one certificate shared with the main domain (CloudPanel on h1, today);
    // "per-host" = one certificate per custom domain (deploy/domains-perhost.sh, the dedicated server).
    'cert_mode' => env('CLAUTH_CERT_MODE', 'san'),
    // per-host mode: where the generated nginx server blocks point (see deploy/domains-perhost.sh).
    'perhost' => [
        'public_root' => env('CLAUTH_PUBLIC_ROOT', base_path('public')),
        'php_fpm' => env('CLAUTH_PHP_FPM', 'unix:/run/php/php8.5-fpm.sock'),
        'acme_root' => env('CLAUTH_ACME_ROOT', '/var/www/clauth-acme'),
        'cert_dir' => env('CLAUTH_CERT_DIR', '/etc/letsencrypt/live'),
        // When set (e.g. http://127.0.0.1:8080 on CloudPanel), the domain's blocks proxy to that backend instead of
        // running PHP themselves.
        'upstream' => env('CLAUTH_PERHOST_UPSTREAM'),
    ],

    'server_ips' => array_filter(explode(',', env('CLAUTH_SERVER_IPS', '209.74.81.192'))),
    'scopes' => [
        'openid' => 'Sign you in',
        'profile' => 'Your name',
        'email' => 'Your email address',
        'clauth' => 'Your organizations and roles in this app',
        'offline_access' => 'Stay signed in',
        'users:read' => 'Look up users (machine-to-machine)',
        'updates:write' => 'Post release notes for this app (machine-to-machine)',
        // Platform API (SPEC-platform §5.1) — only API clients (type "api") may use these.
        'users:write' => 'Manage people: invite, update, lock, disable (API)',
        'orgs:read' => 'Read organizations and members (API)',
        'orgs:write' => 'Add and remove members (API)',
        'apps:read' => 'Read apps, roles and permissions (API)',
        'apps:write' => 'Sync manifests, rotate and revoke app clients (API)',
        'access:read' => 'Read grants, access profiles and who has what (API)',
        'access:write' => 'Change access profiles and people\'s access (API)',
        'audit:read' => 'Read the audit log (API)',
        'settings:read' => 'Read platform settings (API, platform clients only)',
        'settings:write' => 'Change platform settings (API, platform clients only)',
        'connections:read' => 'Read sign-in providers, SMS gateway and email senders (API)',
        'connections:write' => 'Add and change sign-in providers, SMS gateway and email senders (API)',
        'agents:read' => 'Read the organization’s agents (API)',
        'agents:write' => 'Create agents, give them roles, rotate their secrets (API)',
        'config:read' => 'Export an organization’s setup; read variables (API)',
        'config:write' => 'Import a setup; set variables and secrets (API)',
        'authzen' => 'Ask "can this person do X in this app?" (AuthZEN access evaluation)',
        'scim' => 'Provision people and groups with SCIM 2.0 (HR systems, Google Workspace, Entra, Okta)',
        'me:read' => 'Read your own account (personal API tokens)',
        'me:write' => 'Change your own account and sign out sessions (personal API tokens)',
    ],

    // Languages of the sign-in pages and emails (SPEC-platform §8.5). Filipino first (decision 8); add a lang/<code>.json.
    'locales' => ['en' => 'English', 'fil' => 'Filipino'],

    // Scopes an API client can be given (SPEC-platform §5.1); the platform_only ones need a platform client.
    'api' => [
        'scopes' => ['users:read', 'users:write', 'orgs:read', 'orgs:write', 'apps:read', 'apps:write', 'access:read', 'access:write', 'audit:read', 'connections:read', 'connections:write', 'agents:read', 'agents:write', 'config:read', 'config:write', 'authzen', 'scim', 'settings:read', 'settings:write'],
        'platform_only' => ['settings:read', 'settings:write'],
        'per_minute_read' => (int) env('CLAUTH_API_READ_PER_MINUTE', 600),
        'per_minute_write' => (int) env('CLAUTH_API_WRITE_PER_MINUTE', 120),
        'secret_days' => 365,
    ],
];
