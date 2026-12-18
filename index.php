<?php
require __DIR__ . '/../lib/bootstrap.php';
session_start();
if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));
$pdo = db(); $msg = ''; $newKey = null;

if (isset($_POST['login'])) {
    if (password_verify($_POST['password'] ?? '', cfg('admin_password_hash', ''))) { session_regenerate_id(true); $_SESSION['admin'] = true; }
    else $msg = 'Wrong password';
}
if (isset($_GET['logout'])) { session_destroy(); header('Location: ./'); exit; }

if (empty($_SESSION['admin'])) { ?>
<!doctype html><meta name=viewport content="width=device-width,initial-scale=1"><title>Admin</title>
<style>body{font-family:system-ui;background:#10132b;color:#eee;display:grid;place-items:center;height:100vh;margin:0}form{background:#1b1f45;padding:24px;border-radius:12px;width:280px}input,button{width:100%;padding:10px;margin-top:10px;border-radius:8px;border:0;box-sizing:border-box}button{background:#7c5cff;color:#fff}</style>
<form method=post><b>Admin login</b><input type=password name=password placeholder=Password autofocus><button name=login value=1>Sign in</button><p style="color:#f88"><?= h($msg) ?></p></form>
<?php exit; }

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !isset($_POST['login'])) {
    if (!hash_equals($_SESSION['csrf'], $_POST['csrf'] ?? '')) die('CSRF');
    $a = $_POST['a'] ?? '';
    if ($a === 'markup') { set_setting('markup_percent', (string)max(0, (float)$_POST['markup'])); $msg = 'Global markup saved'; }
    if ($a === 'add_supplier') {
        $pdo->prepare('INSERT INTO suppliers (name,type,base_url,token,markup_percent) VALUES (?,?,?,?,?)')
            ->execute([trim($_POST['name']), $_POST['type'], trim($_POST['base_url']), trim($_POST['token']), $_POST['markup'] === '' ? null : (float)$_POST['markup']]);
        $msg = 'Supplier added';
    }
    if ($a === 'supplier_edit') {
        $pdo->prepare('UPDATE suppliers SET markup_percent=?, active=? WHERE id=?')->execute([$_POST['markup'] === '' ? null : (float)$_POST['markup'], isset($_POST['active']) ? 1 : 0, (int)$_POST['id']]);
        if (trim($_POST['token']) !== '') $pdo->prepare('UPDATE suppliers SET token=? WHERE id=?')->execute([trim($_POST['token']), (int)$_POST['id']]);
        $msg = 'Supplier updated';
    }
    if ($a === 'sync' || $a === 'balance') {
        $s = $pdo->prepare('SELECT * FROM suppliers WHERE id=?'); $s->execute([(int)$_POST['id']]); $s = $s->fetch();
        if ($a === 'sync') $msg = $s['name'] . ': ' . sync_supplier($s);
        else { try { $b = connector_for($s)->balance(); $msg = $s['name'] . ' balance: ' . ($b === null ? 'not available' : '$' . $b); } catch (Throwable $e) { $msg = $e->getMessage(); } }
    }
    if ($a === 'add_product') {
        $pdo->prepare("INSERT INTO products (supplier_id,ext_id,name,variant,cost,source) VALUES (?,?,?,?,?, 'manual') ON DUPLICATE KEY UPDATE name=VALUES(name),variant=VALUES(variant),cost=VALUES(cost),source='manual'")
            ->execute([(int)$_POST['supplier_id'], trim($_POST['ext_id']), trim($_POST['name']), trim($_POST['variant']), (float)$_POST['cost']]);
        $msg = 'Product saved';
    }
    if ($a === 'product_toggle') { $pdo->prepare('UPDATE products SET active=1-active WHERE id=?')->execute([(int)$_POST['id']]); }
    if ($a === 'add_user') {
        $newKey = 'rk_' . bin2hex(random_bytes(20));
        $pdo->prepare('INSERT INTO users (username,api_key_hash) VALUES (?,?)')->execute([trim($_POST['username']), hash('sha256', $newKey)]);
        $msg = 'Reseller created - copy the API key now, it is shown only once.';
    }
    if ($a === 'regen_key') {
        $newKey = 'rk_' . bin2hex(random_bytes(20));
        $pdo->prepare('UPDATE users SET api_key_hash=? WHERE id=?')->execute([hash('sha256', $newKey), (int)$_POST['id']]);
        $msg = 'New API key generated (old one stopped working). Copy it now.';
    }
    if ($a === 'topup') {
        $amt = round((float)$_POST['amount'], 2); $uid = (int)$_POST['id'];
        $pdo->beginTransaction();
        $pdo->prepare('UPDATE users SET balance=balance+? WHERE id=?')->execute([$amt, $uid]);
        $pdo->prepare("INSERT INTO wallet_tx (user_id,type,amount,note) VALUES (?, ?, ?, ?)")->execute([$uid, $amt >= 0 ? 'topup' : 'adjust', $amt, 'Admin']);
        $pdo->commit(); $msg = 'Balance updated';
    }
    if ($a === 'user_toggle') $pdo->prepare('UPDATE users SET active=1-active WHERE id=?')->execute([(int)$_POST['id']]);
    if ($a === 'order_refund') {   // for "review" orders the supplier did not deliver
        $o = $pdo->prepare("SELECT * FROM orders WHERE id=? AND status='review'"); $o->execute([(int)$_POST['id']]); $o = $o->fetch();
        if ($o) {
            $pdo->beginTransaction();
            $pdo->prepare('UPDATE users SET balance=balance+? WHERE id=?')->execute([$o['total_sell'], $o['user_id']]);
            $pdo->prepare("INSERT INTO wallet_tx (user_id,type,amount,order_id,note) VALUES (?, 'refund', ?, ?, 'Admin refund')")->execute([$o['user_id'], $o['total_sell'], $o['id']]);
            $pdo->prepare("UPDATE orders SET status='failed' WHERE id=?")->execute([$o['id']]);
            $pdo->commit(); $msg = 'Refunded';
        }
    }
    if ($a === 'order_keys') {     // paste keys manually for a "review" order
        $keys = array_values(array_filter(array_map('trim', explode("\n", $_POST['keys']))));
        $pdo->prepare("UPDATE orders SET status='done', keys_json=? WHERE id=? AND status='review'")->execute([json_encode($keys), (int)$_POST['id']]);
        $msg = 'Order completed';
    }
}

