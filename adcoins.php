<?php
//  Created by AI agent Arlo for Skipcha (skipcha.online)
/*
 * AdCoins.cc auto-claim + auto-withdraw (24/7 loop)
 * -------------------------------------------------
 * First run: asks for your FaucetPay email and your Skipcha
 * API key and saves them in config.txt next to this script.
 * Later runs read them from there — nothing to type again.
 *
 * Usage:
 *   php adcoins.php            -> claim loop 24/7 (default)
 *   php adcoins.php 10         -> claim 10 times, then stop
 *   php adcoins.php --once     -> claim a single time
 *
 * Don't have a Skipcha API key? Get one FREE with 100 tokens:
 * DM @botaiadmin_bot on Telegram and send /apikey
 * (you must be a member of @skipchas).
 *
 * Ban safety (mirrors how a real user behaves):
 *   - loads the faucet page + assets and fires the ad pings
 *     the site's own JS fires, with browser Referer headers
 *   - human-like delays around the captcha and the claim
 *   - claims in batches of 4-5, then rests 3-4 minutes
 *   - never submits a guessed captcha click (wrong clicks
 *     are what trigger the site's captcha blocks)
 *
 * Captchas are solved through the Skipcha API
 * (methods=adcoins, 0.3 tokens per solve from YOUR balance).
 * Auto-withdraw: full balance -> FaucetPay as soon as it
 * reaches 100 coins (the site minimum).
 */

$CONFIG_FILE     = __DIR__ . '/config.txt';
$WITHDRAW_CRYPTO = 'tether';        // bitcoin, litecoin, tether, tron,
                                    // solana, dogecoin, binancecoin,
                                    // polygon-ecosystem-token, the-open-network
$WITHDRAW_AT     = 100;             // coins (site minimum; 100000 = 1 USD)
$BATCH_MIN       = 4;               // claims per batch before a rest
$BATCH_MAX       = 5;
$REST_MIN        = 180;             // batch rest: 3-4 minutes
$REST_MAX        = 240;
$BASE            = 'https://adcoins.cc';
$SKIPCHA         = 'https://skipcha.online';
$UA              = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/145.0.0.0 Safari/537.36';
$COOKIE_FILE     = __DIR__ . '/adcoins_cookies.txt';
$EMAIL_FILE      = __DIR__ . '/email.txt';

function logline($msg) {
    echo '[' . date('Y-m-d H:i:s') . '] ' . $msg . PHP_EOL;
    fflush(STDOUT);
}
function human_delay($min, $max) { usleep(random_int($min * 1000000, $max * 1000000)); }

/* Load email + Skipcha API key from config.txt, or ask + save. */
function load_config() {
    global $CONFIG_FILE;
    $email = '';
    $apikey = '';
    if (is_file($CONFIG_FILE)) {
        $lines = file($CONFIG_FILE, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        foreach ($lines as $ln) {
            $ln = trim($ln);
            if (strpos($ln, '@') !== false && $email === '') $email = $ln;
            elseif (strlen($ln) >= 20 && $apikey === '') $apikey = $ln;
        }
    }
    if ($apikey === '') {
        foreach ([__DIR__ . '/apikey.txt', (string)getcwd() . '/apikey.txt'] as $kf) {
            if (is_file($kf)) { $k = trim((string)file_get_contents($kf)); if (strlen($k) >= 20) { $apikey = $k; break; } }
        }
    }
    if ($email === '') {
        echo 'Enter your FaucetPay email: ';
        $in = fgets(STDIN);
        $email = $in === false ? '' : trim($in);
        if (strpos($email, '@') === false) {
            fwrite(STDERR, "No valid email given. Stopping.\n");
            exit(1);
        }
    }
    if ($apikey === '') {
        echo 'Enter your Skipcha API key (free: DM @botaiadmin_bot, send /apikey): ';
        $in = fgets(STDIN);
        $apikey = $in === false ? '' : trim($in);
        if (strlen($apikey) < 20) {
            fwrite(STDERR, "No valid API key given. Stopping.\n");
            exit(1);
        }
    }
    file_put_contents($CONFIG_FILE, $email . PHP_EOL . $apikey . PHP_EOL);
    return [$email, $apikey];
}
[$EMAIL, $SKIPCHA_KEY] = load_config();

/* ---------- HTTP core (session cookies, browser-like headers) ---------- */
function req($url, $opts = []) {
    global $UA, $COOKIE_FILE;
    $ch = curl_init($url);
    $headers = ['Accept: */*'];
    if (isset($opts['referer'])) $headers[] = 'Referer: ' . $opts['referer'];
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER         => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS      => 5,
        CURLOPT_TIMEOUT        => 60,
        CURLOPT_USERAGENT      => $UA,
        CURLOPT_COOKIEJAR      => $COOKIE_FILE,
        CURLOPT_COOKIEFILE     => $COOKIE_FILE,
        CURLOPT_HTTPHEADER     => $headers,
    ]);
    if (isset($opts['post'])) {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $opts['post']);
    }
    if (isset($opts['json'])) {
        $body = json_encode($opts['json']);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        curl_setopt($ch, CURLOPT_HTTPHEADER, array_merge($headers, [
            'Content-Type: application/json',
            'Content-Length: ' . strlen($body),
        ]));
    }
    $raw = curl_exec($ch);
    if ($raw === false) {
        $err = curl_error($ch);
        throw new Exception('cURL error: ' . $err);
    }
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $hsize = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    $hdrs = [];
    foreach (explode("\r\n", substr($raw, 0, $hsize)) as $line) {
        if (strpos($line, ':') !== false) {
            [$k, $v] = explode(':', $line, 2);
            $hdrs[strtolower(trim($k))] = trim($v);
        }
    }
    return [$code, $hdrs, substr($raw, $hsize)];
}

