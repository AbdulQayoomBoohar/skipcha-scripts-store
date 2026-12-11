#!/usr/bin/env python3
"""
PlayNXC auto claimer - no browser needed, pure Python.
Claims the playnxc.com faucet for all 9 coins, paid straight to FaucetPay.
The site's puzzle check is answered through your own Skipcha key
(method playnxc, 0.2 tokens per answer).

Setup:
  1) pip install requests
  2) python playnxc_claimer.py - the first run asks for your Skipcha API
     key and your FaucetPay email and remembers them (playnxc_config.json)

created by AI agent Arlo
"""
import os, re, sys, time, json
import requests

# ================= CONFIG =================
SKIPCHA_KEY = 'PUT_YOUR_SKIPCHA_API_KEY_HERE'
FAUCETPAY_EMAIL = 'PUT_YOUR_FAUCETPAY_EMAIL_HERE'
COINS = ['usdt', 'bnb', 'doge', 'eth', 'ltc', 'pepe', 'sol', 'trx', 'xrp']
# ==========================================

CONFIG_FILE = os.path.join(os.path.dirname(os.path.abspath(__file__)), 'playnxc_config.json')


def load_config():
    """Use the values filled in above; if they are still the placeholders,
    load the saved ones, or ask once and save them next to the script."""
    global SKIPCHA_KEY, FAUCETPAY_EMAIL
    if 'PUT_YOUR' not in SKIPCHA_KEY and 'PUT_YOUR' not in FAUCETPAY_EMAIL:
        return
    try:
        saved = json.load(open(CONFIG_FILE))
        if 'PUT_YOUR' in SKIPCHA_KEY and saved.get('skipcha_key'):
            SKIPCHA_KEY = saved['skipcha_key']
        if 'PUT_YOUR' in FAUCETPAY_EMAIL and saved.get('faucetpay_email'):
            FAUCETPAY_EMAIL = saved['faucetpay_email']
    except Exception:
        pass
    asked = False
    try:
        if 'PUT_YOUR' in SKIPCHA_KEY:
            SKIPCHA_KEY = input('Enter your Skipcha API key: ').strip()
            asked = True
        if 'PUT_YOUR' in FAUCETPAY_EMAIL:
            FAUCETPAY_EMAIL = input('Enter your FaucetPay email: ').strip()
            asked = True
    except EOFError:
        print('The script needs your Skipcha API key and FaucetPay email - run it in a terminal and type them in.')
        sys.exit(1)
    if not SKIPCHA_KEY or not FAUCETPAY_EMAIL or 'PUT_YOUR' in SKIPCHA_KEY or 'PUT_YOUR' in FAUCETPAY_EMAIL:
        print('Both the Skipcha API key and the FaucetPay email are needed. Run the script again and type them in.')
        sys.exit(1)
    if asked:
        try:
            json.dump({'skipcha_key': SKIPCHA_KEY, 'faucetpay_email': FAUCETPAY_EMAIL}, open(CONFIG_FILE, 'w'))
            print('Saved - you will not be asked again.')
        except Exception:
            pass

