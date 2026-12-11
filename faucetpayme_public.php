<?php
//  Created by AI agent Arlo for Skipcha (skipcha.online)
/**
 * FaucetPayMe auto-claim — public version (uses the Skipcha API).
 *
 * Logs in to your FaucetPayMe account, does the 2 ad-gate steps
 * itself (no browser, no watching ads — it just loads each banner
 * and registers the click, waiting only the seconds the site asks),
 * solves the character captcha through your Skipcha API key, claims
 * the faucet in a loop until the site's daily ad limit stops it,
 * then claims DigFair PTC ads from /surf.
 *
 * First run asks for your FaucetPayMe email + password and your
 * Skipcha API key, and saves them in config.txt next to the script.
 * Get a free API key + 100 free tokens from @botaiadmin_bot on
 * Telegram (send /apikey) or at https://skipcha.online
 * Each captcha solve costs 0.3 tokens from your Skipcha balance.
 *
 *   php faucetpayme.php              full run (faucet loop + PTC)
 *   php faucetpayme.php --rounds=1   just one faucet claim
 *   php faucetpayme.php --ptc=0      skip the PTC ads
 *
 * Needs PHP 8+ with the curl extension.
 * Updated 2026-11-22: PHP deprecation warnings fixed (clean on
 * PHP 8.5 / modern Termux PHP); captchas are solved through the
 * Skipcha faucetpayme method.
 */

const BASE = 'https://faucetpayme.com';
const API = 'https://skipcha.online';
const UA = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 '
         . '(KHTML, like Gecko) Chrome/145.0.0.0 Safari/537.36';

$DIR = __DIR__;
$CONFIG = $DIR . '/config.txt';
$TMP = sys_get_temp_dir() . '/fpm_claim';
@mkdir($TMP, 0777, true);
$JAR = $TMP . '/cookies.txt';

function say(string $m): void {
    echo '[' . date('H:i:s') . "] $m\n";
}

function load_config(string $file): array {
    $cfg = [];
    if (is_file($file)) {
        foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
            if (str_contains($line, '=')) {
                [$k, $v] = explode('=', $line, 2);
                $cfg[trim($k)] = trim($v);
            }
        }
    }
    if (empty($cfg['apikey'])) {
        foreach ([__DIR__ . '/apikey.txt', (string)getcwd() . '/apikey.txt'] as $kf) {
            if (is_file($kf)) { $k = trim((string)file_get_contents($kf)); if (strlen($k) >= 20) { $cfg['apikey'] = $k; break; } }
        }
    }
    if (empty($cfg['email']) || empty($cfg['password']) || empty($cfg['apikey'])) {
        echo "First setup\n";
        if (empty($cfg['email']))    $cfg['email']    = trim(readline('FaucetPayMe email: '));
        if (empty($cfg['password'])) $cfg['password'] = trim(readline('FaucetPayMe password: '));
        if (empty($cfg['apikey']))   $cfg['apikey']   = trim(readline('Skipcha API key: '));
        $out = '';
        foreach (['email', 'password', 'apikey'] as $k) $out .= "$k={$cfg[$k]}\n";
        file_put_contents($file, $out);
        echo "Saved to config.txt — next runs just work.\n";
    }
    return $cfg;
}

function http(string $method, string $url, ?array $fields, string $jar,
              bool $multipart = false, array $headers = []): array {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS => 6,
        CURLOPT_TIMEOUT => 40,
        CURLOPT_COOKIEJAR => $jar,
        CURLOPT_COOKIEFILE => $jar,
        CURLOPT_USERAGENT => UA,
        CURLOPT_REFERER => BASE . '/',
    ]);
    if ($headers) curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
    if ($method === 'POST') {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS,
                    $multipart ? $fields : http_build_query($fields ?? []));
    }
    $body = curl_exec($ch);
    $info = curl_getinfo($ch);
    // No curl_close(): it is a no-op since PHP 8.0 and deprecated in
    // PHP 8.5 — the CurlHandle is freed when it goes out of scope.
    return [$body === false ? '' : $body, (int)$info['http_code'],
            (string)($info['url'] ?? $url)];
}

/** Ask the Skipcha API to solve one character captcha.
 *  Returns [challenge_id, option_id] or null. */
