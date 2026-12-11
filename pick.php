#!/usr/bin/env php
<?php
//  Created by AI agent Arlo for Skipcha (skipcha.online)
/**
 * pick autoclaim - login to the *.pick.io faucet network, claim the hourly
 * faucet and wait out the cooldown, looping forever. Pure HTTP API (no browser).
 *
 * Config (creds + cookies) is kept in pick.json next to this script.
 *
 * Commands:
 *   (default) loop [filter]   login+claim, wait cooldown, claim again... until Ctrl+C
 *   run     [filter]          single pass: claim if due, else report cooldown
 *   set  <domain> <email> <pass>   save credentials for a site
 *   creds                       list saved credentials
 *   cookies                     list which sites have saved sessions
 *   clear  [all|creds|cookies]  wipe pick.json config
 *   del   <domain>              remove credentials + session for one site
 *   -v                          verbose per-attempt tracing
 */

declare(strict_types=1);

const SKIPCHA_BASE = 'https://skipcha.online';
const CSV_FILE = '4_5852632791866418369.csv';
const TXT_FILE = 'pick.txt';
const CONFIG_FILE = __DIR__ . '/pick.json';
const APIKEY_FILE = __DIR__ . '/apikey.txt';

$SKIPCHA_KEY = '';

function load_skipcha_key(): string
{
    global $SKIPCHA_KEY;
    // apikey.txt convention: script dir first, then cwd.
    foreach ([APIKEY_FILE, 'apikey.txt'] as $f) {
        if (file_exists($f)) {
            $key = trim((string)file_get_contents($f));
            if (!empty($key)) {
                $SKIPCHA_KEY = $key;
                return $key;
            }
        }
    }
    return '';
}

function save_skipcha_key(string $key): void
{
    global $SKIPCHA_KEY;
    $SKIPCHA_KEY = $key;
    file_put_contents(APIKEY_FILE, $key);
}

function get_skipcha_key(): string
{
    global $SKIPCHA_KEY;
    return $SKIPCHA_KEY;
}

const UA = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0.0.0 Safari/537.36';

// Hardcoded website names only (cannot be deleted)
const HARDCODED_SITES = [
    'bnbpick.io',
    'dogepick.io',
    'litepick.io',
    'polpick.io',
    'solpick.io',
    'suipick.io',
    'tonpick.game',
    'tronpick.io',
    'usdpick.io',
];

function say(string $msg): void { fwrite(STDOUT, $msg . "\n"); }
function mmss(int $sec): string { return sprintf('%02d:%02d', intdiv($sec, 60), $sec % 60); }
function clear_screen(): void { echo PHP_OS_FAMILY === 'Windows' ? 'cls' : 'clear'; system(PHP_OS_FAMILY === 'Windows' ? 'cls' : 'clear'); }

/* ------------------------------------------------------------------ */
/* Colors (ANSI)                                                       */
/* ------------------------------------------------------------------ */

const GREEN  = "\033[92m";
const RED    = "\033[91m";
const YELLOW = "\033[93m";
const CYAN   = "\033[96m";
const MAGENTA= "\033[95m";
const BLUE   = "\033[94m";
const WHITE  = "\033[97m";
const GRAY   = "\033[90m";
const RESET  = "\033[0m";

/* ------------------------------------------------------------------ */
/* Banner System — super banner for any script                         */
/* ------------------------------------------------------------------ */

function ansi_len(string $text): int
{
    return strlen(preg_replace('/\x1b\[[0-9;]*m/', '', $text));
}

function banner_line(string $content, int $width): string
{
    $pad = $width - ansi_len($content);
    return CYAN . "│" . RESET . $content . str_repeat(' ', max(0, $pad)) . CYAN . "│" . RESET;
}

function banner_sep(string $left, string $right, int $width): string
{
    return CYAN . $left . RESET . CYAN . str_repeat('─', $width) . RESET . CYAN . $right . RESET;
}

function show_banner(
    string $title = 'PICK FAUCET CLAIMER',
    ?string $user_name = null,
    float $user_balance = 0,
    string $tg = 'https://t.me/skipchas',
    string $developer = 'Abdul Qayoom Boohar'
): void {
    $w = 44;

    // Top banner
    say(banner_sep('╭', '╮', $w));
    say(CYAN . '│' . RESET . str_repeat(' ', intdiv($w - strlen($title), 2)) . $title . str_repeat(' ', max(0, $w - strlen($title) - intdiv($w - strlen($title), 2))) . CYAN . '│' . RESET);
    say(banner_sep('├', '┤', $w));

    // Website name and support info
    say(banner_line(' Website: pick.io', $w));
    say(banner_line(' Supports all pick.io', $w));
    say(banner_line(' websites auto login', $w));
    say(banner_line(' and auto faucet claim', $w));
    say(banner_sep('├', '┤', $w));

    // Supported sites list
    $sites = ['bnbpick.io', 'dogepick.io', 'litepick.io', 'polpick.io', 'solpick.io', 'suipick.io', 'tonpick.game', 'tronpick.io', 'usdpick.io'];
    $site_line = ' Supported: ' . implode(', ', array_slice($sites, 0, 3));
    say(banner_line($site_line, $w));
    $site_line2 = '            ' . implode(', ', array_slice($sites, 3, 3));
    say(banner_line($site_line2, $w));
    $site_line3 = '            ' . implode(', ', array_slice($sites, 6, 3));
    say(banner_line($site_line3, $w));
    say(banner_sep('├', '┤', $w));

    // Script functions
    say(banner_line(' Functions: AUTO LOGIN + FAUCET', $w));
    say(banner_sep('├', '┤', $w));

    // User info
    if ($user_name && $user_balance > 0) {
        say(banner_line(' User: ' . $user_name, $w));
        $bt = 'Balance: ' . $user_balance . ' tokens';
        if ($user_balance < 10) {
            say(banner_line(' ' . RED . $bt . RESET, $w));
        } elseif ($user_balance < 50) {
            say(banner_line(' ' . YELLOW . $bt . RESET, $w));
        } else {
            say(banner_line(' ' . GREEN . $bt . RESET, $w));
        }
    } else {
        say(banner_line(' ' . RED . 'Credentials: Not Set' . RESET, $w));
    }

    say(banner_sep('├', '┤', $w));

    // Footer
    say(banner_line(' TG: ' . $tg, $w));
    say(banner_line(' Developer: ' . $developer, $w));
    say(banner_sep('╰', '╯', $w));
    say('');
}

function task_sep(string $left, string $right, int $width): string
{
    return CYAN . $left . RESET . CYAN . str_repeat('─', $width) . RESET . CYAN . $right . RESET;
}

function show_task_header(string $title, int $width = 44): void
{
    say(task_sep('╭', '╮', $width));
    say(CYAN . '│' . RESET . str_repeat(' ', intdiv($width - strlen($title), 2)) . $title . str_repeat(' ', max(0, $width - strlen($title) - intdiv($width - strlen($title), 2))) . CYAN . '│' . RESET);
    say(task_sep('├', '┤', $width));
}

function show_task_item(int $index, string $name, int $width = 44, ?string $tag = null): void
{
    $num = $index . '.';
    $bullet = GREEN . '●' . RESET;
    $tag_str = $tag ? ' ' . YELLOW . '[' . $tag . ']' . RESET : '';
    $tag_len = $tag ? strlen($tag) + 3 : 0;
    $max_name = $width - ansi_len('  ' . $num . ' ') - 1 - $tag_len;
    $disp_name = strlen($name) > $max_name ? substr($name, 0, $max_name) : $name;
    $visible_len = 1 + 1 + 1 + strlen($num) + 1 + strlen($disp_name) + $tag_len;
    $padding = $width - $visible_len;
    say(CYAN . '│' . RESET . ' ' . $bullet . ' ' . $num . ' ' . $disp_name . $tag_str . str_repeat(' ', max(0, $padding)) . CYAN . '│' . RESET);
}

function show_task_footer(int $width = 44): void
{
    say(task_sep('╰', '╯', $width));
    say('');
}

function show_task(string $title, array $items, int $width = 44): void
{
    show_task_header($title, $width);
    foreach ($items as $i => [$name, $tag]) {
        show_task_item($i + 1, $name, $width, $tag);
    }
    show_task_footer($width);
}

function show_claim_banner(string $domain, string $message, bool $success = true): void
{
    $w = 44;
    $status = $success ? GREEN . '✓ SUCCESS' . RESET : RED . '✗ FAILED' . RESET;

    say('');
    say(CYAN . '╭' . str_repeat('─', $w) . '╮' . RESET);
    say(CYAN . '│' . RESET . str_repeat(' ', intdiv($w - strlen($domain), 2)) . GREEN . $domain . RESET . str_repeat(' ', max(0, $w - strlen($domain) - intdiv($w - strlen($domain), 2))) . CYAN . '│' . RESET);
    say(CYAN . '├' . str_repeat('─', $w) . '┤' . RESET);
    say(CYAN . '│' . RESET . '  ' . $status . str_repeat(' ', $w - ansi_len($status) - 2) . CYAN . '│' . RESET);

    if (!empty($message)) {
        $msg_lines = explode("\n", $message);
        foreach ($msg_lines as $line) {
            $line = trim($line);
            if (!empty($line)) {
                $pad = $w - ansi_len($line) - 2;
                say(CYAN . '│' . RESET . '  ' . $line . str_repeat(' ', max(0, $pad)) . '  ' . CYAN . '│' . RESET);
            }
        }
    }

    say(CYAN . '╰' . str_repeat('─', $w) . '╯' . RESET);
    say('');
}

/* ------------------------------------------------------------------ */
/* Response Handling — hide raw data, show only rewards                 */
/* ------------------------------------------------------------------ */

function parse_reward_response($response_data, ?string $ptc_name = null): ?string
{
    $reward_message = null;

    if (is_array($response_data) || is_object($response_data)) {
        $data = (array)$response_data;
        if (isset($data['reward'])) {
            $reward_message = "Earned {$data['reward']} tokens";
        } elseif (isset($data['amount'])) {
            $reward_message = "Earned {$data['amount']} tokens";
        } elseif (isset($data['points'])) {
            $reward_message = "Earned {$data['points']} points";
        } elseif (!empty($data['success']) && isset($data['message'])) {
            $reward_message = "{$data['message']}";
        } elseif (!empty($data['success'])) {
            $reward_message = "Claim successful";
        } elseif (isset($data['status']) && $data['status'] === 'success') {
            if (isset($data['data']['reward'])) {
                $reward_message = "Earned {$data['data']['reward']} tokens";
            }
        }
    } elseif (is_string($response_data)) {
        if (preg_match('/reward[:=]\s*([\d.]+)/i', $response_data, $m)) {
            $reward_message = "Earned {$m[1]} tokens";
        } elseif (stripos($response_data, 'success') !== false) {
            $reward_message = "Claim successful";
        }
    }

    if ($reward_message && $ptc_name) {
        return GREEN . "[+] {$reward_message} - {$ptc_name}" . RESET;
    } elseif ($reward_message) {
        return GREEN . "[+] {$reward_message}" . RESET;
    }

    return null;
}

