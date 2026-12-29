<?php
declare(strict_types=1);

/**
 * Pure PHP 7.4 HTTP scraper for GSTZen Public GSTIN Validator.
 * Works on shared Linux hosting (no Chrome/Chromium, no exec/shell_exec/proc_open required).
 */

define('GSTZEN_URL', 'https://my.gstzen.in/p/gstin-validator/home/free/');
define('GSTZEN_VALIDATE_API', 'https://my.gstzen.in/api/v1/publicutil/gstin-validator/validate');

/**
 * Validate a single 15-character Indian GSTIN format and Mod-36 checksum.
 * Returns null if valid, or a human-readable error message if invalid.
 *
 * @param string $gstin
 * @return string|null
 */
function validate_gstin_format($gstin)
{
    $len = strlen($gstin);
    if ($len !== 15) {
        return 'A GSTIN is 15 characters. This one has ' . $len . '.';
    }

    if (!preg_match('/^[0-9]{2}[A-Z]{5}[0-9]{4}[A-Z]{1}[1-9A-Z]{1}Z[0-9A-Z]{1}$/', $gstin)) {
        return 'Invalid GSTIN format. Expected 15-character PAN-based GSTIN.';
    }

    $alphabet = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZ';
    $sum = 0;
    for ($i = 0; $i < 14; $i++) {
        $val = strpos($alphabet, $gstin[$i]);
        if ($val === false) {
            return 'Invalid character in GSTIN.';
        }
        $factor = ($i % 2 === 0) ? 1 : 2;
        $product = $val * $factor;
        $sum += (int) floor($product / 36) + ($product % 36);
    }

    $expectedCode = (36 - ($sum % 36)) % 36;
    $expectedChar = $alphabet[$expectedCode];
    $actualChar = $gstin[14];

    if ($expectedChar !== $actualChar) {
        return 'The check digit should be ' . $expectedChar . ', not ' . $actualChar . '.';
    }

    return null;
}

/**
 * Parse individual tokens from user input.
 *
 * @param string $rawInput
 * @return array
 */
function parse_gstin_tokens($rawInput)
{
    $parts = preg_split('/[\s,;]+/', strtoupper(trim($rawInput)));
    if (!is_array($parts)) {
        return array();
    }
    $unique = array();
    foreach ($parts as $part) {
        $t = trim($part);
        if ($t !== '' && !in_array($t, $unique, true)) {
            $unique[] = $t;
        }
    }
    return $unique;
}

/**
 * Perform an HTTP request using cURL (preferred) or PHP stream context fallback.
 *
 * @param string $url
 * @param string $method
 * @param array $headers
 * @param string|null $body
 * @return array
 */
function http_request_gstzen($url, $method = 'GET', array $headers = array(), $body = null)
{
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_HEADER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 20);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
        curl_setopt($ch, CURLOPT_USERAGENT, 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36');

        if (DIRECTORY_SEPARATOR === '\\' && defined('CURLOPT_SSL_OPTIONS') && defined('CURLSSLOPT_NATIVE_CA')) {
            curl_setopt($ch, CURLOPT_SSL_OPTIONS, CURLSSLOPT_NATIVE_CA);
        }

        if ($method === 'POST') {
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body !== null ? $body : '');
        }

        if (!empty($headers)) {
            curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        }

        $raw = curl_exec($ch);
        if ($raw === false) {
            $err = curl_error($ch);
            curl_close($ch);
            throw new RuntimeException('HTTP request failed: ' . $err);
        }

        $statusCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $headerSize = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        curl_close($ch);

        return array(
            'status' => $statusCode,
            'headers' => substr($raw, 0, $headerSize),
            'body' => substr($raw, $headerSize),
        );
    }

    $headerText = "User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36\r\n"
        . "Connection: close\r\n";
    if (!empty($headers)) {
        $headerText .= implode("\r\n", $headers) . "\r\n";
    }

    $opts = array(
        'http' => array(
            'method' => $method,
            'header' => $headerText,
            'timeout' => 20,
            'ignore_errors' => true,
        ),
    );
    if ($method === 'POST' && $body !== null) {
        $opts['http']['content'] = $body;
    }

    $ctx = stream_context_create($opts);
    $respBody = @file_get_contents($url, false, $ctx);
    if ($respBody === false) {
        throw new RuntimeException('HTTP request failed via PHP stream wrapper.');
    }

    $respHeaders = isset($http_response_header) && is_array($http_response_header)
        ? implode("\r\n", $http_response_header)
        : '';
    $statusCode = 200;
    if (preg_match('/^HTTP\/\S+\s+(\d{3})/m', $respHeaders, $m)) {
        $statusCode = (int) $m[1];
    }

    return array(
        'status' => $statusCode,
        'headers' => $respHeaders,
        'body' => $respBody,
    );
}

/**
 * Extract csrftoken cookie value from HTTP response headers.
 *
 * @param string $rawHeaders
 * @return string
 */
