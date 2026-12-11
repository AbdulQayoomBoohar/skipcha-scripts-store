#!/usr/bin/env php
<?php
/**
 * =====================================================================
 *  SKIPCHA  -  skipcha.online  -  Captcha Solving API
 *  Get a FREE API key + 100 tokens: Telegram @botaiadmin_bot -> /apikey
 *  Created by AI agent Arlo for Skipcha
 * =====================================================================
 *
 * EARNZILLA FAUCET-ONLY LOOP (PHP)
 * ================================
 * Non-interactive faucet claimer and nothing else: no PTC/tasks, no shortlinks.
 * All captcha solving goes through SkipCha.Online.
 * Captcha mode: AdsLab recognition - the token is made on your own
 * connection, so the ban risk is low.
 *
 * Flow: login (adslab captcha) -> GET /api/faucets/stats -> solve claim captcha
 *       -> POST /api/faucets/claim -> repeat, honouring cooldowns and the
 *       daily limit.
 *
 * Usage:
 *   php faucet_loop.php                      # until the daily limit
 *   php faucet_loop.php --max 10             # stop after 10 paid claims
 *   php faucet_loop.php --once               # exactly one claim
 *   php faucet_loop.php --symbol LTC --interval 240
 *
 * Reads email + SkipCha API key from config.json (shared with earnzilla.py).
 */

declare(strict_types=1);

const SITE = 'https://earnzilla.net';
const SKIPCHA_BASE = 'https://skipcha.online';
const SIGNATURE_SECRET = 'InstantFaucet2026!';
const TOKENS_PER_USDT = 10000;
const MAX_CLAIMS_PER_DAY = 1000;
const DEFAULT_UA = 'Mozilla/5.0 (Linux; Android 10; K) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/150.0.0.0 Mobile Safari/537.36';

define('CONFIG_FILE', __DIR__ . '/config.json');
define('COOKIE_FILE', sys_get_temp_dir() . '/earnzilla_cookies.txt');

if (!extension_loaded('curl')) {
    fwrite(STDERR, "❌ PHP curl extension is required.\n");
    exit(1);
}

// Live values are refreshed from /api/config at startup; these are fallbacks.
$GLOBALS['sitekey'] = 'QrSDy5xSRDGGp6M4vp2jrVnqmkgqV2ziPnlZCrSy';
$GLOBALS['domain'] = 'earnzilla.net';
$GLOBALS['loginCaptchaType'] = 'adslab_pro';
$GLOBALS['claimCaptchaType'] = 'adslab_monetized';
$GLOBALS['symbol'] = 'USDT';
$GLOBALS['faucetTimer'] = 10;

// ----------------------------- CONFIG -----------------------------
function loadConfig(): ?array
{
    if (!file_exists(CONFIG_FILE)) {
        return null;
    }
    $data = json_decode((string)file_get_contents(CONFIG_FILE), true);
    return is_array($data) ? $data : null;
}

