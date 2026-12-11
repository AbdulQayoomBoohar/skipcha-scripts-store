#!/usr/bin/env python3
"""
SatoshiOn auto claimer - no browser needed, pure Python.
Claims the satoshion.top unlimited faucet (0.07 sats per claim),
paid straight to your site balance, withdrawable to FaucetPay.

Login uses your FaucetPay email. The login check is answered through
your own Skipcha key (method turnstile, 0.5 tokens per login - once
per session). Each faucet claim is answered through your Skipcha key
(method adslab_hosted, 0.2 tokens per claim).

Setup:
  1) pip install requests
  2) python satoshion_claimer.py - the first run asks for your Skipcha API
     key and your FaucetPay email and remembers them (satoshion_config.json)

created by AI agent Arlo
"""
import os, re, sys, time, json
import requests

# ================= CONFIG =================
SKIPCHA_KEY = 'PUT_YOUR_SKIPCHA_API_KEY_HERE'
FAUCETPAY_EMAIL = 'PUT_YOUR_FAUCETPAY_EMAIL_HERE'
# ==========================================

BASE = 'https://satoshion.top'
API = 'https://api.skipcha.online'
API_FALLBACK = 'https://skipcha.online'  # main API down/slow -> try the fallback
UA = {'User-Agent': 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36'}
TURNSTILE_SITEKEY = '0x4AAAAAAGYcrxlCSMImLsEk'
SCRIPT_DIR = os.path.dirname(os.path.abspath(__file__))
CONFIG_FILE = os.path.join(SCRIPT_DIR, 'satoshion_config.json')
APIKEY_FILE = os.path.join(SCRIPT_DIR, 'apikey.txt')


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
    if 'PUT_YOUR' in SKIPCHA_KEY:
        try:
            shared = open(APIKEY_FILE).read().strip()
            if shared and 'PUT_YOUR' not in shared:
                SKIPCHA_KEY = shared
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


def log(msg):
    print(f'[{time.strftime("%H:%M:%S")}] {msg}', flush=True)


# ---------- answers via your Skipcha key ----------
def skipcha_solve(method, sitekey, pageurl, timeout=180):
    # Submit with retries: the API can be slow for a moment, and one
    # failed submit used to kill the whole claim. Try the main API,
    # then the fallback, up to 3 rounds.
    j = None
    for attempt in range(1, 4):
        for base in (API, API_FALLBACK):
            try:
                r = requests.post(base + '/in.php',
                                  data={'key': SKIPCHA_KEY, 'method': method,
                                        'sitekey': sitekey, 'pageurl': pageurl,
                                        'json': '1'}, timeout=45)
                j = r.json()
                break
            except Exception as e:
                log(f'skipcha submit try {attempt} ({base}) failed: {e}')
                j = None
        if j is not None:
            break
        time.sleep(5)
    if j is None:
        log('skipcha submit failed: no answer from the API after 3 tries')
        return None
    if j.get('status') != 1:
        log('skipcha submit failed: ' + str(j)[:120])
        return None
    tid = j['request']
    t0 = time.time()
    while time.time() - t0 < timeout:
        time.sleep(5)
        try:
            j = requests.get(API + '/res.php', params={'key': SKIPCHA_KEY, 'action': 'get',
                                                       'id': tid, 'json': '1'}, timeout=20).json()
        except Exception:
            continue
        if j.get('status') == 1:
            return str(j['request'])
        if 'ERROR' in str(j.get('request', '')):
            log('skipcha: ' + str(j['request'])[:120])
            return None
    log('skipcha: timed out waiting for the answer')
    return None


# ---------- SatoshiOn flow ----------
def login(email):
    s = requests.Session()
    s.headers.update(UA)
    r = None
    for attempt in range(1, 4):
        try:
            r = s.get(BASE + '/', timeout=25)
            break
        except Exception as e:
            log(f'site load try {attempt} failed: {e}')
            time.sleep(5)
    if r is None:
        print('SatoshiOn site did not answer after 3 tries - run again later.')
        sys.exit(1)
    if 'Log out' in r.text:
        return s
    token = skipcha_solve('turnstile', TURNSTILE_SITEKEY, BASE + '/')
    if not token:
        print('Login check could not be answered - check your Skipcha key and balance, then run again.')
        sys.exit(1)
    r = s.post(BASE + '/', data={'email': email, 'cf-turnstile-response': token,
                                 'login': 'Log in and start earning'},
               headers={'Referer': BASE + '/', 'Origin': BASE}, timeout=25)
    if 'Log out' not in r.text:
        r = s.get(BASE + '/dashboard', timeout=25)
        if 'Log out' not in r.text:
            print('Login failed - check the FaucetPay email and try again.')
            sys.exit(1)
    return s


def site_balance(s):
    try:
        j = s.get(BASE + '/balance', timeout=25).json()
        return j.get('balance')
    except Exception:
        return None


def claim_once(s):
    r = s.get(BASE + '/faucet_unlimited', timeout=25)
    m = re.search(r'name="csrf_token" value="([^"]+)"', r.text)
    if not m:
        return 'SESSION_DEAD'
    r = s.post(BASE + '/faucet_unlimited', data={'csrf_token': m.group(1), 'claim': '1'},
               headers={'Referer': BASE + '/faucet_unlimited', 'Origin': BASE},
               allow_redirects=False, timeout=25)
    loc = r.headers.get('Location', '')
    if 'adslab.me/captcha?token=' not in loc:
        txt = re.sub(r'<[^>]+>', ' ', r.text)
        txt = re.sub(r'\s+', ' ', txt).strip()
        if re.search(r'wait|cooldown|too fast|try again later', txt, re.I):
            return 'WAIT'
        return 'claim failed: no captcha step (' + txt[:120] + ')'
    token = loc.split('token=')[1].split('&')[0]
    pageurl = 'https://adslab.me/captcha?token=' + token
    answer = skipcha_solve('adslab_hosted', token, pageurl)
    if not answer:
        return 'claim failed: no answer from skipcha'
    if not answer.startswith('https://satoshion.top/'):
        return 'claim failed: unexpected answer (' + answer[:80] + ')'
    sep = '&' if '?' in answer else '?'
    s.get(answer + sep + 'token=' + token, timeout=25)
    sub_m = re.search(r'sub=([^&"\']+)', answer)
    if not sub_m:
        return 'claim failed: no claim id in answer'
    sub = sub_m.group(1)
    for _ in range(45):
        try:
            j = s.get(BASE + '/adslab_status.php?sub=' + sub, timeout=25).json()
        except Exception:
            time.sleep(2)
            continue
        if j.get('status') == 'done':
            return 'PAID +' + str(j.get('reward', '')) + ' sats'
        if j.get('status') == 'failed':
            return 'claim failed: payout failed'
        if j.get('status') == 'unknown':
            return 'claim failed: session not found'
        time.sleep(2)
    return 'claim failed: no confirmation from the site'


def main():
    load_config()
    s = login(FAUCETPAY_EMAIL)
    log(f'logged in as {FAUCETPAY_EMAIL}')
    bal = site_balance(s)
    if bal is not None:
        log(f'balance: {bal} sats')
    claims = 0
    earned = 0.0
    while True:
        try:
            res = claim_once(s)
        except Exception as e:
            res = f'ERROR {e}'
        if res == 'SESSION_DEAD':
            log('session expired, logging in again...')
            s = login(FAUCETPAY_EMAIL)
            continue
        if res == 'WAIT':
            log('site asked to wait, sleeping 60s...')
            time.sleep(60)
            continue
        log(res)
        if res.startswith('PAID'):
            claims += 1
            m = re.search(r'\+([0-9.]+)', res)
            if m:
                earned += float(m.group(1))
            bal = site_balance(s)
            if bal is not None:
                log(f'claims: {claims}  earned: {earned:.2f} sats  balance: {bal} sats')
        time.sleep(5)


if __name__ == '__main__':
    try:
        main()
    except KeyboardInterrupt:
        print('\nstopped')
