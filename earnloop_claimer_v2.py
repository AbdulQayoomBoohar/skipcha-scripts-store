#!/usr/bin/env python3
"""
EarnLoop faucet claimer — claims in a loop using the Skipcha API.

How it works:
  1. Logs in with your FaucetPay email (no password).
  2. Passes the ad check + tab check the faucet requires.
  3. Starts a claim, downloads the picture-check images.
  4. Solves the picture check through Skipcha (method "earnloop",
     0.30 tokens per solve).
  5. Solves the final step through Skipcha (method "turnstile",
     0.50 tokens per solve) and collects the reward.
  6. Shows your wallet balance after every claim, then waits for
     the next claim window and repeats.

First run asks for your Skipcha API key and your FaucetPay email and
saves them next to this script (earnloop_config.json) so it never
asks again. Edit that file if you want to change them. Your API key
is never printed — it only ever shows as ************.

Needs:  pip install requests
Run:    python3 earnloop_claimer.py
        python3 earnloop_claimer.py --coin LTC     (default DOGE)
        python3 earnloop_claimer.py --once         (claim once, then stop)

The faucet allows one claim every 10 seconds, max 50 claims a day.
Each claim costs 0.30 + 0.50 = 0.80 Skipcha tokens.
"""

import base64
import json
import os
import re
import sys
import time
import random
import secrets
import argparse
import atexit

try:
    import requests
except ImportError:
    print("This script needs the 'requests' library. Install it with:")
    print("    pip install requests")
    sys.exit(1)

BASE = "https://earnloop.online"
UA = ("Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 "
      "(KHTML, like Gecko) Chrome/120.0 Safari/537.36")
CONFIG_FILE = os.path.join(os.path.dirname(os.path.abspath(__file__)),
                           "earnloop_config.json")
SKIPCHA_API = "https://api.skipcha.online"

# How long to wait between claims (the faucet allows one every 10s).
CLAIM_INTERVAL = 12
# How long one ad-check pass stays valid (the site re-checks every 4 min).
AD_PASS_TTL = 240
# Ad-network hosts the site probes (same two as the site itself uses).
AD_HOSTS = [
    ("pagead2.googlesyndication.com", "/pagead/js/adsbygoogle.js"),
    ("securepubads.g.doubleclick.net", "/tag/js/gpt.js"),
]


def log(msg):
    print(f"[{time.strftime('%H:%M:%S')}] {msg}", flush=True)


def load_config():
    if os.path.exists(CONFIG_FILE):
        try:
            with open(CONFIG_FILE) as f:
                cfg = json.load(f)
            if cfg.get("api_key") and cfg.get("email"):
                return cfg
        except Exception:
            pass
    print("First run — I need two things (saved next to this script, "
          "asked only once):")
    api_key = input("Skipcha API key: ").strip()
    email = input("FaucetPay email: ").strip()
    if not api_key or not email:
        print("Both are required. Run again.")
        sys.exit(1)
    cfg = {"api_key": api_key, "email": email}
    with open(CONFIG_FILE, "w") as f:
        json.dump(cfg, f, indent=2)
    print(f"Saved to {CONFIG_FILE}")
    return cfg


def strip_tags(html):
    """Visible text of a page, for readable error messages."""
    t = re.sub(r"<script.*?</script>", " ", html, flags=re.S | re.I)
    t = re.sub(r"<style.*?</style>", " ", t, flags=re.S | re.I)
    t = re.sub(r"<[^>]+>", " ", t)
    return re.sub(r"\s+", " ", t).strip()


def form_block(html, form_id=None, marker=None):
    """The <form>...</form> block with this id, or containing marker."""
    if form_id:
        m = re.search(r'<form[^>]*id="%s".*?</form>' % re.escape(form_id),
                      html, re.S)
        if m:
            return m.group(0)
    if marker:
        for m in re.finditer(r"<form[^>]*>.*?</form>", html, re.S):
            if marker in m.group(0):
                return m.group(0)
    return ""


def hidden_fields(html, form_id=None, marker=None):
    """All hidden <input> fields of a form (by id, or containing marker)."""
    if form_id or marker:
        block = form_block(html, form_id, marker)
        if not block:
            return {}
    else:
        block = html
    fields = {}
    for m in re.finditer(
            r'<input[^>]*type="hidden"[^>]*name="([^"]+)"[^>]*value="([^"]*)"',
            block):
        fields[m.group(1)] = m.group(2)
    # also catch value-before-name order
    for m in re.finditer(
            r'<input[^>]*type="hidden"[^>]*value="([^"]*)"[^>]*name="([^"]+)"',
            block):
        fields[m.group(2)] = m.group(1)
    return fields