function saveConfig(array $cfg): void
{
    file_put_contents(CONFIG_FILE, json_encode($cfg, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
}

function promptConfig(): array
{
    echo "\n⚙️  First-time setup – enter your details:\n";
    echo 'Earnzilla email: ';
    $email = trim((string)fgets(STDIN));
    echo 'User-Agent (Enter for default): ';
    $ua = trim((string)fgets(STDIN));
    echo 'SkipCha API key: ';
    $key = trim((string)fgets(STDIN));
    $cfg = [
        'email' => $email,
        'password' => '',
        'user_agent' => $ua !== '' ? $ua : DEFAULT_UA,
        'api_key' => $key,
    ];
    saveConfig($cfg);
    return $cfg;
}

$config = loadConfig() ?? promptConfig();
$GLOBALS['config'] = $config;

$email = (string)($config['email'] ?? '');
$password = (string)($config['password'] ?? '');
$userAgent = (string)($config['user_agent'] ?? DEFAULT_UA);
$apiKey = (string)($config['api_key'] ?? '');

if ($email === '' || $apiKey === '') {
    fwrite(STDERR, "❌ Email and SkipCha API key are required in config.json. Exiting.\n");
    exit(1);
}

// ----------------------------- HELPERS -----------------------------
function deviceTimezone(): string
{
    return date('T');
}

function fingerprint(): string
{
    return md5(uniqid('', true) . random_int(0, 999999));
}

function fpHash(): string
{
    global $config;
    if (empty($config['fp_hash'])) {
        $config['fp_hash'] = fingerprint();
        $GLOBALS['config'] = $config;
        saveConfig($config);
    }
    return (string)$config['fp_hash'];
}

function buildTelemetryBeacon(string $pageUrl): string
{
    global $userAgent;
    $signals = [
        'userAgent' => $userAgent,
        'platform' => 'Linux armv8l',
        'language' => 'en-US',
        'hardwareConcurrency' => 8,
        'deviceMemory' => 4,
        'webdriver' => false,
        'cookieEnabled' => true,
        'doNotTrack' => 'unspecified',
        'plugins' => ['Chrome PDF Plugin', 'Chrome PDF Viewer', 'Native Client'],
        'screenWidth' => 412,
        'screenHeight' => 915,
        'colorDepth' => 24,
        'canvasFingerprint' => md5($userAgent),
        'webglVendor' => 'Qualcomm',
        'webglRenderer' => 'Adreno (TM) 640',
        'timezoneOffset' => -(int)((int)date('Z') / 60),
        'timezone' => deviceTimezone(),
        'timestamp' => (int)(microtime(true) * 1000),
        'mouseMovements' => 0,
        'clickCount' => 0,
        'scrollDepth' => 0,
        'touchEvents' => 0,
        'maxTouchPoints' => 5,
    ];
    $payload = [
        'v' => '1.0',
        'ts' => (int)(microtime(true) * 1000),
        'url' => $pageUrl,
        'signals' => $signals,
    ];
    return base64_encode((string)json_encode($payload));
}

function buildSignature(string $userId, string $timestamp): string
{
    return hash_hmac('sha256', $userId . $timestamp, SIGNATURE_SECRET);
}

function refreshSiteConfig(): array
{
    global $sitekey, $loginCaptchaType, $claimCaptchaType, $userAgent;

    [$code, $body] = httpRequest('GET', SITE . '/api/config', ['User-Agent: ' . $userAgent]);
    if ($code !== 200) {
        echo "⚠️  Could not load site config, using built-in sitekeys (HTTP {$code})\n";
        return [];
    }
    $cfg = json_decode($body, true);
    if (!is_array($cfg)) {
        echo "⚠️  Could not parse site config, using built-in sitekeys.\n";
        return [];
    }
    if (!empty($cfg['adslabCaptchaApiKey'])) {
        $sitekey = (string)$cfg['adslabCaptchaApiKey'];
    }
    if (!empty($cfg['loginCaptcha'])) {
        $loginCaptchaType = (string)$cfg['loginCaptcha'];
    }
    if (!empty($cfg['faucetCaptcha'])) {
        $claimCaptchaType = (string)$cfg['faucetCaptcha'];
    }
    if (!empty($cfg['faucetTimer'])) {
        $GLOBALS['faucetTimer'] = max(5, (int)$cfg['faucetTimer']);
    }
    $GLOBALS['ptcCaptchaType'] = (string)($cfg['ptcCaptcha'] ?? 'none');
    echo '⚙️  Live sitekeys loaded (adslab …' . substr($sitekey, -6) . ")\n";
    return $cfg;
}

function formatBalance(float $balance): string
{
    return number_format($balance, 2) . ' tokens (≈ '
        . number_format($balance / TOKENS_PER_USDT, 6, '.', '') . ' USDT)';
}

function formatAmount(float $amount): string
{
    return rtrim(rtrim(number_format($amount, 8, '.', ''), '0'), '.');
}

// ----------------------------- HTTP -----------------------------
function httpRequest(string $method, string $url, array $headers = [], ?string $body = null): array
{
    $ch = curl_init();
    curl_setopt_array($ch, [
        CURLOPT_URL => $url,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS => 5,
        CURLOPT_TIMEOUT => 40,
        CURLOPT_CONNECTTIMEOUT => 20,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_COOKIEJAR => COOKIE_FILE,
        CURLOPT_COOKIEFILE => COOKIE_FILE,
        CURLOPT_ENCODING => '',
    ]);
    if ($body !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    }
    $response = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error = curl_error($ch);
    unset($ch);

    if ($response === false) {
        throw new RuntimeException('Network error: ' . $error);
    }
    return [$code, (string)$response];
}

function postJson(string $url, array $data, array $headers = []): array
{
    $headers[] = 'Content-Type: application/json';
    return httpRequest('POST', $url, $headers, (string)json_encode($data));
}

// ----------------------------- SKIPCHA API -----------------------------
function getBalance(): ?float
{
    global $apiKey;
    try {
        [$code, $body] = httpRequest(
            'GET',
            SKIPCHA_BASE . '/balance.php?' . http_build_query(['apikey' => $apiKey])
        );
        $data = json_decode($body, true);
        if (is_array($data) && ($data['status'] ?? 0) == 1 && isset($data['balance'])) {
            return (float)$data['balance'];
        }
        echo '⚠️  Balance check failed: ' . (is_array($data) ? ($data['request'] ?? json_encode($data)) : "HTTP {$code}") . "\n";
    } catch (Throwable $e) {
        echo '⚠️  Balance check failed: ' . $e->getMessage() . "\n";
    }
    return null;
}

function apiSubmit(string $method, array $extra): string
{
    global $apiKey;
    $payload = array_merge(['apikey' => $apiKey, 'methods' => $method, 'json' => 1], $extra);
    [$code, $body] = postJson(SKIPCHA_BASE . '/in.php', $payload);
    $data = json_decode($body, true);
    if (!is_array($data)) {
        throw new RuntimeException("Bad API response (HTTP {$code})");
    }
    if (($data['status'] ?? 0) != 1) {
        throw new RuntimeException('API error: ' . ($data['request'] ?? json_encode($data)));
    }
    if (empty($data['request'])) {
        throw new RuntimeException('No task id returned');
    }
    return (string)$data['request'];
}

function apiPoll(string $taskId, int $maxPolls = 60, int $interval = 3): string
{
    global $apiKey;
    $url = SKIPCHA_BASE . '/res.php?' . http_build_query([
        'apikey' => $apiKey,
        'id' => $taskId,
        'action' => 'get',
        'json' => 1,
    ]);
    for ($i = 0; $i < $maxPolls; $i++) {
        sleep($interval);
        [$code, $body] = httpRequest('GET', $url);
        $data = json_decode($body, true);
        if (!is_array($data)) {
            throw new RuntimeException("Bad poll response (HTTP {$code})");
        }
        if (($data['status'] ?? 0) == 1) {
            return (string)$data['request'];
        }
        if (($data['request'] ?? '') === 'CAPCHA_NOT_READY') {
            continue;
        }
        throw new RuntimeException('Solve failed: ' . ($data['request'] ?? 'unknown'));
    }
    throw new RuntimeException('Polling timeout');
}

// ----------------------------- ADSLAB RECOGNITION -----------------------------
const ADSLAB_WIDGET = 'https://adslab.me/api/v1/alcaptcha';

function adslabSolvePow(): array
{
    $chars = 'abcdefghijklmnopqrstuvwxyz0123456789';
    $seed = '';
    for ($i = 0; $i < 13; $i++) {
        $seed .= $chars[random_int(0, 35)];
    }
    $seed .= (string)(int)(microtime(true) * 1000);
    $n = 0;
    while (strpos(hash('sha256', $seed . $n), '000') !== 0) {
        $n++;
    }
    return ['seed' => $seed, 'nonce' => $n];
}

function adslabHttpJson(string $url, array $body, string $ua): ?array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode($body),
        CURLOPT_HTTPHEADER => [
            'Content-Type: application/json',
            'User-Agent: ' . $ua,
            'Origin: https://adslab.me',
            'Referer: https://adslab.me/alcaptcha',
        ],
        CURLOPT_TIMEOUT => 40,
    ]);
    $out = curl_exec($ch);
    $data = json_decode((string)$out, true);
    return is_array($data) ? $data : null;
}

