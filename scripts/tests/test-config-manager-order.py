#!/usr/bin/env python3
"""
ACR-Claw — config-manager.py SIRA, KAYDIRMA ve KAYIT (runner 1.3.9, 23.10.2026).

Aydın: "sıra numarası olsun, yer değiştirme olsun, scroll çok hızlı hareket ediyor, daha premium görünsün".
Kartlardaki numara runner'ın dolaşma sırasıdır (mac.sh compute_pairs apis[] → projects[] sırasıyla düzleştirir);
sürükle-bırak bu sırayı değiştirir. Proje yalnız kendi sunucu grubunda yer değiştirir (gruplar kayıtta birleşir).

Kapsam:
  - saf: flat_order, insertion_index, reorder_target (tek grup / çok grup), reorder_project (girdi değişmez),
    wheel_pixels (eskisinden yavaş, yön, sınır), ease_toward (hedefi geçmez, yakınsar),
    write_json_atomic (izin korunur, sembolik bağ korunur, yarım kayıtta eski dosya kalır, geçici dosya kalmaz)
  - ekran (ekran yoksa atlanır): numaralar sırayla, sürükle-bırak sonrası sıra + kayıt + numaralar,
    tekerlek yalnız liste üzerinde, önizleme kipinde zamanlayıcı düğmeleri gerçek sisteme dokunmaz
Gerçek ~/scripts dosyalarına DOKUNULMAZ.

Kullanım:  python3 scripts/tests/test-config-manager-order.py
Çıkış kodu: 0 = hepsi yeşil, 1 = en az bir test kırmızı
"""
import importlib.util
import json
import os
import shutil
import stat
import subprocess
import sys
import tempfile

CM_PATH = os.path.normpath(os.path.join(os.path.dirname(os.path.abspath(__file__)), "..", "config-manager.py"))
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


def load(name="config_manager"):
    spec = importlib.util.spec_from_file_location(name, CM_PATH)
    mod = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(mod)
    return mod


cm = load()
OFF = "http://localhost:8080/api/dev"


def grup(base, *adlar):
    return {"api_base": base, "projects": [{"name": a} for a in adlar]}


def adlar(apis):
    return [p["name"] for a in apis for p in a["projects"]]


print("── flat_order / insertion_index")
apis = [grup(OFF, "A", "B", "C"), grup("https://eski/api/dev", "X")]
ok(cm.flat_order(apis) == [(0, 0), (0, 1), (0, 2), (1, 0)], "düz sıra mac.sh ile aynı (gruplar sırayla)")
ok(cm.insertion_index([10, 30, 50], 5) == 0, "en üste bırakma → 0")
ok(cm.insertion_index([10, 30, 50], 31) == 2, "ikinci kartın ortasının altı → 2")
ok(cm.insertion_index([10, 30, 50], 99) == 3, "en alta bırakma → sona")

print("── reorder_target / reorder_project (tek grup)")
one = [grup(OFF, "A", "B", "C", "D")]
ok(cm.reorder_target(one, 0, 0, 4) == 3, "A en alta → 3")
ok(cm.reorder_target(one, 0, 3, 0) == 0, "D en üste → 0")
ok(cm.reorder_target(one, 0, 1, 1) == 1 and cm.reorder_target(one, 0, 1, 2) == 1, "B kendi yerine bırakılınca yer değişmez")
ok(cm.reorder_target(one, 0, 0, 2) == 1, "A, B ile C arasına → 1")
ok(adlar(cm.reorder_project(one, 0, 0, 3)) == ["B", "C", "D", "A"], "A sona taşındı")
ok(adlar(cm.reorder_project(one, 0, 3, 0)) == ["D", "A", "B", "C"], "D başa taşındı")
ok(adlar(one) == ["A", "B", "C", "D"], "girdi listesi değişmedi")
ok(adlar(cm.reorder_project(one, 0, 1, 99)) == ["A", "C", "D", "B"], "sınır dışı hedef sona sıkışır")

print("── reorder_target (çok grup: proje yalnız kendi grubunda)")
ok(cm.reorder_target(apis, 1, 0, 0) == 0, "X'i A'nın önüne bırakmak → kendi grubunun başı (gruplar arası geçiş yok)")
ok(cm.reorder_target(apis, 0, 0, 4) == 2, "A'yı X'in altına bırakmak → kendi grubunun sonu")

print("── wheel_pixels / ease_toward")
ok(0 < cm.wheel_pixels(-1, "aqua") <= 16, "aqua: bir birim aşağı ≤ 16 px (eskiden pencerenin onda biri ~70 px)",
   str(cm.wheel_pixels(-1, "aqua")))
ok(cm.wheel_pixels(1, "aqua") < 0, "aqua: yukarı → eksi")
ok(cm.wheel_pixels(-100, "aqua") == 240, "tek olayda en çok 240 px")
ok(cm.wheel_pixels(-120, "win32") == 48, "win32: bir çentik 48 px")
ok(cm.wheel_pixels(-1, "x11") == 48, "x11: Button-5 48 px aşağı")
pos, adim = 0.0, 0
while pos != 100 and adim < 100:
    yeni = cm.ease_toward(pos, 100)
    if yeni < pos or yeni > 100:
        break
    pos, adim = yeni, adim + 1
