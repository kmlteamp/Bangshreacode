<?php
/**
 * Backend proxy LayMa.net + Cloudflare Turnstile
 * - Hỗ trợ JSON và TEXT (fallback)
 * - Debug mode: thêm ?debug=1 để test không qua Turnstile
 */

// ⚠️ BẬT HIỂN THỊ LỖI KHI DEBUG (production tắt)
if (isset($_GET['debug'])) {
    error_reporting(E_ALL);
    ini_set('display_errors', '1');
}

require_once __DIR__ . '/config.php';

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, GET, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

// Preflight
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

// ============================================================
// 🛠️ HELPERS
// ============================================================
function toSafeString($val) {
    if (is_string($val)) return $val;
    if (is_numeric($val)) return (string)$val;
    if (is_array($val)) {
        $parts = [];
        array_walk_recursive($val, function($v, $k) use (&$parts) {
            if (is_scalar($v)) $parts[] = "$k: $v";
        });
        return implode('; ', $parts) ?: json_encode($val, JSON_UNESCAPED_UNICODE);
    }
    if (is_object($val)) return json_encode($val, JSON_UNESCAPED_UNICODE);
    return (string)$val;
}

function httpGet($url) {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 20,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_HTTPHEADER     => [
            'Accept: application/json, text/plain, */*',
            'User-Agent: Mozilla/5.0 (compatible; BypassBot/1.0)'
        ]
    ]);
    $body = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err  = curl_error($ch);
    curl_close($ch);
    return ['ok' => ($err === '' && $code === 200), 'body' => $body, 'code' => $code, 'err' => $err];
}

// ============================================================
// 🛡️ VERIFY TURNSTILE
// ============================================================
function verifyTurnstile($token, $ip = null) {
    if (empty($token)) {
        return ['success' => false, 'error' => 'Thiếu mã xác minh Turnstile'];
    }

    $postData = [
        'secret'   => TURNSTILE_SECRET_KEY,
        'response' => $token
    ];
    if ($ip) $postData['remoteip'] = $ip;

    $ch = curl_init(TURNSTILE_VERIFY_URL);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => http_build_query($postData),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 10,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_HTTPHEADER     => ['Content-Type: application/x-www-form-urlencoded']
    ]);
    $resp = curl_exec($ch);
    $err  = curl_error($ch);
    curl_close($ch);

    if ($err) return ['success' => false, 'error' => 'Lỗi Cloudflare: ' . $err];

    $result = json_decode($resp, true);
    if (!is_array($result)) return ['success' => false, 'error' => 'Cloudflare trả không hợp lệ: ' . substr($resp, 0, 200)];

    if (empty($result['success'])) {
        $codes = implode(', ', $result['error-codes'] ?? ['unknown']);
        return ['success' => false, 'error' => 'Turnstile verify fail: ' . $codes];
    }
    return ['success' => true];
}

// ============================================================
// 🔗 GỌI LAYMA — JSON trước, TEXT fallback
// ============================================================
function callLayMa($originUrl, $linkBackup) {
    // BƯỚC 1: JSON
    $paramsJson = http_build_query([
        'tokenUser'     => LAYMA_API_TOKEN,
        'format'        => 'json',
        'url'           => $originUrl,
        'link_du_phong' => $linkBackup
    ], '', '&', PHP_QUERY_RFC3986);

    $respJson = httpGet(LAYMA_API_URL . '?' . $paramsJson);

    if ($respJson['ok']) {
        $decoded = json_decode($respJson['body'], true);
        if (is_array($decoded)) {
            $isSuccess = !empty($decoded['success']) || !empty($decoded['thành công']) || !empty($decoded['thanh_cong']);
            if ($isSuccess) {
                $link = trim(toSafeString($decoded['html'] ?? $decoded['link'] ?? ''));
                if ($link && filter_var($link, FILTER_VALIDATE_URL)) {
                    return ['success' => true, 'shortLink' => $link, 'mode' => 'json'];
                }
            }
        }
    }

    // BƯỚC 2: TEXT fallback
    $paramsText = http_build_query([
        'tokenUser'     => LAYMA_API_TOKEN,
        'format'        => 'text',
        'url'           => $originUrl,
        'link_du_phong' => $linkBackup
    ], '', '&', PHP_QUERY_RFC3986);

    $respText = httpGet(LAYMA_API_URL . '?' . $paramsText);

    if ($respText['ok']) {
        $body = trim($respText['body']);
        if ($body && filter_var($body, FILTER_VALIDATE_URL)) {
            return ['success' => true, 'shortLink' => $body, 'mode' => 'text'];
        }
    }

    return [
        'success' => false,
        'error'   => 'LayMa không trả link hợp lệ (JSON + TEXT đều fail)',
        'debug'   => [
            'json_body' => substr($respJson['body'] ?? '', 0, 300),
            'json_code' => $respJson['code'] ?? 0,
            'json_err'  => $respJson['err'] ?? '',
            'text_body' => substr($respText['body'] ?? '', 0, 300),
            'text_code' => $respText['code'] ?? 0
        ]
    ];
}