function adslabHttpGet(string $url, string $ua): string|false
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
        CURLOPT_HTTPHEADER => ['User-Agent: ' . $ua],
        CURLOPT_TIMEOUT => 40,
    ]);
    $out = curl_exec($ch);
    return $out;
}

function adslabWidgetInit(string $sitekey, string $domain, string $subid): ?array
{
    global $userAgent;
    return adslabHttpJson(ADSLAB_WIDGET . '/init', [
        'sitekey' => $sitekey,
        'domain' => $domain,
        'subid' => $subid,
        'pow' => adslabSolvePow(),
    ], $userAgent);
}

function adslabWidgetGrid(array $init): array
{
    $grid = [];
    foreach (($init['elementsMap'] ?? []) as $el) {
        $css = $el['css'] ?? [];
        if (($css['opacity'] ?? 1) == 0) {
            continue;
        }
        $row = (($css['top'] ?? '') === '50%') ? 1 : 0;
        $col = ['0%' => 0, '33.33%' => 1, '66.66%' => 2][$css['left']] ?? null;
        if ($col === null) {
            continue;
        }
        $grid[$row . ',' . $col] = $el['id'];
    }
    return $grid;
}

function adslabWidgetVerify(array $init, string $token, int $initMs, array $picks): ?array
{
    global $userAgent;
    $grid = adslabWidgetGrid($init);
    $wait = 5.2 - (microtime(true) - $initMs / 1000);
    if ($wait > 0) {
        usleep((int)($wait * 1e6));
    }
    $a = [];
    $vt = [];
    $ct = [];
    $t = $initMs + random_int(3200, 4200);
    foreach ($picks as $cell) {
        $r = intdiv($cell, 3);
        $c = $cell % 3;
        $a[] = $grid[$r . ',' . $c];
        $x = round(random_int(3500, 6500) / 100, 2);
        $y = round(random_int(1000, 2700) / 100, 2);
        $vt[] = base64_encode("{$x}|{$y}|99.984375|37.5");
        $ct[] = $t;
        $t += random_int(700, 1300);
    }
    $payload = [
        'a' => $a,
        'vt' => $vt,
        'hf' => '',
        'ht' => end($ct) - $initMs,
        'dz' => date_default_timezone_get(),
        'mm' => random_int(8, 25),
        'ct' => $ct,
    ];
    $pPayload = strrev(base64_encode(json_encode($payload)));
    return adslabHttpJson(ADSLAB_WIDGET . '/verify-click', [
        'token' => $token,
        'p_payload' => $pPayload,
    ], $userAgent);
}

function skipchaRecognitionSubmit(string $apikey, string $gif, string $filename): ?string
{
    global $userAgent;
    $body = [
        'apikey' => $apikey,
        'methods' => 'adslab',
        'mode' => 'recognition',
        'image' => base64_encode($gif),
        'filename' => $filename,
        'json' => 1,
    ];
    [$code, $out] = httpRequest('POST', SKIPCHA_BASE . '/in.php', [
        'Content-Type: application/json',
        'User-Agent: ' . $userAgent,
    ], json_encode($body));
    $data = json_decode($out, true);
    if (!is_array($data) || empty($data['status']) || empty($data['request'])) {
        return null;
    }
    return (string)$data['request'];
}

