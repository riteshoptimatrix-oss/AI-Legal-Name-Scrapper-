<?php
declare(strict_types=1);

/**
 * Pure PHP 7.4 Playwright-equivalent scraper for GSTZen Public GSTIN Validator.
 * Drives local Chrome / Chromium / Edge directly via Chrome DevTools Protocol (CDP).
 */

define('GSTZEN_URL', 'https://my.gstzen.in/p/gstin-validator/home/free/');

class CdpClient
{
    /** @var resource */
    private $socket;
    /** @var int */
    private $nextId = 1;
    /** @var string */
    private $readBuffer = '';

    /**
     * @param string $wsUrl
     * @param int $timeoutSec
     */
    public function __construct($wsUrl, $timeoutSec = 25)
    {
        $parts = parse_url($wsUrl);
        if (!is_array($parts) || empty($parts['host']) || empty($parts['port'])) {
            throw new RuntimeException('Invalid CDP WebSocket URL: ' . $wsUrl);
        }

        $host = $parts['host'];
        $port = (int) $parts['port'];
        $path = isset($parts['path']) ? $parts['path'] : '/';
        if (!empty($parts['query'])) {
            $path .= '?' . $parts['query'];
        }

        $errno = 0;
        $errstr = '';
        $socket = @stream_socket_client('tcp://' . $host . ':' . $port, $errno, $errstr, $timeoutSec);
        if ($socket === false) {
            throw new RuntimeException('Failed to connect to CDP WebSocket: ' . $errstr . ' (' . $errno . ')');
        }

        stream_set_timeout($socket, $timeoutSec);
        $this->socket = $socket;

        $key = base64_encode(random_bytes(16));
        $handshake = "GET {$path} HTTP/1.1\r\n"
            . "Host: {$host}:{$port}\r\n"
            . "Upgrade: websocket\r\n"
            . "Connection: Upgrade\r\n"
            . "Sec-WebSocket-Key: {$key}\r\n"
            . "Sec-WebSocket-Version: 13\r\n\r\n";

        $this->writeAll($handshake);

        $response = '';
        while (strpos($response, "\r\n\r\n") === false) {
            $chunk = fread($this->socket, 4096);
            if ($chunk === false || $chunk === '') {
                throw new RuntimeException('CDP WebSocket handshake failed.');
            }
            $response .= $chunk;
        }

        if (strpos($response, '101') === false) {
            throw new RuntimeException('Unexpected CDP handshake response.');
        }

        $headerEnd = strpos($response, "\r\n\r\n");
        $this->readBuffer = substr($response, $headerEnd + 4);
    }

    /**
     * @param string $method
     * @param array $params
     * @return array
     */
    public function call($method, array $params = array())
    {
        $id = $this->nextId++;
        $payload = json_encode(array(
            'id' => $id,
            'method' => $method,
            'params' => empty($params) ? new stdClass() : $params,
        ));

        if ($payload === false) {
            throw new RuntimeException('Failed to encode CDP command JSON.');
        }

        $this->sendFrame($payload, 0x1);

        $deadline = microtime(true) + 30.0;
        while (microtime(true) < $deadline) {
            $raw = $this->readMessage();
            $decoded = json_decode($raw, true);
            if (!is_array($decoded)) {
                continue;
            }
            if (isset($decoded['id']) && (int) $decoded['id'] === $id) {
                if (isset($decoded['error'])) {
                    $errMsg = isset($decoded['error']['message'])
                        ? (string) $decoded['error']['message']
                        : json_encode($decoded['error']);
                    throw new RuntimeException('CDP error on ' . $method . ': ' . $errMsg);
                }
                return isset($decoded['result']) && is_array($decoded['result']) ? $decoded['result'] : array();
            }
        }

        throw new RuntimeException('Timed out waiting for CDP response: ' . $method);
    }

    /**
     * @param string $expression
     * @return mixed
     */
    public function evaluate($expression)
    {
        $res = $this->call('Runtime.evaluate', array(
            'expression' => $expression,
            'returnByValue' => true,
        ));

        if (isset($res['exceptionDetails'])) {
            $desc = isset($res['exceptionDetails']['text']) ? $res['exceptionDetails']['text'] : 'JS evaluation error';
            throw new RuntimeException($desc);
        }

        return isset($res['result']['value']) ? $res['result']['value'] : null;
    }

    /**
     * @return void
     */
    public function close()
    {
        if (is_resource($this->socket)) {
            @fclose($this->socket);
        }
    }

