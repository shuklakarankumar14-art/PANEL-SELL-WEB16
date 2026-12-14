<?php
$path = rtrim(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH), '/');
if (!str_starts_with($path, '/api/') && $path !== '/dm-api') { header('Content-Type: text/html; charset=utf-8'); header('Content-Type: text/plain; charset=utf-8'); echo 'API chal rahi hai'; exit; }

header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Authorization, Content-Type');
header('Content-Type: application/json');
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') exit;

function out($data, $code = 200) { http_response_code($code); echo json_encode($data); exit; }
function fail($msg, $code = 400) { out(['success' => false, 'message' => $msg], $code); }
function http($url, $method = 'GET', $body = null, $headers = []) {
    $etag = '';
    $c = curl_init($url);
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_TIMEOUT => 25, CURLOPT_HTTPHEADER => $headers,
        CURLOPT_HEADERFUNCTION => function ($c, $h) use (&$etag) { if (stripos($h, 'etag:') === 0) $etag = trim(substr($h, 5)); return strlen($h); }]);
    if ($body !== null) curl_setopt($c, CURLOPT_POSTFIELDS, $body);
    $res = curl_exec($c);
    return ['code' => curl_getinfo($c, CURLINFO_HTTP_CODE), 'json' => json_decode((string)$res, true), 'etag' => $etag];
}
function url($p) { return rtrim(getenv('DB_URL') ?: 'https://junaid-bot-aaeb1-default-rtdb.firebaseio.com', '/') . '/' . str_replace('%2F', '/', rawurlencode($p)) . '.json?auth=' . getenv('FB_SECRET'); }
function db($p, $method = 'GET', $data = null) {
    $r = http(url($p), $method, $data === null ? null : json_encode($data));
    if ($r['code'] !== 200) fail('Database error ' . $r['code'], 500);
    return $r['json'];
}
function addBalance($uid, $amount) {
    for ($i = 0; $i < 5; $i++) {
        $r = http(url("users/$uid/balance"), 'GET', null, ['X-Firebase-ETag: true']);
        if ($r['code'] !== 200) break;
        $next = round((float)$r['json'] + $amount, 2);
        if ($next < 0) return false;
        if (http(url("users/$uid/balance"), 'PUT', json_encode($next), ['if-match: ' . $r['etag']])['code'] === 200) return true;
    }
    fail('Balance update nahi hua, dobara try karo', 503);
}

$sup = db('supplier_settings') ?: [];
$supUrl = trim((string)($sup['url'] ?? ''));
if ($supUrl !== '' && !preg_match('#^https?://#i', $supUrl)) $supUrl = "https://$supUrl";
$supOn = !empty($sup['enabled']) && $supUrl !== '' && !str_ends_with(rtrim($supUrl, '/'), '/dm-api');
function supplier($fields) { global $supUrl, $sup; return http($supUrl, 'POST', http_build_query(['api_key' => $sup['apiKey'] ?? ''] + $fields), ['x-master-key: ' . ($sup['masterKey'] ?? '')]); }

// Admin app ka "connection check": sirf ADMIN_EMAIL wala Firebase login
if ($path === '/api/admin/test') {
    $token = (json_decode(file_get_contents('php://input'), true) ?: [])['idToken'] ?? '';
    $who = http('https://identitytoolkit.googleapis.com/v1/accounts:lookup?key=AIzaSyCr_PXya9KqdggzjE_hgWkb_ZDls-oYIHk', 'POST', json_encode(['idToken' => $token]), ['Content-Type: application/json']);
    $mail = strtolower((string)($who['json']['users'][0]['email'] ?? ''));
    if (!getenv('ADMIN_EMAIL') || $mail !== strtolower(getenv('ADMIN_EMAIL'))) fail('Sirf admin (Render me ADMIN_EMAIL check karo)', 403);
    if (!$supOn) fail('Supplier OFF hai ya URL khali/galat hai');
    $r = supplier(['action' => 'balance']);
    out(['success' => $r['code'] > 0, 'message' => $r['code'] ? "Server mila. HTTP {$r['code']}, jawab: " . substr(strip_tags(json_encode($r['json'])), 0, 200) : 'Supplier server connect nahi hua']);
}

$legacy = $path === '/dm-api';
$in = $_POST ?: (json_decode(file_get_contents('php://input'), true) ?: []);
$auth = $_SERVER['HTTP_AUTHORIZATION'] ?? (function_exists('getallheaders') ? (getallheaders()['Authorization'] ?? '') : '');
$key = $legacy ? (string)($in['api_key'] ?? '') : trim(preg_replace('/^Bearer\s+/i', '', $auth));
if (strlen($key) < 16) fail('API key nahi di', 401);
$uid = null;
foreach (db('users') ?: [] as $id => $u) if (hash_equals((string)($u['apiKey'] ?? ''), $key)) { $uid = $id; $user = $u; break; }
if (!$uid) fail('Galat API key', 401);
if (!empty($user['banned']) || in_array($user['status'] ?? '', ['Banned', 'OFF'])) fail('Account band hai', 403);
$reseller = ($user['role'] ?? '') === 'Reseller';
if (!$legacy) {
    if (!empty($user['apiDisabled'])) fail('Aapki API admin ne band ki hai', 403);
    if (!$reseller) fail('API sirf reseller ke liye hai', 403);
}
$action = $legacy ? ($in['action'] ?? '') : basename($path);
if ($action === 'balance') out(['success' => true, 'balance' => (float)($user['balance'] ?? 0)]);