function extract_csrf_cookie($rawHeaders)
{
    if (preg_match_all('/^Set-Cookie:\s*csrftoken=([^;\r\n]+)/mi', $rawHeaders, $matches)) {
        if (!empty($matches[1])) {
            return trim((string) end($matches[1]));
        }
    }
    return '';
}

/**
 * Fetch GSTIN Legal Name from GSTZen using pure PHP HTTP requests (no browser needed).
 *
 * @param string $gstinInput
 * @param bool|null $headless Kept for API signature compatibility (unused in HTTP mode).
 * @return array
 */
function lookup_gstin($gstinInput, $headless = null)
{
    $cleaned = strtoupper(trim((string) $gstinInput));
    if ($cleaned === '') {
        throw new InvalidArgumentException('Please enter a valid GSTIN number.');
    }

    $tokens = parse_gstin_tokens($cleaned);
    if (empty($tokens)) {
        throw new InvalidArgumentException('Please enter a valid GSTIN number.');
    }

    // Fast client-side check for single invalid GSTIN (mirrors GSTZen validation message).
    if (count($tokens) === 1) {
        $formatErr = validate_gstin_format($tokens[0]);
        if ($formatErr !== null) {
            return array(
                'ok' => false,
                'gstin' => $tokens[0],
                'legal_name' => null,
                'format_check' => 'Invalid',
                'source_url' => GSTZEN_URL,
                'results' => array(),
                'error' => $formatErr,
            );
        }
    }

    // Step 1: GET GSTZen page to obtain a fresh csrftoken cookie.
    $pageResp = http_request_gstzen(GSTZEN_URL, 'GET');
    if ($pageResp['status'] < 200 || $pageResp['status'] >= 400) {
        throw new RuntimeException('GSTZen returned HTTP ' . $pageResp['status'] . ' while initializing session.');
    }

    $csrfToken = extract_csrf_cookie($pageResp['headers']);
    if ($csrfToken === '') {
        throw new RuntimeException('Failed to obtain CSRF cookie from GSTZen.');
    }

    // Step 2: POST GSTIN list to GSTZen validator endpoint.
    $postHeaders = array(
        'Content-Type: application/x-www-form-urlencoded',
        'Accept: application/json, text/plain, */*',
        'Origin: https://my.gstzen.in',
        'Referer: ' . GSTZEN_URL,
        'X-CSRFToken: ' . $csrfToken,
        'Cookie: csrftoken=' . $csrfToken,
    );
    $postBody = http_build_query(array(
        'text' => implode("\n", $tokens),
        'validator' => 'free',
    ));

    $apiResp = http_request_gstzen(GSTZEN_VALIDATE_API, 'POST', $postHeaders, $postBody);
    if ($apiResp['status'] !== 200) {
        throw new RuntimeException('GSTZen lookup returned HTTP ' . $apiResp['status'] . '.');
    }

    $json = json_decode($apiResp['body'], true);
    if (!is_array($json) || !isset($json['results']) || !is_array($json['results'])) {
        throw new RuntimeException('Unexpected response format from GSTZen.');
    }

    $scrapedRows = array();
    foreach ($json['results'] as $item) {
        if (!is_array($item)) {
            continue;
        }
        $rowGstin = isset($item['input']) ? trim((string) $item['input']) : '';
        $isValid = !empty($item['valid']);
        $legalName = isset($item['legal_name']) ? trim((string) $item['legal_name']) : '';
        if ($legalName === '' && !$isValid) {
            $legalName = 'Read on lookup';
        }
        $scrapedRows[] = array(
            'gstin' => $rowGstin,
            'legal_name' => $legalName,
            'format_check' => $isValid ? 'Valid' : 'Invalid',
        );
    }

    if (empty($scrapedRows)) {
        return array(
            'ok' => false,
            'gstin' => $cleaned,
            'legal_name' => null,
            'format_check' => 'Unknown',
            'source_url' => GSTZEN_URL,
            'results' => array(),
            'error' => 'No result rows were returned by GSTZen.',
        );
    }

    $primary = $scrapedRows[0];
    if ($primary['format_check'] !== 'Valid' && count($scrapedRows) === 1) {
        $reason = validate_gstin_format($primary['gstin']);
        return array(
            'ok' => false,
            'gstin' => $primary['gstin'],
            'legal_name' => null,
            'format_check' => 'Invalid',
            'source_url' => GSTZEN_URL,
            'results' => $scrapedRows,
            'error' => $reason !== null ? $reason : 'GSTZen rejected the entered GSTIN.',
        );
    }

    return array(
        'ok' => true,
        'gstin' => $primary['gstin'],
        'legal_name' => $primary['legal_name'],
        'format_check' => $primary['format_check'],
        'source_url' => GSTZEN_URL,
        'results' => $scrapedRows,
        'error' => null,
    );
}
