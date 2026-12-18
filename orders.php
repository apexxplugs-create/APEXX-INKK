<?php
/** Place an order: charge reseller wallet atomically -> call supplier -> refund on definite failure. */
function place_order(array $user, int $productId, int $qty, ?string $clientRef): array {
    $pdo = db();
    $qty = max(1, min(100, $qty));

    if ($clientRef !== null && $clientRef !== '') {           // idempotency: same client_ref returns the same order
        $q = $pdo->prepare('SELECT * FROM orders WHERE user_id=? AND client_ref=?'); $q->execute([$user['id'], $clientRef]);
        if ($o = $q->fetch()) return order_response($o, (float)$pdo->query('SELECT balance FROM users WHERE id=' . (int)$user['id'])->fetchColumn());
    } else $clientRef = null;

    $q = $pdo->prepare('SELECT p.*, s.markup_percent, s.active AS s_active, s.id AS sid FROM products p JOIN suppliers s ON s.id=p.supplier_id WHERE p.id=?');
    $q->execute([$productId]); $p = $q->fetch();
    if (!$p || !$p['active'] || !$p['s_active']) return ['http' => 404, 'success' => false, 'code' => 'NOT_FOUND', 'error' => 'Product not available'];
    if ($p['stock'] !== null && (int)$p['stock'] < $qty) return ['http' => 409, 'success' => false, 'code' => 'OUT_OF_STOCK', 'error' => 'Not enough stock'];

    $unit = sell_price((float)$p['cost'], $p['markup_percent']);
    $total = round($unit * $qty, 2);

    $pdo->beginTransaction();
    $d = $pdo->prepare('UPDATE users SET balance=balance-? WHERE id=? AND balance>=?');
    $d->execute([$total, $user['id'], $total]);
    if ($d->rowCount() !== 1) { $pdo->rollBack(); return ['http' => 402, 'success' => false, 'code' => 'INSUFFICIENT_BALANCE', 'error' => 'Insufficient balance']; }
    $pdo->prepare('INSERT INTO orders (user_id,product_id,supplier_id,qty,unit_sell,total_sell,status,client_ref) VALUES (?,?,?,?,?,?,?,?)')
        ->execute([$user['id'], $productId, $p['sid'], $qty, $unit, $total, 'pending', $clientRef]);
    $oid = (int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO wallet_tx (user_id,type,amount,order_id,note) VALUES (?, 'debit', ?, ?, 'Order')")->execute([$user['id'], -$total, $oid]);
    $pdo->commit();

    $sup = $pdo->prepare('SELECT * FROM suppliers WHERE id=?'); $sup->execute([$p['sid']]);
    try { $res = connector_for($sup->fetch())->generate($p['ext_id'], $qty, 'hub-' . $oid); }
    catch (Throwable $e) { $res = ['ok' => false, 'review' => false, 'keys' => [], 'cost' => null, 'error' => $e->getMessage(), 'raw' => '']; }

    if ($res['ok']) {
        $cost = $res['cost'] ?? round((float)$p['cost'] * $qty, 4);
        $pdo->prepare("UPDATE orders SET status='done', keys_json=?, total_cost=?, raw_response=? WHERE id=?")
            ->execute([json_encode($res['keys']), $cost, substr($res['raw'], 0, 60000), $oid]);
        if ($p['stock'] !== null) $pdo->prepare('UPDATE products SET stock=GREATEST(stock-?,0) WHERE id=?')->execute([$qty, $productId]);
    } elseif ($res['review']) {   // unclear outcome: keep the charge, admin checks manually (no double-spend risk)
        $pdo->prepare("UPDATE orders SET status='review', error=?, raw_response=? WHERE id=?")->execute([$res['error'], substr($res['raw'], 0, 60000), $oid]);
    } else {                      // definite failure: refund
        $pdo->beginTransaction();
        $pdo->prepare('UPDATE users SET balance=balance+? WHERE id=?')->execute([$total, $user['id']]);
        $pdo->prepare("INSERT INTO wallet_tx (user_id,type,amount,order_id,note) VALUES (?, 'refund', ?, ?, 'Order failed')")->execute([$user['id'], $total, $oid]);
        $pdo->prepare("UPDATE orders SET status='failed', error=?, raw_response=? WHERE id=?")->execute([$res['error'], substr($res['raw'], 0, 60000), $oid]);
        $pdo->commit();
    }
    $o = $pdo->query('SELECT * FROM orders WHERE id=' . $oid)->fetch();
    return order_response($o, (float)$pdo->query('SELECT balance FROM users WHERE id=' . (int)$user['id'])->fetchColumn());
}

function order_response(array $o, float $balance): array {
    $base = ['order_id' => (int)$o['id'], 'status' => $o['status'], 'quantity' => (int)$o['qty'], 'total_cost' => number_format((float)$o['total_sell'], 2, '.', ''), 'new_balance' => number_format($balance, 2, '.', ''), 'currency' => cfg('currency', 'USD')];
    if ($o['status'] === 'done') return ['http' => 200, 'success' => true, 'keys' => json_decode($o['keys_json'], true)] + $base;
    if ($o['status'] === 'review') return ['http' => 202, 'success' => false, 'code' => 'PENDING_REVIEW', 'error' => 'Order is being verified. Check /history later or contact support.'] + $base;
    if ($o['status'] === 'pending') return ['http' => 202, 'success' => false, 'code' => 'PROCESSING', 'error' => 'Order is processing'] + $base;
    return ['http' => 502, 'success' => false, 'code' => 'SUPPLIER_FAILED', 'error' => 'Could not fulfil order, amount refunded'] + $base;
}
