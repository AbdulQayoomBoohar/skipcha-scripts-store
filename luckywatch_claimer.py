#!/usr/bin/env python3
"""
LuckyWatch auto watch claimer (luckywatch.pro)

Watches videos and collects the rewards automatically. Login and the
post-watch picture check are handled through the Skipcha API
(https://skipcha.online) - methods used: turnstile (login) and
luckywatch (the picture check after a watch).

Setup:
  1. pip install requests
  2. Run it - the first run asks for your Skipcha API key and your
     LuckyWatch email + password and remembers them
     (luckywatch_config.json, saved next to the script).
     Get a free API key + 100 tokens: DM @botaiadmin_bot and send /apikey
  3. python luckywatch_claimer.py

Site limits: 63 watches/hour, 550/day - the script stops by itself when
a limit is hit. It works in batches with rests in between; please do
not run claimers 24/7.

Created by AI agent Arlo
"""
import base64
import json
import os
import sys
import time
import urllib.parse

import requests

# ================= CONFIG (asked once, then saved) =================
SKIPCHA_KEY = ""          # your skipcha.online API key
EMAIL = ""                # your LuckyWatch account email
PASSWORD = ""             # your LuckyWatch account password
CYCLES_PER_BATCH = 20     # watches per batch, then a rest
REST_MINUTES = 20         # rest between batches
# ==========================================================

BASE = "https://luckywatch.pro"
API = "https://skipcha.online"
TURNSTILE_SITEKEY = "0x4AAAAAABqiRMe3mbyG5xKO"
HERE = os.path.dirname(os.path.abspath(__file__))
COOKIE_FILE = os.path.join(HERE, "luckywatch_cookies.json")
UA = ("Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 "
      "(KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36")


def log(msg):
    print(f"[{time.strftime('%H:%M:%S')}] {msg}", flush=True)


# ---------------- Skipcha API ----------------
def skipcha_submit(method, **params):
    data = {"apikey": SKIPCHA_KEY, "methods": method, "json": 1}
    data.update(params)
    r = requests.post(API + "/in.php", data=data, timeout=60)
    j = r.json()
    if j.get("status") != 1:
        raise RuntimeError(f"skipcha submit failed: {r.text[:150]}")
    return j["request"]


def skipcha_poll(task_id, timeout=180):
    start = time.time()
    while time.time() - start < timeout:
        time.sleep(3)
        r = requests.get(API + "/res.php",
                         params={"apikey": SKIPCHA_KEY, "action": "get",
                                 "id": task_id, "json": 1}, timeout=30)
        j = r.json()
        req = str(j.get("request", ""))
        if j.get("status") == 1 and req != "CAPTCHA_NOT_READY":
            return req
        if "ERROR" in req:
            raise RuntimeError(f"skipcha solve failed: {req}")
    raise RuntimeError("skipcha solve timed out")


def solve_turnstile():
    tid = skipcha_submit("turnstile", sitekey=TURNSTILE_SITEKEY, pageurl=BASE)
    return skipcha_poll(tid)


def solve_picture(image_b64, queue_b64):
    tid = skipcha_submit("luckywatch", image=image_b64, queue=queue_b64)
    ans = skipcha_poll(tid)
    pts = []
    for part in ans.split("|"):
        x, y = part.split(",")
        pts.append((int(x), int(y)))
    return pts


