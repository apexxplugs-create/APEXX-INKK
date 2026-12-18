<?php
// Edit these values. Generate admin hash:
//   php -r "echo password_hash('YourStrongPassword', PASSWORD_DEFAULT);"
return [
    'db_dsn'   => 'mysql:host=localhost;dbname=reseller_hub;charset=utf8mb4',
    'db_user'  => 'dbuser',
    'db_pass'  => 'dbpass',
    'admin_password_hash' => 'PASTE_HASH_HERE',
    'currency' => 'USD',
    'api_rate_limit_per_min' => 120,
    'cron_secret' => 'CHANGE_ME_LONG_RANDOM',   // used only if you call cron via URL
];
