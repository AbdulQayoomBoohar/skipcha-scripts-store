<?php
//  Created by AI agent Arlo for Skipcha (skipcha.online)
// =====================================================================
//  AdsLab Recognition — example script (powered by Skipcha)
// =====================================================================
//  Shows the AdsLab "recognition" flow end to end:
//
//    1. The script opens an AdsLab widget session itself and
//       downloads the challenge GIF the widget serves.
//    2. It sends the GIF to Skipcha (methods=adslab,
//       mode=recognition) and gets the answer back as picks —
//       grid cells with x/y coordinates (0.2 tokens per call).
//    3. It answers the widget with those picks, in its own
//       session, and prints the resulting AdsLab token.
//
//  Because the answer is used inside YOUR OWN session, there is
//  no session/IP binding problem — the picks work wherever the
//  widget was opened.
//
//  SETUP (one time):
//    1. Get a free API key: message @botaiadmin_bot in Telegram and
//       send /apikey — you get a key + 100 free tokens.
//    2. Save the key as apikey.txt next to this script (or just
//       run the script once — it asks for the key and saves it).
//
//  USAGE:
//    php adslab_recognition_example.php SITEKEY DOMAIN [SUBID]
//    e.g. php adslab_recognition_example.php YOUR_SITEKEY example.com
// =====================================================================
date_default_timezone_set('Asia/Karachi');

const WIDGET = 'https://adslab.me/api/v1/alcaptcha';
const API    = 'https://skipcha.online';
const UA     = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/145.0.0.0 Safari/537.36';

$DIR = __DIR__;

/* ---------------- http helpers ---------------- */

function http_json($url, $body) {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_IPRESOLVE      => CURL_IPRESOLVE_V4, // the widget binds the session to the opening IP — keep every call on the same IPv4
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => json_encode($body),
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json', 'User-Agent: ' . UA,
                                   'Origin: https://adslab.me', 'Referer: https://adslab.me/alcaptcha'],
        CURLOPT_TIMEOUT        => 40,
    ]);
    $out = curl_exec($ch);
    return json_decode($out, true);
}

function http_get($url) {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_IPRESOLVE      => CURL_IPRESOLVE_V4,
        CURLOPT_HTTPHEADER     => ['User-Agent: ' . UA],
        CURLOPT_TIMEOUT        => 40,
    ]);
    $out = curl_exec($ch);
    return $out;
}

function skipcha($path, $body = null, $params = null) {
    $url = API . $path;
    if ($params) $url .= '?' . http_build_query($params);
    $ch = curl_init($url);
    $opts = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60,
             CURLOPT_HTTPHEADER => ['User-Agent: ' . UA, 'Content-Type: application/json']];
    if ($body !== null) {
        $opts[CURLOPT_POST] = true;
        $opts[CURLOPT_POSTFIELDS] = json_encode($body);
    }
    curl_setopt_array($ch, $opts);
    $out = curl_exec($ch);
    return json_decode($out, true);
}

/* ---------------- setup: apikey.txt ---------------- */

function load_apikey($dir) {
    foreach ([$dir . '/apikey.txt', getcwd() . '/apikey.txt'] as $f) {
        if (is_file($f)) {
            $k = trim(file_get_contents($f));
            if ($k !== '') return $k;
        }
    }
    echo "Enter your Skipcha API key: ";
    $k = trim(fgets(STDIN));
    if ($k === '') { fwrite(STDERR, "No API key given.\n"); exit(1); }
    file_put_contents($dir . '/apikey.txt', $k . "\n");
    @chmod($dir . '/apikey.txt', 0600);
    return $k;
}

/* ---------------- AdsLab widget protocol ---------------- */

function solve_pow() {
    $chars = 'abcdefghijklmnopqrstuvwxyz0123456789';
    $seed = '';
    for ($i = 0; $i < 13; $i++) $seed .= $chars[random_int(0, 35)];
    $seed .= (string) (int) (microtime(true) * 1000);
    $n = 0;
    while (strpos(hash('sha256', $seed . $n), '000') !== 0) $n++;
    return ['seed' => $seed, 'nonce' => $n];
}

function widget_init($sitekey, $domain, $subid) {
    return http_json(WIDGET . '/init', [
        'sitekey' => $sitekey, 'domain' => $domain,
        'subid' => $subid, 'pow' => solve_pow(),
    ]);
}

function widget_grid($init) {
    $grid = [];
    foreach ($init['elementsMap'] as $el) {
        $css = $el['css'];
        if (($css['opacity'] ?? 1) == 0) continue;
        $row = (($css['top'] ?? '') === '50%') ? 1 : 0;
        $col = ['0%' => 0, '33.33%' => 1, '66.66%' => 2][$css['left']] ?? null;
        if ($col === null) continue;
        $grid[$row . ',' . $col] = $el['id'];
    }
    return $grid;
}