function process_ptc_response($response, ?string $ptc_name = null, bool $show_reward = true): bool
{
    $reward_msg = parse_reward_response($response, $ptc_name);

    if ($reward_msg && $show_reward) {
        say($reward_msg);
        return true;
    } elseif ($reward_msg) {
        return true;
    }

    if (is_array($response) || is_object($response)) {
        $data = (array)$response;
        if (isset($data['error']) || (!empty($data['success']) && !$data['success'])) {
            say(RED . "[-] Claim failed" . RESET);
            return false;
        }
    }

    if ($ptc_name) {
        say(GREEN . "[+] {$ptc_name} claimed successfully" . RESET);
    } else {
        say(GREEN . "[+] Claim successful" . RESET);
    }
    return true;
}

/* ------------------------------------------------------------------ */
/* HTTP                                                                */
/* ------------------------------------------------------------------ */

function http_curl(string $url, array $opts = []): object
{
    $defaults = [
        'method'    => 'GET',
        'headers'   => [],
        'post'      => null,      // urlencoded string or array
        'multipart' => null,      // ['field' => value]
        'json_body' => null,      // array -> json POST
        'cookie_jar' => null,
        'referer'   => null,
        'timeout'   => 30,
        'raw_resp'  => false,
    ];
    $o = array_merge($defaults, $opts);

    $ch = curl_init();
    $headers = ['User-Agent: ' . UA, 'Accept: */*'];
    foreach ($o['headers'] as $h) $headers[] = $h;
    if ($o['referer']) $headers[] = 'Referer: ' . $o['referer'];

    curl_setopt_array($ch, [
        CURLOPT_URL => $url,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_SSL_VERIFYHOST => 0,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_TIMEOUT => $o['timeout'],
        CURLOPT_VERBOSE => false,
    ]);

    if ($o['cookie_jar']) {
        curl_setopt($ch, CURLOPT_COOKIEJAR, $o['cookie_jar']);
        curl_setopt($ch, CURLOPT_COOKIEFILE, $o['cookie_jar']);
    }

    switch ($o['method']) {
        case 'POST':
            curl_setopt($ch, CURLOPT_POST, true);
            if ($o['multipart'] !== null) {
                curl_setopt($ch, CURLOPT_POSTFIELDS, $o['multipart']);
            } elseif ($o['json_body'] !== null) {
                curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($o['json_body']));
                curl_setopt($ch, CURLOPT_HTTPHEADER, array_merge($headers, ['Content-Type: application/json']));
            } else {
                $data = is_array($o['post']) ? http_build_query($o['post']) : (string)$o['post'];
                curl_setopt($ch, CURLOPT_POSTFIELDS, $data);
            }
            break;
    }

    $body = curl_exec($ch);
    $err  = curl_error($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);

    return (object)['body' => (string)$body, 'status' => $status, 'error' => $err];
}

/** BOM-tolerant JSON decode. Several pick backends intermittently
 *  prepend a UTF-8 BOM (\xEF\xBB\xBF) to their JSON responses, which
 *  makes a plain json_decode() return null on an otherwise valid
 *  success response (e.g. {"ret":1,"mes":"Login successfully!"}). */
function jdec(?string $body): ?array
{
    if ($body === null) return null;
    $s = ltrim($body);
    if (str_starts_with($s, "\xEF\xBB\xBF")) $s = substr($s, 3);
    $d = json_decode(trim($s), true);
    return is_array($d) ? $d : null;
}

/* ------------------------------------------------------------------ */
/* skipcha API                                                         */
/* ------------------------------------------------------------------ */

/* ------------------------------------------------------------------ */
/* skipcha API — NEW contract (2026-11-16)                             */
/*   Submit : POST /in.php   JSON body {apikey, methods, domain,       */
/*            sitekey / image / question, json:1}  (POST only)         */
/*   Poll   : GET  /res.php?apikey=KEY&id=TASK&action=get&json=1       */
/*   Balance: GET  /balance.php?apikey=KEY                             */
/* Old key/method/pageurl GET calls no longer work.                    */
/* ------------------------------------------------------------------ */

function skipcha_submit(array $payload): array
{
    $key = get_skipcha_key();
    if (empty($key)) return ['error' => 'no skipcha API key'];
    $payload['apikey'] = $key;
    $payload['json'] = 1;
    $r = http_curl(SKIPCHA_BASE . '/in.php', ['method' => 'POST', 'json_body' => $payload, 'timeout' => 45]);
    $d = json_decode((string)$r->body, true) ?: [];
    if (!isset($d['status']) || (int)$d['status'] !== 1) {
        return ['error' => 'submit: ' . substr((string)($d['request'] ?? $r->body), 0, 160)];
    }
    return ['id' => (string)$d['request']];
}

function skipcha_poll(string $taskId, int $timeoutSec): array
{
    $key = get_skipcha_key();
    $deadline = time() + $timeoutSec;
    do {
        sleep(3);
        $res = http_curl(SKIPCHA_BASE . '/res.php?' . http_build_query(
            ['apikey' => $key, 'action' => 'get', 'id' => $taskId, 'json' => 1]));
        $got = json_decode((string)$res->body, true) ?: [];
        if (isset($got['status']) && (int)$got['status'] === 1) {
            return ['result' => (string)$got['request']];
        }
        $req = (string)($got['request'] ?? '');
        if ($req !== '' && $req !== 'CAPCHA_NOT_READY') {
            return ['error' => $req]; // e.g. ERROR_CAPTCHA_UNSOLVABLE (refunded)
        }
    } while (time() < $deadline);
    return ['error' => 'solve timeout'];
}

function skipcha_balance(): ?float
{
    $key = get_skipcha_key();
    if (empty($key)) return null;
    $r = http_curl(SKIPCHA_BASE . '/balance.php?' . http_build_query(['apikey' => $key]));
    $d = json_decode((string)$r->body, true) ?: [];
    return (isset($d['status']) && (int)$d['status'] === 1) ? (float)$d['balance'] : null;
}

function skipcha_solve_icon(string $imageB64, string $theme, bool $showStatus = true): array
{
    if ($showStatus) say('  · solving captcha ...');
    $sub = skipcha_submit(['methods' => 'iconcaptcha', 'image' => $imageB64, 'theme' => $theme]);
    if (isset($sub['error'])) return $sub;
    $pol = skipcha_poll($sub['id'], 90);
    if (isset($pol['error'])) return $pol;
    if ($showStatus) say('  · captcha solved');
    $raw = trim($pol['result']);
    // Live API returns the click point as "x,y" (e.g. "19,24")
    if (preg_match('/^(\d+)\s*,\s*(\d+)$/', $raw, $m)) {
        return ['x' => (int)$m[1], 'y' => (int)$m[2]];
    }
    $json = json_decode($raw, true);
    if (is_array($json)) {
        if (isset($json['x'], $json['y'])) return ['x' => (int)$json['x'], 'y' => (int)$json['y']];
        if (!empty($json['coords']) && preg_match('/(\d+)\s*,\s*(\d+)/', (string)$json['coords'], $m)) {
            return ['x' => (int)$m[1], 'y' => (int)$m[2]];
        }
    }
    return ['index' => (int)$raw];
}

function skipcha_solve_token(string $method, string $sitekey, string $pageurl, bool $showStatus = true): array
{
    if ($showStatus) say('  · solving captcha ...');
    $sub = skipcha_submit(['methods' => $method, 'domain' => $pageurl, 'sitekey' => $sitekey]);
    if (isset($sub['error'])) return $sub;
    // hCaptcha gets a 120s server-side retry budget; allow poll margin on top
    $pol = skipcha_poll($sub['id'], $method === 'hcaptcha' ? 240 : 150);
    if (isset($pol['error'])) return $pol;
    if ($showStatus) say('  · captcha solved');
    return ['token' => $pol['result']];
}

function skipcha_solve_pcaptcha(string $imageB64, string $question, bool $showStatus = true): array
{
    if ($showStatus) say('  · solving pcaptcha ...');
    $sub = skipcha_submit(['methods' => 'pcaptcha', 'image' => $imageB64, 'question' => $question]);
    if (isset($sub['error'])) return $sub;
    $pol = skipcha_poll($sub['id'], 90);
    if (isset($pol['error'])) return $pol;
    if ($showStatus) say('  · pcaptcha solved');
    $parts = array_map(fn($s) => strtolower(trim($s)) === 'true', explode(',', $pol['result']));
    $selected = [];
    foreach ($parts as $i => $b) if ($b) $selected[] = $i;
    return ['answers' => $parts, 'selected' => $selected];
}

function png_dimensions(string $data): array
{
    if (substr($data, 0, 8) !== "\x89PNG\r\n\x1a\n") return [0, 0];
    $ihdr = substr($data, 16, 8);
    if (strlen($ihdr) !== 8) return [0, 0];
    $u = unpack('Nw/Nh', $ihdr);
    return [$u['w'], $u['h']];
}

/* ------------------------------------------------------------------ */
/* config (pick.json)                                                  */
/* ------------------------------------------------------------------ */

function load_config(): array
{
    if (!is_file(CONFIG_FILE)) return ['creds' => [], 'cookies' => []];
    $d = json_decode((string)file_get_contents(CONFIG_FILE), true);
    if (!is_array($d)) return ['creds' => [], 'cookies' => []];
    $d['creds']   = $d['creds'] ?? [];
    $d['cookies'] = $d['cookies'] ?? [];
    return $d;
}

