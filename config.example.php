<?php
/**
 * Copy this file to config.php and fill in your values. config.php is ignored by git.
 * Every value can also be supplied through an environment variable of the same name.
 */
return [
    // Database (MySQL / MariaDB).
    'DB_HOST' => getenv('DB_HOST') ?: '127.0.0.1',
    'DB_PORT' => getenv('DB_PORT') ?: '3306',
    'DB_NAME' => getenv('DB_NAME') ?: 'coalition_ledger',
    'DB_USER' => getenv('DB_USER') ?: 'root',
    'DB_PASS' => getenv('DB_PASS') ?: '',

    // Shown in the sidebar, page titles and the public results page.
    'APP_NAME' => getenv('APP_NAME') ?: 'Coalition Ledger',

    // Name of the in-game currency used by money().
    'CURRENCY_LABEL' => getenv('CURRENCY_LABEL') ?: 'septims',

    // PHP timezone used for draw times.
    'TIMEZONE' => getenv('TIMEZONE') ?: 'UTC',

    // Show full error messages in the browser. Keep false in production.
    'DEBUG' => filter_var(getenv('DEBUG') ?: 'false', FILTER_VALIDATE_BOOLEAN),
];