ok(pos == 100 and 5 <= adim <= 30, "yumuşak kaydırma hedefi geçmeden {} adımda hedefe oturur".format(adim))
ok(cm.ease_toward(50, 50.5) == 50.5, "son pikselde hedefe oturur")

print("── write_json_atomic")
d = tempfile.mkdtemp()
try:
    p = os.path.join(d, "ayar.json")
    with open(p, "w") as f:
        f.write('{"eski": true}')
    os.chmod(p, 0o600)
    cm.write_json_atomic(p, {"yeni": "ş"})
    ok(json.load(open(p)) == {"yeni": "ş"}, "yeni içerik yazıldı (UTF-8)")
    ok(stat.S_IMODE(os.stat(p).st_mode) == 0o600, "dosya izni (600) korundu")
    ok([n for n in os.listdir(d) if n.endswith(".tmp")] == [], "geçici dosya kalmadı")
    try:
        cm.write_json_atomic(p, {"bozuk": object()})
        ok(False, "yazılamayan veri hata vermeli")
    except TypeError:
        ok(json.load(open(p)) == {"yeni": "ş"}, "yarıda kalan kayıtta eski dosya olduğu gibi kaldı")
    ok([n for n in os.listdir(d) if n.endswith(".tmp")] == [], "hata sonrası geçici dosya kalmadı")
    hedef = os.path.join(d, "gercek.json")
    with open(hedef, "w") as f:
        f.write("{}")
    os.chmod(hedef, 0o640)
    bag = os.path.join(d, "bag.json")
    os.symlink(hedef, bag)
    cm.write_json_atomic(bag, {"bag": 1})
    ok(os.path.islink(bag) and json.load(open(hedef)) == {"bag": 1}, "sembolik bağ korundu, hedefi yazıldı")
    ok(stat.S_IMODE(os.stat(hedef).st_mode) == 0o640, "bağın hedefindeki izin (640) korundu")
    yeni = os.path.join(d, "alt", "ilk.json")
    cm.write_json_atomic(yeni, {"ilk": 1})
    ok(stat.S_IMODE(os.stat(yeni).st_mode) == 0o600, "ilk kez açılan dosya 600")
finally:
    shutil.rmtree(d, ignore_errors=True)

print("── ekran: numaralar, sürükle-bırak, tekerlek (ekran yoksa atlanır)")
import tkinter as tk  # noqa: E402

d = tempfile.mkdtemp()
cfg = os.path.join(d, "ayar.json")
with open(cfg, "w") as f:
    json.dump({"machine": "deneme", "interval_minutes": 5, "apis": [
        {"api_base": OFF, "projects": [{"name": n, "api_key": "dpk_1234567890abcdef", "engine": "claude"}
                                       for n in ("alfa", "beta", "gama")]},
        {"api_base": "https://eski/api/dev", "projects": [{"name": "delta", "api_key": "dpk_x", "engine": "claude"}]}]}, f)
os.chmod(cfg, 0o600)
cm.CONFIG_FILE = cfg
cm.fetch_latest_version = lambda key, **kw: None  # ağa çıkmaz
try:
    app = cm.ConfigManager()
except tk.TclError as e:  # CI'da ekran yoktur
    app = None
    print("  (ekran yok, atlandı: %s)" % e)

if app is not None:
    app.withdraw()

    def kartlar():
        return [(c.number, c.project["name"]) for c in app._cards]

    def kayit():
        with open(cfg) as f:
            return [p["name"] for a in json.load(f)["apis"] for p in a["projects"]]

    ok(kartlar() == [(1, "alfa"), (2, "beta"), (3, "gama"), (4, "delta")], "kartlar sırayla 1-4 numaralı", str(kartlar()))
    rozetler = [w.text for c in app._cards for w in c.inner.winfo_children()[0].winfo_children()
                if isinstance(w, cm.NumberBadge)]
    ok(rozetler == ["1", "2", "3", "4"], "her kartta sıra numarası rozeti", str(rozetler))

    app._drag = {"card": app._cards[0], "y0": 0, "moved": True, "insert": 3}  # alfa'yı delta'nın önüne bırak
    app._drag_end(None)
    ok(kayit() == ["beta", "gama", "alfa", "delta"], "sürükle-bırak: alfa kendi grubunun sonuna taşındı ve kaydedildi",
       str(kayit()))
    ok(kartlar() == [(1, "beta"), (2, "gama"), (3, "alfa"), (4, "delta")], "numaralar yeni sıraya göre yeniden çizildi")
    ok(stat.S_IMODE(os.stat(cfg).st_mode) == 0o600, "kayıttan sonra ayar dosyası izni (600) korundu")

    app._drag = {"card": app._cards[3], "y0": 0, "moved": True, "insert": 0}  # delta'yı (başka sunucu) en üste
    app._drag_end(None)
    ok(kayit() == ["beta", "gama", "alfa", "delta"], "başka sunucudaki proje öteki grubun arasına geçemez")

    app._drag = {"card": app._cards[0], "y0": 0, "moved": False, "insert": None}  # tıklandı, sürüklenmedi
    app._drag_end(None)
    ok(kayit() == ["beta", "gama", "alfa", "delta"], "sürüklenmeyen tıklama sırayı değiştirmez")

    kayan = []
    app._scroll_by = lambda px: kayan.append(px)

    class Olay:
        x_root = y_root = 0
        delta = -1

    app.winfo_containing = lambda x, y: app._cards[1]
    app._on_wheel(Olay())
    ok(kayan and 0 < kayan[0] <= 16, "liste üzerinde tekerlek: küçük adımla aşağı", str(kayan))
    dialog = tk.Toplevel(app)
    app.winfo_containing = lambda x, y: dialog
    kayan.clear()
    app._on_wheel(Olay())
    ok(kayan == [], "açık bir pencerede (ör. Prompt) tekerlek arkadaki listeyi kaydırmaz")
    dialog.destroy()
    app.destroy()
