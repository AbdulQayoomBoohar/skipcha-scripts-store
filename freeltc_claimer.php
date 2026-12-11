<?php
//  Created by AI agent Arlo for Skipcha (skipcha.online)
// =====================================================================
//  FreeLTC Auto Claimer — powered by the Skipcha API (skipcha.online)
// =====================================================================
//  Claims the FreeLTC faucet fully automatically:
//    * login is email-only (your FaucetPay email — no password) and is
//      guarded by Turnstile, solved through your Skipcha API key:
//      methods=turnstile -> 0.5 tokens per login solve
//    * every claim pays +10 coins instantly to your account
//    * after a few claims the site shows a "Verify you are human"
//      picture grid — the script solves it through your Skipcha API
//      key: methods=vturn -> 0.3 tokens per solve (only when it shows)
//
//  ANTI-BAN PACING IS BUILT IN — do not remove it:
//  claims run in batches of 10, then the script rests 20-30 minutes,
//  and it takes a 6-hour break every night (00:00-06:00 PKT).
//  Running any claimer 24/7 non-stop gets accounts banned.
//
//  SETUP (one time):
//    1. Get a free API key: message @botaiadmin_bot in Telegram and
//       send /apikey — you get a key + 100 free tokens.
//    2. Run:  php freeltc_claimer.php
//       It asks for your FaucetPay email + your Skipcha API key once
//       and saves them in config.txt next to this script.
//
//  USAGE:
//    php freeltc_claimer.php           run forever (paced, safe)
//    php freeltc_claimer.php --once    a single claim, then exit
// =====================================================================
date_default_timezone_set('Asia/Karachi');

const SITE = 'https://freeltc.fun';
const API = 'https://skipcha.online';
const UA = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0.0.0 Safari/537.36';
const TS_KEY = '0x4AAAAAABe0a1edZofyKcHQ';
const GAP = 70; // seconds between claims (site claim timer)

$dir = __DIR__;
$cfgFile = $dir . '/config.txt';
$jar = $dir . '/cookies.txt';

function cfg_load($file) {
    $cfg = [];
    if (is_file($file)) {
        foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
            if (strpos($line, '=') !== false && $line[0] !== '#') {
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

function logmsg($s) { echo '[' . date('H:i:s') . "] $s\n"; }

function http($url, $data = null, $json = false, $ajax = false) {
    $ch = curl_init($url);
    $headers = ['User-Agent: ' . UA, 'Accept: */*'];
    if ($ajax) {
        $headers[] = 'X-Requested-With: XMLHttpRequest';
        $headers[] = 'Referer: ' . SITE . '/faucet';
    }
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS => 5,
        CURLOPT_TIMEOUT => 40,
        CURLOPT_COOKIEJAR => $GLOBALS['jar'],
        CURLOPT_COOKIEFILE => $GLOBALS['jar'],
        CURLOPT_HTTPHEADER => $headers,
    ]);
    if ($data !== null) {
        curl_setopt($ch, CURLOPT_POST, true);
        if ($json) {
            $headers[] = 'Content-Type: application/json';
            curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $data);
        } else {
            curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($data));
        }
    }
    $body = curl_exec($ch);
    $final = curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
    return [$body ?: '', $final];
}

function form_fields($html, $actionPart, &$action = null) {
    if (!preg_match('/<form[^>]*' . preg_quote($actionPart, '/') . '.*?<\/form>/s', $html, $m)) return null;
    $body = $m[0];
    preg_match('/action="([^"]+)"/', $body, $am);
    $action = $am[1] ?? null;
    $data = [];
    if (preg_match_all('/<(input|select)[^>]*>/', $body, $tags)) {
        foreach ($tags[0] as $t) {
            if (!preg_match('/name="([^"]+)"/', $t, $nm)) continue;
            if (strpos($t, '<select') === 0) {
                preg_match('/<option[^>]*value="([^"]+)"/', $body, $om);
                $data[$nm[1]] = $om[1] ?? '';
            } else {
                preg_match('/value="([^"]*)"/', $t, $vm);
                $data[$nm[1]] = $vm[1] ?? '';
            }
        }
    }
    return $data;
}

// --- Skipcha API: submit + poll a solve; returns the answer or null. ---
function skipcha_solve($apikey, $payload, $deadlineSecs = 180) {
    $payload['apikey'] = $apikey;
    $payload['json'] = 1;
    [$raw] = http(API . '/in.php', json_encode($payload), true);
    $sub = json_decode($raw, true);
    if (empty($sub['request']) || ($sub['status'] ?? 0) != 1) {
        logmsg('Skipcha submit failed: ' . substr($raw, 0, 120));
        return null;
    }
    $id = $sub['request'];
    $deadline = time() + $deadlineSecs;
    while (time() < $deadline) {
        sleep(3);
        [$raw] = http(API . '/res.php?apikey=' . urlencode($apikey) .
                      '&id=' . urlencode($id) . '&action=get');
        $res = json_decode($raw, true);
        if (($res['status'] ?? 0) == 1) return (string)$res['request'];
        $r = (string)($res['request'] ?? '');
        if ($r !== '' && strpos($r, 'NOT_READY') === false) {
            logmsg("Skipcha solve failed: $r");
            return null;
        }
    }
    logmsg('Skipcha solve timed out');
    return null;
}

