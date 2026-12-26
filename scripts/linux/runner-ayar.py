#!/usr/bin/env python3
"""Linux runner'ının ayar dosyasını yazar (07.11.2026).

claw kullanıcısı olarak koşar: ~/scripts/acr-claw-projects.json (600). Proje anahtarı YALNIZ stdin'den gelir; ekrana,
komut satırına ve günlüğe girmez. Yapılabilenler:
  ekle   --ad <ad> --dizin <klasör> [--istem <dosya>]   anahtar stdin'den; aynı adlı kayıt varsa yerine geçer
  cikar  --ad <ad>                                      kaydı siler
  genel  --istem <dosya> [--makine <ad>]                genel runner istemini (prompt) yazar
  liste                                                 adları, klasörleri ve istem uzunluğunu yazar (anahtar yazmaz)
Yazım atomiktir (geçici dosya + os.replace). Biçimi bozuk ayar dosyasına dokunulmaz (fail-closed).
"""
import argparse
import json
import os
import re
import sys

API_BASE = os.environ.get("ACR_CLAW_API_BASE", "http://localhost:8080/api/dev")
ANAHTAR = re.compile(r"(dpk_)?[A-Za-z0-9]{32,128}")
TERMINAL = re.compile(r"\x1b\[[0-9;?]*[~A-Za-z]")


def yol():
    return os.environ.get("ACR_CLAW_AYAR") or os.path.expanduser("~/scripts/acr-claw-projects.json")


def oku(p):
    if not os.path.exists(p):
        return {"machine": "linux-runner", "interval_minutes": 5, "apis": [{"api_base": API_BASE, "projects": []}]}
    with open(p, encoding="utf-8") as f:
        d = json.load(f)
    if not isinstance(d.get("apis"), list) or not d["apis"] or not isinstance(d["apis"][0].get("projects"), list):
        sys.exit("HATA: ayar dosyasının biçimi beklenmedik; dokunulmadı.")
    return d


def yaz(p, d):
    os.makedirs(os.path.dirname(p), exist_ok=True)
    g = p + ".yeni"
    fd = os.open(g, os.O_WRONLY | os.O_CREAT | os.O_TRUNC, 0o600)
    with os.fdopen(fd, "w", encoding="utf-8") as f:
        json.dump(d, f, ensure_ascii=False, indent=2)
    os.replace(g, p)


def anahtar_oku():
    k = TERMINAL.sub("", sys.stdin.read()).replace("\x1b", "").strip().strip("\"'` ").strip()
    if not ANAHTAR.fullmatch(k):
        sys.exit("HATA: stdin'deki değer proje API anahtarına benzemiyor (harf ve rakam, en az 32); ayar yazılmadı.")
    return k


def main(argv=None):
    a = argparse.ArgumentParser()
    a.add_argument("komut", choices=["ekle", "cikar", "genel", "liste"])
    a.add_argument("--ad")
    a.add_argument("--dizin")
    a.add_argument("--istem")
    a.add_argument("--makine")
    o = a.parse_args(argv)
    p = yol()
    d = oku(p)
    projeler = d["apis"][0]["projects"]
    if o.komut == "liste":
        for x in projeler:
            print(f'{x.get("name")}\t{x.get("project_dir")}\tistem {len(x.get("prompt") or "")} karakter\t'
                  f'anahtar {"var" if x.get("api_key") else "YOK"}')
        print(f'genel istem: {len(d.get("prompt") or "")} karakter')
        return 0
    if o.komut == "genel":
        if not o.istem:
            sys.exit("HATA: --istem gerekli.")
        d["prompt"] = open(o.istem, encoding="utf-8").read().strip()
        if o.makine:
            d["machine"] = o.makine
        yaz(p, d)
        print(f'genel istem yazıldı ({len(d["prompt"])} karakter)')
        return 0
    if not o.ad:
        sys.exit("HATA: --ad gerekli.")
    if o.komut == "cikar":
        kalan = [x for x in projeler if x.get("name") != o.ad]
        d["apis"][0]["projects"] = kalan
        yaz(p, d)
        print(f"çıkarıldı: {o.ad} ({len(projeler) - len(kalan)} kayıt)")
        return 0
    if not o.dizin or not os.path.isdir(o.dizin):
        sys.exit("HATA: --dizin var olan bir klasör olmalı.")
    try:
        ajan = json.load(open(os.environ.get("AJAN_PROJELER", "/opt/acr-claw/ajan-projeler.json"), encoding="utf-8"))
        ajan_dizinleri = {os.path.realpath(x.get("dizin", "")) for x in ajan.values()}
    except (OSError, ValueError, AttributeError):
        ajan_dizinleri = set()
    if os.path.realpath(o.dizin) in ajan_dizinleri:
        sys.exit("HATA: bu klon uzak ajana ayrılmış; runner ile ajan aynı klonda birlikte çalışmaz (tek yazar).")
    kayit = {"name": o.ad, "window_name": o.ad, "project_dir": o.dizin, "api_key": anahtar_oku(),
             "engine": "claude", "enabled": True}
    if o.istem:
        kayit["prompt"] = open(o.istem, encoding="utf-8").read().strip()
    d["apis"][0]["projects"] = [x for x in projeler if x.get("name") != o.ad] + [kayit]
    yaz(p, d)
    print(f'eklendi: {o.ad} → {o.dizin} (anahtar {len(kayit["api_key"])} karakter)')
    return 0


if __name__ == "__main__":
    sys.exit(main())