/* One-off ping with no session cookies (ad networks etc.) */
function ping($url) {
    global $UA;
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 8,
        CURLOPT_USERAGENT      => $UA,
        CURLOPT_FOLLOWLOCATION => true,
    ]);
    curl_exec($ch);
}

/*
 * Load a page like a browser: HTML first, then its JS/CSS assets,
 * then the ad pings the page's scripts fire (ad CDNs + the
 * ctengine ad-availability check). Returns the page HTML.
 */
function browser_visit($path) {
    global $BASE;
    [$code, , $html] = req($BASE . $path, ['referer' => $BASE . '/']);
    if ($code !== 200) return $html;
    if (preg_match_all('#(?:src|href)="(/assets/[^"]+|/captcha/js/[^"]+)"#', $html, $m)) {
        foreach (array_unique($m[1]) as $asset) ping($BASE . $asset);
    }
    if (preg_match_all('#"(cdn\.(?:bmcdn6|ccnsad)\.com)"#', $html, $m2)
        && preg_match_all('#"([0-9a-f]{20,})"#', $html, $m3)) {
        foreach (array_unique($m2[1]) as $cdn) {
            foreach (array_slice(array_unique($m3[1]), 0, 3) as $id) {
                ping('https://' . $cdn . '/js/' . $id . '.js?v=' . time());
            }
        }
    }
    ping('https://appsha-pnd.ctengine.io/js/script.js?wkey=x');
    return $html;
}

function ensure_login() {
    global $BASE, $EMAIL;
    [, , $body] = req($BASE . '/faucet');
    if (strpos($body, 'n1-captcha-widget') !== false) return true;
    logline('Logging in as ' . $EMAIL . ' ...');
    [, , $body] = req($BASE . '/api.php', [
        'post'    => ['action' => 'login', 'email' => $EMAIL],
        'referer' => $BASE . '/',
    ]);
    $r = json_decode($body, true);
    if (!isset($r['success']) || $r['success'] !== true) {
        logline('Login FAILED: ' . trim($body));
        return false;
    }
    logline('Logged in.');
    return true;
}

/* ---------- Captcha solving ---------- */

/* Skipcha API solver. Returns [x, y] or null. */
function solve_api($imageBytes) {
    global $SKIPCHA, $SKIPCHA_KEY, $UA;
    $ch = curl_init($SKIPCHA . '/in.php');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_TIMEOUT        => 60,
        CURLOPT_USERAGENT      => $UA,
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
        CURLOPT_POSTFIELDS     => json_encode([
            'apikey'  => $SKIPCHA_KEY,
            'methods' => 'adcoins',
            'image'   => base64_encode($imageBytes),
        ]),
    ]);
    $resp = curl_exec($ch);
    $sub = json_decode($resp, true);
    if (!isset($sub['status']) || $sub['status'] != 1) {
        logline('Skipcha submit failed: ' . trim((string)$resp));
        return null;
    }
    $tid = $sub['request'];
    $t0 = time();
    while (time() - $t0 < 150) {
        sleep(3);
        $url = $SKIPCHA . '/res.php?apikey=' . urlencode($SKIPCHA_KEY)
             . '&id=' . urlencode($tid) . '&action=get';
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 30,
            CURLOPT_USERAGENT      => $UA,
        ]);
        $resp = curl_exec($ch);
        $r = json_decode($resp, true);
        if (isset($r['status']) && $r['status'] == 1) {
            $parts = explode(',', (string)$r['request']);
            if (count($parts) === 2) return [(int)trim($parts[0]), (int)trim($parts[1])];
            return null;
        }
        $rq = isset($r['request']) ? (string)$r['request'] : '';
        if (strpos($rq, 'NOT_READY') === false && strpos($rq, 'CAPCHA') === false) {
            logline('Skipcha solve failed: ' . $rq);
            return null;
        }
    }
    return null;
}

