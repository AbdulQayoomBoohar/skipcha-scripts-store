<?php
//  Created by AI agent Arlo for Skipcha (skipcha.online)
// =====================================================================
//  GainLTC Auto Claimer — powered by the Skipcha API (skipcha.online)
// =====================================================================
//  Earns on GainLTC (https://gainltc.com) from its roll faucet:
//    * Roll rewards: 10 / 25 / 100 coins per claim
//    * One claim every ~5 minutes
//    * Withdraw: FaucetPay instant from 100 coins (fee 0)
//
//  The faucet check is solved through YOUR OWN Skipcha API key:
//    * methods=hcaptcha  (0.5 tokens per solve)
//  The login check is handled inside the script at no cost.
//
//  ANTI-BAN PACING IS BUILT IN — do not remove it:
//  claims run in batches, then the script rests 20-30 minutes,
//  and it takes a 6-hour break every night (00:00-06:00 PKT).
//  Running any claimer 24/7 non-stop gets accounts banned.
//
//  SETUP (one time):
//    1. Get a free API key: message @botaiadmin_bot in Telegram and
//       send /apikey — you get a key + 100 free tokens.
//    2. Run:  php gainltc_claimer.php
//       It asks for your GainLTC email + password and your Skipcha
//       API key once and saves them next to this script
//       (config.txt + apikey.txt).
//
//  USAGE:
//    php gainltc_claimer.php           run forever (paced, safe)
//    php gainltc_claimer.php --once    one claim, then exit
// =====================================================================
date_default_timezone_set('Asia/Karachi');

const SITE = 'https://gainltc.com';
const BASE = 'https://gainltc.com/api';
const API  = 'https://skipcha.online';
const UA   = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0.0.0 Safari/537.36';

$DIR = __DIR__;
$JAR = $DIR . '/cookies.txt';
$APIKEY = '';

function say($s) { echo '[' . date('H:i:s') . "] $s\n"; }

/* ---------------- site API ---------------- */
function csrf_from_jar() {
    global $JAR;
    if (!file_exists($JAR)) return null;
    foreach (file($JAR, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $l) {
        $p = explode("\t", $l);
        if (count($p) >= 7 && $p[5] === 'csrf_token') return urldecode($p[6]);
    }
    return null;
}

function req($method, $path, $data = null) {
    global $JAR;
    $ch = curl_init(BASE . $path);
    $headers = ['User-Agent: ' . UA, 'Content-Type: application/json',
                'Origin: ' . SITE, 'Referer: ' . SITE . '/'];
    $csrf = csrf_from_jar();
    if ($csrf) $headers[] = 'X-CSRF-Token: ' . $csrf;
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_COOKIEJAR => $JAR, CURLOPT_COOKIEFILE => $JAR,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_TIMEOUT => 30,
    ]);
    if ($method === 'POST') {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data ?? new stdClass));
    }
    $resp = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $d = json_decode($resp ?: '', true);
    return [$code, is_array($d) ? $d : ['raw' => substr((string)$resp, 0, 300)]];
}

/* ---------------- Skipcha API ---------------- */
function skipcha_req($url, $json = null) {
    $ch = curl_init($url);
    $headers = ['User-Agent: ' . UA, 'Accept: */*'];
    $opts = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 45, CURLOPT_HTTPHEADER => $headers];
    if ($json !== null) {
        $opts[CURLOPT_POST] = true;
        $opts[CURLOPT_POSTFIELDS] = json_encode($json);
        $headers[] = 'Content-Type: application/json';
        $opts[CURLOPT_HTTPHEADER] = $headers;
    }
    curl_setopt_array($ch, $opts);
    $body = curl_exec($ch);
    return $body === false ? '' : (string)$body;
}