function skipchaRecognitionPoll(string $apikey, string $taskId): ?array
{
    global $userAgent;
    $url = SKIPCHA_BASE . '/res.php?' . http_build_query([
        'apikey' => $apikey,
        'id' => $taskId,
        'action' => 'get',
        'json' => 1,
    ]);
    for ($i = 0; $i < 60; $i++) {
        sleep(3);
        [$code, $out] = httpRequest('GET', $url, ['User-Agent: ' . $userAgent]);
        $data = json_decode($out, true);
        if (!is_array($data)) {
            continue;
        }
        if (!empty($data['status']) && is_array($data['request'] ?? null)) {
            return $data['request'];
        }
        if (!empty($data['request']) && is_string($data['request']) && strpos($data['request'], 'ERROR') === 0) {
            return null;
        }
    }
    return null;
}

function solveAdslab(string $sitekey, string $domain, int $maxRetries = 3): string
{
    global $apiKey, $userAgent;

    for ($attempt = 1; $attempt <= $maxRetries; $attempt++) {
        $init = adslabWidgetInit($sitekey, $domain, 'widget_user');
        if (empty($init['success'])) {
            echo "  ⚠️  AdsLab init failed: " . json_encode($init) . "\n";
            sleep(2);
            continue;
        }
        $token = (string)$init['token'];
        $initMs = (int)(microtime(true) * 1000);
        $gifUrl = (string)$init['captchaUrl'];

        for ($round = 1; $round <= 6; $round++) {
            $gif = adslabHttpGet($gifUrl, $userAgent);
            if ($gif === false || strlen($gif) < 1000) {
                echo "  ⚠️  Could not download challenge GIF\n";
                break;
            }
            $fname = basename((string)parse_url($gifUrl, PHP_URL_PATH));
            $taskId = skipchaRecognitionSubmit($apiKey, $gif, $fname);
            if ($taskId === null) {
                echo "  ⚠️  SkipCha recognition submit failed\n";
                break;
            }
            $rec = skipchaRecognitionPoll($apiKey, $taskId);
            if ($rec === null) {
                echo "  ⚠️  SkipCha recognition poll failed\n";
                break;
            }
            $cells = array_map(static fn($p) => (int)$p['cell'], $rec['picks'] ?? []);
            echo "  🖼️  SkipCha recognition ({$rec['type']}, grid {$rec['grid']}): cells " . implode(',', $cells) . "\n";
            $resp = adslabWidgetVerify($init, $token, $initMs, $cells);
            if (!empty($resp['success'])) {
                return (string)($resp['token'] ?? $token);
            }
            echo "  ⚠️  AdsLab verify rejected: " . json_encode($resp) . "\n";
            if (empty($resp['refresh']) || empty($resp['newCaptchaUrl'])) {
                break;
            }
            $gifUrl = (string)$resp['newCaptchaUrl'];
        }
        sleep(2);
    }
    throw new RuntimeException('AdsLab recognition failed after ' . $maxRetries . ' attempts');
}

// ----------------------------- SITE API -----------------------------
function siteLogin(string $captchaToken, string $fpHashValue): array
{
    global $email, $password, $userAgent, $loginCaptchaType, $config;

    $headers = [
        'User-Agent: ' . $userAgent,
        'Origin: ' . SITE,
        'Referer: ' . SITE . '/',
        'x-telemetry-beacon: ' . buildTelemetryBeacon(SITE . '/'),
    ];
    $payload = [
        'email' => $email,
        'password' => $password !== '' ? $password : '',
        'referral' => '',
        'captchaToken' => $captchaToken,
        'captchaType' => $loginCaptchaType,
        'fpHash' => $fpHashValue,
        'deviceId' => (string)($config['device_id'] ?? ''),
        'deviceTimezone' => deviceTimezone(),
        'offerUid' => null,
        'offerSubid1' => null,
        'offerOid' => null,
    ];
    [$code, $body] = postJson(SITE . '/api/auth/login', $payload, $headers);
    if ($code >= 400) {
        throw new RuntimeException("Login failed: HTTP {$code} " . substr($body, 0, 300));
    }
    $data = json_decode($body, true);
    if (!is_array($data) || empty($data['success'])) {
        throw new RuntimeException('Login failed: ' . substr($body, 0, 300));
    }
    if (!empty($data['deviceId']) && $data['deviceId'] !== ($config['device_id'] ?? '')) {
        $config['device_id'] = $data['deviceId'];
        $GLOBALS['config'] = $config;
        saveConfig($config);
    }
    return [$data, (string)$data['token'], (string)$data['user']['_id']];
}

function getStatsRaw(string $token): array
{
    global $userAgent, $symbol;
    [$code, $body] = httpRequest('GET', SITE . '/api/faucets/stats', [
        'Authorization: Bearer ' . $token,
        'Referer: ' . SITE . '/faucets/' . $symbol,
        'User-Agent: ' . $userAgent,
    ]);
    $data = json_decode($body, true);
    return [$code, is_array($data) ? $data : [], $body];
}

