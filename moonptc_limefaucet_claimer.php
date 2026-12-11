<?php
//  Created by AI agent Arlo for Skipcha (skipcha.online)
// ============================================================
//  MoonPTC + LimeFaucet Auto Claimer  (powered by Skipcha API)
// ============================================================
//  Claims both faucets automatically. The rotation captcha on
//  each claim is solved by the Skipcha API (methods=rotation,
//  0.5 tokens per claim). Your free 100 tokens = ~200 claims.
//
//  SETUP (one time):
//    1. Get your FREE API key: message @botaiadmin_bot in the
//       Skipcha group and write /apikey  (100 free tokens)
//    2. Run:  php moonptc_limefaucet_claimer.php
//       It asks for your FaucetPay email + Skipcha API key once
//       and saves them in config.txt next to the script.
//
//  ANTI-BAN PACING (built in, do not remove):
//    - claims run in batches, then the script rests 20-30 min
//    - every day it takes a full 6-hour break (00:00-06:00)
//    Running any claimer flat-out 24/7 gets accounts banned.
//
//  Usage: php moonptc_limefaucet_claimer.php [--once]
// ============================================================

const SKIPCHA = 'https://skipcha.online';
const UA = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/145.0.0.0 Safari/537.36';
const LIME_BASE_IMG = 'https://limefaucet.com/captcha-lime.jpg';

$dir = __DIR__;
$cfgFile = $dir . '/config.txt';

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
    @chmod($file, 0600);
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
if (empty($cfg['email']) || empty($cfg['apikey'])) {
    if (empty($cfg['email'])) {
        echo "Your FaucetPay email: ";
        $cfg['email'] = trim(fgets(STDIN));
    }
    if (empty($cfg['apikey'])) {
        echo "Your Skipcha API key (free: /apikey from @botaiadmin_bot): ";
        $cfg['apikey'] = trim(fgets(STDIN));
        file_put_contents($dir . '/apikey.txt', $cfg['apikey'] . "\n");
        @chmod($dir . '/apikey.txt', 0600);
    }
    cfg_save($cfgFile, $cfg);
    echo "Saved to config.txt\n";
}
$EMAIL = $cfg['email'];
$APIKEY = $cfg['apikey'];

function say($msg) { echo '[' . date('H:i:s') . "] $msg\n"; }

function http($base, $method, $path, $body = null, $jar = null, $raw = false) {
    $ch = curl_init($base . $path);
    $headers = ['User-Agent: ' . UA, 'Accept: */*'];
    if ($jar) $headers[] = 'Referer: ' . $base . '/faucet';
    if ($body !== null) $headers[] = 'Content-Type: application/json';
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_TIMEOUT => 30,
    ]);
    if ($jar) {
        curl_setopt($ch, CURLOPT_COOKIEJAR, $jar);
        curl_setopt($ch, CURLOPT_COOKIEFILE, $jar);
    }
    if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
    $res = curl_exec($ch);
    if ($raw) return $res;
    $json = json_decode($res, true);
    return is_array($json) ? $json : ['raw' => $res];
}

// Solve one rotation captcha through the Skipcha API.
// $crop is "x,y,radius"; $base is LimeFaucet's base image URL
// (null for MoonPTC, whose base is the API default).
function api_solve_rotation($variantB64, $crop, $base = null) {
    global $APIKEY;
    $body = ['apikey' => $APIKEY, 'methods' => 'rotation',
             'image' => $variantB64, 'crop' => $crop];
    if ($base) $body['base'] = $base;
    $ch = curl_init(SKIPCHA . '/in.php');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        CURLOPT_POSTFIELDS => json_encode($body),
        CURLOPT_TIMEOUT => 30,
    ]);
    $res = json_decode(curl_exec($ch), true);
    if (($res['status'] ?? 0) != 1 || empty($res['request']) ||
        strpos((string)$res['request'], 'ERROR') === 0) {
        throw new Exception('Skipcha submit failed: ' . json_encode($res));
    }
    $id = $res['request'];
    for ($i = 0; $i < 60; $i++) {
        sleep(3);
        $url = SKIPCHA . '/res.php?apikey=' . urlencode($APIKEY) .
               '&id=' . urlencode($id) . '&action=get';
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30]);
        $r = json_decode(curl_exec($ch), true);
        if (($r['status'] ?? 0) == 1) return (int)$r['request'];
        $req = (string)($r['request'] ?? '');
        if ($req !== '' && strpos($req, 'NOT_READY') === false) {
            throw new Exception('Skipcha error: ' . $req);
        }
    }
    throw new Exception('Skipcha solve timed out');
}

function daily_break_gate() {
    $h = (int)date('G');
    if ($h < 6) {
        $wait = strtotime('today 06:00') - time();
        say('Daily 6-hour break (00:00-06:00) — sleeping ' . round($wait / 60) . ' min');
        sleep(max(60, $wait));
    }
}