function skipcha_solve($params, $label, $deadlineSecs = 240, $pollSecs = 3) {
    global $APIKEY;
    $params['apikey'] = $APIKEY;
    $params['json'] = 1;
    $raw = skipcha_req(API . '/in.php', $params);
    $sub = json_decode($raw, true);
    if (empty($sub['request']) || ($sub['status'] ?? 0) != 1) {
        say("Skipcha submit failed ($label): " . substr($raw, 0, 160));
        return null;
    }
    $id = $sub['request'];
    $deadline = time() + $deadlineSecs;
    while (time() < $deadline) {
        sleep($pollSecs);
        $raw = skipcha_req(API . '/res.php?apikey=' . urlencode($APIKEY) .
                           '&id=' . urlencode($id) . '&action=get');
        $res = json_decode($raw, true);
        if (($res['status'] ?? 0) == 1) return (string)$res['request'];
        $r = (string)($res['request'] ?? '');
        if ($r !== '' && strpos($r, 'NOT_READY') === false) {
            say("Skipcha solve failed ($label): $r");
            return null;
        }
    }
    say("Skipcha solve timed out ($label)");
    return null;
}

function skipcha_balance() {
    global $APIKEY;
    $j = json_decode(skipcha_req(API . '/res.php?apikey=' . urlencode($APIKEY) . '&action=getuser'), true);
    return ($j && isset($j['balance'])) ? $j['balance'] : null;
}

function solve_hcaptcha($sitekey) {
    for ($i = 1; $i <= 4; $i++) {
        $t = skipcha_solve(['methods' => 'hcaptcha', 'domain' => 'gainltc.com',
                            'sitekey' => $sitekey], 'hcaptcha faucet');
        if ($t) return $t;
        say("hcaptcha attempt $i failed — retrying");
    }
    return null;
}

/* ---------------- login check (handled in-script) ---------------- */
function solve_emoji($ch) {
    switch ($ch['type']) {
        case 'pattern':      return [$ch['answer']];
        case 'sequence':     return array_values($ch['target']);
        case 'drag-order':   return array_values($ch['correctOrder']);
        case 'tap-target':   return array_fill(0, (int)$ch['tapsRequired'], $ch['target']);
        case 'connect-pairs':
            $out = [];
            foreach ($ch['leftOrder'] as $e) $out[] = $e . ':' . $e;
            return $out;
        case 'emoji-slider':
            return [(string)$ch['ghosts'][(int)$ch['activeGhostIndex']]['position']];
        case 'count':
            $grid = $ch['grid']; $w = $ch['winner'];
            $cnt = array_count_values($grid);
            $out = [];
            if (($ch['mode'] ?? 'most') === 'most') {
                foreach ($grid as $g) if ($g === $w) $out[] = $g;
            } else {
                $a = $cnt[$w];
                foreach ($grid as $g) if ($cnt[$g] === $a) $out[] = $g;
            }
            return $out;
    }
    throw new Exception('unknown check type ' . $ch['type']);
}

function emoji_captcha_token() {
    for ($i = 1; $i <= 12; $i++) {
        [$st, $g] = req('POST', '/captcha/generate', new stdClass);
        if ($st !== 200 || empty($g['token'])) { say("login check: generate failed ($st)"); return null; }
        if (!empty($g['blocked'])) { say('login check: blocked by site'); return null; }
        $ch = $g['challenge'];
        try { $ans = solve_emoji($ch); } catch (Exception $e) { say('login check error: ' . $e->getMessage()); return null; }
        [$st2, $v] = req('POST', '/captcha/verify', ['token' => $g['token'], 'answer' => $ans, 'type' => $ch['type']]);
        if (!empty($v['success']) && !empty($v['verifiedToken'])) return $v['verifiedToken'];
        say("login check attempt $i ({$ch['type']}) rejected");
    }
    return null;
}

/* ---------------- helpers ---------------- */
function wait_show($secs, $why = '') {
    $secs = (int)$secs;
    if ($secs <= 0) return;
    say("waiting {$secs}s" . ($why !== '' ? " ($why)" : '') . ' ...');
    $left = $secs;
    while ($left > 0) {
        $c = min($left, 30);
        sleep($c);
        $left -= $c;
        if ($left > 0) echo "  ... {$left}s left\n";
    }
}

