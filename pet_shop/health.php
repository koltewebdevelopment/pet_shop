<?php
/**
 * Health check endpoint for Render & monitoring.
 * Verifies PHP runtime and Cloudflare D1 connectivity without leaking secrets.
 */
header('Content-Type: application/json; charset=utf-8');

require_once(__DIR__ . '/initialize.php');
require_once(__DIR__ . '/classes/D1Client.php');

$client = new D1Client([
    'account_id' => CLOUDFLARE_ACCOUNT_ID,
    'api_token' => CLOUDFLARE_API_TOKEN,
    'database_id' => D1_DATABASE_ID,
    'api_url' => D1_API_URL,
    'api_secret' => D1_API_SECRET,
]);

$configured = $client->isConfigured();
$mode = D1_API_URL !== '' ? 'worker_api' : ($configured ? 'cloudflare_rest_api' : 'unconfigured');

if (!$configured) {
    http_response_code(503);
    echo json_encode([
        'status' => 'degraded',
        'app' => 'pet_shop',
        'd1_mode' => $mode,
        'database' => 'unconfigured',
        'message' => 'Set CLOUDFLARE_ACCOUNT_ID, CLOUDFLARE_API_TOKEN, D1_DATABASE_ID (or D1_API_URL).',
    ]);
    exit;
}

$pingOk = $client->ping();
$tables = [];
$dbError = '';

if ($pingOk) {
    $tblRes = $client->executeRaw("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%' AND name NOT LIKE '_cf_%' ORDER BY name");
    if ($tblRes['ok']) {
        foreach ($tblRes['results'] as $row) {
            if (isset($row['name'])) {
                $tables[] = $row['name'];
            }
        }
    } else {
        $dbError = $tblRes['error'];
    }
} else {
    $pingRes = $client->executeRaw('SELECT 1 AS ok');
    $dbError = $pingRes['error'];
}

if (!$pingOk) {
    http_response_code(503);
    echo json_encode([
        'status' => 'error',
        'app' => 'pet_shop',
        'd1_mode' => $mode,
        'database' => 'disconnected',
        'error' => $dbError,
    ]);
    exit;
}

echo json_encode([
    'status' => 'ok',
    'app' => 'pet_shop',
    'd1_mode' => $mode,
    'database' => 'connected',
    'tables_count' => count($tables),
    'tables' => $tables,
]);