$products = db('store_products') ?: [];
$catalog = []; $plans = [];
foreach (db('store_management') ?: [] as $slug => $list) {
    $pid = (string)($products[$slug]['supplierPid'] ?? '');
    $item = ['slug' => $slug, 'product_id' => $pid, 'name' => $products[$slug]['name'] ?? $slug, 'plans' => []];
    foreach ($list as $planId => $p) {
        $price = (float)($reseller && isset($p['resellerPrice']) ? $p['resellerPrice'] : ($p['priceRate'] ?? 0));
        $row = ['plan_id' => (string)$planId, 'duration' => $p['daysPlan'] ?? '', 'price' => $price];
        $item['plans'][] = $row;
        $plans[] = $row + ['product_id' => $pid, 'name' => $item['name'], 'slug' => $slug];
    }
    $catalog[] = $item;
}
if ($action === 'catalog') out(['success' => true, 'products' => $catalog]);
if ($action !== ($legacy ? 'buy' : 'generate')) fail('Endpoint nahi mila', 404);
if ($_SERVER['REQUEST_METHOD'] !== 'POST') fail('POST use karo', 405);

$plan = null;
foreach ($plans as $p) {
    if ($legacy ? ($p['product_id'] === (string)($in['product_id'] ?? '') && $p['duration'] === ($in['duration'] ?? '')) : $p['plan_id'] === (string)($in['plan_id'] ?? '')) { $plan = $p; break; }
}
$qty = filter_var($in['quantity'] ?? 1, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 20]]);
if (!$plan || $plan['price'] <= 0 || !$qty) fail('plan_id ya quantity galat');

// Same idempotency_key dobara aaye to dobara paise nahi katenge
$order = null;
if (!$legacy) {
    $idem = (string)($in['idempotency_key'] ?? '');
    if (!preg_match('/^[A-Za-z0-9_-]{4,64}$/', $idem)) fail('idempotency_key chahiye (4-64 letters/numbers)');
    $order = "api_orders/$uid/$idem";
    $claim = http(url($order), 'PUT', json_encode(['success' => false, 'message' => 'Order process ho raha hai']), ['if-match: null_etag']);
    if ($claim['code'] === 412) out(db($order), 200);
    if ($claim['code'] !== 200) fail('Database error', 500);
}
function finish($data, $code = 200) { global $order; if ($order) db($order, 'PUT', $data); out($data, $code); }

if (!addBalance($uid, -round($plan['price'] * $qty, 2))) finish(['success' => false, 'message' => 'Balance kam hai'], 402);
$keys = []; $why = 'Stock khatam hai';
if ($plan['product_id'] !== '' && $supOn) {
    $r = supplier(['action' => 'buy', 'product_id' => $plan['product_id'], 'duration' => $plan['duration'], 'quantity' => $qty]);
    $j = is_array($r['json']) ? $r['json'] : [];
    $keys = array_slice(array_values(array_filter((array)($j['keys'] ?? $j['key'] ?? []))), 0, $qty);
    $why = (string)($j['message'] ?? $j['error'] ?? "Supplier se key nahi mili (HTTP {$r['code']})");
} else {
    $dir = "key_stock/{$plan['slug']}/{$plan['plan_id']}";
    foreach (db($dir) ?: [] as $id => $x) {
        if (count($keys) >= $qty) break;
        $r = http(url("$dir/$id"), 'GET', null, ['X-Firebase-ETag: true']);
        if ($r['json'] !== null && http(url("$dir/$id"), 'DELETE', null, ['if-match: ' . $r['etag']])['code'] === 200) $keys[] = is_array($r['json']) ? ($r['json']['key'] ?? '') : $r['json'];
    }
}
if (count($keys) < $qty) addBalance($uid, round($plan['price'] * ($qty - count($keys)), 2));
if (!$keys) {
    db('error_logs', 'POST', ['page' => 'api', 'where' => 'supplier', 'msg' => substr($why, 0, 300), 'user' => $uid, 'at' => time() * 1000]);
    finish(['success' => false, 'message' => "$why | paise wapas"], 502);
}
foreach ($keys as $k) db("users/$uid/generatedKeys", 'POST', ['product' => $plan['name'], 'duration' => $plan['duration'], 'qty' => 1, 'keyCode' => (string)$k, 'timestamp' => gmdate('c'), 'source' => 'stock', 'supplier' => true, 'price' => $plan['price']]);
db("users/$uid/transactions", 'POST', ['type' => 'Generation', 'amount' => round($plan['price'] * count($keys), 2), 'description' => 'Generated ' . count($keys) . " Key for {$plan['name']}", 'date' => date('d/m/Y, H:i:s')]);
finish(['success' => true, 'keys' => $keys]);
