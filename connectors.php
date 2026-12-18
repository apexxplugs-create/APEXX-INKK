<?php
/**
 * One class per supplier API. To add a new API: extend Connector, implement
 * fetchProducts / generate / balance, and register it in connector_for().
 */
abstract class Connector {
    protected array $s;
    public function __construct(array $supplier) { $this->s = $supplier; }

    protected function http(string $method, string $path, array $headers, $body = null, bool $json = false): array {
        $ch = curl_init(rtrim($this->s['base_url'], '/') . $path);
        $headers[] = 'Accept: application/json';
        $headers[] = 'User-Agent: ResellerHub/1.0';
        $opts = [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 40, CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true, CURLOPT_CUSTOMREQUEST => $method,
        ];
        if ($body !== null) {
            if ($json) { $headers[] = 'Content-Type: application/json'; $opts[CURLOPT_POSTFIELDS] = json_encode($body); }
            else $opts[CURLOPT_POSTFIELDS] = http_build_query($body);
        }
        $opts[CURLOPT_HTTPHEADER] = $headers;
        curl_setopt_array($ch, $opts);
        $raw = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch); curl_close($ch);
        return ['http' => $code, 'raw' => (string)$raw, 'data' => json_decode((string)$raw, true), 'err' => $err];
    }

    /** Pull key strings out of whatever shape the supplier returns. */
    protected function extractKeys($d): array {
        if (!is_array($d)) return [];
        foreach (['keys', 'key', 'licenses', 'license', 'data'] as $f) {
            if (!isset($d[$f])) continue;
            $v = $d[$f];
            if (is_string($v) && $v !== '') return [$v];
            if ($f === 'data' && is_array($v) && $v !== array_values($v)) { $n = $this->extractKeys($v); if ($n) return $n; }
            if (is_array($v)) {
                $out = [];
                foreach ($v as $item) {
                    if (is_string($item)) $out[] = $item;
                    elseif (is_array($item)) { foreach (['key', 'license', 'value'] as $kk) if (!empty($item[$kk]) && is_string($item[$kk])) { $out[] = $item[$kk]; break; } }
                }
                if ($out) return $out;
            }
        }
        return [];
    }

    /** Standard result: ok=true+keys / ok=false (definitely failed, safe to refund) / review=true (unclear). */
    protected function result(array $r, array $keys, ?float $cost): array {
        $d = $r['data'];
        $failed = $r['err'] !== '' || !is_array($d) || ($d['success'] ?? true) === false || ($d['ok'] ?? true) === false || !empty($d['error']) || $r['http'] >= 400;
        if ($failed && !$keys) {
            // Cloudflare may wrap origin errors as 200 with success:false — treated as failed above.
            $netUnknown = ($r['err'] !== '' && strpos($r['err'], 'timed out') !== false); // can't know if supplier processed it
            $e = is_array($d) ? ($d['error'] ?? $d['message'] ?? 'Supplier error') : 'Invalid response from supplier';
            if (is_array($e)) $e = $e['message'] ?? json_encode($e);
            $msg = $r['err'] ?: (string)$e;
            return ['ok' => false, 'review' => $netUnknown, 'keys' => [], 'cost' => null, 'error' => substr($msg, 0, 250), 'raw' => $r['raw']];
        }
        if (!$keys) return ['ok' => false, 'review' => true, 'keys' => [], 'cost' => $cost, 'error' => 'Supplier OK but no keys parsed - check raw response', 'raw' => $r['raw']];
        return ['ok' => true, 'review' => false, 'keys' => $keys, 'cost' => $cost, 'error' => null, 'raw' => $r['raw']];
    }

    /** @return array[] each: ext_id, name, variant, cost, stock|null */
    abstract public function fetchProducts(): array;
    abstract public function generate(string $extId, int $qty, string $ref = ''): array;
    abstract public function balance(): ?float;
}