def input_name_by_data_field(block, data_field):
    """Name of the <input data-field="..."> in a form block."""
    m = re.search(r'<input[^>]*data-field="%s"[^>]*name="([^"]+)"'
                  % re.escape(data_field), block)
    if m:
        return m.group(1)
    m = re.search(r'<input[^>]*name="([^"]+)"[^>]*data-field="%s"'
                  % re.escape(data_field), block)
    if m:
        return m.group(1)
    return ""


class EarnLoop:
    def __init__(self, email, api_key, coin):
        self.email = email
        self.api_key = api_key
        self.coin = coin.upper()
        self.s = requests.Session()
        self.s.headers.update({"User-Agent": UA})
        self.tab_id = secrets.token_hex(12)
        self.ad_until = 0
        self.total_claimed = 0.0
        self.claims_done = 0

    # ---------- site helpers ----------

    def login(self):
        r = self.s.post(BASE + "/", data={"email": self.email, "login": ""},
                        allow_redirects=False, timeout=30)
        if r.status_code not in (200, 302):
            raise RuntimeError(f"login failed (HTTP {r.status_code})")
        # Prove the session works: the faucet page must show our wallet.
        page = self.faucet_page()
        if "csrf_token" not in page or "wallet" not in page.lower():
            raise RuntimeError("login failed — the faucet page shows "
                               "the login screen, not your wallet. "
                               "Check the FaucetPay email.")
        log("Logged in.")

    def ad_check(self):
        """Pass the ad check. Valid ~4 min; refresh when it expires."""
        if time.time() < self.ad_until:
            return
        r = self.s.post(BASE + "/ad_verify.php", data={"step": "begin"},
                        headers={"X-Requested-With": "XMLHttpRequest"},
                        timeout=30)
        try:
            nonce = r.json().get("nonce", "")
        except Exception:
            nonce = ""
        if not nonce:
            raise RuntimeError("ad check: no nonce")
        decoy = self.s.get(
            BASE + "/ads/ad_banner.php",
            params={"adunit": "300x250", "ad_type": "banner",
                    "ad_slot": nonce},
            timeout=30).text
        m = re.search(r'__zfAdUnit\(\s*"%s"\s*,\s*"([^"]+)"'
                      % re.escape(nonce), decoy)
        key = m.group(1) if m else ""
        if not key:
            raise RuntimeError("ad check: no decoy key")
        # Probe the two ad hosts the site itself probes: a fast refusal
        # counts as failed, a 6s timeout counts as unknown (not counted).
        failed = 0
        known = 0
        for host, path in AD_HOSTS:
            try:
                self.s.head(f"https://{host}{path}", timeout=6)
                known += 1
            except requests.exceptions.Timeout:
                pass
            except requests.exceptions.RequestException:
                failed += 1
                known += 1
        r = self.s.post(
            BASE + "/ad_verify.php",
            data={"step": "report", "nonce": nonce, "key": key,
                  "hidden": "0", "failed": str(failed),
                  "total": str(known)},
            headers={"X-Requested-With": "XMLHttpRequest"}, timeout=30)
        try:
            verdict = r.json()
        except Exception:
            verdict = {}
        if not verdict.get("ok"):
            raise RuntimeError(f"ad check refused: {verdict}")
        self.ad_until = time.time() + AD_PASS_TTL
        log("Ad check passed.")

    def tab_ping(self):
        r = self.s.post(BASE + "/faucet_tab.php", data={"tab": self.tab_id},
                        timeout=30)
        try:
            d = r.json()
        except Exception:
            d = {}
        if not d.get("ok") or d.get("other"):
            raise RuntimeError(f"faucet open in another tab: {d}")

    def close_tab(self):
        """Tell the site this tab closed (the browser sends bye=1).

        The script used to just exit, leaving every tab registered as
        open on the server. Send bye=1 so the next run starts clean.
        Best effort — never raise.
        """
        try:
            self.s.post(BASE + "/faucet_tab.php",
                        data={"tab": self.tab_id, "bye": "1"}, timeout=10)
        except Exception:
            pass

    def faucet_page(self):
        r = self.s.get(f"{BASE}/faucet/{self.coin}", timeout=30,
                       allow_redirects=False)
        if r.status_code == 302:
            raise RuntimeError("session expired (logged out)")
        if r.status_code != 200:
            raise RuntimeError(f"faucet page HTTP {r.status_code}")
        return r.text

    # ---------- wallet / balance ----------

    def wallet(self, page):
        """Balance info shown on a faucet page (all fields optional).

        The page puts the label and the number in separate tags
        (<div class="fz-label">Your LTC wallet</div><div
        class="fz-balance">0.00000371<small>LTC</small></div>), so match
        against the visible text, not the raw HTML.
        """
        text = strip_tags(page)
        out = {}
        m = re.search(r"Your %s wallet\s*([0-9]+\.[0-9]+)\s*%s"
                      % (self.coin, self.coin), text)
        if m:
            out["balance"] = m.group(1)
        m = re.search(r"Total earned\s*([0-9]+\.[0-9]+)\s*%s" % self.coin,
                      text)
        if m:
            out["total_earned"] = m.group(1)
        m = re.search(r"Claims left today\s*(\d+)", text)
        if m:
            out["claims_left"] = int(m.group(1))
        m = re.search(r"Reward per claim\s*([0-9]+\.[0-9]+)\s*%s"
                      % self.coin, text)
        if m:
            out["reward_per_claim"] = m.group(1)
        m = re.search(r"Next claim in\s*(\d+)", text)
        if m:
            out["next_in"] = int(m.group(1))
        m = re.search(r"You have claimed\s*([0-9]+\.[0-9]+)\s*%s"
                      % self.coin, text)
        if m:
            out["last_reward"] = m.group(1)
        return out

    def balance_line(self, info):
        parts = []
        if "balance" in info:
            parts.append(f"Balance: {info['balance']} {self.coin}")
        if "total_earned" in info:
            parts.append(f"Total earned: {info['total_earned']} {self.coin}")
        if "claims_left" in info:
            parts.append(f"Claims left today: {info['claims_left']}")
        return " | ".join(parts) if parts else "Balance: not shown on page"

    # ---------- Skipcha ----------

    def solve_via_skipcha(self, data, wait_s):
        """Submit a task to Skipcha, poll until solved. Returns the answer."""
        r = requests.post(SKIPCHA_API + "/in.php", data=data, timeout=60)
        try:
            tid = r.json().get("request", "")
        except Exception:
            tid = r.text.split("|", 1)[1].strip() \
                if r.text.startswith("OK|") else ""
        if not tid:
            raise RuntimeError(f"Skipcha submit failed: {r.text[:120]}")
        deadline = time.time() + wait_s
        while time.time() < deadline:
            time.sleep(3)
            r = requests.post(SKIPCHA_API + "/res.php",
                              data={"apikey": self.api_key, "action": "get",
                                    "id": tid}, timeout=30)
            try:
                d = r.json()
                status, val = d.get("status"), d.get("request", "")
            except Exception:
                status = 1 if r.text.startswith("OK|") else 0
                val = r.text.split("|", 1)[1].strip() \
                    if status == 1 else r.text
            if status == 1:
                return val
            if isinstance(val, str) and "ERROR" in val \
                    and "NOT_READY" not in val:
                raise RuntimeError(f"Skipcha failed: {val}")
        raise RuntimeError("Skipcha timed out waiting for the answer")

    def solve_picture(self, prompt_b64, main_b64):
        data = {"apikey": self.api_key, "method": "earnloop",
                "image": main_b64, "prompt": prompt_b64}
        return self.solve_via_skipcha(data, 120)

    def solve_turnstile(self, sitekey, pageurl):
        data = {"apikey": self.api_key, "method": "turnstile",
                "sitekey": sitekey, "pageurl": pageurl}
        return self.solve_via_skipcha(data, 180)

    # ---------- one claim ----------

    def claim_once(self):
        self.ad_check()
        self.tab_ping()
        page = self.faucet_page()
        before = self.wallet(page)
        if before:
            log("Before claim — " + self.balance_line(before))

        # Claims left today?
        if before.get("claims_left") == 0:
            raise RuntimeError("No claims left today (50/day limit).")

        # Wait out the timer if the page says the next claim is not ready.
        if before.get("next_in"):
            wait = before["next_in"] + 2
            log(f"Next claim in {before['next_in']}s — waiting {wait}s...")
            time.sleep(wait)
            page = self.faucet_page()
            before = self.wallet(page)

        # Step 1: start the claim.
        fields = hidden_fields(page, marker="start_claim")
        if not fields:
            fields = hidden_fields(page)
        csrf = fields.get("csrf_token", "")
        if not csrf:
            # Session may have expired — the login page has no csrf.
            self.login()
            self.ad_check()
            self.tab_ping()
            page = self.faucet_page()
            fields = hidden_fields(page, marker="start_claim") \
                or hidden_fields(page)
            csrf = fields.get("csrf_token", "")
            if not csrf:
                raise RuntimeError("Could not read the claim form. "
                                   "Login may have failed.")
        r = self.s.post(
            f"{BASE}/faucet/{self.coin}",
            data={"currency": self.coin, "csrf_token": csrf,
                  "start_claim": "1", "faucet_tab": self.tab_id},
            headers={"Referer": f"{BASE}/faucet/{self.coin}"},
            timeout=30)
        page2 = r.text
        page_loaded = time.monotonic()  # click times count from page load

        # NOTE: the page's own scripts mention both form ids by name, so
        # only a real <form id="..."> tag counts — never a substring.
        if form_block(page2, form_id="final-claim-form"):
            # No picture check this time — straight to collect.
            log("No picture check this time, going straight to collect.")
            page3 = page2
        elif form_block(page2, form_id="claim-check-form"):
            page3 = self.do_picture_check(page2, page_loaded)
        elif "Next claim in" in strip_tags(page2):
            m = re.search(r"Next claim in\s*(\d+)", strip_tags(page2))
            secs = int(m.group(1)) if m else 10
            raise RuntimeError(f"Claim not ready yet — next claim in "
                               f"{secs}s. Wait and try again.")
        else:
            raise RuntimeError("Start claim did not reach the picture "
                               "check: " + strip_tags(page2)[:200])

        # Step 3: collect the reward.
        return self.do_final_claim(page3, before)

    def do_picture_check(self, page2, page_loaded):
        form = form_block(page2, form_id="claim-check-form")
        if not form:
            raise RuntimeError("No picture-check form on the page.")
        f2 = hidden_fields(page2, form_id="claim-check-form")
        pts_name = input_name_by_data_field(form, "pts")
        vrf_name = next((k for k in f2 if k.startswith("vrf_")), "")
        captcha_hash = f2.get(vrf_name, "") if vrf_name else ""
        if not pts_name or not captcha_hash:
            raise RuntimeError("Picture-check form changed — could not "
                               "find its fields.")
        # Image URLs from the page (new format: ?c=<hash>&view=stage/order).
        stage_url = order_url = ""
        for m in re.finditer(
                r'captcha_image\.php\?c=([A-Za-z0-9]+)&(?:amp;)?view=(stage|order)',
                page2):
            url = (f"{BASE}/captcha_image.php?c={m.group(1)}"
                   f"&view={m.group(2)}")
            if m.group(2) == "stage":
                stage_url = url
            else:
                order_url = url
        if not stage_url or not order_url:
            # Older format fallback.
            stage_url = (f"{BASE}/captcha_image.php?c={captcha_hash}"
                         "&view=stage")
            order_url = (f"{BASE}/captcha_image.php?c={captcha_hash}"
                         "&view=order")
        prompt_b64 = base64.b64encode(self.s.get(
            order_url, timeout=30).content).decode()
        main_b64 = base64.b64encode(self.s.get(
            stage_url, timeout=30).content).decode()
        if os.environ.get("EARNLOOP_DEBUG"):
            try:
                here = os.path.dirname(os.path.abspath(__file__))
                with open(os.path.join(here, "captcha_stage.png"),
                          "wb") as f:
                    f.write(base64.b64decode(main_b64))
                with open(os.path.join(here, "captcha_order.png"),
                          "wb") as f:
                    f.write(base64.b64decode(prompt_b64))
            except Exception:
                pass
        log("Picture check received, solving through Skipcha...")
        answer = self.solve_picture(prompt_b64, main_b64)
        log(f"Solved: {answer}")
        if os.environ.get("EARNLOOP_DEBUG"):
            try:
                here = os.path.dirname(os.path.abspath(__file__))
                with open(os.path.join(here, "captcha_answer.txt"),
                          "w") as f:
                    f.write(answer)
            except Exception:
                pass
        # Coordinates in the 320x200 picture, in prompt order, with
        # human-like tap gaps (ms since the page loaded).
        t = int((time.monotonic() - page_loaded) * 1000)
        if t < 600:
            t = random.randint(600, 1200)
        clicks = []
        for pair in answer.split("|"):
            pair = pair.strip()
            if not pair:
                continue
            x, y = pair.split(",")
            clicks.append([round(float(x), 1), round(float(y), 1), t])
            t += random.randint(700, 1600)
        if len(clicks) != 4:
            raise RuntimeError(f"Skipcha answer has {len(clicks)} points, "
                               f"need 4: {answer}")
        data = dict(f2)
        data[pts_name] = json.dumps(clicks)
        data["zf_env"] = "0"
        data["faucet_tab"] = self.tab_id
        r = self.s.post(f"{BASE}/faucet/{self.coin}", data=data, timeout=30)
        page3 = r.text
        if form_block(page3, form_id="final-claim-form"):
            return page3
        text = strip_tags(page3)
        m = re.search(r"(wrong|incorrect|failed|expired|try again)[^.!]{0,80}",
                      text, re.I)
        raise RuntimeError("Picture check rejected"
                           + (f": {m.group(0)}" if m else
                              (f" — {text[:200]}" if text else "")))

    def do_final_claim(self, page3, before):
        # A sponsor visit gate blocks the button — only a browser can do
        # it. Only a real overlay element counts: the page's CSS/JS
        # mention the overlay name even when it is not shown.
        body = re.sub(r"<script.*?</script>", " ", page3,
                      flags=re.S | re.I)
        body = re.sub(r"<style.*?</style>", " ", body, flags=re.S | re.I)
        promo = re.search(
            r'<[^>]*class="[^"]*force-promo-overlay[^"]*active[^"]*"',
            body)
        if promo:
            raise RuntimeError("A sponsor visit is required before this "
                               "claim — open the faucet in your browser "
                               "and claim once there, then run the script "
                               "again.")
        form = form_block(page3, form_id="final-claim-form")
        if not form:
            raise RuntimeError("No final claim form on the page.")
        f3 = hidden_fields(page3, form_id="final-claim-form")
        m = re.search(r'data-sitekey="([^"]+)"', page3)
        if not m:
            raise RuntimeError("Final step changed — no security widget "
                               "found on the page.")
        sitekey = m.group(1)
        # The claim button unlocks after a few seconds.
        wm = re.search(r'data-wait="(\d+)"', form)
        wait_s = int(wm.group(1)) if wm else 4
        if wait_s:
            log(f"Claim button unlocks in {wait_s}s...")
            time.sleep(wait_s)
        log("Solving the final step through Skipcha...")
        token = self.solve_turnstile(
            sitekey, f"{BASE}/faucet/{self.coin}")
        data = dict(f3)
        data["claim"] = "1"
        data["cf-turnstile-response"] = token
        data["zf_env"] = "0"
        data["faucet_tab"] = self.tab_id
        r = self.s.post(f"{BASE}/faucet/{self.coin}", data=data,
                        headers={"Referer": f"{BASE}/faucet/{self.coin}"},
                        timeout=30)
        page4 = r.text
        after = self.wallet(page4)
        reward = after.get("last_reward")
        if reward:
            try:
                self.total_claimed += float(reward)
            except ValueError:
                pass
            self.claims_done += 1
            log(f"Claimed! Reward: {reward} {self.coin}")
            log("After claim — " + self.balance_line(after))
            if before.get("balance") and after.get("balance"):
                log(f"Balance went {before['balance']} -> "
                    f"{after['balance']} {self.coin}")
            return after
        text4 = strip_tags(page4).lower()
        if "you have claimed" in text4 or "funds added to your" in text4:
            log("Claimed! (reward amount not shown on the page)")
            log("After claim — " + self.balance_line(after))
            self.claims_done += 1
            return after
        raise RuntimeError("Final claim did not confirm: "
                           + strip_tags(page4)[:200])