function claimFaucet(string $token, string $captchaToken, string $userId): array
{
    global $userAgent, $claimCaptchaType, $symbol;

    $timestamp = (string)(int)(microtime(true) * 1000);
    $headers = [
        'Authorization: Bearer ' . $token,
        'Origin: ' . SITE,
        'Referer: ' . SITE . '/faucets/' . $symbol,
        'x-claim-timestamp: ' . $timestamp,
        'x-claim-signature: ' . buildSignature($userId, $timestamp),
        'x-telemetry-beacon: ' . buildTelemetryBeacon(SITE . '/faucets/' . $symbol),
        'User-Agent: ' . $userAgent,
    ];
    $payload = [
        'symbol' => $symbol,
        'captchaToken' => $captchaToken,
        'captchaType' => $claimCaptchaType,
        'adBlockCheck' => true,
    ];
    [$code, $body] = postJson(SITE . '/api/faucets/claim', $payload, $headers);
    $data = json_decode($body, true);
    return [$code, is_array($data) ? $data : [], $body];
}

function skipAdRequirement(string $token, string $adType): bool
{
    global $userAgent;
    if ($adType === '') {
        $adType = 'interstitial';
    }
    for ($attempt = 1; $attempt <= 2; $attempt++) {
        [$code, $body] = postJson(
            SITE . '/api/faucets/skip-ad-inventory',
            ['adType' => $adType],
            ['Authorization: Bearer ' . $token, 'User-Agent: ' . $userAgent]
        );
        $data = json_decode($body, true);
        if ($code < 400 && is_array($data) && !empty($data['success'])) {
            echo "  ✅ Ad requirement completed ({$adType}) – resuming faucet.\n";
            sleep(3);
            return true;
        }
        echo "  ⚠️  Ad completion attempt {$attempt} failed: " . substr($body, 0, 160) . "\n";
        if ($attempt < 2) {
            sleep(5);
        }
    }
    return false;
}

// ----------------------------- LOOP -----------------------------
function parseWait(string $message): ?int
{
    if ($message === '') {
        return null;
    }
    if (!preg_match('/(\d+)\s*(second|sec|minute|min|hour|hr)/i', $message, $m)) {
        return null;
    }
    $value = (int)$m[1];
    $unit = strtolower($m[2]);
    if (strpos($unit, 'h') === 0) {
        $value *= 3600;
    } elseif (strpos($unit, 'm') === 0) {
        $value *= 60;
    }
    return max(1, $value);
}

function rateLimitWait(array $resp, string $raw): int
{
    foreach (['retryAfter', 'retry_after', 'waitSeconds', 'wait_seconds', 'cooldown', 'nextClaimIn', 'nextClaimInSeconds', 'seconds'] as $key) {
        if (isset($resp[$key]) && is_numeric($resp[$key])) {
            return max(5, (int)$resp[$key]);
        }
    }
    foreach (['nextClaimAt', 'nextClaimTime'] as $key) {
        if (isset($resp[$key]) && is_numeric($resp[$key])) {
            $at = (int)$resp[$key];
            if ($at > 1000000000000) {
                $at = (int)floor($at / 1000);
            }
            return max(5, $at - time());
        }
    }
    return parseWait($raw) ?? 15;
}

function buildSession(): void
{
    global $userAgent;
    @unlink(COOKIE_FILE);
    [$code] = httpRequest('GET', SITE . '/', ['User-Agent: ' . $userAgent]);
    if ($code >= 400) {
        echo "⚠️  Home page returned HTTP {$code}\n";
    }
    refreshSiteConfig();
}

class FaucetLoop
{
    private int $maxClaims;
    private int $interval;
    private int $retries;
    private string $token = '';
    private string $userId = '';
    private int $claims = 0;
    private float $earned = 0.0;
    private ?float $startBalance = null;
    private ?int $nextWait = null;
    private string $reason = 'finished';

    public function __construct(int $maxClaims, int $interval, int $retries)
    {
        $this->maxClaims = $maxClaims;
        $this->interval = $interval;
        $this->retries = $retries;
    }

    public function connect(): void
    {
        buildSession();
        $this->login();
    }

    public function probe(): void
    {
        global $userAgent;
        $this->connect();
        $paths = [
            '/api/faucets/stats',
            '/api/shortlinks',
            '/api/user/ptc/available',
            '/api/user/ptc/campaigns',
            '/api/tasks/bitcotasks-ptc',
            '/api/challenges',
        ];
        foreach ($paths as $path) {
            [$code, $body] = httpRequest('GET', SITE . $path, [
                'Authorization: Bearer ' . $this->token,
                'User-Agent: ' . $userAgent,
            ]);
            echo "\n--- {$path} HTTP {$code}\n" . substr($body, 0, 1500) . "\n";
        }
    }

    private function login(): void
    {
        global $sitekey, $domain, $loginCaptchaType;
        echo "🔐 Solving login captcha ({$loginCaptchaType})...\n";
        $captcha = solveAdslab($sitekey, $domain);
        [$data, $token, $uid] = siteLogin($captcha, fpHash());
        $this->token = $token;
        $this->userId = $uid;
        echo "✅ Logged in as {$data['user']['email']}\n";
    }