/** resellerpanelpro-style: X-API-Token header, /products.php, /generate_key.php (form-encoded) */
class RppConnector extends Connector {
    private function h(): array { return ['X-API-Token: ' . $this->s['token']]; }
    public function fetchProducts(): array {
        $r = $this->http('GET', '/products.php', $this->h());
        if (!is_array($r['data']) || empty($r['data']['products'])) throw new RuntimeException('products: ' . ($r['err'] ?: substr($r['raw'], 0, 150)));
        $out = [];
        foreach ($r['data']['products'] as $p) {
            $out[] = ['ext_id' => (string)$p['variant_id'], 'name' => (string)($p['product_name'] ?? ''), 'variant' => (string)($p['variant_name'] ?? ''),
                      'cost' => (float)($p['price'] ?? 0), 'stock' => isset($p['in_stock']) ? (int)$p['in_stock'] : null];
        }
        return $out;
    }
    public function generate(string $extId, int $qty, string $ref = ''): array {
        $r = $this->http('POST', '/generate_key.php', $this->h(), ['variant_id' => (int)$extId, 'quantity' => $qty]);
        $cost = isset($r['data']['total_cost']) ? (float)$r['data']['total_cost'] : null;
        return $this->result($r, $this->extractKeys($r['data']), $cost);
    }
    public function balance(): ?float {
        $r = $this->http('GET', '/balance.php', $this->h());
        return isset($r['data']['balance']) ? (float)$r['data']['balance'] : null;
    }
}

/** licencedashboard-style: Bearer token, /api/v1/catalog, /api/v1/generate (JSON). ext_id = "product_id|days" */
class LdashConnector extends Connector {
    private function h(): array { return ['Authorization: Bearer ' . $this->s['token']]; }
    public function fetchProducts(): array {
        $r = $this->http('GET', '/api/v1/catalog', $this->h());
        $d = $r['data'];
        if (!is_array($d)) throw new RuntimeException('catalog: ' . ($r['err'] ?: substr($r['raw'], 0, 150)));
        // Catalog response shape was not in the docs - parsed defensively. Raw copy is saved on the supplier row.
        $items = $d['catalog'] ?? $d['products'] ?? $d['data'] ?? (($d === array_values($d) ? $d : []));
        $out = [];
        foreach ($items as $p) {
            if (!is_array($p)) continue;
            $id = $p['id'] ?? $p['product_id'] ?? null; if ($id === null) continue;
            $name = (string)($p['name'] ?? $p['title'] ?? "Product $id");
            $stock = isset($p['stock']) ? (int)$p['stock'] : null;
            if (!empty($p['prices']) && is_array($p['prices'])) {          // e.g. {"1":2.5,"30":15}
                foreach ($p['prices'] as $days => $price) {
                    $out[] = ['ext_id' => "$id|$days", 'name' => $name, 'variant' => "$days days", 'cost' => (float)$price, 'stock' => $stock];
                }
            } elseif (isset($p['price']) || isset($p['cost'])) {
                $days = $p['days'] ?? 30;
                $out[] = ['ext_id' => "$id|$days", 'name' => $name, 'variant' => "$days days", 'cost' => (float)($p['price'] ?? $p['cost']), 'stock' => $stock];
            }
        }
        return $out;
    }
    public function generate(string $extId, int $qty, string $ref = ''): array {
        [$pid, $days] = array_pad(explode('|', $extId, 2), 2, '30');
        $r = $this->http('POST', '/api/v1/generate', $this->h(), ['product_id' => is_numeric($pid) ? (int)$pid : $pid, 'days' => (int)$days, 'quantity' => $qty], true);
        $cost = isset($r['data']['total_cost']) ? (float)$r['data']['total_cost'] : (isset($r['data']['cost']) ? (float)$r['data']['cost'] : null);
        return $this->result($r, $this->extractKeys($r['data']), $cost);
    }
    public function balance(): ?float {
        $r = $this->http('GET', '/api/v1/balance', $this->h());
        return isset($r['data']['balance']) ? (float)$r['data']['balance'] : null;
    }
}

/** tmpanel-style: Bearer token, POST api.php {action:generate_key, plan_id, quantity}. No catalog endpoint -> add products manually. */
class TmpanelConnector extends Connector {
    public function fetchProducts(): array { return []; }   // manual catalog
    public function generate(string $extId, int $qty, string $ref = ''): array {
        $r = $this->http('POST', '/api.php', ['Authorization: Bearer ' . $this->s['token']],
            ['action' => 'generate_key', 'plan_id' => (int)$extId, 'quantity' => $qty], true);
        return $this->result($r, $this->extractKeys($r['data']), null);
    }
    public function balance(): ?float { return null; }
}


