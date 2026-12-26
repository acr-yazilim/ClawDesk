#!/usr/bin/env python3
"""
ACR-Claw — config-manager.py SÜRÜM göstergesi (runner 1.3.7, 23.10.2026).

Pencere kurulu runner sürümünü yanındaki betikten (mac.sh / acr-claw.sh içindeki RUNNER_VERSION), son sürümü
sunucunun /api/downloads listesinden okur ve karşılaştırır. Ekran sürüm numarası uydurmaz: okunamayan ya da
alınamayan sürüm "okunamadı / alınamadı" olarak görünür.

Kapsam: platform_key, parse_version, installed_version, latest_from_downloads, site_root, fetch_latest_version
(sahte opener — ağa ÇIKMAZ), version_status, is_official_base; repodaki sürüm satırlarının birbirine eşitliği;
ekranın (tkinter) sürüm durumlarını çizmesi (ekran yoksa atlanır). Gerçek ~/scripts dosyalarına DOKUNULMAZ.

Kullanım:  python3 scripts/tests/test-config-manager-version.py
Çıkış kodu: 0 = hepsi yeşil, 1 = en az bir test kırmızı
"""
import importlib.util
import io
import json
import os
import re
import sys
import tempfile

ROOT = os.path.normpath(os.path.join(os.path.dirname(os.path.abspath(__file__)), "..", ".."))
CM_PATH = os.path.join(ROOT, "scripts", "config-manager.py")
PASS = 0
FAIL = 0


def ok(cond, label, extra=""):
    global PASS, FAIL
    if cond:
        PASS += 1
        print("  \033[32m✓\033[0m " + label)
    else:
        FAIL += 1
        print("  \033[31m✗\033[0m " + label + (" — " + extra if extra else ""))


spec = importlib.util.spec_from_file_location("config_manager", CM_PATH)
cm = importlib.util.module_from_spec(spec)
spec.loader.exec_module(cm)


def read(rel):
    with open(os.path.join(ROOT, rel), encoding="utf-8") as f:
        return f.read()


print("── platform_key / parse_version")
ok(cm.platform_key("darwin") == "mac", "Mac → mac")
ok(cm.platform_key("linux") == "ubuntu", "Linux → ubuntu")
ok(cm.parse_version("1.3.6") == (1, 3, 6), "1.3.6 → (1, 3, 6)")
ok(cm.parse_version(" v1.4 ") == (1, 4), "baştaki v ve boşluk kabul")
ok(cm.parse_version("1.3.6-beta") is None, "ek metinli sürüm geçersiz")
ok(cm.parse_version("") is None and cm.parse_version(None) is None and cm.parse_version(136) is None,
   "boş / None / sayı geçersiz")

print("── installed_version (yanındaki runner betiği)")
with tempfile.TemporaryDirectory() as d:
    ok(cm.installed_version(d, "mac") is None, "betik yoksa None")
    with open(os.path.join(d, "mac.sh"), "w") as f:
        f.write('#!/bin/bash\n# RUNNER_VERSION="0.0.1" yorumdaki değil\nRUNNER_VERSION="1.3.7"\n')
    ok(cm.installed_version(d, "mac") == "1.3.7", "mac.sh içindeki satır başı RUNNER_VERSION okunur")
    ok(cm.installed_version(d, "ubuntu") is None, "Ubuntu mac.sh'e bakmaz")
    with open(os.path.join(d, "linux.sh"), "w") as f:
        f.write('RUNNER_VERSION="1.3.5"\n')
    ok(cm.installed_version(d, "ubuntu") == "1.3.5", "Ubuntu: acr-claw.sh yoksa linux.sh")
    with open(os.path.join(d, "acr-claw.sh"), "w") as f:
        f.write('RUNNER_VERSION="1.3.7"\n')
    ok(cm.installed_version(d, "ubuntu") == "1.3.7", "Ubuntu: kurulu acr-claw.sh önce gelir")
    with open(os.path.join(d, "mac.sh"), "w") as f:
        f.write('RUNNER_VERSION="$(cat x)"\n')
    ok(cm.installed_version(d, "mac") is None, "geçersiz sürüm satırı → None")