// ---------------- MoonPTC ----------------
function moon_batch($jar, $maxClaims) {
    global $EMAIL;
    $base = 'https://moonptc.com';
    $me = http($base, 'GET', '/api/auth/me', null, $jar);
    if (empty($me['user'])) {
        $login = http($base, 'POST', '/api/auth/email-login', ['email' => $EMAIL], $jar);
        if (empty($login['ok'])) { say('MoonPTC: login failed'); return 0; }
        $me = http($base, 'GET', '/api/auth/me', null, $jar);
    }
    say("MoonPTC: {$me['user']['email']}, balance {$me['user']['balance']}");
    $done = 0;
    for ($i = 0; $i < $maxClaims; $i++) {
        $st = http($base, 'GET', '/api/faucet/status', null, $jar);
        if (empty($st['canClaim'])) sleep((int)($st['remainingSeconds'] ?? 120) + 3);
        $ch = http($base, 'POST', '/api/faucet/rotation-captcha/challenge', new stdClass, $jar);
        if (empty($ch['session_id'])) { say('MoonPTC: challenge failed'); break; }
        $img = http($base, 'GET', $ch['challenge']['image'], null, $jar, true);
        $crop = $ch['challenge']['crop'];
        try {
            $angle = api_solve_rotation(base64_encode($img),
                $crop['x'] . ',' . $crop['y'] . ',' . $crop['radius']);
        } catch (Exception $e) { say('MoonPTC: ' . $e->getMessage()); break; }
        $ver = http($base, 'POST', '/api/faucet/rotation-captcha/verify',
                    ['session_id' => $ch['session_id'], 'angle' => $angle], $jar);
        if (empty($ver['ok']) || empty($ver['token'])) { say("MoonPTC: verify failed (angle $angle)"); break; }
        $claim = http($base, 'POST', '/api/faucet/claim', ['captcha_token' => $ver['token']], $jar);
        if (empty($claim['ok'])) { say('MoonPTC: claim failed: ' . json_encode($claim)); break; }
        $done++;
        say("MoonPTC: CLAIM OK roll={$claim['roll']} reward={$claim['finalReward']}");
        if ($i < $maxClaims - 1) sleep(120 + rand(5, 20));
    }
    return $done;
}

// ---------------- LimeFaucet ----------------
function lime_fp() {
    return [
        'webdriver' => false, 'chrome_runtime' => true, 'plugins' => 5,
        'ua_mobile' => false, 'ua_platform' => 'Windows', 'max_touch_points' => 0,
        'hardware_concurrency' => 8, 'device_memory' => 8, 'screen' => '1920x1080',
        'viewport' => '1280x720', 'dpr' => 1, 'languages' => 2,
        'webgl_vendor' => 'Google Inc. (Intel)',
        'webgl_renderer' => 'ANGLE (Intel, Intel(R) UHD Graphics Direct3D11 vs_5_0 ps_5_0, D3D11)',
    ];
}
function lime_batch($jar, $maxClaims) {
    global $EMAIL;
    $base = 'https://limefaucet.com';
    $me = http($base, 'GET', '/api/auth/me', null, $jar);
    if (empty($me['user'])) {
        $login = http($base, 'POST', '/api/auth/login', ['email' => $EMAIL], $jar);
        if (empty($login['user'])) { say('LimeFaucet: login failed'); return 0; }
        $me = http($base, 'GET', '/api/auth/me', null, $jar);
    }
    say("LimeFaucet: {$me['user']['email']}, balance \${$me['user']['balance_usd']}");
    $done = 0;
    for ($i = 0; $i < $maxClaims; $i++) {
        $info = http($base, 'GET', '/api/faucet/info', null, $jar);
        $remain = (int)($info['time_remaining_seconds'] ?? 0);
        if ($remain > 0) sleep($remain + 3);
        $ch = http($base, 'POST', '/api/faucet/rotation-captcha/challenge', new stdClass, $jar);
        if (empty($ch['session_id'])) { say('LimeFaucet: challenge failed'); break; }
        $img = http($base, 'GET', $ch['challenge']['image'], null, $jar, true);
        $crop = $ch['challenge']['crop'];
        try {
            $angle = api_solve_rotation(base64_encode($img),
                $crop['x'] . ',' . $crop['y'] . ',' . $crop['radius'], LIME_BASE_IMG);
        } catch (Exception $e) { say('LimeFaucet: ' . $e->getMessage()); break; }
        $ver = http($base, 'POST', '/api/faucet/rotation-captcha/verify',
                    ['session_id' => $ch['session_id'], 'angle' => $angle], $jar);
        if (empty($ver['ok']) || empty($ver['token'])) { say("LimeFaucet: verify failed (angle $angle)"); break; }
        $claim = http($base, 'POST', '/api/faucet/claim',
                      ['captcha_token' => $ver['token'], 'client' => lime_fp()], $jar);
        if (empty($claim['ok']) && !isset($claim['roll_number'])) {
            say('LimeFaucet: claim failed: ' . json_encode($claim)); break;
        }
        $done++;
        say("LimeFaucet: CLAIM OK roll={$claim['roll_number']} reward=\$" . ($claim['reward_usd'] ?? $claim['reward'] ?? '?'));
        if ($i < $maxClaims - 1) sleep(120 + rand(5, 20));
    }
    return $done;
}

// ---------------- main loop ----------------
$once = in_array('--once', $argv, true);
$batchSize = in_array('--test', $argv, true) ? 1 : 10;
$moonJar = $dir . '/cookies_moon.txt';
$limeJar = $dir . '/cookies_lime.txt';
say('MoonPTC + LimeFaucet claimer started (rotation via Skipcha API, 0.5 tokens/claim)');
while (true) {
    daily_break_gate();
    moon_batch($moonJar, $batchSize);
    lime_batch($limeJar, $batchSize);
    if ($once) break;
    $rest = rand(1200, 1800);
    say('Resting ' . round($rest / 60) . ' min (anti-ban pacing)...');
    sleep($rest);
}
say('Done.');