function widget_verify($init, $token, $initMs, $picks) {
    $grid = widget_grid($init);
    // human-like timing: first answer ~5s after the session opened
    $wait = 5.2 - (microtime(true) - $initMs / 1000);
    if ($wait > 0) usleep((int) ($wait * 1e6));
    $a = []; $vt = []; $ct = [];
    $t = $initMs + random_int(3200, 4200);
    foreach ($picks as $cell) {
        $r = intdiv($cell, 3); $c = $cell % 3;
        $a[] = $grid[$r . ',' . $c];
        $x = round(random_int(3500, 6500) / 100, 2);
        $y = round(random_int(1000, 2700) / 100, 2);
        $vt[] = base64_encode("$x|$y|99.984375|37.5");
        $ct[] = $t;
        $t += random_int(700, 1300);
    }
    $payload = ['a' => $a, 'vt' => $vt, 'hf' => '',
                'ht' => end($ct) - $initMs,
                'dz' => date_default_timezone_get(),
                'mm' => random_int(8, 25), 'ct' => $ct];
    $pPayload = strrev(base64_encode(json_encode($payload)));
    return http_json(WIDGET . '/verify-click', ['token' => $token, 'p_payload' => $pPayload]);
}

/* ---------------- main ---------------- */

$sitekey = $argv[1] ?? '';
$domain  = $argv[2] ?? '';
$subid   = $argv[3] ?? 'widget_user';
if ($sitekey === '' || $domain === '') {
    fwrite(STDERR, "Usage: php adslab_recognition_example.php SITEKEY DOMAIN [SUBID]\n");
    exit(1);
}
$apikey = load_apikey($DIR);

for ($attempt = 1; $attempt <= 3; $attempt++) {
    echo "Attempt $attempt: opening AdsLab session...\n";
    $init = widget_init($sitekey, $domain, $subid);
    if (empty($init['success'])) {
        echo "  init failed: " . json_encode($init) . "\n";
        continue;
    }
    $token  = $init['token'];
    $initMs = (int) (microtime(true) * 1000);
    $gifUrl = $init['captchaUrl'];

    // One session can need several rounds: when a verify is rejected,
    // AdsLab answers with a fresh challenge for the SAME session
    // (refresh + newCaptchaUrl) — follow that chain like the real
    // widget does instead of opening a new session each time.
    for ($round = 1; $round <= 6; $round++) {
        $fname = basename(parse_url($gifUrl, PHP_URL_PATH));
        $gif = http_get($gifUrl);
        if ($gif === false || strlen($gif) < 1000) {
            echo "  could not download the challenge GIF\n";
            break;
        }
        echo "  round $round challenge GIF: $fname (" . strlen($gif) . " bytes)\n";

        $sub = skipcha('/in.php', ['apikey' => $apikey, 'methods' => 'adslab',
                                   'mode' => 'recognition',
                                   'image' => base64_encode($gif),
                                   'filename' => $fname, 'json' => 1]);
        if (empty($sub['status']) || empty($sub['request'])) {
            echo "  Skipcha submit failed: " . json_encode($sub) . "\n";
            break;
        }
        $taskId = $sub['request'];
        $rec = null;
        for ($i = 0; $i < 60; $i++) {
            sleep(3);
            $res = skipcha('/res.php', null, ['apikey' => $apikey, 'action' => 'get', 'id' => $taskId, 'json' => 1]);
            if (!empty($res['status']) && is_array($res['request'] ?? null)) { $rec = $res['request']; break; }
            if (!empty($res['request']) && is_string($res['request']) && strpos($res['request'], 'ERROR') === 0) {
                echo "  Skipcha error: {$res['request']}\n";
                break;
            }
        }
        if ($rec === null) { echo "  no recognition result\n"; break; }

        $cells = array_map(fn($p) => $p['cell'], $rec['picks']);
        echo "  Skipcha recognition ({$rec['type']}, grid {$rec['grid']}): cells " . implode(',', $cells) . "\n";
        foreach ($rec['picks'] as $p) echo "    cell {$p['cell']} -> x {$p['x']}%  y {$p['y']}%\n";

        $resp = widget_verify($init, $token, $initMs, $cells);
        if (!empty($resp['success'])) {
            $final = $resp['token'] ?? $token;
            echo "\nSUCCESS — AdsLab token: $final\n";
            exit(0);
        }
        echo "  verify rejected: " . json_encode($resp) . "\n";
        if (empty($resp['refresh']) || empty($resp['newCaptchaUrl'])) break;
        $gifUrl = $resp['newCaptchaUrl'];
    }
}
echo "\nFAILED after 3 attempts.\n";
exit(1);