print("── latest_from_downloads / site_root")
ok(cm.latest_from_downloads({"downloads": {"mac": {"version": "1.3.7"}}}, "mac") == "1.3.7", "listeden mac sürümü")
ok(cm.latest_from_downloads({"downloads": {"mac": {"version": "v1.3.7"}}}, "mac") == "1.3.7", "baştaki v atılır")
ok(cm.latest_from_downloads({"downloads": {"mac": {"version": "1.3.7"}}}, "ubuntu") is None, "platform yoksa None")
ok(cm.latest_from_downloads({"downloads": []}, "mac") is None, "dizi liste → None")
ok(cm.latest_from_downloads({"downloads": {"mac": {"version": "<b>"}}}, "mac") is None, "geçersiz sürüm → None")
ok(cm.latest_from_downloads(None, "mac") is None, "None yanıt → None")
ok(cm.site_root("https://claw.example.com/api/dev") == "https://claw.example.com", "site kökü")
ok(cm.site_root("https://claw.example.com/api/dev/") == "https://claw.example.com", "sondaki / da atılır")

print("── fetch_latest_version (sahte opener, ağ yok)")


class FakeResp(io.BytesIO):
    def __enter__(self):
        return self

    def __exit__(self, *a):
        return False


seen = {}


def opener_ok(req, timeout):
    seen["url"], seen["timeout"] = req.full_url, timeout
    return FakeResp(json.dumps({"downloads": {"mac": {"version": "1.3.7"}, "ubuntu": {"version": "1.3.7"}}}).encode())


def opener_down(req, timeout):
    raise OSError("ağ yok")


ok(cm.fetch_latest_version("mac", opener=opener_ok) == "1.3.7", "sunucu yanıtından sürüm")
ok(seen.get("url") == "http://localhost:8080/api/downloads", "resmî sunucunun listesine gider", seen.get("url", ""))
ok(seen.get("timeout") == 5, "zaman aşımı var (pencere donmaz)")
ok(cm.fetch_latest_version("mac", opener=opener_down) is None, "ağ hatası → None")
ok(cm.fetch_latest_version("mac", opener=lambda r, timeout: FakeResp(b"<html>")) is None, "JSON değilse → None")

print("── version_status")
ok(cm.version_status(None, "1.3.7", True)[0] == "unknown", "kurulu okunamadı")
ok(cm.version_status("1.3.6", None, False)[0] == "checking", "denetim sürüyor")
ok(cm.version_status("1.3.6", None, True)[0] == "offline", "sunucu yanıt vermedi")
ok(cm.version_status("1.3.6", "1.3.7", True) == ("update", "Yeni sürüm var: v1.3.7"), "eski → güncelleme var")
ok(cm.version_status("1.3.10", "1.3.9", True)[0] == "ahead", "1.3.10 > 1.3.9 (sayısal, metin değil)")
ok(cm.version_status("1.3", "1.3.0", True)[0] == "current", "1.3 == 1.3.0")
ok(cm.version_status("1.3.7", "1.3.7", True) == ("current", "Güncel"), "aynı → güncel")

print("── is_official_base")
ok(cm.is_official_base("http://localhost:8080/api/dev"), "resmî adres")
ok(cm.is_official_base("http://localhost:8080/api/dev/"), "sondaki / önemsiz")
ok(not cm.is_official_base("https://other.example.com/api/dev"), "eski adres resmî değil")
ok(not cm.is_official_base(""), "boş adres resmî değil")

print("── repodaki sürüm satırları birbirine eşit (tek nokta değişince unutulan yer kırmızı)")
mac_v = cm.installed_version(os.path.join(ROOT, "scripts"), "mac")
lin_v = re.search(r'^RUNNER_VERSION="([^"]*)"', read("scripts/linux.sh"), re.M)
ctl = re.findall(r"'version' => '([^']*)'", read("app/Http/Controllers/Api/DownloadController.php"))
ok(mac_v is not None, "mac.sh sürümü okunur", str(mac_v))
ok(lin_v is not None and lin_v.group(1) == mac_v, "linux.sh = mac.sh", lin_v.group(1) if lin_v else "yok")
ok(ctl and all(v == mac_v for v in ctl), "DownloadController (mac + ubuntu) = mac.sh", ",".join(ctl))