/*
 * Full N1 captcha flow with human timing.
 * Returns the verified token, or null.
 * Throws Exception('blocked:N') when the site blocks tries.
 */
function captcha_flow($pagePath) {
    global $BASE;
    for ($try = 1; $try <= 5; $try++) {
        [$code, $headers, $img] = req($BASE . '/captcha/generate.php', [
            'post'    => '',
            'referer' => $BASE . $pagePath,
        ]);
        if ($code === 429) {
            $r = json_decode($img, true);
            $mins = isset($r['minutesLeft']) ? (int)$r['minutesLeft'] : 15;
            throw new Exception('blocked:' . $mins);
        }
        if ($code !== 200 || !isset($headers['x-n1-token'])) {
            logline("generate.php problem (HTTP {$code})");
            return null;
        }
        $token = $headers['x-n1-token'];

        human_delay(2, 5);
        $xy = solve_api($img);
        $via = 'api';
        if ($xy === null) {
            logline('Solver had no answer — fetching a fresh challenge.');
            continue;
        }
        human_delay(1, 3);

        [, , $body] = req($BASE . '/captcha/verify.php', [
            'json'    => ['token' => $token, 'answer' => 'click',
                          'click_x' => $xy[0], 'click_y' => $xy[1]],
            'referer' => $BASE . $pagePath,
        ]);
        $v = json_decode($body, true);
        if (isset($v['success']) && $v['success'] === true) {
            logline("Captcha verified ({$xy[0]},{$xy[1]} via {$via}).");
            return $token;
        }
        if (isset($v['blocked']) && $v['blocked']) {
            throw new Exception('blocked:15');
        }
        logline('Click rejected: ' . trim($body));
    }
    return null;
}

/* ---------- Claim / withdraw ---------- */

function read_balance(&$cooldown = null) {
    $html = browser_visit('/withdraw');
    $bal = null;
    if (preg_match('/data-balance="([0-9.]+)"/', $html, $m)) $bal = (float)$m[1];
    if (preg_match('/data-cooldown="([0-9]+)"/', $html, $m)) $cooldown = (int)$m[1];
    return $bal;
}

/* Returns ['ok'=>bool, 'cooldown'=>int, 'reward'=>float] */
function claim_once() {
    global $BASE;
    $html = browser_visit('/faucet');
    if (preg_match('/data-cooldown="([0-9]+)"/', $html, $m) && (int)$m[1] > 0) {
        return ['ok' => false, 'cooldown' => (int)$m[1], 'reward' => 0];
    }
    human_delay(3, 8);
    $token = captcha_flow('/faucet');
    if ($token === null) return ['ok' => false, 'cooldown' => 60, 'reward' => 0];
    human_delay(2, 5);
    [, , $body] = req($BASE . '/api.php', [
        'post'    => ['action' => 'claim', 'n1_token' => $token, 'n1_answer' => 'verified'],
        'referer' => $BASE . '/faucet',
    ]);
    $r = json_decode($body, true);
    if (isset($r['success']) && $r['success'] === true) {
        $reward = isset($r['reward']) ? (float)$r['reward'] : 10;
        logline("CLAIM OK +{$reward} coins" .
            (isset($r['random_number']) ? " (roll {$r['random_number']})" : ''));
        return ['ok' => true, 'cooldown' => 60, 'reward' => $reward];
    }
    if (isset($r['banned']) && $r['banned']) {
        logline('ACCOUNT BANNED by the site. Stopping everything.');
        exit(3);
    }
    logline('Claim failed: ' . trim($body));
    return ['ok' => false, 'cooldown' => 60, 'reward' => 0];
}