function do_login() {
    global $email, $apikey;
    [$html] = http(SITE . '/');
    if (strpos($html, 'auth/logout') !== false) { logmsg('login: already logged in'); return true; }
    // Solve FIRST: an API solve can take a while, and the login form's
    // hidden fields go stale — fetch a fresh form right before posting.
    $tok = skipcha_solve($apikey, [
        'methods' => 'turnstile', 'domain' => 'freeltc.fun', 'sitekey' => TS_KEY,
    ], 240);
    if ($tok === null) { logmsg('login: turnstile solve failed'); return false; }
    [$html] = http(SITE . '/');
    $data = form_fields($html, 'auth/login', $action);
    if (!$data) { logmsg('login: form not found'); return false; }
    $data['wallet'] = $email;
    $data['cf-turnstile-response'] = $tok;
    [$body] = http($action, $data);
    if (strpos($body, 'auth/logout') !== false) { logmsg('login: OK'); return true; }
    [$html] = http(SITE . '/dashboard');
    $ok = strpos($html, 'auth/logout') !== false;
    logmsg('login: ' . ($ok ? 'OK' : 'FAILED'));
    return $ok;
}

function balance() {
    [$html] = http(SITE . '/dashboard');
    $txt = preg_replace('/\s+/', ' ', strip_tags($html));
    if (preg_match('/Account [Bb]alance\s*([\d.]+)\s*Coins/', $txt, $m)) return $m[1];
    return null;
}

// The "Verify you are human" picture grid: fetch a challenge from the
// site, solve it with the Skipcha vturn method, return the extra claim
// fields (captcha_id + captcha_sel + rotated csrf), or null.
function vturn_fields($html, $data) {
    global $apikey;
    if (!preg_match('/data-url="([^"]+)"[^>]*data-csrf-name="([^"]+)"/s', $html, $m)) {
        logmsg('verify: challenge box not found'); return null;
    }
    [, $url, $csrfName] = $m;
    [$resp] = http($url, [$csrfName => $data[$csrfName] ?? ''], false, true);
    $j = json_decode($resp, true);
    if (empty($j['ok']) || empty($j['id']) || empty($j['tokens'])) {
        logmsg('verify: bad challenge response'); return null;
    }
    $img = preg_replace('/^data:[^,]+,/', '', $j['img'] ?? '');
    $question = trim(($j['label'] ?? '') . ' ' . ($j['hint'] ?? ''));
    $ans = skipcha_solve($apikey, ['methods' => 'vturn', 'image' => $img, 'question' => $question], 55);
    if ($ans === null) { logmsg('verify: solve failed'); return null; }
    $extra = ['captcha_id' => $j['id'], 'captcha_sel' => []];
    foreach (explode(',', $ans) as $ix) {
        $ix = (int)trim($ix);
        if (isset($j['tokens'][$ix])) $extra['captcha_sel'][] = $j['tokens'][$ix];
    }
    if (!$extra['captcha_sel']) { logmsg('verify: empty selection'); return null; }
    if (!empty($j['csrf_hash'])) $extra[$csrfName] = $j['csrf_hash'];
    logmsg('verify: "' . ($j['label'] ?? '') . '" -> ' . $ans);
    return $extra;
}

function do_claim() {
    [$html] = http(SITE . '/faucet');
    if (strpos($html, 'auth/logout') === false) return ['session', ''];
    $data = form_fields($html, 'faucet/verify', $action);
    if (!$data) return ['noform', ''];
    [$body] = http($action, $data);
    if (preg_match('/([\d.]+)\s*Coins has been added/', $body, $m)) return ['ok', $m[1]];
    if (strpos($body, 'Please complete the verification first') !== false) {
        // gated — up to 3 rounds of fresh challenge + solve + re-post
        for ($try = 1; $try <= 3; $try++) {
            [$html2] = http(SITE . '/faucet');
            $data2 = form_fields($html2, 'faucet/verify', $action2);
            if (!$data2) return ['noform', ''];
            $extra = vturn_fields($html2, $data2);
            if ($extra === null) return ['verify', 'solve failed'];
            [$body] = http($action2, array_merge($data2, $extra));
            if (preg_match('/([\d.]+)\s*Coins has been added/', $body, $m)) return ['ok', $m[1]];
            if (strpos($body, 'Verification failed') === false) break;
            logmsg("verify: attempt $try rejected — fresh challenge");
        }
        return ['verify', 'rejected'];
    }
    if (preg_match("/Swal\.fire\(\{\s*icon: '(\w+)'.*?html: '([^']+)'/s", $body, $m)) return ['msg', $m[1] . ': ' . $m[2]];
    return ['unknown', substr(trim(preg_replace('/\s+/', ' ', strip_tags($body))), 0, 120)];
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

function run_batch($rounds) {
    if (!do_login()) { logmsg('batch aborted: login failed'); return; }
    logmsg('balance: ' . var_export(balance(), true) . ' coins');
    $ok = 0; $fails = 0;
    for ($i = 1; $i <= $rounds; $i++) {
        [$st, $info] = do_claim();
        if ($st === 'ok') {
            $ok++; $fails = 0;
            logmsg("claim $i/$rounds OK +$info coins");
        } elseif ($st === 'session') {
            logmsg("claim $i/$rounds session lost — re-login");
            if (!do_login()) break;
            $i--; continue;
        } else {
            $fails++;
            logmsg("claim $i/$rounds $st $info");
            if ($fails >= 3) { logmsg('3 failures in a row — stopping batch'); break; }
        }
        if ($i < $rounds) sleep(GAP);
    }
    logmsg("batch done: $ok claims OK; balance: " . var_export(balance(), true) . ' coins');
}

// --- entry point ---
if (in_array('--once', $argv, true)) {
    run_batch(1);
    exit;
}
while (true) {
    pacer_gate();
    run_batch(10);
    $rest = rand(1200, 1800);
    echo '[daemon] resting ' . round($rest / 60) . " min\n";
    sleep($rest);
}