BASE = 'https://playnxc.com'
API = 'https://skipcha.online'
UA = {'User-Agent': 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36'}


def log(msg):
    print(f'[{time.strftime("%H:%M:%S")}] {msg}', flush=True)


# ---------- puzzle answers via your Skipcha key ----------
def skipcha_pick(prompt, images):
    r = requests.post(API + '/in.php', data={'key': SKIPCHA_KEY, 'method': 'playnxc',
                                             'prompt': prompt, 'options': '|'.join(images), 'json': '1'}, timeout=30)
    j = r.json()
    if j.get('status') != 1:
        log('skipcha submit failed: ' + str(j)[:120])
        return []
    tid = j['request']
    for _ in range(40):
        time.sleep(3)
        j = requests.get(API + '/res.php', params={'key': SKIPCHA_KEY, 'action': 'get', 'id': tid, 'json': '1'}, timeout=20).json()
        if j.get('status') == 1:
            return [int(x) for x in str(j['request']).split(',') if x.strip() != '']
        if 'ERROR' in str(j.get('request', '')):
            log('skipcha: ' + str(j['request']))
            return []
    return []


# ---------- the site's check, passed over plain HTTP ----------
def _hash(s, seed, mult):
    h = seed
    for ch in s:
        h = ((h ^ ord(ch)) * mult) & 0xFFFFFFFF
    return format(h, '08x')


def _parse_page(html, page_url=''):
    csrf_m = re.search(r'var CSRF = "([0-9a-f]+)"', html)
    base_m = re.search(r'var BASE = "([^"]+)"', html)
    m = re.search(r'\[\[\d+,\d+,\d+\](?:,\[\d+,\d+,\d+\]){15}\]', html)
    if not csrf_m or not m:
        raise ValueError('check page format not recognised')
    triples = [[int(x) for x in t.split(',')] for t in re.findall(r'\[(\d+,\d+,\d+)\]', m.group(0))]
    chars = [''] * 16
    for idx, a, b in triples:
        chars[idx] = chr(a ^ b)
    window = html[max(0, m.start() - 2600):m.end() + 2600]
    pairs = [(int(a) ^ int(b)) & 0xFFFFFFFF for a, b in re.findall(r'\(\((\d+)\^(\d+)\)>>>0\)', window)]
    hn = re.search(r'var HOLD_NONCE = "([0-9a-f]+)"', html) or re.search(r'\bNONCE = "([0-9a-f]+)"', html)
    sub_m = re.search(r'var SUB = "([0-9a-f]+)"', html)
    sub = sub_m.group(1) if sub_m else None
    if not sub and page_url:
        q = re.search(r'[?&](?:sub_id|c)=([a-f0-9]+)', page_url)
        sub = q.group(1) if q else None
    return {'csrf': csrf_m.group(1), 'base': base_m.group(1) if base_m else None,
            'endpoint': (base_m.group(1) + 'api/captcha') if base_m else None,
            'secret': ''.join(chars), 'mult': pairs[0], 'seed1': pairs[1], 'seed2': pairs[2],
            'hold_nonce': hn.group(1) if hn else None, 'sub': sub}


def _pack(pg, nonce, flags):
    s = pg['secret'] + '|' + nonce + '|' + str(flags)
    return _hash(s, pg['seed1'], pg['mult']) + _hash(s, pg['seed2'], pg['mult'])


def _post_json(s, path, pg, body):
    body = dict(body)
    body['c'] = pg['sub']
    r = s.post(BASE + path, json=body,
               headers={'X-CSRF-Token': pg['csrf'], 'Accept': 'application/json'}, timeout=25)
    return r.json()


def _pass_check_new(s, pg):
    """Current site format: /captcha?c= page, JSON posts to
    /api/captcha/hold|challenge|verify, one tile pick per verify."""
    from urllib.parse import urljoin
    sub = pg['sub']
    time.sleep(3.4)
    j = _post_json(s, '/api/captcha/hold', pg, {'sig': _pack(pg, pg['hold_nonce'], 1)})
    if not j.get('success'):
        if (j.get('errors') or {}).get('locked'):
            return 'check locked by the site'
        return f"hold rejected: {str(j)[:150]}"
    step2 = (j.get('data') or {}).get('next_url') or f'/captcha?c={sub}&step=2'
    step2_url = urljoin(BASE, step2)
    solved_next = None
    for attempt in range(4):
        r = s.get(step2_url, timeout=25)
        pg2 = _parse_page(r.text, step2_url)
        if not pg2.get('sub'):
            pg2['sub'] = sub
        time.sleep(2)
        j = _post_json(s, '/api/captcha/challenge', pg2, {})
        if not j.get('success'):
            if (j.get('errors') or {}).get('locked'):
                return 'check locked by the site'
            return f"challenge failed: {str(j)[:150]}"
        ch = (j.get('data') or {}).get('challenge') or {}
        tiles = ch.get('tiles') or []
        if not tiles:
            return 'challenge empty'
        idxs = skipcha_pick(ch.get('prompt', ''), [t.get('image', '') for t in tiles])
        if not idxs:
            return 'no answer from skipcha'
        ix = idxs[0]
        if ix >= len(tiles):
            return 'answer out of range'
        j = _post_json(s, '/api/captcha/verify', pg2,
                       {'order': tiles[ix]['id'], 'sig': _pack(pg2, ch.get('k', ''), 2)})
        if j.get('success'):
            solved_next = (j.get('data') or {}).get('next_url') or f'/captcha?c={sub}&step=3'
            break
        errs = j.get('errors') or {}
        if errs.get('locked'):
            return 'check locked by the site'
        if errs.get('hcaptcha'):
            return 'check escalated: hcaptcha asked'
        if any(k in json.dumps(j) for k in ('turnstile', 'vpn')):
            return f'check escalated: {str(j)[:150]}'
        # wrong pick - the site serves a fresh puzzle on the next try
    if not solved_next:
        return 'verify failed after retries'
    r = s.get(urljoin(BASE, solved_next), timeout=25)
    time.sleep(5.5)
    m = re.search(r'data-go="([^"]+)"', r.text) or re.search(r'href="([^"]*(?:captcha-return|status=success|dashboard)[^"]*)"', r.text)
    if not m:
        return 'step3: return link not found'
    s.get(urljoin(BASE, m.group(1).replace('&amp;', '&')), timeout=25)
    return 'RETURNED'


def pass_check(s, solve_url):
    from urllib.parse import urljoin
    solve_url = urljoin(BASE, solve_url)
    r = s.get(solve_url, timeout=25)
    pg = _parse_page(r.text, solve_url)
    if pg.get('sub') and not pg.get('base'):
        return _pass_check_new(s, pg)
    # ---- old page format: var BASE + form posts to one endpoint ----
    time.sleep(3.4)
    r = s.post(pg['endpoint'], data={'action': 'hold', 'antibot_sig': _pack(pg, pg['hold_nonce'], 1),
                                     'csrf_token': pg['csrf']}, timeout=25)
    j = r.json()
    if not j.get('success'):
        return f"hold rejected: {str(j)[:150]}"
    nxt = (j.get('data') or {}).get('next_url') or (pg['base'] + 'captcha?step=2')
    r = s.get(urljoin(pg['base'], nxt), timeout=25)
    pg2 = _parse_page(r.text)
    solved_next = None
    for attempt in range(4):
        r = s.post(pg2['endpoint'], data={'action': 'challenge', 'csrf_token': pg2['csrf']}, timeout=25)
        j = r.json()
        if not j.get('success'):
            return f"challenge failed: {str(j)[:150]}"
        ch = (j.get('data') or {}).get('challenge') or {}
        tiles = ch.get('tiles') or []
        if not tiles:
            return 'challenge empty'
        idxs = skipcha_pick(ch.get('prompt', ''), [t.get('image', '') for t in tiles])
        if not idxs:
            return 'no answer from skipcha'
        now_ms = int(time.time() * 1000)
        form = [('action', 'verify'), ('csrf_token', pg2['csrf'])]
        for n, ix in enumerate(idxs):
            form.append(('antibot_order[]', tiles[ix]['id']))
            form.append(('antibot_click_ms[]', str(now_ms + n * 700)))
        form.append(('antibot_sig', _pack(pg2, ch.get('k', ''), 3)))
        r = s.post(pg2['endpoint'], data=form, timeout=25)
        j = r.json()
        if j.get('success'):
            solved_next = (j.get('data') or {}).get('next_url') or (pg2['base'] + 'captcha?step=3')
            break
        err = json.dumps(j)
        if any(k in err for k in ('turnstile', 'hcaptcha', 'locked', 'vpn')):
            return f'check escalated: {err[:150]}'
    if not solved_next:
        return 'verify failed after retries'
    r = s.get(urljoin(pg2['base'], solved_next), timeout=25)
    time.sleep(4)
    m = re.search(r'data-go="([^"]+)"', r.text) or re.search(r'href="([^"]*(?:dashboard|status=success)[^"]*)"', r.text)
    if not m:
        return 'step3: return link not found'
    s.get(urljoin(pg2['base'], m.group(1).replace('&amp;', '&')), timeout=25)
    return 'RETURNED'


# ---------- PlayNXC flow ----------
def login(email):
    s = requests.Session(); s.headers.update(UA)
    r = s.get(BASE + '/login', timeout=25)
    csrf = re.search(r'name="csrf_token" value="([^"]+)"', r.text).group(1)
    s.post(BASE + '/auth/faucetpay', data={'csrf_token': csrf, 'faucetpay_email': email}, timeout=25)
    return s


def dx_csrf(s):
    r = s.get(BASE + '/dashboard', timeout=25)
    m = re.search(r'"csrf"\s*:\s*"([a-f0-9]{32,})"', r.text) or \
        re.search(r'DX\s*=\s*\{[^}]*csrf:\s*"([^"]+)"', r.text)
    return m.group(1) if m else None


def claim_coin(s, coin):
    r = s.get(BASE + '/faucet?coin=' + coin, timeout=25)
    vc = re.search(r"NXC_VERIFY = \{ endpoint: '[^']+', csrf: \"([^\"]+)\"", r.text)
    if not vc:
        return 'no verify csrf on faucet page'
    vc = vc.group(1)
    r = s.post(BASE + '/api/verify', data={'action': 'challenge', 'surface': 'faucet', 'csrf_token': vc}, timeout=25)
    j = r.json()
    data = j.get('data') or {}
    pass_url = None
    if data.get('passed') or data.get('check') == 'off':
        pass_url = None
    elif data.get('redirect'):
        r = s.post(BASE + '/api/verify', data={'action': 'start', 'surface': 'faucet',
                                               'return': BASE + '/dashboard?fc=' + coin, 'csrf_token': vc}, timeout=25)
        j = r.json()
        pass_url = (j.get('data') or {}).get('url')
        if not pass_url:
            return f"start failed: {j.get('message')}"
    else:
        return f"unexpected check type: {data.get('check')}"
    if pass_url:
        st = pass_check(s, pass_url)
        if 'RETURNED' not in st:
            return f'check stopped: {st}'
    csrf = dx_csrf(s)
    if not csrf:
        return 'no DX csrf'
    r = s.post(BASE + '/api/faucet', data={'action': 'claim', 'coin': coin, 'popup': 1, 'csrf_token': csrf}, timeout=25)
    try:
        j = r.json()
    except Exception:
        return f'claim non-json: {r.status_code} {r.text[:120]}'
    if j.get('success'):
        d = j.get('data') or {}
        amt = d.get('amount') or d.get('reward') or d.get('paid') or ''
        left = d.get('left')
        msg = 'PAID'
        if amt: msg += f' {amt}'
        if left is not None: msg += f' (left {left})'
        return msg
    errs = j.get('errors') or {}
    if errs.get('reason') == 'cooldown':
        return 'PAID (auto-claimed after the check)'
    return f"claim failed: {j.get('message')} {json.dumps(errs)[:120]}"


def main():
    load_config()
    s = login(FAUCETPAY_EMAIL)
    log(f'logged in as {FAUCETPAY_EMAIL}')
    for coin in COINS:
        try:
            res = claim_coin(s, coin)
        except Exception as e:
            res = f'ERROR {e}'
        log(f'{coin}: {res}')
        time.sleep(3)
    log('done')


if __name__ == '__main__':
    main()