$p = $_GET['p'] ?? 'home';
function csrf() { return '<input type=hidden name=csrf value="' . h($_SESSION['csrf']) . '">'; }
?><!doctype html><html><head><meta charset=utf-8><meta name=viewport content="width=device-width,initial-scale=1"><title>Admin</title>
<style>body{font-family:system-ui;background:#f4f5fb;margin:0;color:#222;font-size:14px}nav{background:#13173d;padding:10px;display:flex;gap:12px;flex-wrap:wrap}nav a{color:#cfd3ff;text-decoration:none}
main{padding:12px;max-width:1000px;margin:auto}.card{background:#fff;border-radius:10px;padding:12px;margin-bottom:12px;overflow-x:auto}table{border-collapse:collapse;width:100%}td,th{padding:6px;border-bottom:1px solid #eee;text-align:left;white-space:nowrap}
input,select,button,textarea{padding:7px;border-radius:6px;border:1px solid #ccc;margin:2px}button{background:#5b44e8;color:#fff;border:0}.msg{background:#e7ffe9;padding:10px;border-radius:8px;margin-bottom:10px}.key{background:#fff3cd;padding:10px;border-radius:8px;word-break:break-all;font-family:monospace;margin-bottom:10px}</style></head><body>
<nav><a href="?p=home">Home</a><a href="?p=suppliers">Suppliers</a><a href="?p=products">Products</a><a href="?p=users">Resellers</a><a href="?p=orders">Orders</a><a href="?logout=1">Logout</a></nav><main>
<?php if ($msg) echo '<div class=msg>' . h($msg) . '</div>'; if ($newKey) echo '<div class=key>API KEY: ' . h($newKey) . '</div>';

if ($p === 'home') {
    $m = setting('markup_percent', '10');
    $st = $pdo->query("SELECT (SELECT COUNT(*) FROM users) u,(SELECT COUNT(*) FROM products) pr,(SELECT COUNT(*) FROM orders WHERE status='done') od,(SELECT COUNT(*) FROM orders WHERE status='review') rv,
        (SELECT COALESCE(SUM(total_sell-total_cost),0) FROM orders WHERE status='done') profit")->fetch(); ?>
    <div class=card><b>Global markup</b><form method=post><?= csrf() ?><input type=hidden name=a value=markup><input name=markup value="<?= h($m) ?>" size=5> % <button>Save</button></form>
    <small>Selling price = supplier cost x (1 + markup). Each supplier can override this on the Suppliers page.</small></div>
    <div class=card>Resellers: <b><?= $st['u'] ?></b> | Products: <b><?= $st['pr'] ?></b> | Completed orders: <b><?= $st['od'] ?></b> | Needs review: <b><?= $st['rv'] ?></b> | Profit: <b>$<?= number_format((float)$st['profit'], 2) ?></b></div>
<?php } elseif ($p === 'suppliers') { $types = connector_types(); ?>
    <div class=card><b>Add supplier API</b><form method=post><?= csrf() ?><input type=hidden name=a value=add_supplier>
      <input name=name placeholder="Name (private)" required>
      <select name=type onchange="this.form.base_url.value=this.selectedOptions[0].dataset.url"><?php foreach ($types as $k => $t) echo '<option value="' . $k . '" data-url="' . h($t[1]) . '">' . h($t[0]) . '</option>'; ?></select>
      <input name=base_url placeholder="Base URL" value="<?= h(reset($types)[1]) ?>" required><input name=token placeholder="API token" required>
      <input name=markup placeholder="Markup % (optional)" size=8><button>Add</button></form></div>
    <div class=card><table><tr><th>Name</th><th>Type</th><th>Markup</th><th>Last sync</th><th>Status</th><th></th></tr>
    <?php foreach ($pdo->query('SELECT * FROM suppliers ORDER BY id')->fetchAll() as $s) { ?>
      <tr><td><?= h($s['name']) ?></td><td><?= h($s['type']) ?></td><td colspan=1>
        <form method=post style="display:inline"><?= csrf() ?><input type=hidden name=a value=supplier_edit><input type=hidden name=id value=<?= $s['id'] ?>>
        <input name=markup value="<?= h($s['markup_percent']) ?>" size=4 placeholder=global> <input name=token placeholder="new token" size=10>
        <label><input type=checkbox name=active <?= $s['active'] ? 'checked' : '' ?>>on</label><button>Save</button></form></td>
        <td><?= h($s['last_sync']) ?></td><td style="color:#c00"><?= h($s['last_error']) ?></td>
        <td><form method=post style="display:inline"><?= csrf() ?><input type=hidden name=id value=<?= $s['id'] ?>><button name=a value=sync>Sync</button><button name=a value=balance>Balance</button></form></td></tr>
    <?php } ?></table></div>
<?php } elseif ($p === 'products') { $sups = $pdo->query('SELECT id,name FROM suppliers')->fetchAll(); ?>
    <div class=card><b>Add / update product manually</b> <small>(for APIs without a catalog; ext_id = plan_id / variant_id / "product_id|days")</small>
      <form method=post><?= csrf() ?><input type=hidden name=a value=add_product><select name=supplier_id><?php foreach ($sups as $s) echo '<option value=' . $s['id'] . '>' . h($s['name']) . '</option>'; ?></select>
      <input name=ext_id placeholder=ext_id required size=8><input name=name placeholder=Name required><input name=variant placeholder="Variant (e.g. 30 days)"><input name=cost placeholder="Your cost" size=7 required><button>Save</button></form></div>
    <div class=card><table><tr><th>ID</th><th>Supplier</th><th>Name</th><th>Variant</th><th>Cost</th><th>Sell</th><th>Stock</th><th></th></tr>
    <?php foreach ($pdo->query('SELECT p.*,s.name sn,s.markup_percent FROM products p JOIN suppliers s ON s.id=p.supplier_id ORDER BY s.id,p.name,p.variant')->fetchAll() as $r) { ?>
      <tr style="<?= $r['active'] ? '' : 'opacity:.4' ?>"><td><?= $r['id'] ?></td><td><?= h($r['sn']) ?></td><td><?= h($r['name']) ?></td><td><?= h($r['variant']) ?></td><td>$<?= h($r['cost']) ?></td>
      <td><b>$<?= number_format(sell_price((float)$r['cost'], $r['markup_percent']), 2) ?></b></td><td><?= $r['stock'] === null ? '-' : (int)$r['stock'] ?></td>
      <td><form method=post><?= csrf() ?><input type=hidden name=a value=product_toggle><input type=hidden name=id value=<?= $r['id'] ?>><button><?= $r['active'] ? 'Hide' : 'Show' ?></button></form></td></tr>
    <?php } ?></table></div>
<?php } elseif ($p === 'users') { ?>
    <div class=card><b>New reseller</b><form method=post><?= csrf() ?><input type=hidden name=a value=add_user><input name=username placeholder=Username required><button>Create + API key</button></form></div>
    <div class=card><table><tr><th>User</th><th>Balance</th><th>Top-up</th><th></th></tr>
    <?php foreach ($pdo->query('SELECT * FROM users ORDER BY id')->fetchAll() as $u) { ?>
      <tr style="<?= $u['active'] ? '' : 'opacity:.4' ?>"><td><?= h($u['username']) ?></td><td>$<?= h($u['balance']) ?></td>
      <td><form method=post><?= csrf() ?><input type=hidden name=a value=topup><input type=hidden name=id value=<?= $u['id'] ?>><input name=amount size=6 placeholder="+/- amount"><button>Add</button></form></td>
      <td><form method=post style="display:inline"><?= csrf() ?><input type=hidden name=id value=<?= $u['id'] ?>><button name=a value=regen_key>New API key</button><button name=a value=user_toggle><?= $u['active'] ? 'Disable' : 'Enable' ?></button></form></td></tr>
    <?php } ?></table></div>
<?php } elseif ($p === 'orders') { ?>
    <div class=card><table><tr><th>#</th><th>User</th><th>Product</th><th>Qty</th><th>Sell</th><th>Cost</th><th>Status</th><th>Info</th></tr>
    <?php foreach ($pdo->query('SELECT o.*,u.username,p.name,p.variant FROM orders o JOIN users u ON u.id=o.user_id JOIN products p ON p.id=o.product_id ORDER BY o.id DESC LIMIT 100')->fetchAll() as $o) { ?>
      <tr><td><?= $o['id'] ?></td><td><?= h($o['username']) ?></td><td><?= h($o['name'] . ' ' . $o['variant']) ?></td><td><?= $o['qty'] ?></td><td>$<?= h($o['total_sell']) ?></td><td><?= $o['total_cost'] === null ? '-' : '$' . h($o['total_cost']) ?></td>
      <td><b><?= h($o['status']) ?></b></td><td style="white-space:normal">
      <?php if ($o['status'] === 'review') { ?><small><?= h($o['error']) ?></small><br><small style="word-break:break-all"><?= h(substr((string)$o['raw_response'], 0, 300)) ?></small>
        <form method=post><?= csrf() ?><input type=hidden name=id value=<?= $o['id'] ?>><textarea name=keys placeholder="paste keys, one per line" rows=2></textarea>
        <button name=a value=order_keys>Complete</button> <button name=a value=order_refund onclick="return confirm('Refund this order?')">Refund</button></form>
      <?php } else echo h($o['error']); ?></td></tr>
    <?php } ?></table></div>
<?php } ?></main></body></html>