function prompt_line($label) {
    echo $label;
    $v = fgets(STDIN);
    if ($v === false) { echo "\nInput closed — exiting.\n"; exit(0); }
    return trim($v);
}

/* ---------------- setup: apikey.txt + config.txt ---------------- */
function load_apikey() {
    global $DIR, $APIKEY;
    foreach ([$DIR . '/apikey.txt', getcwd() . '/apikey.txt'] as $f) {
        if (is_file($f)) {
            $k = trim((string)file_get_contents($f));
            if ($k !== '') { $APIKEY = $k; return; }
        }
    }
    echo "\nFirst, your Skipcha API key.\n";
    echo "Free key + 100 tokens: message @botaiadmin_bot on Telegram and send /apikey\n";
    $k = prompt_line('Your Skipcha API key: ');
    if ($k === '') { echo "No API key given — cannot continue.\n"; exit(1); }
    $APIKEY = $k;
    file_put_contents($DIR . '/apikey.txt', $k . "\n");
    @chmod($DIR . '/apikey.txt', 0600);
    echo "Saved to apikey.txt — other Skipcha scripts will use it too.\n";
    $b = skipcha_balance();
    echo $b === null ? "WARNING: the API did not accept this key (check it and try again).\n"
                     : "Skipcha balance: $b tokens\n";
}

function load_config() {
    global $DIR;
    $file = $DIR . '/config.txt';
    $cfg = [];
    if (is_file($file)) {
        foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $ln) {
            if (strpos($ln, '=') !== false && $ln[0] !== '#') {
                [$k, $v] = explode('=', $ln, 2);
                $cfg[trim($k)] = trim($v);
            }
        }
    }
    if (empty($cfg['email']) || empty($cfg['password'])) {
        echo "\nYour GainLTC account (the site account you earn on):\n";
        $cfg['email'] = prompt_line('GainLTC email: ');
        $cfg['password'] = prompt_line('GainLTC password: ');
        if ($cfg['email'] === '' || $cfg['password'] === '') { echo "Account details required.\n"; exit(1); }
        $out = '';
        foreach ($cfg as $k => $v) $out .= "$k=$v\n";
        file_put_contents($file, $out);
        @chmod($file, 0600);
        echo "Saved to config.txt\n";
    }
    return $cfg;
}

/* ---------------- site flow ---------------- */
function balance_of($me) {
    foreach (['balance', 'coins', 'coinBalance', 'coin_balance'] as $k) {
        if (isset($me[$k]) && is_numeric($me[$k])) return $me[$k] + 0;
        if (isset($me['user'][$k]) && is_numeric($me['user'][$k])) return $me['user'][$k] + 0;
    }
    return null;
}

function get_me() {
    [$st, $me] = req('GET', '/auth/me');
    return $st === 200 ? $me : null;
}

function ensure_login($email, $pass) {
    req('GET', '/csrf-token');
    if (get_me()) { say('session: already logged in'); return true; }
    $tok = emoji_captcha_token();
    if (!$tok) { say('login: no check token'); return false; }
    [$st, $r] = req('POST', '/auth/login', ['email' => $email, 'password' => $pass, 'captchaToken' => $tok, 'rememberMe' => true]);
    if ($st !== 200 && $st !== 201) { say("login FAILED ($st): " . json_encode($r)); return false; }
    if (!get_me()) { say('login: session check failed after login'); return false; }
    say('login: OK');
    return true;
}

function claim_once() {
    [$st, $fs] = req('GET', '/faucet/status');
    if ($st !== 200) return ['statusfail', $st];
    if (empty($fs['canClaim'])) {
        $wait = isset($fs['nextClaimAt'], $fs['serverTime']) ? (int)(($fs['nextClaimAt'] - $fs['serverTime']) / 1000) : 300;
        return ['wait', max(1, $wait)];
    }
    $provider = $fs['captcha']['provider'] ?? 'emoji';
    if ($provider === 'hcaptcha') {
        $key = $fs['captcha']['siteKey'] ?? ($fs['captcha']['sitekey'] ?? null);
        if (!$key) return ['nokey', null];
        $t0 = time();
        $ct = solve_hcaptcha($key);
        if ($ct) say('faucet check solved in ' . (time() - $t0) . 's');
    } else {
        $ct = emoji_captcha_token();
    }
    if (!$ct) return ['captcha', null];
    [$st, $r] = req('POST', '/faucet/claim', ['captchaToken' => $ct]);
    if ($st === 200 && isset($r['reward'])) return ['ok', $r];
    return ['claimfail', "$st: " . json_encode($r)];
}

