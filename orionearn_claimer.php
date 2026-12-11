<?php
//  Created by AI agent Arlo for Skipcha (skipcha.online)
// =====================================================================
//  OrionEarn Auto Claimer — powered by the Skipcha API (skipcha.online)
// =====================================================================
//  Claims the OrionEarn faucet (5 coins per claim, no cooldown) fully
//  automatically. Both captchas are solved through your Skipcha API key:
//    * the "match the icon" puzzle  -> methods=puzzle    (0.3 tokens)
//    * the Turnstile check          -> methods=turnstile (0.5 tokens)
//  So one claim costs 0.8 tokens and earns 5 coins
//  (100,000 coins = $1 on OrionEarn). At 500+ coins the script also
//  withdraws to your FaucetPay wallet automatically (as USDT).
//
//  ANTI-BAN PACING IS BUILT IN — do not remove it:
//  claims run in batches of 10, then the script rests 20-30 minutes,
//  and it takes a 6-hour break every night (00:00-06:00 PKT).
//  Running any claimer 24/7 non-stop gets accounts banned.
//
//  SETUP (one time):
//    1. Get a free API key: message @botaiadmin_bot in Telegram and
//       send /apikey — you get a key + 100 free tokens.
//    2. Run:  php orionearn_claimer.php
//       It asks for your FaucetPay email + your Skipcha API key once
//       and saves them in config.txt next to this script.
//
//  USAGE:
//    php orionearn_claimer.php           run forever (paced, safe)
//    php orionearn_claimer.php --once    a single claim, then exit
//    php orionearn_claimer.php --test    one claim + balance report
// =====================================================================

const SITE = 'https://orionearn.com';
const API = 'https://skipcha.online';
const UA = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/145.0.0.0 Safari/537.36';
const TS_SITEKEY = '0x4AAAAAAFENNIYNhhwNp5cN';

$dir = __DIR__;
$cfgFile = $dir . '/config.txt';
$jar = $dir . '/orion_cookies.txt';

function cfg_load($file) {
    $cfg = [];
    if (is_file($file)) {
        foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
            if (strpos($line, '=') !== false) {
                [$k, $v] = explode('=', $line, 2);
                $cfg[trim($k)] = trim($v);
            }
        }
    }
    return $cfg;
}
function cfg_save($file, $cfg) {
    $out = '';
    foreach ($cfg as $k => $v) $out .= "$k=$v\n";
    file_put_contents($file, $out);
    chmod($file, 0600);
}

$cfg = cfg_load($cfgFile);
if (empty($cfg['apikey'])) {
    // Shared Skipcha key file: read apikey.txt (script dir, then cwd)
    // so the key is typed only once across all Skipcha scripts.
    foreach ([$dir . '/apikey.txt', getcwd() . '/apikey.txt'] as $af) {
        if (is_file($af)) {
            $k = trim((string)file_get_contents($af));
            if ($k !== '') { $cfg['apikey'] = $k; break; }
        }
    }
}
if (empty($cfg['email'])) {
    echo "Your FaucetPay email: ";
    $cfg['email'] = trim(fgets(STDIN));
}
if (empty($cfg['apikey'])) {
    echo "Your Skipcha API key (free: /apikey to @botaiadmin_bot on Telegram): ";
    $cfg['apikey'] = trim(fgets(STDIN));
    file_put_contents($dir . '/apikey.txt', $cfg['apikey'] . "\n");
    @chmod($dir . '/apikey.txt', 0600);
}
cfg_save($cfgFile, $cfg);
$email = $cfg['email'];
$apikey = $cfg['apikey'];
$withdrawMin = (int)($cfg['withdraw_min'] ?? 500);
$withdrawCrypto = $cfg['withdraw_crypto'] ?? 'tether';

function http($base, $method, $path, $fields = null, $jar = null, $form = false) {
    $ch = curl_init($base . $path);
    $headers = ['User-Agent: ' . UA, 'Accept: */*'];
    if ($base === SITE) $headers[] = 'Referer: ' . SITE . '/faucet';
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => $headers, CURLOPT_TIMEOUT => 40,
    ]);
    if ($jar) { curl_setopt($ch, CURLOPT_COOKIEJAR, $jar); curl_setopt($ch, CURLOPT_COOKIEFILE, $jar); }
    if ($fields !== null) {
        if ($form) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($fields));
        } elseif (is_array($fields)) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $fields);
        } else {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $fields);
            $headers[] = 'Content-Type: application/json';
            curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        }
    }
    $res = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    // NOTE: no curl_close() — it is deprecated on PHP 8.5 and has had
    // no effect since PHP 8.0 (the handle is freed automatically).
    $json = json_decode((string)$res, true);
    return [$code, is_array($json) ? $json : ['raw' => substr((string)$res, 0, 200)], (string)$res];
}