shutil.rmtree(d, ignore_errors=True)

print("── önizleme kipi (ayrı süreç: macOS'ta ikinci Tk kökü update()'te takılıyor)")
d = tempfile.mkdtemp()
try:
    gercek = os.path.join(d, "gercek.json")
    with open(gercek, "w") as f:
        json.dump({"machine": "m", "interval_minutes": 5, "apis": [{"api_base": OFF, "projects": [{"name": "a"}]}]}, f)
    kopya = os.path.join(d, "onizleme.json")
    kod = r'''
import importlib.util, json, os, sys
spec = importlib.util.spec_from_file_location("cm_onizleme", sys.argv[1]); cm = importlib.util.module_from_spec(spec)
spec.loader.exec_module(cm)
cm.REAL_CONFIG_FILE = sys.argv[2]          # testte gerçek ~/scripts ayarı okunmaz
cm.PLIST_PATH = sys.argv[3] + ".plist"     # yanlışlıkla yazılsa bile gerçek LaunchAgent'a değil
cm.fetch_latest_version = lambda key, **kw: None
cagri = {"bilgi": 0, "alt_surec": 0}
cm.messagebox.showinfo = lambda *a, **k: cagri.__setitem__("bilgi", cagri["bilgi"] + 1)
import subprocess
subprocess.run = lambda *a, **k: cagri.__setitem__("alt_surec", cagri["alt_surec"] + 1)
subprocess.Popen = lambda *a, **k: cagri.__setitem__("alt_surec", cagri["alt_surec"] + 1)
app = cm.ConfigManager(); app.withdraw()
cagri["alt_surec"] = 0                     # açılıştaki salt-okur durum sorgusu sayılmaz
app._toggle_cron(); app._run_now(); app._set_interval(30)
print(json.dumps({"config": cm.CONFIG_FILE, "lock": cm.LOCK_FILE, "baslik": app.title(), "cagri": cagri,
                  "kopya_var": os.path.exists(cm.CONFIG_FILE), "aralik": json.load(open(cm.CONFIG_FILE))["interval_minutes"],
                  "plist": os.path.exists(cm.PLIST_PATH)}))
app.destroy()
'''
    r = subprocess.run([sys.executable, "-I", "-c", kod, CM_PATH, gercek, os.path.join(d, "x")],
                       env={**os.environ, "ACR_CLAW_ONIZLEME": kopya}, capture_output=True, text=True, timeout=60)
    if r.returncode != 0 and "TclError" in r.stderr:
        print("  (ekran yok, atlandı)")
    else:
        sonuc = json.loads(r.stdout.strip().splitlines()[-1]) if r.stdout.strip() else {}
        ok(sonuc.get("config") == kopya and sonuc.get("lock") == kopya + ".lock",
           "önizleme kopya ayarı ve ayrı kilidi kullanır", r.stderr[-300:])
        ok(sonuc.get("kopya_var") and json.load(open(gercek))["apis"][0]["projects"][0]["name"] == "a",
           "kopya gerçek ayardan bir kez alındı, gerçek ayar değişmedi")
        ok("ÖNİZLEME" in sonuc.get("baslik", ""), "pencere başlığı ÖNİZLEME diyor")
        ok(sonuc.get("cagri", {}).get("bilgi") == 3 and sonuc.get("cagri", {}).get("alt_surec") == 0,
           "zamanlayıcı / Şimdi Çalıştır / aralık düğmeleri önizlemede gerçek sisteme dokunmaz", str(sonuc.get("cagri")))
        ok(sonuc.get("aralik") == 5 and not sonuc.get("plist"), "aralık değişmedi, LaunchAgent yazılmadı")
finally:
    shutil.rmtree(d, ignore_errors=True)

print("── tkinter'sız komut yolu bozulmadı")
r = subprocess.run([sys.executable, "-c", "import ast,sys; ast.parse(open(sys.argv[1]).read())", CM_PATH],
                   capture_output=True, text=True)
ok(r.returncode == 0, "config-manager.py sözdizimi temiz", r.stderr[-200:])

print()
print("Sonuç: %d geçti, %d kaldı" % (PASS, FAIL))
sys.exit(1 if FAIL else 0)