    /**
     * @param string $bytes
     * @return void
     */
    private function writeAll($bytes)
    {
        $written = 0;
        $total = strlen($bytes);
        while ($written < $total) {
            $n = @fwrite($this->socket, substr($bytes, $written));
            if ($n === false || $n === 0) {
                throw new RuntimeException('Failed to write to CDP socket.');
            }
            $written += $n;
        }
    }

    /**
     * @param string $payload
     * @param int $opcode
     * @return void
     */
    private function sendFrame($payload, $opcode)
    {
        $len = strlen($payload);
        $header = chr(0x80 | ($opcode & 0x0f));
        if ($len <= 125) {
            $header .= chr(0x80 | $len);
        } elseif ($len <= 65535) {
            $header .= chr(0x80 | 126) . pack('n', $len);
        } else {
            $header .= chr(0x80 | 127) . pack('NN', 0, $len);
        }

        $mask = random_bytes(4);
        $masked = '';
        for ($i = 0; $i < $len; $i++) {
            $masked .= $payload[$i] ^ $mask[$i % 4];
        }

        $this->writeAll($header . $mask . $masked);
    }

    /**
     * @param int $length
     * @return string
     */
    private function readExact($length)
    {
        while (strlen($this->readBuffer) < $length) {
            $chunk = @fread($this->socket, max(4096, $length - strlen($this->readBuffer)));
            if ($chunk === false || $chunk === '') {
                $meta = stream_get_meta_data($this->socket);
                if (!empty($meta['timed_out'])) {
                    throw new RuntimeException('CDP WebSocket read timed out.');
                }
                throw new RuntimeException('CDP WebSocket closed unexpectedly.');
            }
            $this->readBuffer .= $chunk;
        }

        $out = substr($this->readBuffer, 0, $length);
        $this->readBuffer = substr($this->readBuffer, $length);
        return $out;
    }

    /**
     * @return string
     */
    private function readMessage()
    {
        $fullPayload = '';
        while (true) {
            $hdr = $this->readExact(2);
            $b1 = ord($hdr[0]);
            $b2 = ord($hdr[1]);
            $fin = ($b1 & 0x80) !== 0;
            $opcode = $b1 & 0x0f;
            $masked = ($b2 & 0x80) !== 0;
            $len = $b2 & 0x7f;

            if ($len === 126) {
                $arr = unpack('nlen', $this->readExact(2));
                $len = (int) $arr['len'];
            } elseif ($len === 127) {
                $arr = unpack('Nhi/Nlo', $this->readExact(8));
                $len = ($arr['hi'] << 32) | $arr['lo'];
            }

            $maskKey = $masked ? $this->readExact(4) : '';
            $data = $len > 0 ? $this->readExact($len) : '';
            if ($masked && $len > 0) {
                $unmasked = '';
                for ($i = 0; $i < $len; $i++) {
                    $unmasked .= $data[$i] ^ $maskKey[$i % 4];
                }
                $data = $unmasked;
            }

            if ($opcode === 0x8) {
                throw new RuntimeException('CDP WebSocket closed by browser.');
            }
            if ($opcode === 0x9) {
                $this->sendFrame($data, 0xA);
                continue;
            }
            if ($opcode === 0xA) {
                continue;
            }

            $fullPayload .= $data;
            if ($fin) {
                return $fullPayload;
            }
        }
    }
}

/**
 * Locate Chrome, Chromium, or Edge binary on Windows, macOS, or Linux.
 *
 * @return string
 */