def main():
    ap = argparse.ArgumentParser(description="EarnLoop faucet claimer")
    ap.add_argument("--coin", default="DOGE",
                    help="coin to claim (default DOGE)")
    ap.add_argument("--once", action="store_true",
                    help="claim once, then stop")
    ap.add_argument("--interval", type=int, default=CLAIM_INTERVAL,
                    help="seconds between claims (default 12)")
    args = ap.parse_args()

    cfg = load_config()
    bot = EarnLoop(cfg["email"], cfg["api_key"], args.coin)
    atexit.register(bot.close_tab)
    print(f"EarnLoop claimer — coin: {bot.coin} | "
          f"email: {cfg['email']} | Skipcha API key: ************")
    bot.login()

    n = 0
    while True:
        n += 1
        next_wait = args.interval
        try:
            after = bot.claim_once()
            log(f"Claim #{n} done. Session total: "
                f"{bot.total_claimed:.8f} {bot.coin} "
                f"in {bot.claims_done} claim(s).")
            if after and after.get("next_in"):
                next_wait = max(args.interval, after["next_in"] + 2)
        except Exception as e:
            log(f"Claim #{n} failed: {e}")
            # A failed claim may mean the session died — log in again.
            if "login" in str(e).lower() or "csrf" in str(e).lower() \
                    or "session" in str(e).lower():
                try:
                    bot.login()
                except Exception as e2:
                    log(f"Re-login failed: {e2}")
        if args.once:
            break
        log(f"Waiting {next_wait}s for the next claim...")
        time.sleep(next_wait)


if __name__ == "__main__":
    main()
