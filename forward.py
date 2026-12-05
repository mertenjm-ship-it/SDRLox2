#!/usr/bin/env python3
"""
Liest die JSON-Ausgabe von rtl_433 (stdin), schreibt alle Telegramme nach live.json
(für die Web-Oberfläche) und sendet freigegebene Sensoren per MQTT (mosquitto_pub).

Konfiguration (wird bei Änderung automatisch neu geladen, kein Neustart nötig):
  <CFG>/config.json  -> mqtt (bool), filter_mode ("all"|"allow"), allowed (Liste "Modell|ID"), topic
  <CFG>/mqtt.json    -> host, port, user, pass
"""
import json
import os
import re
import subprocess
import sys
import time

CFG_DIR = os.environ.get("RS_CFG", "/opt/loxberry/config/plugins/sdrlox2")
DATA_DIR = os.environ.get("RS_DATA", "/opt/loxberry/data/plugins/sdrlox2")
PUB = os.environ.get("RS_MOSQUITTO_PUB", "mosquitto_pub")

LIVE = os.path.join(DATA_DIR, "live.json")
LIVE_MAX = 1_500_000      # Bytes, danach wird gekürzt
LIVE_KEEP = 500_000       # Bytes, die beim Kürzen erhalten bleiben
RELOAD_SECS = 5

# Felder, die nicht als eigener MQTT-Wert gesendet werden (stecken schon im Topic oder sind Technik)
SKIP_FIELDS = {"time", "model", "id", "protocol", "mic", "freq", "freq1", "freq2", "noise"}

_last_warn = {}


def log(msg):
    print(time.strftime("%F %T") + " [forward] " + msg, file=sys.stderr, flush=True)


def warn_once(key, msg, every=60):
    now = time.time()
    if now - _last_warn.get(key, 0) >= every:
        _last_warn[key] = now
        log(msg)


class Reloader:
    """JSON-Datei, die bei geänderter mtime neu gelesen wird."""

    def __init__(self, path):
        self.path = path
        self.mtime = None
        self.checked = 0
        self.data = {}

    def get(self):
        now = time.time()
        if now - self.checked >= RELOAD_SECS:
            self.checked = now
            try:
                m = os.stat(self.path).st_mtime
                if m != self.mtime:
                    with open(self.path, "r", encoding="utf-8") as fh:
                        d = json.load(fh)
                    self.data = d if isinstance(d, dict) else {}
                    self.mtime = m
            except (OSError, ValueError):
                pass
        return self.data


def seg(value):
    """Topic-Segment bereinigen (keine / + # Leerzeichen)."""
    s = re.sub(r"[^A-Za-z0-9_.-]+", "_", str(value)).strip("_")
    return s or "x"


def is_allowed(ev, cfg):
    if cfg.get("filter_mode", "allow") != "allow":
        return True
    allowed = set(cfg.get("allowed") or [])
    model = str(ev.get("model", ""))
    sid = str(ev.get("id", ""))
    return (model + "|" + sid) in allowed or (model + "|*") in allowed


def publish(ev, cfg, mq):
    host = mq.get("host")
    if not host:
        warn_once("nomqtt", "Keine MQTT-Zugangsdaten (mqtt.json) – bitte in der Oberfläche speichern.")
        return
    base = "/".join(seg(p) for p in str(cfg.get("topic") or "radioscanner").split("/") if p) or "radioscanner"
    parts = [base, seg(ev.get("model", "unknown"))]
    if "id" in ev:
        parts.append(seg(ev["id"]))
    elif "channel" in ev:
        parts.append("ch" + seg(ev["channel"]))
    prefix = "/".join(parts)

    auth = []
    if mq.get("user"):
        auth = ["-u", str(mq["user"]), "-P", str(mq.get("pass", ""))]

    for key, val in ev.items():
        if key in SKIP_FIELDS or not isinstance(val, (str, int, float, bool)):
            continue
        payload = ("1" if val else "0") if isinstance(val, bool) else str(val)
        cmd = [PUB, "-h", str(host), "-p", str(mq.get("port", 1883)),
               "-t", prefix + "/" + seg(key), "-m", payload] + auth
        try:
            r = subprocess.run(cmd, timeout=5, stdout=subprocess.DEVNULL,
                               stderr=subprocess.PIPE, text=True)
            if r.returncode != 0:
                warn_once("pubfail", "mosquitto_pub Fehler: " + (r.stderr or "").strip()[:200])
                return
        except FileNotFoundError:
            warn_once("nopub", "mosquitto_pub nicht gefunden (Paket mosquitto-clients installieren).")
            return
        except subprocess.TimeoutExpired:
            warn_once("pubtimeout", "mosquitto_pub Zeitüberschreitung (Broker erreichbar?).")
            return


def rotate(fh):
    try:
        if os.path.getsize(LIVE) <= LIVE_MAX:
            return fh
        fh.close()
        with open(LIVE, "rb") as src:
            src.seek(-LIVE_KEEP, os.SEEK_END)
            src.readline()                      # angeschnittene Zeile verwerfen
            tail = src.read()
        tmp = LIVE + ".tmp"
        with open(tmp, "wb") as dst:
            dst.write(tail)
        os.replace(tmp, LIVE)
    except OSError as exc:
        log("Rotation fehlgeschlagen: " + str(exc))
    return open(LIVE, "a", buffering=1, encoding="utf-8")


def main():
    os.makedirs(DATA_DIR, exist_ok=True)
    cfg = Reloader(os.path.join(CFG_DIR, "config.json"))
    mq = Reloader(os.path.join(CFG_DIR, "mqtt.json"))
    live = open(LIVE, "a", buffering=1, encoding="utf-8")
    writes = 0
    log("gestartet")
    while True:
        line = sys.stdin.readline()
        if not line:
            break
        line = line.strip()
        if not line:
            continue
        try:
            ev = json.loads(line)
        except ValueError:
            continue                              # z.B. Statusmeldungen, kein JSON
        if not isinstance(ev, dict) or "model" not in ev:
            continue
        live.write(line + "\n")
        writes += 1
        if writes % 50 == 0:
            live = rotate(live)
        c = cfg.get()
        if c.get("mqtt", True) and is_allowed(ev, c):
            publish(ev, c, mq.get())
    log("rtl_433-Ausgabe beendet")


if __name__ == "__main__":
    try:
        main()
    except KeyboardInterrupt:
        pass