function find_browser_binary()
{
    $candidates = array();
    $envPath = getenv('BROWSER_PATH');
    if (is_string($envPath) && trim($envPath) !== '') {
        $candidates[] = trim($envPath);
    }

    $localAppData = getenv('LOCALAPPDATA');
    if (is_string($localAppData) && $localAppData !== '') {
        $pwWin = glob($localAppData . DIRECTORY_SEPARATOR . 'ms-playwright' . DIRECTORY_SEPARATOR . 'chromium-*' . DIRECTORY_SEPARATOR . 'chrome-win*' . DIRECTORY_SEPARATOR . 'chrome.exe');
        if (is_array($pwWin)) {
            foreach ($pwWin as $path) {
                $candidates[] = $path;
            }
        }
    }

    $home = getenv('HOME');
    if (is_string($home) && $home !== '') {
        $pwUnix = glob($home . '/.cache/ms-playwright/chromium-*/chrome-linux*/chrome');
        if (is_array($pwUnix)) {
            foreach ($pwUnix as $path) {
                $candidates[] = $path;
            }
        }
    }

    $candidates = array_merge($candidates, array(
        'C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe',
        'C:\\Program Files (x86)\\Google\\Chrome\\Application\\chrome.exe',
        'C:\\Program Files\\Microsoft\\Edge\\Application\\msedge.exe',
        'C:\\Program Files (x86)\\Microsoft\\Edge\\Application\\msedge.exe',
        '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome',
        '/Applications/Microsoft Edge.app/Contents/MacOS/Microsoft Edge',
        '/usr/bin/google-chrome',
        '/usr/bin/chromium',
        '/usr/bin/chromium-browser',
    ));

    foreach ($candidates as $path) {
        if (is_string($path) && is_file($path)) {
            return $path;
        }
    }

    throw new RuntimeException(
        'No Chrome/Chromium/Edge binary found. Install Chrome or set BROWSER_PATH environment variable.'
    );
}

/**
 * @return bool
 */
function default_headless_mode()
{
    $env = getenv('PLAYWRIGHT_HEADLESS');
    if ($env === false || trim($env) === '') {
        return true;
    }
    return strtolower(trim($env)) !== 'false';
}

/**
 * @param string $url
 * @return string
 */
function fetch_local_json($url)
{
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 5);
        $body = curl_exec($ch);
        curl_close($ch);
        if (is_string($body) && $body !== '') {
            return $body;
        }
    }

    $ctx = stream_context_create(array(
        'http' => array(
            'timeout' => 5,
            'header' => "Connection: close\r\n",
        ),
    ));
    $body = @file_get_contents($url, false, $ctx);
    return is_string($body) ? $body : '';
}

/**
 * @param string $dir
 * @return void
 */
function remove_dir_recursive($dir)
{
    if (!is_dir($dir)) {
        return;
    }
    $items = @scandir($dir);
    if (!is_array($items)) {
        return;
    }
    foreach ($items as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }
        $target = $dir . DIRECTORY_SEPARATOR . $item;
        if (is_dir($target)) {
            remove_dir_recursive($target);
        } else {
            @unlink($target);
        }
    }
    @rmdir($dir);
}

/**
 * @param string $cardText
 * @return string
 */
function extract_rejection_reason($cardText)
{
    $lines = preg_split('/\r\n|\r|\n/', (string) $cardText);
    if (!is_array($lines)) {
        return 'GSTZen rejected the entered GSTIN format.';
    }

    $trimmedLines = array();
    foreach ($lines as $line) {
        $t = trim($line);
        if ($t !== '') {
            $trimmedLines[] = $t;
        }
    }

    foreach ($trimmedLines as $line) {
        $lower = strtolower($line);
        if (
            strpos($lower, 'check digit') !== false
            || strpos($lower, 'characters') !== false
            || strpos($lower, 'invalid') !== false
            || strpos($lower, 'not a valid gstin') !== false
        ) {
            if (strpos($lower, 'left out') === false) {
                return $line;
            }
        }
    }

    foreach ($trimmedLines as $line) {
        if (strpos(strtolower($line), 'not a valid gstin') !== false) {
            return $line;
        }
    }

    return 'GSTZen rejected the entered GSTIN format.';
}

/**
 * Wait briefly for the GSTZen Zoho PageSense ad popup and click its close button.
 *
 * @param CdpClient $cdp
 * @param int $maxWaitMs
 * @return bool
 */
function dismiss_ad_popup(CdpClient $cdp, $maxWaitMs = 5000)
{
    $attempts = max(1, (int) ceil($maxWaitMs / 200));
    $script = '(function() {
        var c = document.querySelector("#zpspb-pst-popup-container");
        var btn = null;
        if (c && c.shadowRoot) {
            btn = c.shadowRoot.querySelector("[aria-label=close]")
                || c.shadowRoot.querySelector("[role=button]");
        }
        if (!btn) {
            btn = document.querySelector("[aria-label=close]");
        }
        if (btn) {
            var st = window.getComputedStyle(btn);
            var rect = btn.getBoundingClientRect();
            if (st.display !== "none" && st.visibility !== "hidden" && rect.width > 0 && rect.height > 0) {
                btn.click();
                return true;
            }
        }
        return false;
    })()';

    for ($i = 0; $i < $attempts; $i++) {
        if ($cdp->evaluate($script) === true) {
            usleep(250000);
            return true;
        }
        usleep(200000);
    }
    return false;
}

