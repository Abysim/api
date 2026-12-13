<?php

// Server-side deploy (`php artisan deploy`, MCP tool `deploy`): the server pulls the branch from the public GitHub
// repository itself, because the host firewall bans outside clients that call it often (a push from GitHub Actions
// would be one of them).
return [
    // Public HTTPS URL: no key or token is needed to fetch it.
    'repo' => env('DEPLOY_REPO', 'https://github.com/Abysim/api.git'),

    'branch' => env('DEPLOY_BRANCH', 'master'),

    'git' => env('DEPLOY_GIT', 'git'),

    // composer.phar to run `install --no-dev` with when composer.json or composer.lock changed. Empty means
    // ~/bin/composer.phar of the user PHP runs as (composer is not in PATH on bigcats).
    'composer' => env('DEPLOY_COMPOSER'),
];