function save_config(array $cfg): void
{
    file_put_contents(CONFIG_FILE,
        json_encode($cfg, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
}

function export_cookies(array $cfg, string $domain, string $jar): array
{
    $s = @file_get_contents($jar);
    if ($s !== false && $s !== '') {
        $cfg['cookies'][$domain] = $s;
        save_config($cfg);
    }
    return $cfg;
}

function import_cookies(array $cfg, string $domain, string $jar): void
{
    if (!empty($cfg['cookies'][$domain])) {
        @file_put_contents($jar, $cfg['cookies'][$domain]);
    }
}

/* ------------------------------------------------------------------ */
/* login page detection                                                */
/* ------------------------------------------------------------------ */

function csrf_from_jar(string $jar): string
{
    $jarData = @file_get_contents($jar) ?: '';
    if (preg_match('/\tcsrf_cookie_name\t(\S+)/', $jarData, $m)) return $m[1];
    return '';
}

function fetch_login_page(string $domain, string $jar): object
{
    $url = "https://{$domain}/login.php";
    $r = http_curl($url, ['cookie_jar' => $jar, 'referer' => "https://{$domain}/"]);
    $html = (string)$r->body;

    $info = (object)[
        'domain'   => $domain,
        'html'     => $html,
        'status'   => $r->status,
        'csrf'     => csrf_from_jar($jar),
        'token'    => '',
        'cfkey'    => '',
        'hckey'    => '',
        'ggkey'    => '',
        'ref'      => 'login.php',
        'has_icon' => false,
        'has_pcaptcha' => false,
    ];
    if (preg_match('/name=["\']_iconcaptcha-token["\'][^>]*?value=["\']([0-9a-f]{64})["\']/', $html, $m)) {
        $info->has_icon = true;
        $info->token = $m[1];
    }
    if (stripos($html, 'pcaptcha') !== false) $info->has_pcaptcha = true;
    if (preg_match('/CF_KEY="([^"]+)"/', $html, $m)) $info->cfkey = $m[1];
    if (preg_match('/HCAPTCHA_KEY="([^"]+)"/', $html, $m)) $info->hckey = $m[1];
    // reCAPTCHA (captcha_type 1) is offered in the same dropdown; it is
    // parsed only so its presence is known — Skipcha has no reCAPTCHA
    // solver yet, so it is never selected (see prefer_order()).
    if (preg_match('/GG_KEY="([^"]+)"/', $html, $m)) $info->ggkey = $m[1];
    return $info;
}

function read_login_page(string $domain, string $jar): object
{
    for ($try = 1; $try <= 5; $try++) {
        $info = fetch_login_page($domain, $jar);
        $complete = $info->has_icon || $info->cfkey !== '' || $info->hckey !== ''
            || $info->has_pcaptcha || $info->ggkey !== '';
        if ($complete || $try === 5) return $info;
        http_curl("https://{$domain}/", ['cookie_jar' => $jar, 'referer' => 'https://' . $domain . '/']);
        usleep(1200000 + random_int(0, 500000));
    }
    return $info;
}

function prefer_order(object $page): array
{
    // Owner's preference order wherever the site lets the client choose
    // the captcha: 1) IconCaptcha, 2) Turnstile, 3) pCaptcha, 4) hCaptcha.
    // reCAPTCHA (captcha_type 1) is also offered by the sites but has no
    // Skipcha solver yet, so it is never selected.
    $order = [];
    if ($page->has_icon) $order[] = 'iconcaptcha';
    if ($page->cfkey !== '') $order[] = 'turnstile';
    if (!empty($page->has_pcaptcha)) $order[] = 'pcaptcha';
    if ($page->hckey !== '') $order[] = 'hcaptcha';
    return array_values(array_unique($order));
}

/** Dynamic per-account detection. Sites do NOT serve the same captcha
 *  to every account: the served page carries a #select_captcha dropdown
 *  listing exactly the captchas offered to this account/session, and
 *  the widget markers (icon token field, CF_KEY, HCAPTCHA_KEY) for the
 *  enabled ones. This intersects the dropdown's offered types with the
 *  marker-detected, Skipcha-supported methods, in preference order.
 *  Returns [methods, only_recaptcha_offered]. */
function captcha_methods_for(object $p): array
{
    $methods = prefer_order($p);
    $onlyRecaptcha = false;
    $html = (string)($p->html ?? '');
    if (preg_match('/<select[^>]*id="select_captcha"[^>]*>(.*?)<\/select>/s', $html, $sm)) {
        preg_match_all('/<option[^>]*value="(\d)"/', $sm[1], $om);
        $offered = $om[1];
        $typeOf = ['iconcaptcha' => '0', 'turnstile' => '3',
                   'pcaptcha' => '4', 'hcaptcha' => '2'];
        $methods = array_values(array_filter(
            $methods, fn($m) => in_array($typeOf[$m], $offered, true)));
        $onlyRecaptcha = ($offered === ['1']);
    }
    return [$methods, $onlyRecaptcha];
}

/* ------------------------------------------------------------------ */
/* icon captcha widget                                                 */
/* ------------------------------------------------------------------ */

function base64json(array $obj): string { return base64_encode(json_encode($obj)); }

function icon_challenge(object $page, string $jar, string $widgetId, int $initTs): array
{
    $payload = base64json([
        'widgetId' => $widgetId, 'action' => 'LOAD', 'theme' => 'light',
        'token' => $page->token,
        'timestamp' => (int)(microtime(true) * 1000),
        'initTimestamp' => $initTs,
    ]);
    $r = http_curl("https://{$page->domain}/iconcaptcha.php", [
        'method' => 'POST',
        'multipart' => ['payload' => $payload],
        'headers' => ['X-IconCaptcha-Token: ' . $page->token, 'X-Requested-With: XMLHttpRequest'],
        'referer' => "https://{$page->domain}/" . ($page->ref ?? 'login.php'),
        'cookie_jar' => $jar,
    ]);
    $data = jdec(base64_decode((string)$r->body));
    if (!is_array($data) || !isset($data['identifier'])) {
        return ['error' => 'icon LOAD failed: ' . substr((string)$r->body, 0, 120)];
    }
    return $data;
}

function icon_select(object $page, string $jar, string $widgetId, string $challengeId, int $x, int $y, int $width, int $initTs): array
{
    $payload = base64json([
        'widgetId' => $widgetId, 'challengeId' => $challengeId, 'action' => 'SELECTION',
        'x' => $x, 'y' => $y, 'width' => $width, 'token' => $page->token,
        'timestamp' => (int)(microtime(true) * 1000),
        'initTimestamp' => $initTs,
    ]);
    $r = http_curl("https://{$page->domain}/iconcaptcha.php", [
        'method' => 'POST',
        'multipart' => ['payload' => $payload],
        'headers' => ['X-IconCaptcha-Token: ' . $page->token, 'X-Requested-With: XMLHttpRequest'],
        'referer' => "https://{$page->domain}/" . ($page->ref ?? 'login.php'),
        'cookie_jar' => $jar,
    ]);
    $data = jdec(base64_decode((string)$r->body));
    return is_array($data) ? $data : ['error' => 'icon SELECT failed'];
}

function solve_iconcaptcha(object $page, string $jar, bool $showStatus = true): array
{
    if ($page->token === '') return ['error' => 'no icon token'];
    $widgetId = sprintf('%04x%04x-%04x-%04x-%04x-%04x%04x%04x',
        random_int(0, 0xffff), random_int(0, 0xffff), random_int(0, 0xffff),
        random_int(0, 0x0fff) | 0x4000, random_int(0, 0x3fff) | 0x8000,
        random_int(0, 0xffff), random_int(0, 0xffff), random_int(0, 0xffff));
    $initTs = (int)(microtime(true) * 1000);

    for ($attempt = 0; $attempt < 4; $attempt++) {
        $d = icon_challenge($page, $jar, $widgetId, $initTs);
        if (isset($d['error'])) return $d;
        if (empty($d['challenge'])) {
            if (!empty($d['completed']) && !empty($d['identifier'])) {
                return ['widget' => $widgetId, 'wid' => $widgetId, 'cid' => $d['identifier']];
            }
            continue;
        }
        $challengeId = (string)$d['identifier'];
        [$w, $h] = png_dimensions(base64_decode($d['challenge']));
        if ($w <= 0) $w = 320;

        $solve = skipcha_solve_icon($d['challenge'], 'light', $showStatus);
        if (isset($solve['error'])) return $solve;
        if (isset($solve['x'])) {
            $x = $solve['x']; $y = $solve['y'];
        } else {
            $cell = $w / 5.0;
            $x = (int)round(($solve['index'] + 0.5) * $cell);
            $y = (int)round($h / 2.0);
        }
        $sel = icon_select($page, $jar, $widgetId, $challengeId, $x, $y, $w, $initTs);
        if (!empty($sel['completed']) && $sel['completed'] === true) {
            return ['widget' => $widgetId, 'wid' => $widgetId, 'cid' => $challengeId];
        }
        usleep(1200000);
    }
    return ['error' => 'icon captcha could not be completed'];
}

/* ------------------------------------------------------------------ */
/* login                                                               */
/* ------------------------------------------------------------------ */

/* ------------------------------------------------------------------ */
/* pcaptcha widget (pick sites): generate -> skipcha -> verify         */
/* ------------------------------------------------------------------ */

function solve_pcaptcha_token(object $page, string $jar): array
{
    $r = http_curl("https://{$page->domain}/generate_pcaptcha.php", [
        'headers' => ['X-Requested-With: XMLHttpRequest'],
        'referer' => "https://{$page->domain}/" . ($page->ref ?? 'login.php'),
        'cookie_jar' => $jar,
    ]);
    $d = jdec((string)$r->body);
    if (!is_array($d) || empty($d['image']) || empty($d['question'])) {
        return ['error' => 'pcaptcha generate failed: ' . substr((string)$r->body, 0, 120)];
    }
    $image = (string)$d['image'];
    if (str_starts_with($image, 'http')) {
        $ir = http_curl($image, ['cookie_jar' => $jar, 'referer' => "https://{$page->domain}/" . ($page->ref ?? 'login.php')]);
        $image = base64_encode((string)$ir->body);
    } elseif (str_contains($image, ',')) {
        $image = substr($image, strpos($image, ',') + 1); // strip data: prefix if present
    }
    $sol = skipcha_solve_pcaptcha($image, (string)$d['question'], false);
    if (isset($sol['error'])) return ['error' => 'pcaptcha: ' . $sol['error']];
    $csrf = csrf_from_jar($jar);
    $v = http_curl("https://{$page->domain}/process.php", [
        'method' => 'POST',
        'post' => [
            'action' => 'verify_pcaptcha',
            'selected_boxes' => json_encode($sol['selected']),
            'csrf_test_name' => $csrf,
        ],
        'headers' => ['X-Requested-With: XMLHttpRequest', 'Origin: https://' . $page->domain],
        'referer' => "https://{$page->domain}/" . ($page->ref ?? 'login.php'),
        'cookie_jar' => $jar,
    ]);
    $vd = jdec((string)$v->body);
    if (!is_array($vd) || empty($vd['success']) || empty($vd['token'])) {
        return ['error' => 'pcaptcha verify failed: ' . substr((string)$v->body, 0, 120)];
    }
    return ['token' => (string)$vd['token']];
}

function do_login(object $page, string $user, string $pass, string $jar, string $method): array
{
    $page->csrf = csrf_from_jar($jar);
    if ($page->csrf === '') return ['error' => 'no csrf token'];

    $base = [
        'action' => 'login', 'email' => $user, 'password' => $pass, 'twofa' => '',
        'csrf_test_name' => $page->csrf,
        'g-recaptcha-response' => '', 'h-captcha-response' => '', 'c_captcha_response' => '',
        'pcaptcha_token' => '',
    ];

    switch ($method) {
        case 'none':
            // This account was served no captcha on the login page:
            // submit the credentials without any captcha fields.
            $post = $base;
            break;
        case 'iconcaptcha':
            $sol = solve_iconcaptcha($page, $jar, false);
            if (isset($sol['error'])) return ['error' => 'icon: ' . $sol['error']];
            $post = array_merge($base, [
                'captcha_type' => '0',
                '_iconcaptcha-token' => $page->token,
                'ic-rq' => '1', 'ic-wid' => $sol['wid'], 'ic-cid' => $sol['cid'], 'ic-hp' => '',
            ]);
            break;
        case 'turnstile':
            if ($page->cfkey === '') return ['error' => 'no cf key'];
            $res = skipcha_solve_token('turnstile', $page->cfkey, "https://{$page->domain}/login.php", false);
            if (isset($res['error'])) return ['error' => 'turnstile: ' . $res['error']];
            $post = array_merge($base, ['captcha_type' => '3', 'c_captcha_response' => $res['token']]);
            break;
        case 'hcaptcha':
            if ($page->hckey === '') return ['error' => 'no hcaptcha key'];
            $res = skipcha_solve_token('hcaptcha', $page->hckey, "https://{$page->domain}/login.php", false);
            if (isset($res['error'])) return ['error' => 'hcaptcha: ' . $res['error']];
            $post = array_merge($base, ['captcha_type' => '2', 'h-captcha-response' => $res['token']]);
            break;
        case 'pcaptcha':
            $sol = solve_pcaptcha_token($page, $jar);
            if (isset($sol['error'])) return ['error' => 'pcaptcha: ' . $sol['error']];
            $post = array_merge($base, ['captcha_type' => '4', 'pcaptcha_token' => $sol['token']]);
            break;
        default:
            return ['error' => "unknown captcha method $method"];
    }

    $r = http_curl("https://{$page->domain}/process.php", [
        'method' => 'POST', 'post' => $post,
        'headers' => ['X-Requested-With: XMLHttpRequest', 'Origin: https://' . $page->domain],
        'referer' => "https://{$page->domain}/login.php",
        'cookie_jar' => $jar,
    ]);
    $data = jdec((string)$r->body);
    if (!is_array($data)) {
        return ['error' => 'login bad resp ' . $r->status . ' ' . substr((string)$r->body, 0, 120)];
    }
    return ['ok' => ((int)($data['ret'] ?? 0) === 1), 'mes' => (string)($data['mes'] ?? '')];
}

function login_site(string $domain, string $jar, array $creds, bool $verbose = false): array
{
    // Next.js sites use different auth flow
    if (is_nextjs_site($domain)) {
        foreach ($creds as [$u, $p]) {
            say("  · trying login as {$u} [" . substr($p, 0, 1) . '****]');
            $t = nextjs_login($domain, $u, $p, $jar);
            if ($verbose) say('     -> ' . (isset($t['error']) ? 'ERR ' . $t['error'] : ($t['ok'] ? 'OK' : 'rej')));
            if (isset($t['error'])) {
                say("  · login failed: " . $t['error']);
                continue;
            }
            if ($t['ok'] === true) {
                return ['ok' => true, 'mes' => 'logged in', 'email' => $u];
            }
        }
        return ['error' => 'no working credentials'];
    }

    $captchaErr = '';
    foreach ($creds as [$u, $p]) {
        $captchaErr = '';
        $page = read_login_page($domain, $jar);
        if ($page->status !== 200) {
            // Try alternative login URLs
            $alt_urls = [
                "https://{$domain}/login",
                "https://{$domain}/signin",
                "https://{$domain}/account/login",
            ];
            $found = false;
            foreach ($alt_urls as $alt_url) {
                $r = http_curl($alt_url, ['cookie_jar' => $jar, 'referer' => "https://{$domain}/"]);
                if ($r->status === 200) {
                    $page->status = 200;
                    $found = true;
                    break;
                }
            }
            if (!$found) {
                return ['error' => 'site unavailable (status ' . $page->status . ')'];
            }
        }
        [$order, $onlyRecaptcha] = captcha_methods_for($page);
        if (!$order) {
            if ($onlyRecaptcha || $page->ggkey !== '') {
                return ['error' => 'only reCAPTCHA is offered on the login page '
                    . '(sitekey ' . $page->ggkey . ') — Skipcha has no reCAPTCHA solver yet'];
            }
            $order = ['none']; // this account is served no captcha at all
        }
        $rejected = false;
        foreach ($order as $method) {
            // A failed captcha is NOT final. Challenges are one-time, so
            // a wrong answer (e.g. pCaptcha missing 1-2 grid images) or a
            // solver hiccup must retry the SAME type with a FRESH
            // challenge — up to 3 attempts — before falling through to
            // the next offered type. (Previously a single pCaptcha
            // failure abandoned the type entirely and the login died
            // with a misleading "no working credentials".)
            for ($attempt = 1; $attempt <= 3; $attempt++) {
                if ($attempt > 1) {
                    say("  · retrying {$method} with a fresh challenge (attempt {$attempt}/3) ...");
                    $page = read_login_page($domain, $jar);
                    if ($page->status !== 200) break;
                    [$stillOffered] = captcha_methods_for($page);
                    if (!in_array($method, $stillOffered, true)) break;
                }
                say("  · trying login as {$u} [" . substr($p, 0, 1) . '****]');
                $t = do_login($page, $u, $p, $jar, $method);
                if ($verbose) say('     -> ' . (isset($t['error']) ? 'ERR ' . $t['error'] : ($t['ok'] ? 'OK' : 'rej ' . ($t['mes'] ?? ''))));
                if (isset($t['error'])) {
                    $captchaErr = $method . ': ' . $t['error'];
                    continue; // fresh-challenge retry of the same type
                }
                if ($t['ok'] === true) {
                    return ['ok' => true, 'mes' => $t['mes'] ?? '', 'email' => $u];
                }
                $low = strtolower($t['mes'] ?? '');
                if (str_contains($low, 'captcha')) {
                    $captchaErr = $method . ': ' . ($t['mes'] ?? 'captcha rejected');
                    continue; // fresh-challenge retry of the same type
                }
                say("  · login rejected: " . ($t['mes'] ?? ''));
                $rejected = true;
                break;
            }
            if ($rejected) break;
        }
    }
    if (!empty($captchaErr)) {
        return ['error' => 'captcha failed after retries (' . $captchaErr . ')'];
    }
    return ['error' => 'no working credentials'];
}

/* ------------------------------------------------------------------ */
/* credentials                                                         */
/* ------------------------------------------------------------------ */

function is_pick_domain(string $host): bool
{
    return (bool)preg_match('/^(bch|bnb|doge|lite|pol|sol|sui|tron|usd|ton)pick\.(io|game)$/i', $host);
}

function normalize_pick_host(string $host): ?string
{
    $host = strtolower($host);
    if (preg_match('/^(bch|bnb|doge|lite|pol|sol|sui|tron|usd|ton)pick\.(io|game)$/i', $host, $m)) {
        return $host;
    }
    if (preg_match('/^ad(bch|bnb|doge|lite|pol|sol|sui|tron|usd|ton)\.[a-z]{2,}$/i', $host, $m)) {
        $coin = $m[1];
        return $coin === 'ton' ? 'tonpick.game' : $coin . 'pick.io';
    }
    return null;
}

/* ------------------------------------------------------------------ */
/* usdpick.io Next.js support                                          */
/* ------------------------------------------------------------------ */

const NEXTJS_SITES = ['usdpick.io'];

function is_nextjs_site(string $domain): bool
{
    return in_array(strtolower($domain), NEXTJS_SITES);
}

function nextjs_login(string $domain, string $email, string $pass, string $jar): array
{
    // Warm up session cookies like a browser visiting the login page
    http_curl("https://{$domain}/login", ['cookie_jar' => $jar]);

    // Captcha tokens are one-time: a solve failure or a captcha
    // rejection retries with a FRESH token, up to 3 attempts.
    $lastErr = 'login failed';
    for ($attempt = 1; $attempt <= 3; $attempt++) {
        if ($attempt > 1) say("  · retrying turnstile with a fresh token (attempt {$attempt}/3) ...");
        say('  · solving turnstile ...');
        $captcha = skipcha_solve_token('turnstile', '0x4AAAAAAAxf0PSg12ZfIp7o', "https://{$domain}/login", false);
        if (isset($captcha['error'])) { $lastErr = 'turnstile: ' . $captcha['error']; continue; }
        say('  · captcha solved');

        // Custom JSON auth route (NOT Auth.js /api/auth/signin/credentials)
        $r = http_curl("https://{$domain}/api/auth/signin", [
            'method' => 'POST',
            'json_body' => [
                'email' => $email,
                'password' => $pass,
                'captcha_token' => 'turnstile:' . $captcha['token'],
            ],
            'headers' => ['Origin: https://' . $domain],
            'referer' => "https://{$domain}/login",
            'cookie_jar' => $jar,
        ]);
        $d = jdec((string)$r->body) ?: [];
        if (isset($d['data']['success'])) return ['ok' => true];
        if (isset($d['error'])) {
            $lastErr = (string)$d['error'];
            if (stripos($lastErr, 'captcha') === false && stripos($lastErr, 'turnstile') === false) {
                return ['error' => $lastErr]; // not captcha-related: no retry
            }
            continue;
        }
        return ['error' => 'login failed: ' . substr((string)$r->body, 0, 120)];
    }
    return ['error' => $lastErr];
}

function nextjs_check_session(string $domain, string $jar): bool
{
    $r = http_curl("https://{$domain}/api/auth/session", ['cookie_jar' => $jar]);
    $d = jdec((string)$r->body);
    return is_array($d) && isset($d['user']);
}

function nextjs_claim(string $domain, string $jar): array
{
    // Captcha tokens are one-time: a solve failure or a captcha
    // rejection retries with a FRESH token, up to 3 attempts.
    $lastErr = 'claim failed';
    for ($attempt = 1; $attempt <= 3; $attempt++) {
        if ($attempt > 1) say("  · retrying turnstile with a fresh token (attempt {$attempt}/3) ...");
        // Step 1: Solve turnstile captcha for claim
        say('  · solving turnstile for claim ...');
        $captcha = skipcha_solve_token('turnstile', '0x4AAAAAAAxf0PSg12ZfIp7o', "https://{$domain}/faucet", false);
        if (isset($captcha['error'])) { $lastErr = 'turnstile: ' . $captcha['error']; continue; }
        say('  · captcha solved');

        // Step 2: Submit claim
        $r = http_curl("https://{$domain}/api/faucet", [
            'method' => 'POST',
            'json_body' => ['captcha_token' => 'turnstile:' . $captcha['token']],
            'headers' => ['Origin: https://' . $domain],
            'referer' => "https://{$domain}/faucet",
            'cookie_jar' => $jar,
        ]);

        $data = jdec((string)$r->body);
        if (!is_array($data)) {
            return ['error' => 'bad response: ' . substr((string)$r->body, 0, 120)];
        }
        if (isset($data['error'])) {
            $lastErr = (string)$data['error'];
            if (stripos($lastErr, 'captcha') === false && stripos($lastErr, 'turnstile') === false) {
                return ['error' => $lastErr]; // not captcha-related: no retry
            }
            continue;
        }
        break; // success payload: fall through to the parsing below
    }
    if (!isset($data) || isset($data['error'])) {
        return ['error' => $lastErr]; // captcha retries exhausted
    }
    // Success - claim API returns {data: {...}} on success
    $info = is_array($data['data'] ?? null) ? $data['data'] : $data;
    $msg = '';
    foreach (['earned', 'amount', 'reward', 'balance'] as $k) {
        if (isset($info[$k])) $msg .= ($msg !== '' ? ' | ' : '') . ucfirst($k) . ': ' . (is_scalar($info[$k]) ? $info[$k] : json_encode($info[$k]));
    }
    return ['ok' => true, 'mes' => $msg !== '' ? $msg : ($data['data']['success'] ?? 'claimed'), 'data' => $info];
}

function nextjs_get_faucet_info(string $domain, string $jar): array
{
    $r = http_curl("https://{$domain}/api/faucet", [
        'headers' => ['Accept: application/json'],
        'cookie_jar' => $jar,
        'referer' => "https://{$domain}/faucet",
    ]);
    $d = jdec((string)$r->body);
    if (!is_array($d)) return ['error' => 'bad response'];
    if (isset($d['error'])) return ['error' => $d['error']];
    return is_array($d['data'] ?? null) ? $d['data'] : $d;
}

/* ------------------------------------------------------------------ */

function load_csv_credentials(): array
{
    $sites = [];
    if (!file_exists(CSV_FILE)) return $sites;
    $fh = fopen(CSV_FILE, 'r');
    if (!$fh) return $sites;
    $first = true;
    while (($row = fgetcsv($fh, 0, ',', '"', '')) !== false) {
        if ($first) { $first = false; continue; }
        if (count($row) < 4) continue;
        $name = strtolower(trim((string)$row[0]));
        $url  = strtolower(trim((string)$row[1]));
        $user = trim((string)$row[2]);
        $pass = trim((string)$row[3]);
        if ($user === '' || $pass === '') continue;
        $host = null;
        if (preg_match('#https?://([^/\s]+)#i', $url, $m)) $host = strtolower($m[1]);
        elseif (preg_match('/^([a-z0-9.-]+\.[a-z]{2,})$/i', $name, $m)) $host = strtolower($m[1]);
        $normalized = ($host !== null) ? normalize_pick_host($host) : null;
        if ($normalized !== null) $sites[$normalized][] = [$user, $pass];
    }
    fclose($fh);
    return $sites;
}

function load_txt_credentials(): array
{
    $sites = [];
    if (!file_exists(TXT_FILE)) return $sites;
    foreach (file(TXT_FILE, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '=') || str_starts_with($line, 'Website')) continue;
        $parts = array_map('trim', explode('|', $line));
        if (count($parts) < 3) continue;
        $domain = strtolower($parts[0]);
        if (str_contains($domain, '.') && $parts[1] !== '' && $parts[2] !== '') {
            $sites[$domain][] = [$parts[1], $parts[2]];
        }
    }
    return $sites;
}

function sort_credentials(array $creds): array
{
    usort($creds, fn($a, $b) => (int)!filter_var($a[0], FILTER_VALIDATE_EMAIL)
        - (int)!filter_var($b[0], FILTER_VALIDATE_EMAIL));
    return $creds;
}

/* ------------------------------------------------------------------ */
/* faucet claim                                                        */
/* ------------------------------------------------------------------ */

function build_claim_hash(string $key): string
{
    $data = '0:0:' . time();
    $xl = strlen($key);
    $xor = '';
    for ($i = 0, $L = strlen($data); $i < $L; $i++) {
        $xor .= chr(ord($data[$i]) ^ ord($key[$i % $xl]));
    }
    return base64_encode($xor);
}

function faucet_clock(string $html): int
{
    if (preg_match('/show_countdown_clock\((\d+)\)/', $html, $m)) return (int)$m[1];
    return 0;
}

function faucet_authed(string $html): bool
{
    return str_contains($html, 'claim_hourly_faucet');
}

/** Perform one login/claim/cooldown-report step inside an active session. */
function cycle_once(string $domain, string $jar, array $creds, bool $verbose = false): array
{
    // Next.js sites use different API endpoints
    if (is_nextjs_site($domain)) {
        // Check session
        if (!nextjs_check_session($domain, $jar)) {
            say('  · session expired, logging in ...');
            $lg = login_site($domain, $jar, $creds, $verbose);
            if (isset($lg['error'])) return ['error' => 'login: ' . $lg['error']];
            say('  · login ok - ' . $lg['mes']);
            if (!nextjs_check_session($domain, $jar)) {
                return ['error' => 'login ok but session not established'];
            }
        }

        // Get faucet info (cooldown from cycle_ended_at)
        $info = nextjs_get_faucet_info($domain, $jar);
        if (!isset($info['error'])) {
            $end = isset($info['cycle_ended_at']) ? strtotime((string)$info['cycle_ended_at']) : 0;
            if ($end && $end > time()) {
                return ['claimed' => false, 'wait' => $end - time(), 'mes' => 'cooldown active'];
            }
        }

        // Claim
        $cr = nextjs_claim($domain, $jar);
        if (isset($cr['error'])) return ['error' => 'claim: ' . $cr['error']];

        // Extract wait time from claim response
        $wait = 3600;
        $data = $cr['data'] ?? [];
        if (isset($data['cycle_ended_at']) && strtotime((string)$data['cycle_ended_at']) > time()) {
            $wait = strtotime((string)$data['cycle_ended_at']) - time();
        } elseif (isset($data['nextClaim'])) $wait = (int)$data['nextClaim'];
        elseif (isset($data['cooldown'])) $wait = (int)$data['cooldown'];
        elseif (isset($data['wait'])) $wait = (int)$data['wait'];

        return ['claimed' => true, 'wait' => $wait, 'mes' => $cr['mes'] ?? 'claimed'];
    }

    $html = (string)http_curl("https://{$domain}/faucet.php", ['cookie_jar' => $jar])->body;

    if (!faucet_authed($html)) {
        say('  · session expired, logging in ...');
        $lg = login_site($domain, $jar, $creds, $verbose);
        if (isset($lg['error'])) return ['error' => 'login: ' . $lg['error']];
        say('  · login ok - ' . $lg['mes']);
        $html = (string)http_curl("https://{$domain}/faucet.php", ['cookie_jar' => $jar])->body;
        if (!faucet_authed($html)) return ['error' => 'login ok but faucet page not authed'];
    }

    $wait = faucet_clock($html);
    if ($wait > 0) {
        return ['claimed' => false, 'wait' => $wait, 'mes' => 'cooldown active'];
    }

    if (!preg_match("/get_hash\(event,\s*[\"']([0-9a-f]+)[\"']\)/", $html, $k)) {
        return ['error' => 'no hash key on faucet page'];
    }
    $key = $k[1];

    /* Dynamic captcha detection: accounts are NOT all served the same
     * captcha. Inspect THIS page load for the markers of each type:
     *   IconCaptcha  -> hidden _iconcaptcha-token field (64 hex)
     *   Turnstile    -> CF_KEY="0x4AAAA..." in the page JS vars
     *   pCaptcha     -> generate_pcaptcha.php flow referenced on page
     *   hCaptcha     -> HCAPTCHA_KEY="<uuid>" in the page JS vars
     *   reCAPTCHA    -> GG_KEY="6L..." (known, but NO Skipcha solver yet)
     * Whatever is present is solved via the matching Skipcha method;
     * when several are offered, the owner's preference order applies:
     * IconCaptcha -> Turnstile -> pCaptcha -> hCaptcha. */
    // Detection is a closure so a captcha retry can re-run it on a
    // freshly fetched faucet page (fresh hash key + fresh markers).
    $detect = function (string $h) use ($domain, $jar): object {
        $p = (object)['domain' => $domain, 'html' => $h, 'token' => '',
            'has_icon' => false, 'csrf' => csrf_from_jar($jar), 'ref' => 'faucet.php',
            'cfkey' => '', 'hckey' => '', 'ggkey' => '', 'has_pcaptcha' => false];
        if (preg_match("/name=[\"']_iconcaptcha-token[\"'][^>]*?value=[\"']([0-9a-f]{64})[\"']/", $h, $m)) {
            $p->token = $m[1];
            $p->has_icon = true;
        }
        if (preg_match('/CF_KEY="([^"]+)"/', $h, $m)) $p->cfkey = $m[1];
        if (preg_match('/HCAPTCHA_KEY="([^"]+)"/', $h, $m)) $p->hckey = $m[1];
        if (preg_match('/GG_KEY="([^"]+)"/', $h, $m)) $p->ggkey = $m[1];
        if (stripos($h, 'pcaptcha') !== false) $p->has_pcaptcha = true;
        return $p;
    };
    $fx = $detect($html);

    [$methods, $onlyRecaptcha] = captcha_methods_for($fx);
    if (!$methods) {
        if ($onlyRecaptcha || $fx->ggkey !== '') {
            return ['error' => 'only reCAPTCHA is offered on the faucet page '
                . '(sitekey ' . $fx->ggkey . ') — Skipcha has no reCAPTCHA solver yet, skipping this site'];
        }
        // Some accounts are served no captcha at all: claim without one.
        $methods = ['none'];
    }

    $out = ['claimed' => false, 'mes' => ''];
    $done = false;
    foreach ($methods as $method) {
        if ($done) break;
        // A failed captcha is NOT final. Challenges are one-time, so a
        // wrong answer (e.g. pCaptcha missing 1-2 grid images) or a
        // solver hiccup retries the SAME type with a FRESH challenge —
        // up to 3 attempts — before falling through to the next offered
        // type. (Previously one pCaptcha failure ended the claim.)
        for ($attempt = 1; $attempt <= 3; $attempt++) {
            if ($attempt > 1) {
                say("  · retrying {$method} with a fresh challenge (attempt {$attempt}/3) ...");
                $h = (string)http_curl("https://{$domain}/faucet.php", ['cookie_jar' => $jar])->body;
                $fxNew = $detect($h);
                [$nowOffered] = captcha_methods_for($fxNew);
                if (!in_array($method, $nowOffered, true)) break;
                $fx = $fxNew;
                if (preg_match("/get_hash\(event,\s*[\"']([0-9a-f]+)[\"']\)/", $h, $k2)) $key = $k2[1];
            }
            $post = [
                'action' => 'claim_hourly_faucet',
                'hash' => build_claim_hash($key),
                'captcha_type' => '0',
                '_iconcaptcha-token' => $fx->token,
                'ic-rq' => '', 'ic-wid' => '', 'ic-cid' => '', 'ic-hp' => '',
                'g-recaptcha-response' => '', 'h-captcha-response' => '',
                'c_captcha_response' => '', 'pcaptcha_token' => '',
                'ft' => '',
                'csrf_test_name' => csrf_from_jar($jar),
            ];
            $solErr = null;
            switch ($method) {
                case 'iconcaptcha':
                    $sol = solve_iconcaptcha($fx, $jar, false);
                    if (isset($sol['error'])) { $solErr = 'icon: ' . $sol['error']; break; }
                    $post['ic-rq'] = '1'; $post['ic-wid'] = $sol['wid']; $post['ic-cid'] = $sol['cid'];
                    break;
                case 'turnstile':
                    $res = skipcha_solve_token('turnstile', $fx->cfkey, "https://{$domain}/faucet.php", false);
                    if (isset($res['error'])) { $solErr = 'turnstile: ' . $res['error']; break; }
                    $post['captcha_type'] = '3'; $post['c_captcha_response'] = $res['token'];
                    break;
                case 'pcaptcha':
                    $sol = solve_pcaptcha_token($fx, $jar);
                    if (isset($sol['error'])) { $solErr = 'pcaptcha: ' . $sol['error']; break; }
                    $post['captcha_type'] = '4'; $post['pcaptcha_token'] = $sol['token'];
                    break;
                case 'hcaptcha':
                    $res = skipcha_solve_token('hcaptcha', $fx->hckey, "https://{$domain}/faucet.php", false);
                    if (isset($res['error'])) { $solErr = 'hcaptcha: ' . $res['error']; break; }
                    $post['captcha_type'] = '2'; $post['h-captcha-response'] = $res['token'];
                    break;
                case 'none':
                    break; // no captcha served for this account: submit as-is
            }
            if ($solErr !== null) {
                say('  · ' . $solErr);
                continue; // fresh-challenge retry; after 3rd attempt the next method gets its turn
            }
            $rr = http_curl("https://{$domain}/process.php", [
                'method' => 'POST', 'post' => $post,
                'headers' => ['X-Requested-With: XMLHttpRequest'],
                'referer' => "https://{$domain}/faucet.php",
                'cookie_jar' => $jar,
            ]);
            $data = jdec((string)$rr->body) ?: [];
            $out = ['claimed' => ((int)($data['ret'] ?? 0) === 1), 'mes' => (string)($data['mes'] ?? '')];
            if ($out['claimed']) { $done = true; break; }
            if (!str_contains(strtolower($out['mes']), 'captcha')) { $done = true; break; }
            say("  · claim captcha rejected ({$method})" . ($attempt < 3 ? ', retrying ...' : ', trying next ...'));
        }
    }

    $h2 = (string)http_curl("https://{$domain}/faucet.php", ['cookie_jar' => $jar])->body;
    $w = faucet_clock($h2);
    if (!$out['claimed'] && $out['mes'] === '' && $w >= 3500) {
        // The claim response body was lost/unreadable, but the faucet
        // just went on a fresh full cooldown: the claim landed.
        $out['claimed'] = true;
        $out['mes'] = 'claimed (confirmed by new cooldown)';
    }
    if ($w > 0) {
        $out['wait'] = $w;
    } elseif (preg_match('/(\d+) minutes?, (\d+) seconds?/i', $out['mes'], $m)) {
        $out['wait'] = (int)$m[1] * 60 + (int)$m[2];
    } else {
        $out['wait'] = 3600;
    }
    return $out;
}

/* ------------------------------------------------------------------ */
/* per-site worker                                                     */
/* ------------------------------------------------------------------ */

function process_site(string $domain, array $creds, array $cfg, string $jar, bool $verbose): array
{
    $st = cycle_once($domain, $jar, $creds, $verbose);
    $cfg = export_cookies($cfg, $domain, $jar);
    if (isset($st['error'])) {
        // Skip if site is down
        if (str_contains($st['error'], '404') || str_contains($st['error'], 'unavailable') || str_contains($st['error'], 'connection')) {
            show_claim_banner($domain, "SITE DOWN - skipping", false);
        } else {
            show_claim_banner($domain, $st['error'], false);
        }
        return ['ok' => false, 'cfg' => $cfg];
    }
    if (!empty($st['claimed'])) {
        $msg = "Claimed: " . $st['mes'] . "\nNext faucet in " . mmss($st['wait'] ?? 3600);
        show_claim_banner($domain, $msg, true);
    } else {
        show_claim_banner($domain, "Cooldown left " . mmss($st['wait'] ?? 3600), true);
    }
    return ['ok' => true, 'cfg' => $cfg];
}

/* ------------------------------------------------------------------ */
/* CLI commands                                                        */
/* ------------------------------------------------------------------ */

function cmd_set(array $args): void
{
    if (count($args) < 2) {
        say('usage: php autologin.php set <domain> <email> [password]');
        return;
    }
    $domain = strtolower($args[0]);
    $email  = $args[1];
    $pass   = $args[2] ?? null;
    if ($pass === null) {
        say("password for {$email}: ");
        $pass = rtrim(fgets(STDIN) ?: '');
    }
    if ($pass === '') { say('empty password, abort.'); return; }
    $cfg = load_config();
    $cfg['creds'][$domain] = ['email' => $email, 'password' => $pass];
    save_config($cfg);
    say("saved credentials for $domain ($email)");
}

function cmd_creds(): void
{
    $cfg = load_config();
    if (!$cfg['creds']) { say('no saved credentials'); return; }
    foreach ($cfg['creds'] as $d => $c) {
        say(sprintf('  %-14s %s (%d chars)', $d, $c['email'] ?? '?', strlen($c['password'] ?? '')));
    }
}

function cmd_cookies(): void
{
    $cfg = load_config();
    if (!$cfg['cookies']) { say('no saved cookies'); return; }
    foreach ($cfg['cookies'] as $d => $s) {
        $n = substr_count($s, "\tcsrf_cookie_name\t") > 0 ? 'session' : 'cookies';
        say(sprintf('  %-14s %-7s %d B', $d, $n, strlen($s)));
    }
}

function cmd_clear(array $args): void
{
    $what = $args[0] ?? 'all';
    $cfg = load_config();
    if ($what === 'creds') $cfg['creds'] = [];
    elseif ($what === 'cookies') $cfg['cookies'] = [];
    else $cfg = ['creds' => [], 'cookies' => []];
    save_config($cfg);
    say("cleared $what from pick.json");
}

function cmd_del(string $domain): void
{
    $cfg = load_config();
    unset($cfg['creds'][$domain], $cfg['cookies'][$domain]);
    save_config($cfg);
    say("removed $domain");
}

/* ------------------------------------------------------------------ */
/* main                                                                */
/* ------------------------------------------------------------------ */

function get_all_domains(): array
{
    $config = load_config();
    $txt = load_txt_credentials();
    $csv = load_csv_credentials();

    $all_domains = array_unique(array_merge(
        HARDCODED_SITES,
        array_keys($config['cookies'] ?? []),
        array_keys($config['creds'] ?? []),
        array_keys($txt),
        array_keys($csv)
    ));
    return array_values($all_domains);
}

function get_user_added_domains(): array
{
    $config = load_config();
    $user_added = array_diff(
        array_unique(array_merge(
            array_keys($config['cookies'] ?? []),
            array_keys($config['creds'] ?? [])
        )),
        HARDCODED_SITES
    );
    return array_values($user_added);
}

function show_main_menu(): void
{
    clear_screen();
    show_banner('PICK FAUCET CLAIMER');
    say(CYAN . '╭' . str_repeat('─', 44) . '╮' . RESET);
    say(CYAN . '│' . RESET . str_repeat(' ', 14) . 'MAIN MENU' . str_repeat(' ', 21) . CYAN . '│' . RESET);
    say(CYAN . '├' . str_repeat('─', 44) . '┤' . RESET);
    say(CYAN . '│' . RESET . '  ' . GREEN . '1.' . RESET . ' Claim Faucet' . str_repeat(' ', 27) . CYAN . '│' . RESET);
    say(CYAN . '│' . RESET . '  ' . GREEN . '2.' . RESET . ' Add Accounts' . str_repeat(' ', 27) . CYAN . '│' . RESET);
    say(CYAN . '╰' . str_repeat('─', 44) . '╯' . RESET);
    say('');
}

function show_website_list(string $mode = 'claim'): int
{
    $domains = get_all_domains();
    $user_added = get_user_added_domains();

    clear_screen();
    show_banner('PICK FAUCET CLAIMER');

    if ($mode === 'claim') {
        say(CYAN . '╭' . str_repeat('─', 44) . '╮' . RESET);
        say(CYAN . '│' . RESET . str_repeat(' ', 8) . 'SELECT WEBSITE TO CLAIM' . str_repeat(' ', 13) . CYAN . '│' . RESET);
        say(CYAN . '├' . str_repeat('─', 44) . '┤' . RESET);
    } elseif ($mode === 'edit') {
        say(CYAN . '╭' . str_repeat('─', 44) . '╮' . RESET);
        say(CYAN . '│' . RESET . str_repeat(' ', 11) . 'EDIT WEBSITE' . str_repeat(' ', 21) . CYAN . '│' . RESET);
        say(CYAN . '├' . str_repeat('─', 44) . '┤' . RESET);
    } elseif ($mode === 'delete') {
        say(CYAN . '╭' . str_repeat('─', 44) . '╮' . RESET);
        say(CYAN . '│' . RESET . str_repeat(' ', 10) . 'DELETE WEBSITE' . str_repeat(' ', 20) . CYAN . '│' . RESET);
        say(CYAN . '├' . str_repeat('─', 44) . '┤' . RESET);
    } else {
        say(CYAN . '╭' . str_repeat('─', 44) . '╮' . RESET);
        say(CYAN . '│' . RESET . str_repeat(' ', 10) . 'ADD/EDIT ACCOUNTS' . str_repeat(' ', 16) . CYAN . '│' . RESET);
        say(CYAN . '├' . str_repeat('─', 44) . '┤' . RESET);
    }

    if (empty($domains)) {
        say(CYAN . '│' . RESET . '  ' . YELLOW . 'No saved websites found' . RESET . str_repeat(' ', 21) . CYAN . '│' . RESET);
    } else {
        foreach ($domains as $i => $domain) {
            $num = str_pad((string)($i + 1), 2, ' ', STR_PAD_LEFT);
            $name = str_pad($domain, 30);
            $tag = in_array($domain, HARDCODED_SITES) ? YELLOW . ' [builtin]' . RESET : GREEN . ' [yours]' . RESET;
            say(CYAN . '│' . RESET . '  ' . GREEN . $num . '. ' . RESET . $name . $tag . CYAN . '│' . RESET);
        }
    }

    say(CYAN . '├' . str_repeat('─', 44) . '┤' . RESET);

    if ($mode === 'claim') {
        if (!empty($domains)) {
            say(CYAN . '│' . RESET . '  ' . GREEN . '0.' . RESET . ' Claim ALL websites' . str_repeat(' ', 22) . CYAN . '│' . RESET);
        }
        say(CYAN . '│' . RESET . '  ' . YELLOW . '00.' . RESET . ' Go back to main menu' . str_repeat(' ', 19) . CYAN . '│' . RESET);
    } elseif ($mode === 'edit') {
        say(CYAN . '│' . RESET . '  ' . YELLOW . '0.' . RESET . ' Go back' . str_repeat(' ', 32) . CYAN . '│' . RESET);
    } elseif ($mode === 'delete') {
        if (empty($user_added)) {
            say(CYAN . '│' . RESET . '  ' . YELLOW . 'No user-added websites to delete' . RESET . str_repeat(' ', 11) . CYAN . '│' . RESET);
        }
        say(CYAN . '│' . RESET . '  ' . YELLOW . '0.' . RESET . ' Go back' . str_repeat(' ', 32) . CYAN . '│' . RESET);
    } else {
        if (!empty($domains)) {
            $next = count($domains) + 1;
            say(CYAN . '│' . RESET . '  ' . GREEN . $next . '. ' . RESET . 'Add new website' . str_repeat(' ', 25) . CYAN . '│' . RESET);
            $next++;
            say(CYAN . '│' . RESET . '  ' . GREEN . $next . '. ' . RESET . 'Edit website' . str_repeat(' ', 27) . CYAN . '│' . RESET);
            if (!empty($user_added)) {
                $next++;
                say(CYAN . '│' . RESET . '  ' . RED . $next . '. ' . RESET . 'Delete website (yours only)' . str_repeat(' ', 14) . CYAN . '│' . RESET);
            }
        } else {
            say(CYAN . '│' . RESET . '  ' . GREEN . '1.' . RESET . ' Add new website' . str_repeat(' ', 25) . CYAN . '│' . RESET);
        }
        say(CYAN . '│' . RESET . '  ' . YELLOW . '0.' . RESET . ' Go back to main menu' . str_repeat(' ', 20) . CYAN . '│' . RESET);
    }

    say(CYAN . '╰' . str_repeat('─', 44) . '╯' . RESET);
    say('');

    return count($domains);
}

function add_account_flow(): void
{
    while (true) {
        $count = show_website_list('add');
        $user_added = get_user_added_domains();
        $has_delete = !empty($user_added);

        if ($count === 0) {
            $choice = readline(CYAN . 'Select (0-1): ' . RESET);
            if ($choice === '0') return;
            if ($choice === '1') {
                $new_domain = readline(CYAN . 'Enter domain (e.g., pick.io): ' . RESET);
                if (!empty($new_domain)) {
                    add_credentials_for_domain($new_domain);
                }
            }
        } else {
            $max = $count + 2 + ($has_delete ? 1 : 0);
            $choice = (int)readline(CYAN . "Select (0-{$max}): " . RESET);

            if ($choice === 0) {
                return;
            } elseif ($choice > 0 && $choice <= $count) {
                $domains = get_all_domains();
                $selected = $domains[$choice - 1];
                add_credentials_for_domain($selected);
            } elseif ($choice === $count + 1) {
                $new_domain = readline(CYAN . 'Enter domain (e.g., pick.io): ' . RESET);
                if (!empty($new_domain)) {
                    add_credentials_for_domain($new_domain);
                }
            } elseif ($choice === $count + 2) {
                edit_website_flow();
            } elseif ($has_delete && $choice === $count + 3) {
                delete_website_flow();
            }
        }
    }
}

function edit_website_flow(): void
{
    while (true) {
        $count = show_website_list('edit');

        if ($count === 0) {
            say(YELLOW . 'No websites to edit' . RESET);
            sleep(1);
            return;
        }

        $choice = (int)readline(CYAN . "Select website to edit (0-{$count}): " . RESET);

        if ($choice === 0) return;

        if ($choice > 0 && $choice <= $count) {
            $domains = get_all_domains();
            $selected = $domains[$choice - 1];
            edit_credentials_for_domain($selected);
        }
    }
}

function edit_credentials_for_domain(string $domain): void
{
    $config = load_config();
    $email = $config['creds'][$domain]['email'] ?? null;
    $password = $config['creds'][$domain]['password'] ?? null;

    say('');
    say(CYAN . "Editing: {$domain}" . RESET);

    if ($email && $password) {
        say('Current email: ' . $email);
        say('Current password: ' . str_repeat('*', strlen($password)));
    } else {
        say(YELLOW . 'No saved credentials for this domain' . RESET);
    }

    say('');
    say(CYAN . 'Leave blank to keep current value' . RESET);

    $new_email = readline(CYAN . 'New email: ' . RESET);
    $new_password = readline(CYAN . 'New password: ' . RESET);

    if (empty($new_email) && empty($new_password)) {
        say(YELLOW . 'No changes made' . RESET);
        sleep(1);
        return;
    }

    if (!empty($new_email)) {
        $email = $new_email;
    }
    if (!empty($new_password)) {
        $password = $new_password;
    }

    $config['creds'][$domain] = [
        'email' => $email,
        'password' => $password
    ];
    save_config($config);
    say(GREEN . "[+] Credentials updated for {$domain}" . RESET);
    sleep(1);
}

function delete_website_flow(): void
{
    while (true) {
        $user_added = get_user_added_domains();
        $count = count($user_added);

        clear_screen();
        show_banner('PICK FAUCET CLAIMER');
        say(CYAN . '╭' . str_repeat('─', 44) . '╮' . RESET);
        say(CYAN . '│' . RESET . str_repeat(' ', 10) . 'DELETE WEBSITE' . str_repeat(' ', 20) . CYAN . '│' . RESET);
        say(CYAN . '├' . str_repeat('─', 44) . '┤' . RESET);

        if ($count === 0) {
            say(CYAN . '│' . RESET . '  ' . YELLOW . 'No user-added websites to delete' . RESET . str_repeat(' ', 11) . CYAN . '│' . RESET);
        } else {
            foreach ($user_added as $i => $domain) {
                $num = str_pad((string)($i + 1), 2, ' ', STR_PAD_LEFT);
                $name = str_pad($domain, 30);
                say(CYAN . '│' . RESET . '  ' . RED . $num . '. ' . RESET . $name . CYAN . '│' . RESET);
            }
        }

        say(CYAN . '├' . str_repeat('─', 44) . '┤' . RESET);
        say(CYAN . '│' . RESET . '  ' . YELLOW . '0.' . RESET . ' Go back' . str_repeat(' ', 32) . CYAN . '│' . RESET);
        say(CYAN . '╰' . str_repeat('─', 44) . '╯' . RESET);
        say('');

        if ($count === 0) {
            readline(CYAN . 'Press Enter to go back...' . RESET);
            return;
        }

        $choice = (int)readline(CYAN . "Select website to delete (0-{$count}): " . RESET);

        if ($choice === 0) return;

        if ($choice > 0 && $choice <= $count) {
            $selected = $user_added[$choice - 1];
            delete_website($selected);
        }
    }
}

function delete_website(string $domain): void
{
    say('');
    say(RED . "Delete: {$domain}" . RESET);
    $confirm = readline(YELLOW . 'Are you sure? (y/n): ' . RESET);

    if (strtolower($confirm) !== 'y') {
        say(YELLOW . 'Cancelled' . RESET);
        sleep(1);
        return;
    }

    $config = load_config();

    // Remove from creds
    if (isset($config['creds'][$domain])) {
        unset($config['creds'][$domain]);
    }

    // Remove from cookies
    if (isset($config['cookies'][$domain])) {
        unset($config['cookies'][$domain]);
    }

    save_config($config);

    // Also remove from TXT file if exists
    if (file_exists(TXT_FILE)) {
        $lines = file(TXT_FILE, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        $new_lines = [];
        foreach ($lines as $line) {
            $parts = array_map('trim', explode('|', $line));
            if (isset($parts[0]) && strtolower($parts[0]) !== strtolower($domain)) {
                $new_lines[] = $line;
            }
        }
        file_put_contents(TXT_FILE, implode("\n", $new_lines) . "\n");
    }

    say(GREEN . "[+] {$domain} deleted successfully" . RESET);
    sleep(1);
}

function add_credentials_for_domain(string $domain): void
{
    $config = load_config();
    $email = $config['creds'][$domain]['email'] ?? null;
    $password = $config['creds'][$domain]['password'] ?? null;

    say('');
    if ($email && $password) {
        say(CYAN . "Current credentials for {$domain}:" . RESET);
        say('  Email: ' . $email);
        say('  Password: ' . str_repeat('*', strlen($password)));
        say('');
        $update = readline(YELLOW . 'Update credentials? (y/n): ' . RESET);
        if (strtolower($update) !== 'y') return;
    } else {
        say(YELLOW . "No saved credentials for {$domain}" . RESET);
    }

    $email = readline(CYAN . 'Email: ' . RESET);
    $password = readline(CYAN . 'Password: ' . RESET);

    if (empty($email) || empty($password)) {
        say(RED . '[-] Empty email or password, aborting' . RESET);
        return;
    }

    $config['creds'][$domain] = [
        'email' => $email,
        'password' => $password
    ];
    save_config($config);
    say(GREEN . "[+] Credentials saved for {$domain}" . RESET);
    sleep(1);
}

function claim_faucet_flow(): void
{
    while (true) {
        $count = show_website_list('claim');

        if ($count === 0) {
            say(RED . '[-] No websites with saved credentials' . RESET);
            say(CYAN . 'Go to Add Accounts to add websites first' . RESET);
            say('');
            readline(CYAN . 'Press Enter to go back...' . RESET);
            return;
        }

        $choice = readline(CYAN . 'Select website (0 to claim all, 00 to go back): ' . RESET);

        if ($choice === '00' || $choice === '0') {
            if ($choice === '00') return;

            // Claim all websites
            say('');
            say(GREEN . '[+] Starting faucet claim for ALL websites...' . RESET);
            say('');
            start_claiming([], true);
            return;
        }

        $choice = (int)$choice;
        if ($choice > 0 && $choice <= $count) {
            $domains = get_all_domains();
            $selected = $domains[$choice - 1];

            say('');
            say(GREEN . "[+] Starting faucet claim for {$selected}..." . RESET);
            say('');
            start_claiming([$selected], false);
            say('');
            readline(CYAN . 'Press Enter to continue...' . RESET);
        }
    }
}

function start_claiming(array $specific_domains, bool $claim_all): void
{
    $csv = load_csv_credentials();
    $txt = load_txt_credentials();
    $cfg = load_config();

    // Get domains to claim
    if ($claim_all) {
        $domains = get_all_domains();
    } else {
        $domains = $specific_domains;
    }

    if (empty($domains)) {
        say(RED . '[-] No websites to process' . RESET);
        return;
    }

    // Build credential map
    $credsMap = [];
    $tempDir = sys_get_temp_dir();
    $jars = [];

    foreach ($domains as $domain) {
        // Load credentials: TXT overrides CSV (CSV has wrong username passwords)
        $creds_from_txt = $txt[$domain] ?? [];
        $creds_from_csv = !empty($creds_from_txt) ? [] : ($csv[$domain] ?? []);
        $conf = $cfg['creds'][$domain] ?? null;
        $creds_from_config = $conf ? [[$conf['email'], $conf['password']]] : [];

        $credsMap[$domain] = sort_credentials(array_values(array_unique(
            array_merge(
                $creds_from_config,
                $creds_from_csv,
                $creds_from_txt
            ), SORT_REGULAR)));

        if (!$credsMap[$domain]) {
            say("[$domain]  " . RED . "no credentials" . RESET);
            unset($credsMap[$domain]);
            continue;
        }

        $jar = $tempDir . '/pick_' . preg_replace('/[^\w.-]/', '', $domain) . '.jar';
        @unlink($jar);
        import_cookies($cfg, $domain, $jar);
        $jars[$domain] = $jar;
    }

    if (!$credsMap) {
        say(RED . '[-] No credentials found for any selected website' . RESET);
        return;
    }

    say(GREEN . '[+] Starting continuous faucet claim loop (Ctrl+C to stop)...' . RESET);
    say(GREEN . '[+] Processing ' . count($credsMap) . ' website(s)...' . RESET);
    say('');

    // Continuous loop
    $state = [];
    while (true) {
        $now = time();
        $acted = false;

        foreach ($credsMap as $domain => $creds) {
            if (($state[$domain]['next'] ?? 0) > $now) continue;
            $acted = true;

            $jar = $jars[$domain];
            $st = cycle_once($domain, $jar, $creds, false);
            $cfg = export_cookies($cfg, $domain, $jar);

            if (isset($st['error'])) {
                $msg = $st['error'];
                // Skip permanently if site is down (404, connection errors)
                if (str_contains($st['error'], '404') || str_contains($st['error'], 'unavailable') || str_contains($st['error'], 'connection')) {
                    show_claim_banner($domain, "SITE DOWN - skipping", false);
                    unset($credsMap[$domain]);
                    continue;
                }
                $wait = 600;
                show_claim_banner($domain, $msg, false);
            } else {
                $wait = max(1, $st['wait'] ?? 3600);
                $msg = !empty($st['claimed']) ? 'Claimed: ' . $st['mes'] : 'Cooldown: ' . mmss($wait);
                show_claim_banner($domain, $msg, true);
            }

            $state[$domain] = ['next' => $now + $wait, 'label' => $msg];
            usleep(250000 + random_int(0, 250000));
        }

        // Show live countdown until next claim is due
        if (!empty($state)) {
            live_countdown($state);
        }
    }
}

function show_cooldown_banner(array $state): void
{
    if (empty($state)) return;

    $w = 44;
    $now = time();
    $lines = [];
    $lines[] = CYAN . '╭' . str_repeat('─', $w) . '╮' . RESET;
    $lines[] = CYAN . '│' . RESET . str_repeat(' ', 12) . 'NEXT CLAIMS' . str_repeat(' ', 21) . CYAN . '│' . RESET;
    $lines[] = CYAN . '├' . str_repeat('─', $w) . '┤' . RESET;

    foreach ($state as $domain => $s) {
        $remaining = max(0, $s['next'] - $now);
        $mins = intdiv($remaining, 60);
        $secs = $remaining % 60;
        $countdown = sprintf('%02d:%02d', $mins, $secs);
        $next_time = date('H:i', $s['next']);
        $line = $domain . ' @ ' . $next_time . ' (' . $countdown . ')';
        $pad = $w - strlen($line) - 2;
        $lines[] = CYAN . '│' . RESET . '  ' . GREEN . $line . RESET . str_repeat(' ', max(0, $pad)) . '  ' . CYAN . '│' . RESET;
    }

    $lines[] = CYAN . '╰' . str_repeat('─', $w) . '╯' . RESET;

    // Move cursor up and overwrite previous banner
    static $banner_height = 0;
    if ($banner_height > 0) {
        echo "\033[{$banner_height}A";
    }

    foreach ($lines as $line) {
        echo "\033[2K" . $line . "\n";
    }
    $banner_height = count($lines);
    flush();
}

function live_countdown(array &$state): void
{
    if (empty($state)) return;

    $w = 44;
    $banner_height = 0;

    while (true) {
        $now = time();
        $all_done = true;

        foreach ($state as $domain => &$s) {
            if ($s['next'] > $now) {
                $all_done = false;
            }
        }
        unset($s);

        if ($all_done) break;

        // Move cursor up to overwrite previous banner
        if ($banner_height > 0) {
            echo "\033[" . ($banner_height) . "A";
        }

        $lines = [];
        $lines[] = CYAN . '╭' . str_repeat('─', $w) . '╮' . RESET;
        $lines[] = CYAN . '│' . RESET . str_repeat(' ', 12) . 'NEXT CLAIMS' . str_repeat(' ', 21) . CYAN . '│' . RESET;
        $lines[] = CYAN . '├' . str_repeat('─', $w) . '┤' . RESET;

        foreach ($state as $domain => $s) {
            $remaining = max(0, $s['next'] - $now);
            $mins = intdiv($remaining, 60);
            $secs = $remaining % 60;
            $countdown = sprintf('%02d:%02d', $mins, $secs);
            $next_time = date('H:i', $s['next']);
            $line = $domain . ' @ ' . $next_time . ' (' . $countdown . ')';
            $pad = $w - strlen($line) - 2;
            $lines[] = CYAN . '│' . RESET . '  ' . GREEN . $line . RESET . str_repeat(' ', max(0, $pad)) . '  ' . CYAN . '│' . RESET;
        }

        $lines[] = CYAN . '╰' . str_repeat('─', $w) . '╯' . RESET;

        foreach ($lines as $line) {
            echo "\033[2K" . $line . "\n";
        }
        $banner_height = count($lines);
        flush();

        sleep(1);
    }
}

function first_time_setup(): void
{
    clear_screen();
    show_banner('PICK FAUCET CLAIMER');

    say(CYAN . '╭' . str_repeat('─', 44) . '╮' . RESET);
    say(CYAN . '│' . RESET . str_repeat(' ', 8) . 'FIRST TIME SETUP' . str_repeat(' ', 19) . CYAN . '│' . RESET);
    say(CYAN . '├' . str_repeat('─', 44) . '┤' . RESET);
    say(CYAN . '│' . RESET . '  Welcome! Let\'s set up your account.' . str_repeat(' ', 4) . CYAN . '│' . RESET);
    say(CYAN . '╰' . str_repeat('─', 44) . '╯' . RESET);
    say('');

    // Step 1: Ask for SkipCha API key
    say(YELLOW . '[Step 1] Enter your SkipCha API key' . RESET);
    say(GRAY . '  Get it from: https://skipcha.online' . RESET);
    $api_key = readline(CYAN . '  API Key: ' . RESET);

    if (empty($api_key)) {
        say(RED . '[-] API key is required!' . RESET);
        sleep(2);
        first_time_setup();
        return;
    }

    save_skipcha_key($api_key);
    say(GREEN . '[+] API key saved to apikey.txt' . RESET);
    say('');

    // Step 2: Show all available websites
    $all_sites = [
        'bnbpick.io', 'dogepick.io', 'litepick.io', 'polpick.io',
        'solpick.io', 'suipick.io', 'tonpick.game', 'tronpick.io', 'usdpick.io'
    ];

    $w = 44;
    say(CYAN . '╭' . str_repeat('─', $w) . '╮' . RESET);
    say(CYAN . '│' . RESET . str_repeat(' ', 10) . 'AVAILABLE WEBSITES' . str_repeat('(', 15) . CYAN . '│' . RESET);
    say(CYAN . '├' . str_repeat('─', $w) . '┤' . RESET);

    foreach ($all_sites as $i => $site) {
        $num = str_pad((string)($i + 1), 2, ' ', STR_PAD_LEFT);
        $line = '  ' . $num . '. ' . $site;
        $pad = $w - strlen($line) - 2;
        say(CYAN . '│' . RESET . $line . str_repeat(' ', max(0, $pad)) . '  ' . CYAN . '│' . RESET);
    }

    say(CYAN . '├' . str_repeat('─', $w) . '┤' . RESET);
    $back = '  0. Go back to main menu';
    $pad = $w - strlen($back) - 2;
    say(CYAN . '│' . RESET . YELLOW . $back . RESET . str_repeat(' ', max(0, $pad)) . '  ' . CYAN . '│' . RESET);
    say(CYAN . '╰' . str_repeat('─', $w) . '╯' . RESET);
    say('');

    // Step 3: Select website
    $choice = (int)readline(CYAN . 'Select website (1-' . count($all_sites) . '): ' . RESET);

    if ($choice === 0) return;
    if ($choice < 1 || $choice > count($all_sites)) {
        say(RED . '[-] Invalid selection' . RESET);
        sleep(1);
        first_time_setup();
        return;
    }

    $selected = $all_sites[$choice - 1];
    say(GREEN . "[+] Selected: {$selected}" . RESET);
    say('');

    // Step 4: Ask for credentials
    say(YELLOW . "[Step 3] Enter your credentials for {$selected}" . RESET);
    $email = readline(CYAN . '  Email/Username: ' . RESET);
    $password = readline(CYAN . '  Password: ' . RESET);

    if (empty($email) || empty($password)) {
        say(RED . '[-] Email and password are required!' . RESET);
        sleep(2);
        first_time_setup();
        return;
    }

    // Save credentials
    $config = load_config();
    $config['creds'][$selected] = [
        'email' => $email,
        'password' => $password
    ];
    save_config($config);

    say(GREEN . "[+] Credentials saved for {$selected}" . RESET);
    say('');

    // Step 5: Try to login
    say(YELLOW . '[Step 4] Testing login...' . RESET);
    $jar = sys_get_temp_dir() . '/pick_setup_' . preg_replace('/[^\w.-]/', '', $selected) . '.jar';
    @unlink($jar);

    $st = login_site($selected, $jar, [[$email, $password]], false);

    if (isset($st['ok']) && $st['ok']) {
        // Save session cookies
        $config = load_config();
        $config['cookies'][$selected] = @file_get_contents($jar) ?: '';
        save_config($config);

        show_claim_banner($selected, "Login successful!\nSession saved for faucet claims", true);
        say(GREEN . '[+] Setup complete! You can now claim faucets.' . RESET);
    } else {
        show_claim_banner($selected, "Login failed: " . ($st['error'] ?? 'unknown error'), false);
        say(YELLOW . '[!] Credentials saved anyway. You can retry later.' . RESET);
    }

    @unlink($jar);
    sleep(2);
}

function main(): void
{
    global $argv, $SKIPCHA_KEY;
    $args = array_slice($argv, 1);
    $verbose = in_array('-v', $args, true);
    $args = array_values(array_filter($args, fn($a) => $a !== '-v'));

    $command = $args[0] ?? '';
    $commands = ['set', 'creds', 'cookies', 'clear', 'del'];

    // Handle legacy commands
    if (in_array($command, $commands, true)) {
        array_shift($args);
        if ($command === 'set')  { cmd_set($args); return; }
        if ($command === 'creds')   { cmd_creds(); return; }
        if ($command === 'cookies') { cmd_cookies(); return; }
        if ($command === 'clear')   { cmd_clear($args); return; }
        if ($command === 'del')     { if (isset($args[0])) cmd_del(strtolower($args[0])); else say('usage: del <domain>'); return; }
    }

    // Load skipcha key
    load_skipcha_key();

    // Check if first time setup needed
    $has_key = !empty($SKIPCHA_KEY);
    $config = load_config();
    $has_creds = !empty($config['creds']) || !empty($txt = load_txt_credentials());

    if (!$has_key || !$has_creds) {
        first_time_setup();
    }

    // Main menu loop
    while (true) {
        show_main_menu();
        $choice = readline(CYAN . 'Select option (1-2): ' . RESET);

        switch ($choice) {
            case '1':
                claim_faucet_flow();
                break;
            case '2':
                add_account_flow();
                break;
            default:
                say(RED . '[-] Invalid option' . RESET);
                sleep(1);
                break;
        }
    }
}

if (PHP_SAPI === 'cli'
    && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === realpath(__FILE__)) {
    main();
}