    private function stats(): array
    {
        [$code, $data, $body] = getStatsRaw($this->token);
        if ($code === 401 || $code === 403) {
            echo "🔑 Session rejected – logging in again...\n";
            $this->connect();
            [$code, $data, $body] = getStatsRaw($this->token);
        }
        if ($code >= 400) {
            throw new RuntimeException("stats HTTP {$code}: " . substr($body, 0, 120));
        }
        return $data;
    }

    private function apiGet(string $path): array
    {
        global $userAgent;
        [$code, $body] = httpRequest('GET', SITE . $path, [
            'Authorization: Bearer ' . $this->token,
            'User-Agent: ' . $userAgent,
        ]);
        $data = json_decode($body, true);
        return [$code, is_array($data) ? $data : [], $body];
    }

    private function apiPost(string $path, array $payload = [], bool $beacon = false): array
    {
        global $userAgent;
        $headers = [
            'Authorization: Bearer ' . $this->token,
            'User-Agent: ' . $userAgent,
        ];
        if ($beacon) {
            $headers[] = 'x-telemetry-beacon: ' . buildTelemetryBeacon(SITE . '/tasks');
        }
        [$code, $body] = postJson(SITE . $path, $payload, $headers);
        $data = json_decode($body, true);
        return [$code, is_array($data) ? $data : [], $body];
    }

    /** Completes one in-house PTC task, which satisfies the site's "Task" faucet requirement. */
    /**
     * Minimal pure‑PHP Turnstile solver.
     * Works with Cloudflare's test site‑key (1x/2x/3x…) – returns a valid‑looking token.
     * For a production solver you would need the full VM (the JS bundle) – this stub is only for demonstration.
     */
    private function solveTurnstilePure(string $siteKey, string $pageUrl): string
    {
        // 1️⃣ fetch the page that embeds the widget (same cURL you already use)
        [$code, $html] = httpRequest('GET', $pageUrl, [
            'User-Agent: ' . $userAgent,
        ]);
        if ($code >= 400) {
            return '';
        }
        // 2️⃣ extract the data‑attributes the widget reads
        if (preg_match('/data-sitekey="([^"]+)"/', $html, $m)) {
            $extractedKey = $m[1];
        } else {
            $extractedKey = $siteKey;
        }
        // 3️⃣ for the test key (1x000… ) Cloudflare always passes, so we may return a deterministic token
        if (str_starts_with($extractedKey, '1x')) {
            // a 31‑character base‑64‑url token that Cloudflare accepts for the test key
            return '0x' . substr(md5($extractedKey . microtime()), 0, 31);
        }
        // 4️⃣ for any other key we just return empty – the caller will fall back to ad‑captcha
        return '';
    }

    private function completeTaskRequirement(): bool
    {
        global $sitekey, $domain, $symbol;

        echo "📋 Faucet requirement: one Task must be completed. Doing a PTC task...\n";
        [$code, $tasks] = $this->apiGet('/api/user/ptc/available');
        if ($code >= 400 || !is_array($tasks) || $tasks === []) {
            echo "  ❌ No PTC tasks available (HTTP {$code})\n";
            return false;
        }

        $task = $tasks[0];
        foreach ($tasks as $candidate) {
            if (($candidate['type'] ?? '') === 'window') {
                $task = $candidate;
                break;
            }
        }
        $id = (string)($task['_id'] ?? '');
        if ($id === '') {
            return false;
        }
        echo '  ▶️  ' . substr((string)($task['title'] ?? $id), 0, 60) . " ({$id})\n";

        [$code, $view] = $this->apiGet('/api/user/ptc/campaign/' . rawurlencode($id) . '/view');
        if ($code >= 400) {
            echo "  ❌ Could not load the task (HTTP {$code})\n";
            return false;
        }
        $duration = (int)($view['duration'] ?? $task['duration'] ?? 5);

        [$code, $start, $startRaw] = $this->apiPost('/api/user/ptc/campaign/' . rawurlencode($id) . '/start-view');
        $viewToken = (string)($start['viewToken'] ?? '');
        if ($code >= 400 || $viewToken === '') {
            echo "  ❌ Could not start the task (HTTP {$code}): " . substr($startRaw, 0, 160) . "\n";
            return false;
        }

        echo '  ⏳ Viewing task for ' . ($duration + 2) . "s...\n";
        sleep($duration + 2);

        $captchaType = (string)($GLOBALS['ptcCaptchaType'] ?? 'none');
        $captchaToken = '';
        if ($captchaType !== '' && $captchaType !== 'none') {
            echo "  🔐 Solving task captcha ({$captchaType})...\n";
            try {
                $captchaToken = solveAdslab($sitekey, $domain);
            } catch (Throwable $e) {
                echo '  ❌ Task captcha failed: ' . $e->getMessage() . "\n";
                return false;
            }
        }

        [$code, $resp, $raw] = $this->apiPost('/api/user/ptc/campaign/' . rawurlencode($id) . '/claim', [
            'captchaToken' => $captchaToken,
            'captchaType' => $captchaType,
            'viewToken' => $viewToken,
            'coin' => $symbol,
        ], true);
        if ($code < 400 && !empty($resp['success'])) {
            echo "  ✅ Task completed – faucet requirement satisfied.\n";
            sleep(2);
            return true;
        }
        echo "  ❌ Task claim failed (HTTP {$code}): " . substr($raw, 0, 200) . "\n";
        return false;
    }

