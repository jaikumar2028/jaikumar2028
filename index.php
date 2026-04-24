<?php
/**
 * AliBridge Pro - Shopify Import Bridge
 * File: import.php
 *
 * Receives scraped product data from the AliBridge Pro Chrome Extension
 * and creates the product inside a Shopify store via the Admin REST API.
 *
 * Requirements: PHP 7.4+ with cURL extension.
 * Host over HTTPS in production.
 */

// ========== CORS (must be first, before any output) ==========
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, GET, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Accept, Authorization, X-Requested-With');
header('Access-Control-Max-Age: 86400');
header('Content-Type: application/json; charset=utf-8');

// Preflight
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

// Health check (so the extension's "Test Connection" works)
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    echo json_encode([
        'success' => true,
        'service' => 'AliBridge Pro Import Bridge',
        'version' => '1.0.0',
        'php'     => PHP_VERSION,
        'time'    => gmdate('c')
    ]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Method not allowed']);
    exit;
}

// ========== Helpers ==========
function json_fail($msg, $code = 400, $extra = []) {
    http_response_code($code);
    echo json_encode(array_merge(['success' => false, 'error' => $msg], $extra));
    exit;
}

function clean_price($raw) {
    if ($raw === null || $raw === '') return null;
    // Keep only digits, dot, comma, minus; take the first number.
    if (preg_match('/([\d]+[.,]?[\d]*)/', str_replace(',', '.', (string)$raw), $m)) {
        $n = (float) str_replace(',', '.', $m[1]);
        return number_format($n, 2, '.', '');
    }
    return null;
}

function normalize_shop_domain($domain) {
    $d = strtolower(trim((string)$domain));
    $d = preg_replace('#^https?://#', '', $d);
    $d = rtrim($d, '/');
    return $d;
}

function shopify_request($shop, $token, $path, $method = 'GET', $payload = null) {
    $url = "https://{$shop}{$path}";
    $ch  = curl_init($url);

    $headers = [
        'X-Shopify-Access-Token: ' . $token,
        'Content-Type: application/json',
        'Accept: application/json'
    ];

    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST  => $method,
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_TIMEOUT        => 45,
        CURLOPT_CONNECTTIMEOUT => 15,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_FOLLOWLOCATION => true,
    ]);
    if ($payload !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
    }

    $body   = curl_exec($ch);
    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err    = curl_error($ch);
    curl_close($ch);

    return ['status' => $status, 'body' => $body, 'error' => $err];
}

// ========== Parse input ==========
$raw   = file_get_contents('php://input');
$input = json_decode($raw, true);

if (!is_array($input)) {
    json_fail('Invalid JSON payload');
}

$shop  = normalize_shop_domain($input['shopify_url']   ?? '');
$token = trim((string)($input['shopify_token'] ?? ''));
$p     = $input['product'] ?? null;

if ($shop === '' || $token === '') {
    json_fail('Missing shopify_url or shopify_token');
}
if (!preg_match('/^[a-z0-9][a-z0-9\-]*\.myshopify\.com$/i', $shop)) {
    json_fail('Invalid Shopify domain (expected *.myshopify.com)');
}
if (!is_array($p) || empty($p['title'])) {
    json_fail('Missing product data or title');
}

// ========== Build Shopify product payload ==========
$title       = trim((string)$p['title']);
$price       = clean_price($p['price'] ?? null);
$description = (string)($p['description'] ?? '');
$sourceUrl   = (string)($p['url'] ?? '');
$images      = isset($p['images']) && is_array($p['images']) ? array_values(array_filter($p['images'])) : [];
$variantsIn  = isset($p['variants']) && is_array($p['variants']) ? $p['variants'] : [];

// Shopify allows max 3 option sets per product
$variantsIn = array_slice($variantsIn, 0, 3);

// Build body_html (preserve line breaks + add source link)
$bodyHtml  = '<div class="alibridge-description">';
$bodyHtml .= nl2br(htmlspecialchars($description, ENT_QUOTES, 'UTF-8'));
$bodyHtml .= '</div>';
if ($sourceUrl !== '') {
    $bodyHtml .= '<p style="font-size:11px;color:#888;margin-top:12px;">Imported via AliBridge Pro</p>';
}

// Build options + variants matrix
$options  = [];
$variants = [];

if (!empty($variantsIn)) {
    foreach ($variantsIn as $i => $v) {
        $options[] = [
            'name'     => substr((string)($v['name'] ?? ('Option ' . ($i + 1))), 0, 255),
            'position' => $i + 1,
            'values'   => array_values(array_slice(array_filter(array_map('strval', $v['options'] ?? [])), 0, 100)),
        ];
    }

    // Cartesian product of option values -> variants
    $lists = array_map(fn($o) => $o['values'], $options);
    $combos = [[]];
    foreach ($lists as $list) {
        $new = [];
        foreach ($combos as $c) {
            foreach ($list as $val) {
                $new[] = array_merge($c, [$val]);
            }
        }
        $combos = $new;
    }
    // Shopify hard cap: 100 variants per product
    $combos = array_slice($combos, 0, 100);

    foreach ($combos as $combo) {
        $variant = [
            'price'                => $price ?? '0.00',
            'inventory_management' => null,
            'requires_shipping'    => true,
            'taxable'              => true,
        ];
        foreach ($combo as $idx => $val) {
            $variant['option' . ($idx + 1)] = $val;
        }
        $variants[] = $variant;
    }
} else {
    $variants[] = [
        'price'                => $price ?? '0.00',
        'inventory_management' => null,
        'requires_shipping'    => true,
        'taxable'              => true,
    ];
}

$shopifyImages = [];
foreach ($images as $src) {
    if (filter_var($src, FILTER_VALIDATE_URL)) {
        $shopifyImages[] = ['src' => $src];
    }
}

$productPayload = [
    'product' => [
        'title'     => substr($title, 0, 255),
        'body_html' => $bodyHtml,
        'vendor'    => 'AliBridge Pro',
        'product_type' => 'Imported',
        'tags'      => 'alibridge,imported,' . ($p['source'] ?? 'source'),
        'status'    => 'draft',
        'variants'  => $variants,
    ]
];

if (!empty($options)) {
    $productPayload['product']['options'] = $options;
}
if (!empty($shopifyImages)) {
    $productPayload['product']['images'] = $shopifyImages;
}

// ========== Send to Shopify ==========
$resp = shopify_request(
    $shop,
    $token,
    '/admin/api/2024-04/products.json',
    'POST',
    $productPayload
);

if ($resp['error']) {
    json_fail('cURL error: ' . $resp['error'], 502);
}

$parsed = json_decode($resp['body'], true);

if ($resp['status'] >= 200 && $resp['status'] < 300 && isset($parsed['product']['id'])) {
    $prod = $parsed['product'];
    echo json_encode([
        'success'      => true,
        'message'      => 'Product created successfully',
        'product_id'   => $prod['id'],
        'admin_url'    => "https://{$shop}/admin/products/{$prod['id']}",
        'handle'       => $prod['handle'] ?? null,
        'variants'     => isset($prod['variants']) ? count($prod['variants']) : 0,
        'images'       => isset($prod['images'])   ? count($prod['images'])   : 0,
    ]);
    exit;
}

// Failure path - bubble up Shopify error
json_fail(
    'Shopify API error',
    $resp['status'] ?: 500,
    [
        'shopify_status' => $resp['status'],
        'shopify_body'   => $parsed ?: $resp['body']
    ]
);
