<?php
declare(strict_types=1);

/**
 * PHP 7.4 JSON API endpoint for GSTIN Legal Name lookup.
 * Supports:
 *   GET  api.php?action=health
 *   GET  api.php?gstin=24AAXFT8617P1Z2
 *   POST api.php  with JSON {"gstin": "24AAXFT8617P1Z2", "headless": true}
 */

@set_time_limit(90);

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');

if (isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

require_once __DIR__ . '/scraper.php';

/**
 * @param int $statusCode
 * @param array $data
 * @return void
 */
function send_json($statusCode, array $data)
{
    http_response_code($statusCode);
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

$method = isset($_SERVER['REQUEST_METHOD']) ? strtoupper($_SERVER['REQUEST_METHOD']) : 'GET';
$action = isset($_GET['action']) ? trim((string) $_GET['action']) : '';

if ($method === 'GET' && $action === 'health') {
    send_json(200, array('status' => 'ok', 'php_version' => PHP_VERSION));
}

$gstin = '';
$headless = null;

if ($method === 'POST') {
    $rawBody = file_get_contents('php://input');
    $decoded = is_string($rawBody) && trim($rawBody) !== '' ? json_decode($rawBody, true) : null;

    if (is_array($decoded)) {
        $gstin = isset($decoded['gstin']) ? (string) $decoded['gstin'] : '';
        if (array_key_exists('headless', $decoded) && $decoded['headless'] !== null) {
            $headless = (bool) $decoded['headless'];
        }
    } elseif (isset($_POST['gstin'])) {
        $gstin = (string) $_POST['gstin'];
        if (isset($_POST['headless'])) {
            $headless = filter_var($_POST['headless'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        }
    }
} elseif ($method === 'GET') {
    $gstin = isset($_GET['gstin']) ? (string) $_GET['gstin'] : '';
    if (isset($_GET['headless']) && $_GET['headless'] !== '') {
        $headless = filter_var($_GET['headless'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
    }
} else {
    send_json(405, array('detail' => 'Method not allowed. Use GET or POST.'));
}

if (trim($gstin) === '') {
    send_json(400, array('detail' => 'GSTIN cannot be empty.'));
}

try {
    $result = lookup_gstin($gstin, $headless);
    send_json(200, $result);
} catch (InvalidArgumentException $e) {
    send_json(400, array('detail' => $e->getMessage()));
} catch (Throwable $e) {
    send_json(502, array('detail' => 'Failed to scrape GSTZen: ' . $e->getMessage()));
}