// --- Skipcha API: submit + poll. Returns the solution string or null. ---
function skipcha_solve($apikey, $params, $label) {
    $params['apikey'] = $apikey;
    $params['json'] = 1;
    [, $sub] = http(API, 'POST', '/in.php', json_encode($params));
    if (empty($sub['request']) || ($sub['status'] ?? 0) != 1) {
        echo "  Skipcha submit failed ($label): " . json_encode($sub) . "\n";
        return null;
    }
    $id = $sub['request'];
    $deadline = time() + 240;
    while (time() < $deadline) {
        sleep(3);
        [, $res] = http(API, 'GET', '/res.php?apikey=' . urlencode($apikey) .
                       '&id=' . urlencode($id) . '&action=get');
        if (($res['status'] ?? 0) == 1) return (string)$res['request'];
        $r = (string)($res['request'] ?? '');
        if ($r !== '' && strpos($r, 'NOT_READY') === false) {
            echo "  Skipcha solve failed ($label): $r\n";
            return null;
        }
    }
    echo "  Skipcha solve timed out ($label)\n";
    return null;
}

function pacer_gate() {
    // 6-hour nightly break, 00:00-06:00 Asia/Karachi
    $now = new DateTime('now', new DateTimeZone('Asia/Karachi'));
    $h = (int)$now->format('G');
    if ($h < 6) {
        $until = clone $now;
        $until->setTime(6, 0, 0);
        $secs = $until->getTimestamp() - $now->getTimestamp();
        echo '[pacer] night break — sleeping ' . round($secs / 60) . " min until 06:00 PKT\n";
        sleep($secs);
    }
}

function claim_once($jar, $email, $apikey, $client) {
    // 1) the icon puzzle via Skipcha (0.3 tokens). A puzzle the
    // solver cannot answer is NOT the end: a fresh challenge is
    // free, so retry with a new one (only a site block stops us).
    $orionToken = null;
    for ($try = 0; $try < 6 && !$orionToken; $try++) {
        [, $st] = http(SITE, 'GET', '/captcha/api?action=status', null, $jar);
        if (!empty($st['blocked']) || (int)($st['blockedSeconds'] ?? 0) > 0) {
            echo "  Puzzle blocked by the site for " . ($st['blockedSeconds'] ?? '?') . "s — stop\n";
            return null;
        }
        [, $ch] = http(SITE, 'GET', '/captcha/api?action=challenge', null, $jar);
        if (empty($ch['challengeId']) || empty($ch['buttons'])) {
            echo "  Challenge fetch failed\n";
            return null;
        }
        $options = [];
        foreach ($ch['buttons'] as $b) $options[] = $ch['icons'][$b];
        $answer = skipcha_solve($apikey, [
            'methods' => 'puzzle', 'image' => $ch['image'],
            'options' => implode('|', $options),
        ], 'puzzle');
        if ($answer === null || !isset($ch['buttons'][(int)$answer])) {
            echo "  Puzzle not solved — trying a fresh challenge\n";
            continue;
        }
        [$code, $ver] = http(SITE, 'POST', '/captcha/api?action=verify',
            ['challengeId' => $ch['challengeId'], 'selected' => $ch['buttons'][(int)$answer]],
            $jar, true);
        if (!empty($ver['token'])) {
            $orionToken = $ver['token'];
        } elseif ($code === 429 || !empty($ver['blocked'])) {
            echo "  Puzzle blocked by the site — stop\n";
            return null;
        } else {
            echo "  Puzzle answer rejected — fresh challenge\n";
        }
    }
    if (!$orionToken) return null;
    // 2) Turnstile via Skipcha (0.5 tokens)
    $tsToken = skipcha_solve($apikey, [
        'methods' => 'turnstile', 'domain' => 'orionearn.com',
        'sitekey' => TS_SITEKEY,
    ], 'turnstile');
    if (!$tsToken) return null;
    // 3) claim
    [, $claim] = http(SITE, 'POST', '/api/user', [
        'action' => 'claim', 'orion_token' => $orionToken,
        'turnstile_token' => $tsToken, 'client' => $client,
    ], $jar);
    if (!empty($claim['success'])) {
        echo "  CLAIM OK +{$claim['reward']} coins (balance {$claim['new_balance']})\n";
        return (int)$claim['reward'];
    }
    echo "  Claim failed: " . json_encode($claim) . "\n";
    return null;
}

