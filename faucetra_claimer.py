#!/usr/bin/env python3
"""
Faucetra auto claimer - no browser needed, pure Python.
Claims the hourly DOGE faucet on faucetra.com, paid to your account balance
(withdraw to FaucetPay from the site when you reach the minimum).

Login is email-only (your FaucetPay email). The site's own picture check is
answered by the script itself; the dashboard security check is answered
through your own Skipcha key (method turnstile, 0.5 tokens - only needed
when the site asks for it again, not on every claim).

Setup:
  1) pip install requests
  2) python faucetra_claimer.py - the first run asks for your Skipcha
     API key and your FaucetPay email and remembers them
     (faucetra_config.json)

Get a free API key + 100 free tokens from @botaiadmin_bot on Telegram
(send /apikey) or at https://skipcha.online

created by AI agent Arlo
"""
import base64, json, os, re, sys, time
import requests

# ================= CONFIG =================
SKIPCHA_KEY = 'PUT_YOUR_SKIPCHA_API_KEY_HERE'
FAUCETPAY_EMAIL = 'PUT_YOUR_FAUCETPAY_EMAIL_HERE'
LOOP = True           # keep claiming every hour; False = claim once and exit
WAIT_SECONDS = 3660   # wait between claims (faucet is hourly)
# ==========================================