print("── ekran: sürüm durumları çizilir (ekran yoksa atlanır)")
# Ayrı bir Tk() ile ekran yoklaması YAPILMAZ: macOS'ta ilk kök kapatılıp ikincisi açılınca update() dönmüyor
# (23.10.2026'da bu testte yaşandı). Pencere doğrudan kurulur; kurulamazsa bölüm atlanır.
import shutil
import tkinter as tk

d = tempfile.mkdtemp()
cfg = os.path.join(d, "acr-claw-projects.json")
with open(cfg, "w") as f:
    json.dump({"machine": "deneme", "interval_minutes": 5, "apis": [
        {"api_base": "http://localhost:8080/api/dev", "projects": [
            {"name": "alfa", "window_name": "alfa", "api_key": "dpk_1234567890abcdef", "engine": "claude",
             "enabled": True},
            {"name": "beta", "window_name": "beta-pencere", "api_key": "dpk_abcdefabcdef1234",
             "engine": "claude", "enabled": False, "prompt": "özel"}]},
        {"api_base": "https://other.example.com/api/dev", "projects": [
            {"name": "gama", "window_name": "gama", "api_key": "dpk_0000000000000000", "engine": "claude"}]}]},
        f)
cm.CONFIG_FILE = cfg
cm.fetch_latest_version = lambda key, **kw: "9.9.9"  # ağa çıkmaz
try:
    app = cm.ConfigManager()
except tk.TclError as e:  # CI'da ekran yoktur
    app = None
    print("  (ekran yok, atlandı: %s)" % e)

if app is not None:
    app.withdraw()
    def texts(widget):
        """Ekrandaki bütün yazılar: etiketler + tuvale çizilen yazılar (1.3.9'dan beri düğme ve rozetler tuvalde)."""
        out = []
        for w in widget.winfo_children():
            if isinstance(w, tk.Canvas):
                out.extend(w.itemcget(i, "text") for i in w.find_all() if w.type(i) == "text")
            else:
                try:
                    t = w.cget("text")
                    if t:
                        out.append(t)
                except tk.TclError:
                    pass
            out.extend(texts(w))
        return out

    all_text = " | ".join(texts(app))
    ok("v" + mac_v in all_text, "başlıkta kurulu sürüm görünür", all_text[:200])
    ok("2/3 aktif" in all_text, "aktif sayısı doğru")
    ok("Duraklatıldı" in all_text, "duraklatılmış kart etiketli")
    ok("Farklı sunucu" in all_text and "https://other.example.com/api/dev" in all_text,
       "resmî olmayan adres uyarıyla görünür")
    ok(all_text.count("http://localhost:8080/api/dev") == 0, "resmî adres kartlarda tekrar edilmez")

    for _ in range(50):  # arka plan denetimi bitsin (sahte, anında döner)
        app.update()
        if app._latest_checked:
            break
        app.after(50)
    all_text = " | ".join(texts(app))
    ok("Yeni sürüm var: v9.9.9" in all_text, "sunucuda yeni sürüm varsa şerit çıkar", all_text[-300:])
    ok("İndir" in all_text, "şeritte indirme düğmesi var")

    app._latest, app._latest_checked = mac_v, True
    app._render_version()
    all_text = " | ".join(texts(app))
    ok("Güncel" in all_text and "Yeni sürüm var" not in all_text, "aynı sürümde şerit kalkar, 'Güncel' yazar")

    app._latest = None
    app._render_version()
    ok("Son sürüm alınamadı" in " | ".join(texts(app)), "sunucuya ulaşılamazsa açıkça söylenir")

    app._toggle_project(0, 0)  # alfa duraklatılır → sayaç yenilenmeli
    ok("1/3 aktif" in " | ".join(texts(app)), "proje duraklatılınca sayaç güncellenir")
    with open(cfg) as f:
        ok(json.load(f)["apis"][0]["projects"][0]["enabled"] is False, "geçici ayar dosyasına yazıldı")
    app.destroy()
shutil.rmtree(d, ignore_errors=True)

print()
print("Sonuç: %d geçti, %d kaldı" % (PASS, FAIL))
sys.exit(1 if FAIL else 0)