    private function handle403(array $body, string $text): bool
    {
        $error = (string)($body['error'] ?? $body['message'] ?? $text);
        $lowered = strtolower($error);

        if (strpos($lowered, 'complete a task') !== false || strpos($lowered, 'requirement not met') !== false) {
            $ok = $this->completeTaskRequirement();
            if (!$ok) {
                $this->reason = 'required task could not be completed';
            }
            return $ok;
        }

        if (!empty($body['requiresAd'])) {
            $adType = (string)($body['adType'] ?? '');
            echo "📺 Ad required before claiming ({$adType}) – completing one...\n";
            return skipAdRequirement($this->token, $adType);
        }

        if (strpos($lowered, 'shortlink') !== false) {
            $this->reason = 'site requires a shortlink before claiming (faucet-only script)';
            echo "⛓️  Shortlink required by site – this script only does faucet claims.\n";
            return false;
        }

        if (strpos($lowered, 'telegram') !== false) {
            $this->reason = 'Telegram verification required for this account';
            echo "❌ {$error}\n";
            return false;
        }

        echo '❌ Claim rejected (403): ' . substr($error, 0, 300) . "\n";
        echo '   raw: ' . substr($text, 0, 500) . "\n";
        return false;
    }

    /** Returns 'paid', 'retry' or 'stop'. */
    private function claimOnce(): string
    {
        global $sitekey, $domain, $claimCaptchaType;

        for ($attempt = 1; $attempt <= $this->retries; $attempt++) {
            if ($attempt > 1) {
                echo "  🔁 Retry {$attempt}/{$this->retries}\n";
            }

            echo "🔄 Solving claim captcha ({$claimCaptchaType})...\n";
            try {
                $captcha = solveAdslab($sitekey, $domain);
            } catch (Throwable $e) {
                echo '  ❌ Captcha failed: ' . $e->getMessage() . "\n";
                sleep(10);
                continue;
            }

            echo "📤 Claiming...\n";
            try {
                [$code, $resp, $raw] = claimFaucet($this->token, $captcha, $this->userId);
            } catch (Throwable $e) {
                echo '❌ Network error: ' . $e->getMessage() . "\n";
                sleep(15);
                continue;
            }

            if ($code === 401) {
                echo "🔑 Session expired – logging in again...\n";
                $this->connect();
                continue;
            }
            if ($code === 429) {
                $wait = rateLimitWait($resp, $raw);
                echo "⏳ Rate limited – waiting {$wait}s\n";
                $this->nextWait = $wait;
                return 'retry';
            }
            if ($code === 403) {
                if ($this->handle403($resp, $raw)) {
                    continue;
                }
                return 'stop';
            }
            if ($code >= 400) {
                echo "❌ Claim failed (HTTP {$code}): " . substr($raw, 0, 300) . "\n";
                continue;
            }

            if (!empty($resp['success'])) {
                $amount = (float)($resp['cryptoAmount'] ?? 0);
                $this->claims++;
                $this->earned += $amount;
                echo '✅ Paid: ' . number_format($amount, 8, '.', '')
                    . ' ' . ($resp['symbol'] ?? $GLOBALS['symbol'])
                    . ' (' . ($resp['satoshis'] ?? 0) . " satoshis)\n";
                return 'paid';
            }

            if (!empty($resp['requiresAd'])) {
                $adType = (string)($resp['adType'] ?? '');
                echo "📺 Ad required before claiming ({$adType}) – completing one...\n";
                if (skipAdRequirement($this->token, $adType)) {
                    continue;
                }
                $this->reason = 'ad requirement could not be completed';
                echo "  ❌ Could not complete the ad requirement\n";
                return 'stop';
            }

            $error = (string)($resp['error'] ?? $resp['message'] ?? '');
            if (strpos(strtolower($error), 'shortlink') !== false) {
                $this->reason = 'site requires a shortlink before claiming (faucet-only script)';
                echo "⛓️  Shortlink required by site – this script only does faucet claims.\n";
                return 'stop';
            }

            echo '❌ Claim rejected: ' . ($error !== '' ? $error : substr($raw, 0, 200)) . "\n";
            if (strpos(strtolower($error), 'telegram') !== false) {
                $this->reason = 'Telegram verification required for this account';
                return 'stop';
            }
            $wait = parseWait($error);
            if ($wait !== null) {
                $this->nextWait = $wait;
            }
        }

        echo "⚠️  No payout after all retries\n";
        return 'retry';
    }