/**
 * Dismiss the GDPR cookie banner if visible so it does not overlap page buttons.
 *
 * @param CdpClient $cdp
 * @return void
 */
function dismiss_cookie_banner(CdpClient $cdp)
{
    $cdp->evaluate('(function() {
        var banner = document.querySelector("#gdpr_banner");
        if (!banner) return false;
        var btns = banner.querySelectorAll("button, [role=button]");
        for (var i = 0; i < btns.length; i++) {
            var txt = (btns[i].innerText || "").trim();
            var st = window.getComputedStyle(btns[i]);
            var rect = btns[i].getBoundingClientRect();
            if (/accept|use essential/i.test(txt) && st.display !== "none" && st.visibility !== "hidden" && rect.width > 0 && rect.height > 0) {
                btns[i].click();
                return true;
            }
        }
        return false;
    })()');
}

/**
 * Open GSTZen free GSTIN validator, close ad popup, search GSTIN, and scrape Legal Name.
 *
 * @param string $gstinInput
 * @param bool|null $headless
 * @return array
 */
function lookup_gstin($gstinInput, $headless = null)
{
    $cleaned = strtoupper(trim((string) $gstinInput));
    if ($cleaned === '') {
        throw new InvalidArgumentException('Please enter a valid GSTIN number.');
    }

    $useHeadless = $headless === null ? default_headless_mode() : (bool) $headless;
    $browserBin = find_browser_binary();

    $userDataDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'php74_cdp_' . bin2hex(random_bytes(6));
    if (!@mkdir($userDataDir, 0777, true) && !is_dir($userDataDir)) {
        throw new RuntimeException('Failed to create temporary browser profile directory.');
    }

    $args = array(
        '"' . $browserBin . '"',
        '--no-first-run',
        '--no-default-browser-check',
        '--disable-gpu',
        '--remote-debugging-port=0',
        '--window-size=1280,800',
        '"--user-data-dir=' . $userDataDir . '"',
    );
    if ($useHeadless) {
        $args[] = '--headless=new';
    }
    $args[] = 'about:blank';

    $cmd = implode(' ', $args);
    $nullDev = DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null';
    $descriptors = array(
        0 => array('file', $nullDev, 'r'),
        1 => array('file', $nullDev, 'w'),
        2 => array('file', $nullDev, 'w'),
    );

    $options = DIRECTORY_SEPARATOR === '\\' ? array('bypass_shell' => true) : array();
    $proc = @proc_open($cmd, $descriptors, $pipes, null, null, $options);
    if (!is_resource($proc)) {
        remove_dir_recursive($userDataDir);
        throw new RuntimeException('Failed to start browser binary: ' . $browserBin);
    }

    $status = proc_get_status($proc);
    $pid = isset($status['pid']) ? (int) $status['pid'] : 0;
    $cdp = null;

    try {
        $portFile = $userDataDir . DIRECTORY_SEPARATOR . 'DevToolsActivePort';
        $port = null;
        for ($i = 0; $i < 120; $i++) {
            if (is_file($portFile)) {
                $lines = @file($portFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
                if (is_array($lines) && count($lines) >= 1 && is_numeric($lines[0])) {
                    $port = (int) $lines[0];
                    break;
                }
            }
            usleep(50000);
        }

        if ($port === null || $port <= 0) {
            throw new RuntimeException('Browser started, but DevTools debugging port was not created.');
        }

        $pageWs = null;
        for ($i = 0; $i < 20; $i++) {
            $targetsJson = fetch_local_json('http://127.0.0.1:' . $port . '/json/list');
            $targets = json_decode($targetsJson, true);
            if (is_array($targets)) {
                foreach ($targets as $target) {
                    if (
                        is_array($target)
                        && isset($target['type'])
                        && $target['type'] === 'page'
                        && !empty($target['webSocketDebuggerUrl'])
                    ) {
                        $pageWs = (string) $target['webSocketDebuggerUrl'];
                        break 2;
                    }
                }
            }
            usleep(100000);
        }

        if ($pageWs === null) {
            throw new RuntimeException('Unable to attach to Chrome DevTools page target.');
        }

        $cdp = new CdpClient($pageWs, 25);
        $cdp->call('Page.enable');
        $cdp->call('Runtime.enable');
        $cdp->call('Page.navigate', array('url' => GSTZEN_URL));

        $textareaReady = false;
        for ($i = 0; $i < 75; $i++) {
            if ($cdp->evaluate('Boolean(document.querySelector("#gstin-input"))') === true) {
                $textareaReady = true;
                break;
            }
            usleep(200000);
        }

        if (!$textareaReady) {
            throw new RuntimeException('Timed out waiting for GSTZen page to load (#gstin-input not found).');
        }

        // Close the ad popup that loads shortly after page render.
        $adClosed = dismiss_ad_popup($cdp, 5000);
        dismiss_cookie_banner($cdp);

        // Focus #gstin-input and type using native CDP Input.insertText so React updates state.
        $cdp->evaluate('(function() {
            var el = document.querySelector("#gstin-input");
            if (el) {
                el.focus();
                el.select();
            }
        })()');
        $cdp->call('Input.insertText', array('text' => $cleaned));
        usleep(400000);

        // Guard against a late-rendering ad popup right before submit.
        if (!$adClosed) {
            $adClosed = dismiss_ad_popup($cdp, 500);
        }

        $btnCheck = $cdp->evaluate('(function() {
            var ta = document.querySelector("#gstin-input");
            var card = ta ? ta.closest("[data-slot=card]") : null;
            if (!card) return { found: false };
            var btns = Array.prototype.slice.call(card.querySelectorAll("button"));
            var submit = null;
            for (var i = 0; i < btns.length; i++) {
                if (/look up/i.test(btns[i].innerText || "")) {
                    submit = btns[i];
                    break;
                }
            }
            if (!submit) return { found: false };
            if (submit.disabled) {
                return { found: true, disabled: true, cardText: card.innerText || "" };
            }
            submit.click();
            return { found: true, disabled: false };
        })()');

        if (!is_array($btnCheck) || empty($btnCheck['found'])) {
            throw new RuntimeException('Could not locate Look up button on GSTZen page.');
        }

        if (!empty($btnCheck['disabled'])) {
            $cardText = isset($btnCheck['cardText']) ? (string) $btnCheck['cardText'] : '';
            return array(
                'ok' => false,
                'gstin' => $cleaned,
                'legal_name' => null,
                'format_check' => 'Invalid',
                'ad_closed' => $adClosed,
                'source_url' => GSTZEN_URL,
                'results' => array(),
                'error' => extract_rejection_reason($cardText),
            );
        }

        $scrapedRows = array();
        for ($i = 0; $i < 100; $i++) {
            $rows = $cdp->evaluate('(function() {
                var trs = document.querySelectorAll("table tbody tr");
                if (!trs.length) return null;
                var out = [];
                for (var i = 0; i < trs.length; i++) {
                    var tds = trs[i].querySelectorAll("td");
                    if (tds.length >= 3) {
                        out.push({
                            gstin: (tds[0].innerText || "").trim(),
                            legal_name: (tds[1].innerText || "").trim(),
                            format_check: (tds[2].innerText || "").trim()
                        });
                    }
                }
                return out.length ? out : null;
            })()');

            if (is_array($rows) && count($rows) > 0) {
                $scrapedRows = $rows;
                break;
            }
            usleep(200000);
        }

        if (empty($scrapedRows)) {
            return array(
                'ok' => false,
                'gstin' => $cleaned,
                'legal_name' => null,
                'format_check' => 'Unknown',
                'ad_closed' => $adClosed,
                'source_url' => GSTZEN_URL,
                'results' => array(),
                'error' => 'Timed out waiting for result rows from GSTZen.',
            );
        }

        $primary = $scrapedRows[0];
        return array(
            'ok' => true,
            'gstin' => $primary['gstin'],
            'legal_name' => $primary['legal_name'],
            'format_check' => $primary['format_check'],
            'ad_closed' => $adClosed,
            'source_url' => GSTZEN_URL,
            'results' => $scrapedRows,
            'error' => null,
        );
    } finally {
        if ($cdp instanceof CdpClient) {
            $cdp->close();
        }
        if ($pid > 0) {
            if (DIRECTORY_SEPARATOR === '\\') {
                @exec('taskkill /F /T /PID ' . $pid . ' >NUL 2>&1');
            } else {
                if (function_exists('posix_kill')) {
                    @posix_kill($pid, 15);
                }
                @proc_terminate($proc);
            }
        }
        @proc_close($proc);
        remove_dir_recursive($userDataDir);
    }
}