// ============================================================
// 🚀 MAIN
// ============================================================

// ---------- DEBUG MODE: GET ?debug=1&url=xxx ----------
if (isset($_GET['debug']) && $_GET['debug'] == '1') {
    $testUrl = $_GET['url'] ?? ORIGIN_URL;
    $result = callLayMa($testUrl, $testUrl);
    echo json_encode([
        'debug_mode' => true,
        'token_check' => [
            'layma_token' => substr(LAYMA_API_TOKEN, 0, 8) . '...',
            'turnstile_site' => TURNSTILE_SITE_KEY,
            'turnstile_secret' => substr(TURNSTILE_SECRET_KEY, 0, 8) . '...'
        ],
        'layma_result' => $result
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    exit;
}

// ---------- CHỐNG SPAM ----------
session_start();
$now = time();
if (isset($_SESSION['last_req']) && ($now - $_SESSION['last_req']) < RATE_LIMIT_SECONDS) {
    http_response_code(429);
    echo json_encode(['success' => false, 'error' => 'Vui lòng chờ ' . RATE_LIMIT_SECONDS . ' giây']);
    exit;
}

// ---------- ĐỌC INPUT ----------
$input = json_decode(file_get_contents('php://input'), true);
if (!is_array($input)) $input = [];

$originUrl      = trim($input['url']    ?? ORIGIN_URL);
$linkBackup     = trim($input['backup'] ?? LINK_BACKUP);
$turnstileToken = trim($input['cf_token'] ?? '');
$siteId         = trim($input['site_id'] ?? '');

// ---------- 1) VERIFY TURNSTILE ----------
$ip = $_SERVER['REMOTE_ADDR'] ?? null;
$verify = verifyTurnstile($turnstileToken, $ip);

if (!$verify['success']) {
    http_response_code(403);
    echo json_encode([
        'success'          => false,
        'error'            => $verify['error'],
        'turnstile_failed' => true,
        'hint'             => 'Kiểm tra: 1) Secret key đúng 2) Domain đã whitelist trong Cloudflare Turnstile 3) Token chưa hết hạn 5 phút'
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

// ---------- 2) VALIDATE site_id (vuotlink_ + 10 số) ----------
if ($siteId !== '' && !preg_match('/^vuotlink_\d{10}$/', $siteId)) {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'error'   => 'site_id không hợp lệ (phải dạng vuotlink_XXXXXXXXXX)',
        'got'     => $siteId
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

// ---------- 3) VALIDATE URL ----------
if (empty($originUrl) || !filter_var($originUrl, FILTER_VALIDATE_URL)) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'URL không hợp lệ']);
    exit;
}

// ---------- 4) LOG ----------
if ($siteId) {
    @file_put_contents(
        __DIR__ . '/sessions.log',
        sprintf("[%s] IP=%s site_id=%s\n", date('Y-m-d H:i:s'), $ip ?? '?', $siteId),
        FILE_APPEND | LOCK_EX
    );
}

// ---------- 5) GỌI LAYMA ----------
$result = callLayMa($originUrl, $linkBackup);

if (!$result['success']) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error'   => $result['error'],
        'debug'   => $result['debug'] ?? null
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

// ---------- 6) THÀNH CÔNG ----------
$_SESSION['last_req'] = $now;

echo json_encode([
    'success'   => true,
    'shortLink' => $result['shortLink'],
    'mode'      => $result['mode'],
    'originUrl' => $originUrl
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