/** adminshops.com: Bearer token, POST /api/v1/generate {product_id, quantity, idempotency_key} -> {ok, data:{keys}} */
class AdminshopsConnector extends Connector {
    private function h(): array { return ['Authorization: Bearer ' . $this->s['token']]; }
    public function fetchProducts(): array {
        // Catalog endpoint is not in the docs I received: tries common paths. If all fail, add products manually.
        foreach (['/api/v1/products', '/api/v1/catalog'] as $path) {
            $r = $this->http('GET', $path, $this->h()); $d = $r['data'];
            if (!is_array($d) || ($d['ok'] ?? true) === false) continue;
            $items = $d['data']['products'] ?? $d['data'] ?? $d['products'] ?? $d['catalog'] ?? $d;
            if (!is_array($items)) continue;
            $out = [];
            foreach ($items as $p) {
                if (!is_array($p)) continue;
                $id = $p['id'] ?? $p['product_id'] ?? null; $price = $p['price'] ?? $p['cost'] ?? null;
                if ($id === null || $price === null) continue;
                $out[] = ['ext_id' => (string)$id, 'name' => (string)($p['name'] ?? $p['title'] ?? "Product $id"), 'variant' => (string)($p['variant'] ?? $p['duration'] ?? ''),
                          'cost' => (float)$price, 'stock' => isset($p['stock']) ? (int)$p['stock'] : null];
            }
            if ($out) return $out;
        }
        throw new RuntimeException('Catalog endpoint not found - add Admin Shops products manually (ext_id = product_id)');
    }
    public function generate(string $extId, int $qty, string $ref = ''): array {
        $body = ['product_id' => (int)$extId, 'quantity' => $qty];
        if ($ref !== '') $body['idempotency_key'] = $ref;
        $r = $this->http('POST', '/api/v1/generate', $this->h(), $body, true);
        $d = $r['data'];
        $cost = isset($d['data']['total_cost']) ? (float)$d['data']['total_cost'] : (isset($d['data']['cost']) ? (float)$d['data']['cost'] : null);
        return $this->result($r, $this->extractKeys($d), $cost);
    }
    public function balance(): ?float {
        $r = $this->http('GET', '/api/v1/balance', $this->h());
        $b = $r['data']['data']['balance'] ?? $r['data']['balance'] ?? null;
        return $b === null ? null : (float)$b;
    }
}

function connector_types(): array {
    return [
        'adminshops' => ['Admin Shops (Bearer, ok/data)', 'https://adminshops.com'],
        'rpp'     => ['RPP-style (X-API-Token, products.php)', 'https://whitexmodz.store/api/v1'],
        'ldash'   => ['Licence Dashboard (Bearer, /api/v1)', 'https://licencedashboard.store'],
        'tmpanel' => ['TM Panel (Bearer, api.php)', 'https://tmpanel.shop'],
    ];
}
function connector_for(array $supplier): Connector {
    switch ($supplier['type']) {
        case 'rpp': return new RppConnector($supplier);
        case 'ldash': return new LdashConnector($supplier);
        case 'tmpanel': return new TmpanelConnector($supplier);
        case 'adminshops': return new AdminshopsConnector($supplier);
    }
    throw new RuntimeException('Unknown supplier type');
}

/** Sync one supplier's catalog into products. Manual products are never touched. */
function sync_supplier(array $s): string {
    $pdo = db();
    try {
        $c = connector_for($s);
        $items = $c->fetchProducts();
        $seen = [];
        $up = $pdo->prepare("INSERT INTO products (supplier_id,ext_id,name,variant,cost,stock,source) VALUES (?,?,?,?,?,?, 'sync')
            ON DUPLICATE KEY UPDATE name=IF(source='sync',VALUES(name),name), variant=IF(source='sync',VALUES(variant),variant),
            cost=IF(source='sync',VALUES(cost),cost), stock=IF(source='sync',VALUES(stock),stock), updated_at=NOW()");
        foreach ($items as $i) { $up->execute([$s['id'], $i['ext_id'], $i['name'], $i['variant'], $i['cost'], $i['stock']]); $seen[] = $i['ext_id']; }
        if ($seen) { // synced items that disappeared upstream -> out of stock
            $in = implode(',', array_fill(0, count($seen), '?'));
            $pdo->prepare("UPDATE products SET stock=0 WHERE supplier_id=? AND source='sync' AND ext_id NOT IN ($in)")->execute(array_merge([$s['id']], $seen));
        }
        $pdo->prepare('UPDATE suppliers SET last_sync=NOW(), last_error=NULL, last_sync_raw=? WHERE id=?')->execute([substr(json_encode($items), 0, 500000), $s['id']]);
        return count($items) . ' products synced';
    } catch (Throwable $e) {
        $pdo->prepare('UPDATE suppliers SET last_error=? WHERE id=?')->execute([substr($e->getMessage(), 0, 250), $s['id']]);
        return 'ERROR: ' . $e->getMessage();
    }
}
