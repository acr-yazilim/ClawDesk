#!/usr/bin/env python3
"""scripts/linux/runner-ayar.py testleri (07.11.2026). Geçici klasörde; gerçek ayara dokunmaz.
Kullanım: python3 scripts/tests/test-linux-runner-ayar.py"""
import json
import os
import stat
import subprocess
import sys
import tempfile

BETIK = os.path.join(os.path.dirname(os.path.abspath(__file__)), "..", "linux", "runner-ayar.py")
gecti = kaldi = 0


def kontrol(kosul, ad):
    global gecti, kaldi
    if kosul:
        gecti += 1
        print(f"  ✓ {ad}")
    else:
        kaldi += 1
        print(f"  ✗ {ad}")


def kos(ayar, *args, girdi=""):
    r = subprocess.run([sys.executable, "-I", BETIK, *args], input=girdi, capture_output=True, text=True,
                       env={"ACR_CLAW_AYAR": ayar, "PATH": "/usr/bin:/bin", "HOME": os.path.dirname(ayar)})
    return r.returncode, r.stdout + r.stderr


with tempfile.TemporaryDirectory() as t:
    ayar = os.path.join(t, "scripts", "ayar.json")
    proje = os.path.join(t, "proje"); os.makedirs(proje)
    istem = os.path.join(t, "istem.md"); open(istem, "w").write("Genel istem {api_key}\n")
    pistem = os.path.join(t, "pistem.md"); open(pistem, "w").write("Proje istemi\n")
    k64 = "A1b2" * 16

    rc, out = kos(ayar, "genel", "--istem", istem, "--makine", "vm")
    kontrol(rc == 0 and json.load(open(ayar))["prompt"] == "Genel istem {api_key}", "genel istem yazılır")
    kontrol(stat.S_IMODE(os.stat(ayar).st_mode) == 0o600, "ayar dosyası 600")

    rc, out = kos(ayar, "ekle", "--ad", "p1", "--dizin", proje, "--istem", pistem, girdi="\x1b[200~" + k64 + "\x1b[201~\n")
    d = json.load(open(ayar)); p = d["apis"][0]["projects"]
    kontrol(rc == 0 and len(p) == 1 and p[0]["api_key"] == k64, "yapıştırma işaretleri temizlenir, kayıt eklenir")
    kontrol(k64 not in out, "anahtar çıktıya yazılmaz")
    kontrol(p[0]["prompt"] == "Proje istemi" and d["prompt"] == "Genel istem {api_key}", "proje istemi eklenir, genel istem korunur")

    rc, out = kos(ayar, "ekle", "--ad", "p1", "--dizin", proje, girdi="dpk_" + "z" * 40)
    p = json.load(open(ayar))["apis"][0]["projects"]
    kontrol(rc == 0 and len(p) == 1 and p[0]["api_key"] == "dpk_" + "z" * 40, "aynı ad yeniden eklenince yerine geçer")

    rc, out = kos(ayar, "ekle", "--ad", "p2", "--dizin", proje, girdi="ppk_1234567890abcdef1234567890abcdef")
    kontrol(rc != 0 and len(json.load(open(ayar))["apis"][0]["projects"]) == 1, "ppk_ portal bağlantısı reddedilir")
    rc, out = kos(ayar, "ekle", "--ad", "p2", "--dizin", proje, girdi="kisa")
    kontrol(rc != 0, "kısa değer reddedilir")
    rc, out = kos(ayar, "ekle", "--ad", "p2", "--dizin", os.path.join(t, "yok"), girdi=k64)
    kontrol(rc != 0, "olmayan klasör reddedilir")

    ajanlar = os.path.join(t, "ajan.json"); json.dump({"reklam": {"dizin": proje}}, open(ajanlar, "w"))
    r = subprocess.run([sys.executable, "-I", BETIK, "ekle", "--ad", "p9", "--dizin", proje], input=k64, capture_output=True,
                       text=True, env={"ACR_CLAW_AYAR": ayar, "AJAN_PROJELER": ajanlar, "PATH": "/usr/bin:/bin", "HOME": t})
    kontrol(r.returncode != 0 and "tek yazar" in r.stderr, "uzak ajana ayrılmış klon runner'a eklenmez")

    rc, out = kos(ayar, "liste")
    kontrol(rc == 0 and "p1" in out and k64 not in out and "dpk_" not in out, "liste anahtar yazmaz")

    rc, out = kos(ayar, "cikar", "--ad", "p1")
    kontrol(rc == 0 and json.load(open(ayar))["apis"][0]["projects"] == [], "kayıt çıkarılır")

    open(ayar, "w").write('{"bozuk": true}')
    rc, out = kos(ayar, "ekle", "--ad", "p3", "--dizin", proje, girdi=k64)
    kontrol(rc != 0 and json.load(open(ayar)) == {"bozuk": True}, "bozuk ayar dosyasına dokunulmaz")

print(f"\n=== Sonuç: {gecti} geçti, {kaldi} kaldı ===")
sys.exit(1 if kaldi else 0)
