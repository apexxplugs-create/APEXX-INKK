<?php
// Run every 10-15 min:  */10 * * * * php /path/reseller-hub/cron/sync.php
if (PHP_SAPI !== 'cli') { require __DIR__ . '/../lib/bootstrap.php'; if (($_GET['secret'] ?? '') !== cfg('cron_secret')) { http_response_code(403); exit; } }
else require __DIR__ . '/../lib/bootstrap.php';
foreach (db()->query('SELECT * FROM suppliers WHERE active=1')->fetchAll() as $s) echo $s['name'] . ': ' . sync_supplier($s) . "\n";
