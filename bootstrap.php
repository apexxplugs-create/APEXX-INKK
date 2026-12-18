<?php
declare(strict_types=1);
$GLOBALS['cfg'] = require __DIR__ . '/../config.php';
function cfg(string $k, $d = null) { return $GLOBALS['cfg'][$k] ?? $d; }
function h($s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

function db(): PDO {
    static $pdo = null;
    if (!$pdo) {
        $pdo = new PDO(cfg('db_dsn'), cfg('db_user'), cfg('db_pass'), [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
    }
    return $pdo;
}
function setting(string $k, string $d = ''): string {
    $s = db()->prepare('SELECT v FROM settings WHERE k=?'); $s->execute([$k]);
    $v = $s->fetchColumn(); return $v === false ? $d : (string)$v;
}
function set_setting(string $k, string $v): void {
    db()->prepare('INSERT INTO settings (k,v) VALUES (?,?) ON DUPLICATE KEY UPDATE v=VALUES(v)')->execute([$k, $v]);
}
/** Selling price = cost + markup (supplier override, else global). Always rounded up to a cent. */
function sell_price(float $cost, ?string $supplierMarkup): float {
    $m = ($supplierMarkup !== null && $supplierMarkup !== '') ? (float)$supplierMarkup : (float)setting('markup_percent', '10');
    return ceil(round($cost * (1 + $m / 100) * 100, 6)) / 100;
}
require __DIR__ . '/connectors.php';
require __DIR__ . '/orders.php';