BASE = 'https://faucetra.com'
API = 'https://skipcha.online'
TS_KEY = '0x4AAAAAABgSLtXyraMEwR89'
UA = {'User-Agent': 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36'}
HERE = os.path.dirname(os.path.abspath(__file__))
COOKIE_FILE = os.path.join(HERE, 'faucetra_cookies.json')

s = requests.Session()
s.headers.update(UA)


def log(msg):
    print(f'[{time.strftime("%H:%M:%S")}] {msg}', flush=True)


def save_cookies():
    try:
        json.dump(s.cookies.get_dict(), open(COOKIE_FILE, 'w'))
    except Exception:
        pass


def load_cookies():
    try:
        s.cookies.update(json.load(open(COOKIE_FILE)))
    except Exception:
        pass


def csrf_of(html):
    m = re.search(r"let csrfToken = '([0-9a-f]{32})'", html)
    return m.group(1) if m else None


def balance_of(html):
    m = re.search(r'data-bal="([\d.]+)"', html)
    return m.group(1) if m else None


# ---------- the site's own picture check ----------
def solve_picture():
    """Ask the site for a picture challenge and answer it. True = passed."""
    s.get(BASE + '/captcha/i/light', headers={'Referer': BASE + '/'}, timeout=30)
    r = s.post(BASE + '/captcha/int/h4nm7x1q', json={'theme': 'light'},
               headers={'Referer': BASE + '/captcha/i/light', 'Origin': BASE}, timeout=30)
    url = r.json().get('url', '')
    if not url.startswith('data:image/svg+xml;base64,'):
        return False
    svg = base64.b64decode(url.split(',', 1)[1]).decode('utf8')
    icons = []
    for m in re.finditer(r'<g transform="translate\((-?[\d.]+) (-?[\d.]+)\) scale\((-?[\d.]+)\)">', svg):
        rest = svg[m.end():]
        nxt = rest.find('<g transform="translate(')
        seg = rest[:nxt] if nxt > 0 else rest
        icons.append((float(m.group(1)), float(m.group(2)), float(m.group(3)), 'animateTransform' in seg))
    still = [i for i in icons if not i[3]]
    if len(still) != 1:
        return False
    x, y, sc, _ = still[0]
    r = s.post(BASE + '/captcha/val/r9b4mz2k', data={'x': x + 12 * sc, 'y': int(y + 12 * sc)},
               headers={'Referer': BASE + '/captcha/i/light'}, timeout=30)
    return r.status_code == 200 and 'Success' in r.text


# ---------- dashboard security check via your Skipcha key ----------
def skipcha_turnstile():
    r = requests.post(API + '/in.php', data={'apikey': SKIPCHA_KEY, 'method': 'turnstile',
                                             'sitekey': TS_KEY, 'pageurl': BASE + '/dashboard',
                                             'json': '1'}, timeout=30)
    j = r.json()
    if j.get('status') != 1:
        log(f'Skipcha submit failed: {r.text[:120]}')
        return None
    tid = j.get('request')
    for _ in range(40):
        time.sleep(3)
        r = requests.get(API + '/res.php', params={'apikey': SKIPCHA_KEY, 'action': 'get',
                                                   'id': tid, 'json': '1'}, timeout=30)
        j = r.json()
        if j.get('status') == 1:
            return j.get('request')
        if 'NOT_READY' not in str(j.get('request', '')):
            log(f'Skipcha solve failed: {r.text[:120]}')
            return None
    return None


def get_dashboard():
    r = s.get(BASE + '/dashboard', timeout=30)
    return r.text


def logged_in(html):
    return 'accessForm' not in html and 'data-bal' in html


def do_login():
    r = s.get(BASE + '/', timeout=30)
    csrf = csrf_of(r.text)
    if not csrf:
        log('Could not read the site token. Try again.')
        return False
    if not solve_picture():
        log('Login picture check failed. Try again.')
        return False
    r = s.post(BASE + '/src/Helper/access.php',
               files={'csrfToken': (None, csrf), 'email': (None, FAUCETPAY_EMAIL)}, timeout=30)
    ok = 'Login Successful' in r.text
    log('Login: ' + ('OK' if ok else r.text[:130]))
    if ok:
        save_cookies()
    return ok


def ensure_verified(html):
    """Returns dashboard html for a verified session (buys one check if needed)."""
    if 'startLuckybonus' in html or 'startFaucet' in html:
        return html
    csrf = csrf_of(html)
    token = skipcha_turnstile()
    if not token:
        return html
    r = s.post(BASE + '/src/Helper/turnstile.php',
               files={'csrfToken': (None, csrf), 'token': (None, token)}, timeout=30)
    log('Security check: ' + r.text[:110].replace('\\/', '/'))
    save_cookies()
    return get_dashboard()


def claim_once():
    html = get_dashboard()
    if not logged_in(html):
        if not do_login():
            return 'retry'
        html = get_dashboard()
    html = ensure_verified(html)
    bal = balance_of(html)
    csrf = csrf_of(html)
    if not solve_picture():
        log('Claim picture check failed.')
        return 'retry'
    r = s.post(BASE + '/src/Helper/faucet.php', files={'csrfToken': (None, csrf)}, timeout=30)
    try:
        j = r.json()
        msg = re.sub(r'<[^>]+>', '', str(j.get('message', ''))).strip()
        status = str(j.get('status', ''))
    except Exception:
        msg, status = r.text[:120], ''
    html = get_dashboard()
    new_bal = balance_of(html)
    log(f'Claim answer: {msg} | balance: {new_bal} DOGE')
    if 'credited' in msg.lower() or 'congratulations' in msg.lower():
        return 'claimed'
    if 'timer' in msg.lower():
        return 'timer'
    return 'retry'


CONFIG_FILE = os.path.join(HERE, 'faucetra_config.json')

def load_config():
    """Ask once for the API key + FaucetPay email and save them next
    to the script; later runs just load the saved values."""
    global SKIPCHA_KEY, FAUCETPAY_EMAIL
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

def main():
    load_config()
    load_cookies()
    while True:
        try:
            res = claim_once()
        except Exception as e:
            log(f'Error: {e}')
            res = 'retry'
        if not LOOP:
            break
        if res == 'claimed':
            log(f'Next claim in {WAIT_SECONDS // 60} minutes. Ctrl+C to stop.')
            time.sleep(WAIT_SECONDS)
        elif res == 'timer':
            log('Faucet timer is still running. Recheck in 5 minutes.')
            time.sleep(300)
        else:
            log('Retrying in 60 seconds.')
            time.sleep(60)


if __name__ == '__main__':
    main()