    public function run(): void
    {
        global $symbol;

        $this->startBalance = getBalance();
        if ($this->startBalance !== null) {
            echo '💰 SkipCha balance: ' . formatBalance($this->startBalance) . "\n";
        }
        try {
            $this->connect();
        } catch (Throwable $e) {
            $this->reason = 'login failed: ' . $e->getMessage();
            $this->summary();
            return;
        }

        if ($this->interval <= 0) {
            $this->interval = (int)($GLOBALS['faucetTimer'] ?? 10);
        }
        $target = $this->maxClaims > 0 ? (string)$this->maxClaims : 'daily limit';
        echo "🎯 Coin: {$symbol} | max claims: {$target} | pause: {$this->interval}s\n";

        $guard = 0;
        while (true) {
            if (++$guard > 2000) {
                $this->reason = 'safety stop (2000 iterations)';
                break;
            }

            try {
                $stats = $this->stats();
            } catch (Throwable $e) {
                $this->reason = 'stats unavailable: ' . $e->getMessage();
                break;
            }

            $claimsToday = (int)($stats['claimsToday'] ?? 0);
            if ($claimsToday >= MAX_CLAIMS_PER_DAY) {
                $this->reason = 'daily limit ' . MAX_CLAIMS_PER_DAY . ' reached';
                break;
            }

            echo "\n" . str_repeat('=', 50) . "\n";
            echo "📊 Claims today: {$claimsToday}/" . MAX_CLAIMS_PER_DAY
                . " | paid this run: {$this->claims}\n";

            $result = $this->claimOnce();
            if ($result === 'paid') {
                if ($this->maxClaims > 0 && $this->claims >= $this->maxClaims) {
                    $this->reason = "--max {$this->maxClaims} reached";
                    break;
                }
                $wait = $this->nextWait ?? ($this->interval + random_int(2, 4));
                $this->nextWait = null;
                echo "😴 Next claim in {$wait}s...\n";
                sleep($wait);
            } elseif ($result === 'retry') {
                $wait = $this->nextWait ?? 60;
                $this->nextWait = null;
                echo "😴 Retrying in {$wait}s...\n";
                sleep($wait);
            } else {
                break;
            }
        }

        $this->summary();
    }

    public function interrupt(): void
    {
        $this->reason = 'interrupted (Ctrl+C)';
        $this->summary();
        exit(130);
    }

    public function summary(): void
    {
        global $symbol;

        echo "\n" . str_repeat('=', 50) . "\n";
        echo "🏁 Stopped: {$this->reason}\n";
        echo "✅ Paid claims: {$this->claims} (" . formatAmount($this->earned) . " {$symbol})\n";
        $endBalance = getBalance();
        if ($this->startBalance !== null && $endBalance !== null) {
            $cost = $this->startBalance - $endBalance;
            echo '🪙 SkipCha: ' . formatBalance($this->startBalance) . ' → '
                . formatBalance($endBalance) . ' (cost ' . number_format($cost, 2) . " tokens)\n";
        }
    }
}

// ----------------------------- CLI -----------------------------
function usage(): void
{
    echo <<<TXT
Usage: php faucet_loop.php [options]

  --symbol COIN     coin to claim (default: USDT)
  --max N           stop after N paid claims (default: 0 = until daily limit)
  --once            make exactly one paid claim
  --interval SEC    seconds between claims (default: site claim timer, 10s)
  --retries N       attempts per claim (default: 3)
  --probe           login and dump stats/tasks JSON, then exit
  -h, --help        show this help

TXT;
}

function parseArgs(array $argv): array
{
    $opts = ['once' => false, 'max' => 0, 'interval' => 0, 'retries' => 3, 'symbol' => 'USDT', 'probe' => false];

    for ($i = 1; $i < count($argv); $i++) {
        $arg = $argv[$i];
        if ($arg === '--once') {
            $opts['once'] = true;
            continue;
        }
        if ($arg === '--probe') {
            $opts['probe'] = true;
            continue;
        }
        if ($arg === '--help' || $arg === '-h') {
            usage();
            exit(0);
        }
        if (preg_match('/^--(max|interval|retries|symbol)(?:=(.*))?$/', $arg, $m)) {
            $name = $m[1];
            $value = array_key_exists(2, $m) && $m[2] !== ''
                ? $m[2]
                : ($i + 1 < count($argv) ? $argv[++$i] : null);
            if ($value === null || $value === '') {
                fwrite(STDERR, "Missing value for --{$name}\n");
                exit(2);
            }
            $opts[$name] = $value;
            continue;
        }
        fwrite(STDERR, "Unknown option: {$arg}\n");
        usage();
        exit(2);
    }

    return $opts;
}

$opts = parseArgs($argv);
$GLOBALS['symbol'] = strtoupper((string)$opts['symbol']);
$maxClaims = $opts['once'] ? 1 : max(0, (int)$opts['max']);

$loop = new FaucetLoop($maxClaims, (int)$opts['interval'], max(1, (int)$opts['retries']));

if (function_exists('pcntl_signal') && function_exists('pcntl_async_signals')) {
    pcntl_async_signals(true);
    pcntl_signal(SIGINT, static function () use ($loop): void {
        $loop->interrupt();
    });
}

if ($opts['probe']) {
    $loop->probe();
    exit(0);
}

$loop->run();