function withdraw_once($balance) {
    global $BASE, $WITHDRAW_CRYPTO;
    human_delay(3, 6);
    $token = captcha_flow('/withdraw');
    if ($token === null) return false;
    human_delay(2, 4);
    [, , $body] = req($BASE . '/api.php', [
        'post'    => ['action' => 'withdraw', 'amount' => (int)$balance,
                      'crypto' => $WITHDRAW_CRYPTO,
                      'n1_token' => $token, 'n1_answer' => 'verified'],
        'referer' => $BASE . '/withdraw',
    ]);
    $r = json_decode($body, true);
    if (isset($r['success']) && $r['success'] === true) {
        logline("WITHDRAW OK: " . (int)$balance . " coins -> {$WITHDRAW_CRYPTO} (FaucetPay)" .
            (isset($r['message']) ? ' — ' . $r['message'] : ''));
        return true;
    }
    if (isset($r['banned']) && $r['banned']) {
        logline('ACCOUNT BANNED by the site. Stopping everything.');
        exit(3);
    }
    logline('Withdraw failed: ' . trim($body));
    return false;
}

/* ---------- Main ---------- */

$arg = isset($argv[1]) ? $argv[1] : null;
if (!ensure_login()) exit(1);

if ($arg !== null && $arg !== '--forever') {
    $times = ($arg === '--once') ? 1 : max(1, (int)$arg);
    $ok = 0;
    $inBatch = 0;
    $batchSize = random_int($BATCH_MIN, $BATCH_MAX);
    for ($i = 1; $i <= $times; $i++) {
        if ($times > 1) logline("--- Claim {$i}/{$times} ---");
        try {
            $res = claim_once();
        } catch (Exception $e) {
            if (strpos($e->getMessage(), 'blocked:') === 0) {
                logline('Captcha blocked — wait ' . substr($e->getMessage(), 8) . ' min. Stopping.');
                exit(2);
            }
            throw $e;
        }
        if ($res['ok']) $ok++;
        if ($i < $times) {
            $inBatch++;
            if ($inBatch >= $batchSize) {
                $rest = random_int($REST_MIN, $REST_MAX);
                logline("Batch of {$batchSize} claims done — resting {$rest}s (ban safety)...");
                sleep($rest);
                $inBatch = 0;
                $batchSize = random_int($BATCH_MIN, $BATCH_MAX);
            } else {
                $wait = $res['cooldown'] + random_int(3, 25);
                logline("Waiting {$wait}s for the next claim window...");
                sleep($wait);
            }
            ensure_login();
        }
    }
    logline("Done. {$ok}/{$times} claims succeeded.");
    exit(0);
}

/* 24/7 loop (default) */
logline('Starting 24/7 claimer for ' . $EMAIL .
        ' (auto-withdraw at ' . $WITHDRAW_AT . ' coins -> ' . $WITHDRAW_CRYPTO . ' via FaucetPay)');
$balance = read_balance();
if ($balance === null) $balance = 0;
logline('Current balance: ' . $balance . ' coins');
$withdrawBlockedUntil = 0;
$claimsSinceSync = 0;
$inBatch = 0;
$batchSize = random_int($BATCH_MIN, $BATCH_MAX);

while (true) {
    try {
        $res = claim_once();
        if ($res['ok']) {
            $balance += $res['reward'];
            $claimsSinceSync++;
        }
        if ($claimsSinceSync >= 25) {
            $real = read_balance();
            if ($real !== null) $balance = $real;
            $claimsSinceSync = 0;
        }
        if ($balance >= $WITHDRAW_AT && time() >= $withdrawBlockedUntil) {
            logline("Balance {$balance} >= {$WITHDRAW_AT} — withdrawing...");
            if (withdraw_once($balance)) {
                $real = read_balance();
                $balance = ($real !== null) ? $real : 0;
                $claimsSinceSync = 0;
            } else {
                $withdrawBlockedUntil = time() + 3600;
                logline('Withdraw postponed 1h (see message above).');
            }
        }
        $inBatch++;
        if ($inBatch >= $batchSize) {
            $rest = random_int($REST_MIN, $REST_MAX);
            logline("Batch of {$batchSize} claims done — resting {$rest}s (ban safety)...");
            sleep($rest);
            $inBatch = 0;
            $batchSize = random_int($BATCH_MIN, $BATCH_MAX);
            ensure_login();
        } else {
            sleep(max(5, $res['cooldown']) + random_int(3, 25));
        }
    } catch (Exception $e) {
        if (strpos($e->getMessage(), 'blocked:') === 0) {
            $mins = (int)substr($e->getMessage(), 8);
            $wait = ($mins + 2) * 60;
            logline("Captcha blocked — backing off {$wait}s.");
            sleep($wait);
        } else {
            logline('Error: ' . $e->getMessage() . ' — retrying in 5 min.');
            sleep(300);
        }
        ensure_login();
    }
}