# ---------------- LuckyWatch API ----------------
class LuckyWatch:
    def __init__(self):
        self.s = requests.Session()
        self.s.headers.update({"User-Agent": UA, "Origin": BASE,
                               "Referer": BASE + "/watch"})

    def call(self, path, **kw):
        r = self.s.post(BASE + "/api" + path, data=kw, timeout=30)
        return r.json()

    def user(self):
        j = self.call("/user/", method="getCurrentUser")
        return j.get("data") or {}

    def login(self):
        if os.path.exists(COOKIE_FILE):
            try:
                self.s.cookies.update(json.load(open(COOKIE_FILE)))
                if self.user().get("id"):
                    log("logged in with saved cookies")
                    return True
            except Exception:
                pass
        token = solve_turnstile()
        j = self.call("/user/auth/", method="mailAuth", email=EMAIL,
                      password=PASSWORD, captchaResponse=token)
        if j.get("status") != "ok" and not self.user().get("id"):
            log(f"login failed: {str(j)[:160]}")
            return False
        json.dump(self.s.cookies.get_dict(), open(COOKIE_FILE, "w"))
        log("logged in")
        return True

    def watch_once(self):
        lim = self.call("/user/tasks/", method="getLimits")
        d = lim.get("data") or {}
        udata, uurls = d.get("ucheckerData"), d.get("ucheckerUrls") or []
        if udata:
            body = "data=" + urllib.parse.quote(udata, safe="")
            for u in uurls:
                try:
                    requests.post(u, data=body,
                                  headers={"User-Agent": UA,
                                           "Content-Type": "application/x-www-form-urlencoded",
                                           "Origin": BASE, "Referer": BASE + "/watch"},
                                  timeout=20)
                except Exception:
                    pass
        task = self.call("/user/tasks/", method="get")
        t = task.get("data") or {}
        if not t.get("id"):
            return "notask"
        r = self.call("/user/tasks/start/", TaskId=t["id"], fin=0)
        if r.get("status") != "ok":
            return "startfail"
        time.sleep(int(t.get("duration") or 12) + 3)
        j = self.call("/user/captcha/check/")
        return self.finish(j)

    def finish(self, j):
        data = j.get("data") or {}
        if isinstance(data, dict) and "reward" in data:
            return "ok"
        if isinstance(data, dict) and data.get("image") and data.get("queue"):
            # picture check: ask the Skipcha API for the 3 click points
            for attempt in range(2):
                try:
                    pts = solve_picture(data["image"], data["queue"])
                except Exception as e:
                    log(f"picture check solve failed: {e}")
                    return "captcha"
                form = {}
                for i, (x, y) in enumerate(pts):
                    form[f"coor[{i}][x]"] = x
                    form[f"coor[{i}][y]"] = y
                j2 = self.call("/user/captcha/check/", **form)
                d2 = j2.get("data") or {}
                if isinstance(d2, dict) and "reward" in d2:
                    return "ok"
                if isinstance(d2, dict) and d2.get("image") and d2.get("queue"):
                    data = d2  # fresh picture, one more try
                    continue
                log(f"picture check rejected: {str(j2)[:140]}")
                return "captcha"
            return "captcha"
        msg = str(j.get("message") or "")
        if "limit" in msg.lower():
            return "limit"
        log(f"check without reward: {json.dumps(j)[:160]}")
        return "fail"


CONFIG_FILE = os.path.join(HERE, "luckywatch_config.json")

def load_config():
    """Ask once for the API key + site login and save them next to the
    script; later runs just load the saved values."""
    global SKIPCHA_KEY, EMAIL, PASSWORD
    try:
        saved = json.load(open(CONFIG_FILE))
        if not SKIPCHA_KEY and saved.get("skipcha_key"):
            SKIPCHA_KEY = saved["skipcha_key"]
        if not EMAIL and saved.get("email"):
            EMAIL = saved["email"]
        if not PASSWORD:
            PASSWORD = saved.get('password') or ''
    except Exception:
        pass
    asked = False
    try:
        if not SKIPCHA_KEY:
            SKIPCHA_KEY = input("Enter your Skipcha API key: ").strip()
            asked = True
        if not EMAIL:
            EMAIL = input("Enter your LuckyWatch email: ").strip()
            asked = True
        if not PASSWORD:
            PASSWORD = input("Enter your LuckyWatch password: ").strip()
            asked = True
    except EOFError:
        print("The script needs your Skipcha API key and LuckyWatch login - run it in a terminal and type them in.")
        sys.exit(1)
    if asked and SKIPCHA_KEY and EMAIL and PASSWORD:
        try:
            json.dump({"skipcha_key": SKIPCHA_KEY, "email": EMAIL, "password": PASSWORD},
                      open(CONFIG_FILE, "w"))
            print("Saved - you will not be asked again.")
        except Exception:
            pass

def main():
    load_config()
    if not SKIPCHA_KEY or not EMAIL or not PASSWORD:
        print("Your Skipcha API key and LuckyWatch login are needed - run the script again and type them in.")
        sys.exit(1)
    lw = LuckyWatch()
    if not lw.login():
        sys.exit(1)
    u = lw.user()
    log(f"start: balance {u.get('balance')} clover {u.get('clover')}")
    done = 0
    fails = 0
    while True:
        for _ in range(CYCLES_PER_BATCH):
            r = lw.watch_once()
            if r == "ok":
                done += 1
                fails = 0
                u = lw.user()
                log(f"watch {done}: +reward | balance {u.get('balance')} clover {u.get('clover')}")
            elif r in ("limit", "notask"):
                log("site limit reached or no tasks left - stopping")
                return
            else:
                fails += 1
                log(f"cycle result: {r} (fails {fails})")
                if fails >= 3:
                    log("3 fails in a row - stopping")
                    return
                time.sleep(10)
        log(f"batch done ({done} watches) - resting {REST_MINUTES} min")
        time.sleep(REST_MINUTES * 60)


if __name__ == "__main__":
    main()