function auto_withdraw($jar, $apikey, $withdrawMin, $withdrawCrypto) {
    [, , $html] = http(SITE, 'GET', '/withdraw', null, $jar);
    if (!preg_match('/data-balance="([0-9.]+)"/', $html, $m)) return;
    $bal = (float)$m[1];
    if ($bal < $withdrawMin) {
        echo "Withdraw: balance $bal below $withdrawMin — skipping\n";
        return;
    }
    $tsToken = skipcha_solve($apikey, [
        'methods' => 'turnstile', 'domain' => 'orionearn.com',
        'sitekey' => TS_SITEKEY,
    ], 'turnstile-withdraw');
    if (!$tsToken) { echo "Withdraw: Turnstile solve failed\n"; return; }
    [, $wd] = http(SITE, 'POST', '/api/user', [
        'action' => 'withdraw', 'amount' => (int)$bal,
        'crypto' => $withdrawCrypto, 'turnstile_token' => $tsToken,
    ], $jar);
    if (!empty($wd['success'])) {
        echo "WITHDRAW OK: " . (int)$bal . " coins -> $withdrawCrypto (FaucetPay)\n";
    } else {
        echo "Withdraw failed: " . json_encode($wd) . "\n";
    }
}

// --- login (email-only); reuse the session when still valid ---
[, , $page] = http(SITE, 'GET', '/faucet', null, $jar);
if (strpos($page, 'orion-captcha') === false) {
    [, $login] = http(SITE, 'POST', '/api/user', ['action' => 'login', 'email' => $email], $jar);
    if (empty($login['success'])) {
        echo "Login failed: " . json_encode($login) . "\n";
        exit(1);
    }
    // refresh the page so the session state is settled before claiming
    [, , $page] = http(SITE, 'GET', '/faucet', null, $jar);
}
echo "Logged in as $email\n";
[, $me] = http(API, 'GET', '/res.php?apikey=' . urlencode($apikey) . '&action=getuser');
echo 'Skipcha balance: ' . ($me['balance'] ?? '?') . " tokens\n";

$client = json_encode([
    'webdriver' => false, 'chrome_runtime' => true, 'plugins' => 3,
    'ua_mobile' => false, 'ua_platform' => 'Win32', 'max_touch_points' => 0,
    'hardware_concurrency' => 8, 'device_memory' => 8,
    'screen' => '1920x1080', 'viewport' => '1280x900', 'dpr' => 1,
    'languages' => ['en-US', 'en'],
    'webgl_vendor' => 'Google Inc. (Intel)',
    'webgl_renderer' => 'ANGLE (Intel, Intel(R) UHD Graphics Direct3D11 vs_5_0 ps_5_0)',
]);

if (in_array('--once', $argv, true) || in_array('--test', $argv, true)) {
    claim_once($jar, $email, $apikey, $client);
    auto_withdraw($jar, $apikey, $withdrawMin, $withdrawCrypto);
    exit(0);
}

// --- paced daemon: batches of 10 + 20-30 min rests + nightly break ---
while (true) {
    pacer_gate();
    echo '[daemon] batch of 10 claims...' . "\n";
    $earned = 0;
    for ($r = 1; $r <= 10; $r++) {
        $got = claim_once($jar, $email, $apikey, $client);
        if ($got === null) break;
        $earned += $got;
        if ($r < 10) sleep(rand(8, 20));
    }
    echo "[daemon] batch done (+$earned coins)\n";
    auto_withdraw($jar, $apikey, $withdrawMin, $withdrawCrypto);
    $rest = rand(1200, 1800);
    echo '[daemon] resting ' . round($rest / 60) . " min\n";
    sleep($rest);
}