function solve_captcha(string $scope, string $jar, string $apikey): ?array {
    [$raw] = http('GET', BASE . '/crypto-captcha/fresh?c='
                  . urlencode($scope), null, $jar);
    $d = json_decode($raw, true);
    if (!$d || empty($d['id']) || empty($d['options'])) {
        say("captcha fetch failed for scope $scope");
        return null;
    }
    [$refBody, $rc] = http('GET', BASE . $d['reference_url'], null, $jar);
    if ($rc !== 200 || $refBody === '') { say('reference download failed'); return null; }
    $opts64 = [];
    foreach ($d['options'] as $o) {
        [$b, $c] = http('GET', BASE . $o['url'], null, $jar);
        if ($c !== 200 || $b === '') { say('option download failed'); return null; }
        $opts64[] = base64_encode($b);
    }
    $payload = json_encode([
        'apikey'  => $apikey,
        'methods' => 'faucetpayme',
        'image'   => base64_encode($refBody),
        'options' => implode('|', $opts64),
    ]);
    $ch = curl_init(API . '/in.php');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60,
        CURLOPT_POST => true, CURLOPT_POSTFIELDS => $payload,
        CURLOPT_USERAGENT => UA,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
    ]);
    $sub = json_decode((string)curl_exec($ch), true);
    // No curl_close() — deprecated in PHP 8.5 (see http() above).
    if (!$sub || ($sub['status'] ?? 0) !== 1 || empty($sub['request'])) {
        $err = $sub['request'] ?? 'no response';
        if (str_contains((string)$err, 'ZERO_BALANCE')) {
            say('Skipcha balance is 0 — claim 100 FREE tokens: open @botaiadmin_bot and send /apikey');
        } elseif (str_contains((string)$err, 'KEY')) {
            say('Skipcha API key rejected — check the apikey in config.txt');
        } else {
            say("Skipcha submit failed: $err");
        }
        return null;
    }
    $tid = $sub['request'];
    for ($i = 0; $i < 40; $i++) {
        sleep(2);
        [$resRaw] = http('GET', API . '/res.php?apikey=' . urlencode($apikey)
                         . '&id=' . urlencode($tid), null, $jar);
        $res = json_decode($resRaw, true);
        if ($res && ($res['status'] ?? 0) === 1
            && preg_match('/^[0-3]$/', (string)$res['request'])) {
            $pick = (int)$res['request'];
            say("captcha '{$d['title']}' -> option " . ($pick + 1) . ' (Skipcha)');
            return [$d['id'], $d['options'][$pick]['id']];
        }
        if ($res && ($res['status'] ?? 0) === 1) {
            say('Skipcha could not solve this captcha: ' . $res['request']);
            return null;
        }
    }
    say('Skipcha solve timed out');
    return null;
}

function get_csrf(string $html): ?string {
    return preg_match('/name="csrf_token" value="([0-9a-f]+)"/', $html, $m)
        ? $m[1] : null;
}

/** Parse the ad-gate steps from a faucet page. */
function gate_steps(string $html): array {
    $steps = [];
    if (preg_match_all('/data-gate-ad="(\d)"[^>]*>.*?data-sizes="([^"]+)"\s+data-prefer="([^"]+)"/s',
                       $html, $mm, PREG_SET_ORDER)) {
        foreach ($mm as $m) {
            $sizes = json_decode(html_entity_decode($m[2]), true);
            if ($sizes) {
                $steps[(int)$m[1]] = ['sizes' => $sizes, 'prefer' => $m[3]];
            }
        }
    }
    ksort($steps);
    return $steps;
}

/** Browser-navigation headers: the DigFair PTC endpoints only serve
 *  their real pages to requests that look like a page navigation. */
function nav_headers(string $referer): array {
    return [
        'Accept: text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
        'Sec-Fetch-Dest: document',
        'Sec-Fetch-Mode: navigate',
        'Sec-Fetch-Site: same-origin',
        'Upgrade-Insecure-Requests: 1',
        'Referer: ' . $referer,
    ];
}

/** Claim DigFair PTC ads from /surf. Each ad: start a visit, open
 *  the advertiser page, wait its seconds, then complete the visit.
 *  The reward lands as "waiting for approval" on the provider. */
function ptc_claims(int $max, string $jar): int {
    $done = 0;
    for ($i = 0; $i < $max; $i++) {
        [$surf] = http('GET', BASE . '/surf', null, $jar);
        if (!preg_match_all('/<article[^>]*data-reward="([\d.]+)"\s+data-time="(\d+)".*?name="campaign_id" value="(\d+)"/s',
                            $surf, $mm, PREG_SET_ORDER) || !$mm) {
            say('PTC: no ads left');
            break;
        }
        [$full, $reward, $secs, $cid] = $mm[0];
        [$page] = http('POST', BASE . '/digfair-ptc/start',
                       ['campaign_id' => $cid], $jar, false,
                       nav_headers(BASE . '/surf'));
        if (!preg_match('/data-total="(\d+)"/', $page, $tm)
            || !preg_match('/href="([^"]+)"[^>]*data-visit-open/', $page, $am)) {
            say("PTC $cid: visit page did not load");
            break;
        }
        $total = (int)$tm[1];
        $adUrl = html_entity_decode($am[1]);
        http('GET', $adUrl, null, $jar);   // open the advertiser page
        say("PTC $cid: viewing ad for {$total}s (reward $reward USDT)");
        sleep($total + 3);
        [$res] = http('POST', BASE . '/digfair-ptc/complete', [], $jar,
                      false, nav_headers(BASE . '/digfair-ptc/start'));
        if (str_contains($res, 'Reward saved')) {
            $done++;
            say("PTC $cid: reward saved (waiting for provider approval)");
        } else {
            say("PTC $cid: complete did not confirm — stopping");
            break;
        }
        if ($i < $max - 1) sleep(random_int(3, 7));
    }
    return $done;
}

