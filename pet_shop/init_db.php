<?php
/**
 * Idempotent Cloudflare D1 database initializer (CLI or secret-protected HTTP).
 */
require_once(__DIR__ . '/initialize.php');
require_once(__DIR__ . '/classes/D1Client.php');

$isCli = (PHP_SAPI === 'cli');
if (!$isCli) {
    header('Content-Type: application/json; charset=utf-8');
    $expectedSecret = trim((string)D1_API_SECRET);
    if ($expectedSecret === '') {
        http_response_code(403);
        echo json_encode([
            'ok' => false,
            'error' => 'HTTP initialization requires D1_API_SECRET to be configured, or run via CLI: php init_db.php',
        ]);
        exit;
    }
    $authHeader = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
    $bearer = '';
    if (preg_match('/Bearer\s+(.+)/i', $authHeader, $m)) {
        $bearer = trim($m[1]);
    }
    $provided = $_SERVER['HTTP_X_API_SECRET'] ?? ($_GET['secret'] ?? $bearer);
    if (!hash_equals($expectedSecret, (string)$provided)) {
        http_response_code(401);
        echo json_encode(['ok' => false, 'error' => 'Unauthorized']);
        exit;
    }
}

$client = new D1Client([
    'account_id' => CLOUDFLARE_ACCOUNT_ID,
    'api_token' => CLOUDFLARE_API_TOKEN,
    'database_id' => D1_DATABASE_ID,
    'api_url' => D1_API_URL,
    'api_secret' => D1_API_SECRET,
]);

if (!$client->isConfigured()) {
    if (!$isCli) {
        http_response_code(500);
    }
    echo json_encode([
        'ok' => false,
        'error' => 'Cloudflare D1 credentials are not configured.',
    ], JSON_PRETTY_PRINT) . PHP_EOL;
    exit(1);
}

$result = D1Initializer::runSqlFile($client);
if (!$result['ok'] && !$isCli) {
    http_response_code(500);
}
echo json_encode($result, JSON_PRETTY_PRINT) . PHP_EOL;
exit($result['ok'] ? 0 : 1);