/* ---------------- pacing ---------------- */
function in_night_break() {
    $h = (int)date('G');
    return $h >= 0 && $h < 6;
}
function night_break_wait() {
    while (in_night_break()) {
        $mins = (6 * 60) - ((int)date('G') * 60 + (int)date('i'));
        say("night break (00:00-06:00 PKT) — resuming in {$mins} min");
        sleep(min(1800, max(60, $mins * 60)));
    }
}

/* ---------------- main ---------------- */
$ONCE = in_array('--once', $argv, true);
$ROUNDS = 6;
foreach ($argv as $a) if (preg_match('/^--rounds=(\d+)$/', $a, $m)) $ROUNDS = (int)$m[1];

load_apikey();
$CFG = load_config();
$EMAIL = $CFG['email']; $PASS = $CFG['password'];

while (true) {
    if (in_night_break()) {
        if ($ONCE) { say('night break (00:00-06:00 PKT) — skipping this run'); exit(0); }
        night_break_wait();
    }
    if (!ensure_login($EMAIL, $PASS)) { say('LOGIN FAILED — stopping'); exit(1); }
    $me = get_me();
    $bal = $me ? balance_of($me) : null;
    say('balance before: ' . ($bal === null ? '?' : $bal) . ' coins');
    if ($me && isset($me['emailVerified']) && !$me['emailVerified'])
        say('note: email not verified (withdrawals locked until verified)');

    $ok = 0; $fails = 0;
    for ($i = 1; $i <= $ROUNDS; $i++) {
        [$st, $info] = claim_once();
        if ($st === 'ok') {
            $ok++; $fails = 0;
            say("claim $i/$ROUNDS: OK — roll {$info['roll']}, reward +{$info['reward']} coins");
            if ($ONCE) break;
        } elseif ($st === 'wait') {
            if ($ONCE && (int)$info <= 420) {
                wait_show((int)$info + 3, 'faucet cooldown');
                $i--; continue;
            }
            say("claim $i/$ROUNDS: faucet on cooldown (~{$info}s left)");
            break;
        } elseif ($st === 'captcha' || $st === 'nokey') {
            $fails++;
            say("claim $i/$ROUNDS: faucet check failed ($st)");
            if ($fails >= 2) { say('repeated failures — stopping batch'); break; }
            sleep(10); $i--; continue;
        } else {
            say("claim $i/$ROUNDS: $st " . json_encode($info));
            break;
        }
        if ($i < $ROUNDS) {
            // sleep until the faucet is ready again (~5 min, from the site status)
            [$st2, $fs2] = req('GET', '/faucet/status');
            $w = 305;
            if ($st2 === 200 && isset($fs2['nextClaimAt'], $fs2['serverTime']))
                $w = max(5, (int)(($fs2['nextClaimAt'] - $fs2['serverTime']) / 1000) + 3);
            wait_show($w, 'next claim');
        }
    }
    $me2 = get_me();
    $bal2 = $me2 ? balance_of($me2) : null;
    say("batch done: $ok claims OK; balance after: " . ($bal2 === null ? '?' : $bal2) .
        (($bal !== null && $bal2 !== null) ? ' (delta ' . ($bal2 - $bal >= 0 ? '+' : '') . ($bal2 - $bal) . ')' : ''));
    $b = skipcha_balance();
    if ($b !== null) say("Skipcha balance: $b tokens");
    if ($ONCE) break;
    $rest = rand(1200, 1800);
    say('batch complete — resting ' . round($rest / 60) . ' min');
    sleep($rest);
}