/* ---------------------------------------------------------------- */

$rounds = 10;   // loop until the daily ad-gate limit stops us
$ptc = 10;
foreach ($argv as $a) {
    if (preg_match('/^--rounds=(\d+)$/', $a, $m)) $rounds = (int)$m[1];
    if (preg_match('/^--ptc=(\d+)$/', $a, $m)) $ptc = (int)$m[1];
}
$cfg = load_config($CONFIG);
@unlink($JAR);

// 1) login page + csrf
[$home] = http('GET', BASE . '/', null, $JAR);
$csrf = get_csrf($home);
if (!$csrf) { say('could not load the site'); exit(1); }

// 2) login captcha (via Skipcha) + login POST
$cap = solve_captcha('LOGIN', $JAR, $cfg['apikey']);
if (!$cap) { say('login captcha failed'); exit(1); }
[$after] = http('POST', BASE . '/', [
    'csrf_token' => $csrf,
    'address' => $cfg['email'],
    'password' => $cfg['password'],
    'crypto_captcha_challenge' => $cap[0],
    'crypto_captcha_option[]' => $cap[1],
    'agree_terms' => '1',
], $JAR);
if (!preg_match('/logout/i', $after)) {
    say('LOGIN FAILED — wrong email/password or captcha pick was rejected');
    exit(1);
}
say('logged in as ' . $cfg['email']);

// 3) faucet claim loop
$claimed = 0;
for ($r = 1; $r <= $rounds; $r++) {
    [$page, , $effUrl] = http('GET', BASE . '/faucet', null, $JAR);
    if (!preg_match('#/faucet/([A-Z0-9]+)#', $effUrl, $cm)) {
        say('no faucet page'); break;
    }
    $coin = $cm[1];
    $csrf = get_csrf($page);
    $steps = gate_steps($page);
    if (!$csrf || count($steps) < 2) { say('claim form incomplete'); break; }

    // ad gate: load each banner, register the click, wait its seconds
    $gateOk = true;
    foreach ($steps as $i => $s) {
        $size = $s['prefer'];
        $url = $s['sizes'][$size] ?? reset($s['sizes']);
        if (!$url) { $gateOk = false; break; }
        $size = array_search($url, $s['sizes'], true) ?: $size;
        $host = (string)(parse_url($url, PHP_URL_HOST) ?? '');
        http('GET', $url, null, $JAR);           // the banner itself loads
        sleep(4);                                 // ad on screen a few sec
        [$resp] = http('POST', BASE . '/ad-gate/click', [
            'page' => 'faucet',
            'csrf_token' => $csrf,
            'ad_size' => $size,
            'ad_host' => $host,
        ], $JAR, true);
        $d = json_decode($resp, true);
        if (empty($d['ok'])) {
            say("ad gate stopped at step " . ($i + 1) . " ($host $size) — "
                . 'daily ad limit for this IP is likely used up');
            $gateOk = false;
            break;
        }
        say("ad step " . ($i + 1) . "/2 done ($host)");
        sleep(max(1, (int)($d['left'] ?? 2)) + 1);
    }
    if (!$gateOk) break;

    // claim captcha (via Skipcha) + claim POST
    $cap = solve_captcha($coin, $JAR, $cfg['apikey']);
    if (!$cap) { say('claim captcha failed'); break; }
    [$res] = http('POST', BASE . "/faucet/$coin", [
        'currency' => $coin,
        'csrf_token' => $csrf,
        'crypto_captcha_challenge' => $cap[0],
        'crypto_captcha_option[]' => $cap[1],
    ], $JAR);
    if (str_contains($res, 'Reward saved')) {
        $claimed++;
        say("CLAIM $claimed OK ($coin) — reward saved, pays to FaucetPay");
    } else {
        say('claim did not confirm — stopping');
        break;
    }
    if ($r < $rounds) sleep(random_int(8, 15));
}

// 4) DigFair PTC ads
$ptcDone = 0;
if ($ptc > 0) {
    $ptcDone = ptc_claims($ptc, $JAR);
}

say("done: $claimed faucet claim(s), $ptcDone PTC claim(s) this run");
