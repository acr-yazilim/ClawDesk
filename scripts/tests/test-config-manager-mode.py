#!/usr/bin/env python3
"""
ACR-Claw — config-manager.py PROJE KİPİ testleri (runner 1.5.0, docs/ISTEM-ISI.md).

Proje kipi ayarda "mode" alanıdır: "code" (araçlı kod projesi; alan yoksa da bu) ya da "prompt" (istem projesi:
runner claude'u araçsız ve tek turda koşar). Kurallar:
  1) Komut satırı: `proje-kipi liste` (ad<TAB>kip) · `proje-kipi <ad> code|prompt`. Ad yoksa ya da birden çok
     eşleşirse hata; ekran açıkken (kilit canlı bir config-manager'da) yazılmaz; yazım atomik, dosya izni korunur.
  2) Ekran kipi korur: yeni proje code doğar, düzenleme alanı yerinde bırakır.
  3) Sunucudan içe aktarma: "kind": "prompt" gelen proje prompt olur; "code" gelirse yerel prompt GERİ ALINMAZ.

Gerçek ayar dosyasına ve gerçek kilide DOKUNULMAZ: komut satırı ayrı süreçte, geçici HOME ile koşar.

Kullanım:  python3 scripts/tests/test-config-manager-mode.py
Çıkış kodu: 0 = hepsi yeşil, 1 = en az bir test kırmızı
"""
import copy
import importlib.util
import inspect
import json
import os
import stat
import subprocess
import sys
import tempfile

HERE = os.path.dirname(os.path.abspath(__file__))
CM_PATH = os.path.normpath(os.path.join(HERE, "..", "config-manager.py"))
PASS = 0
FAIL = 0


def ok(cond, label, extra=""):
    global PASS, FAIL
    if cond:
        PASS += 1
        print("  \033[32m✓\033[0m " + label)
    else:
        FAIL += 1
        print("  \033[31m✗\033[0m " + label + (" — " + str(extra) if extra != "" else ""))


spec = importlib.util.spec_from_file_location("config_manager", CM_PATH)
cm = importlib.util.module_from_spec(spec)
spec.loader.exec_module(cm)

CLAW = "http://localhost:8080/api/dev"

print("=== config-manager.py — proje kipi ===")

print("── saf yardımcılar")
ok(cm.project_mode({"name": "a"}) == "code", "alan yoksa code")
ok(cm.project_mode({"mode": "prompt"}) == "prompt", "prompt okunur")
ok(cm.project_mode({"mode": "PROMPT"}) == "PROMPT", "geçersiz değer olduğu gibi döner (runner onu atlar)")
ok(cm.mode_label({"name": "a"}) == "", "kod projesinde kart etiketi yok (görünüm değişmez)")
ok(cm.mode_label({"mode": "prompt"}) == "istem işi (araçsız)", "istem projesi etiketi")
ok("geçersiz kip" in cm.mode_label({"mode": "promt"}), "geçersiz kip kartta uyarı")
ok(cm.server_mode("prompt") == "prompt" and cm.server_mode("code") == "code" and cm.server_mode(None) == "code",
   "sunucu türünden yeni kaydın kipi")
p = {"name": "a", "mode": "code"}
ok(cm.apply_server_kind(p, "prompt")["mode"] == "prompt", "kind=prompt → kip prompt (kısıtlayıcı yön otomatik)")
p = {"name": "a", "mode": "prompt"}
ok(cm.apply_server_kind(p, "code")["mode"] == "prompt", "kind=code yerel prompt'u GERİ ALMAZ")
ok(cm.apply_server_kind({"name": "a", "mode": "prompt"}, None)["mode"] == "prompt", "kind yoksa yerel kip kalır")
ok("mode" not in cm.apply_server_kind({"name": "a"}, "code"), "kind=code kipsiz kayda alan eklemez (zaten code)")

print("── ekran: yeni proje ve düzenleme kipi korur")
e = cm.new_project_entry({"name": "Yeni", "window_name": "Yeni", "api_key": "dpk_1", "project_dir": "/x",
                          "engine": "claude"})
ok(e["mode"] == "code" and e["enabled"] is True and "prompt" not in e, "yeni proje code doğar, boş prompt yazılmaz")
e = cm.new_project_entry({"name": "Y", "window_name": "Y", "api_key": "k", "prompt": "özel"})
ok(e.get("prompt") == "özel" and e["engine"] == "claude", "dolu prompt yazılır, motor varsayılanı claude")
proj = {"name": "Okul", "window_name": "Okul", "api_key": "dpk_eski", "project_dir": "", "engine": "claude",
        "enabled": False, "mode": "prompt", "prompt": "eski", "ozel_alan": 7}
cm.apply_edit(proj, {"name": "Okul 2", "window_name": "Okul 2", "api_key": "dpk_yeni", "project_dir": "/d",
                     "engine": "claude"})
ok(proj["mode"] == "prompt", "düzenleme kipi KORUR")
ok(proj["enabled"] is False and proj["ozel_alan"] == 7, "düzenleme ekranın bilmediği alanları korur")
ok(proj["name"] == "Okul 2" and proj["api_key"] == "dpk_yeni" and "prompt" not in proj,
   "düzenlenen alanlar yazıldı, boşaltılan prompt kaldırıldı")

print("── sunucudan içe aktarma (orchestrator/config)")
mevcut = [{"api_base": CLAW, "projects": [
    {"name": "Kod", "window_name": "Kod", "api_key": "k1", "project_dir": "/k", "engine": "claude", "enabled": True},
    {"name": "Istem", "window_name": "Istem", "api_key": "k2", "project_dir": "", "engine": "claude", "enabled": True,
     "mode": "prompt", "prompt": "korunur"},
    {"name": "Cevrilecek", "window_name": "Cevrilecek", "api_key": "k3", "project_dir": "", "engine": "claude",
     "enabled": False}]}]
gelen = [{"api_base": CLAW, "projects": [
    {"name": "Kod", "api_key": "k1", "window_name": "Kod", "project_dir": "", "enabled": True, "kind": "code"},
    {"name": "Istem", "api_key": "k2", "window_name": "Istem", "project_dir": "", "enabled": True, "kind": "code"},
    {"name": "Cevrilecek", "api_key": "k3", "window_name": "Cevrilecek", "project_dir": "", "enabled": True,
     "kind": "prompt"},
    {"name": "YeniIstem", "api_key": "k4", "window_name": "YeniIstem", "project_dir": "", "enabled": True,
     "kind": "prompt"},
    {"name": "YeniKod", "api_key": "k5", "window_name": "YeniKod", "project_dir": "", "enabled": True},
    {"name": "EskiSunucu", "api_key": "k6", "window_name": "EskiSunucu", "project_dir": "", "enabled": True,
     "kind": "bilinmeyen"}]}]
apis, added = cm.import_apis(copy.deepcopy(mevcut), copy.deepcopy(gelen))
by = {p["name"]: p for p in apis[0]["projects"]}
ok("mode" not in by["Kod"] and cm.project_mode(by["Kod"]) == "code", "kod projesi kod kalır (alan eklenmez)")
ok(by["Istem"]["mode"] == "prompt", "yerelde prompt olan proje kind=code ile GERİ ALINMAZ")
ok(by["Istem"]["prompt"] == "korunur", "gelen veride prompt alanı yoksa yerel prompt korunur")
ok(by["Cevrilecek"]["mode"] == "prompt", "var olan kod projesi kind=prompt ile prompt olur")
ok(by["Cevrilecek"]["enabled"] is False, "içe aktarma etkin/duraklatılmış durumunu değiştirmez")
ok(by["YeniIstem"]["mode"] == "prompt" and by["YeniIstem"]["enabled"] is True, "yeni istem projesi prompt doğar")
ok(by["YeniKod"]["mode"] == "code", "kind yoksa yeni proje code doğar")
ok(by["EskiSunucu"]["mode"] == "code", "bilinmeyen tür code sayılır (araçsız kip yalnız açık prompt ile)")
ok(by["Kod"]["project_dir"] == "", "eski içe aktarma kuralı aynen: gelen alan yazılır")
ok([a["name"] for a in added] == ["Kod", "Istem", "Cevrilecek", "YeniIstem", "YeniKod", "EskiSunucu"],
   "eklenenler listesi (ekrandaki bilgi penceresi için)")
apis, _ = cm.import_apis([], [{"api_base": "", "projects": [{"name": "x"}]},
                              {"api_base": CLAW, "projects": [{"name": ""}, {"name": "Tek", "prompt": "  "}]}])
ok(len(apis) == 1 and [p["name"] for p in apis[0]["projects"]] == ["Tek"] and "prompt" not in apis[0]["projects"][0],
   "adressiz grup ve adsız proje atlanır, boş prompt yazılmaz")

print("── kipi değiştirme (set_project_mode)")
liste = [{"api_base": CLAW, "projects": [{"name": "A"}, {"name": "B", "mode": "prompt"}]},
         {"api_base": "https://baska.invalid/api/dev", "projects": [{"name": "Iki"}, {"name": "C"}]},
         {"api_base": CLAW, "projects": [{"name": "Iki"}]}]
ok(cm.set_project_mode(liste, "A", "prompt") is None and liste[0]["projects"][0]["mode"] == "prompt", "kip yerinde değişir")
ok(cm.set_project_mode(liste, "B", "code") is None and liste[0]["projects"][1]["mode"] == "code", "prompt → code")
ok("yok" in (cm.set_project_mode(liste, "a", "prompt") or ""), "ad büyük/küçük harfe duyarlı tam eşleşir")
ok("2 proje" in (cm.set_project_mode(liste, "Iki", "prompt") or ""), "birden çok eşleşme hata")
ok("code ya da prompt" in (cm.set_project_mode(liste, "C", "kod") or ""), "geçersiz kip hata")
ok("mode" not in liste[1]["projects"][1], "hatalı çağrı hiçbir kaydı değiştirmez")

print("── ekran yolları yardımcıları kullanır")
src_add = inspect.getsource(cm.ConfigManager._add_project)
src_edit = inspect.getsource(cm.ConfigManager._edit_project)
src_imp = inspect.getsource(cm.ConfigManager._import_json)
ok("new_project_entry(" in src_add, "yeni proje new_project_entry ile (kip code)")
ok("apply_edit(" in src_edit and 'proj["name"] =' not in src_edit, "düzenleme apply_edit ile (yerinde, kip korunur)")
ok("import_apis(" in src_imp, "içe aktarma import_apis ile (tür → kip)")
ok("mode_label(" in inspect.getsource(cm.ProjectCard.__init__), "kart istem kipini gösterir")

print("── komut satırı: proje-kipi (ayrı süreç, geçici HOME)")
home = tempfile.mkdtemp(prefix="acr-cm-mode-")
scripts = os.path.join(home, "scripts")
os.makedirs(scripts)
cfg_path = os.path.join(scripts, "acr-claw-projects.json")
lock_path = os.path.join(scripts, ".config-manager.lock")
# tkinter'siz ortam: komut satırı ekran kütüphanesini YÜKLEMEMELİ (sunucuda ve ajansız kurulumda da çalışsın)
notk = os.path.join(home, "notk")
os.makedirs(notk)
with open(os.path.join(notk, "tkinter.py"), "w") as f:
    f.write("raise ImportError('tkinter bu testte yok')\n")


def write_cfg(data):
    with open(cfg_path, "w") as f:
        json.dump(data, f, ensure_ascii=False, indent=2)
    os.chmod(cfg_path, 0o600)


def run(*args, runner=False):
    env = dict(os.environ, HOME=home, PYTHONPATH=notk)
    env.pop("ACR_CLAW_ONIZLEME", None)
    env.pop("ACR_CLAW_RUNNER", None)
    if runner:
        env["ACR_CLAW_RUNNER"] = "1"  # runner'ın ajan oturumu (mac.sh claude'u bununla başlatır)
    p = subprocess.run([sys.executable, CM_PATH, "proje-kipi"] + list(args), capture_output=True, text=True,
                       env=env, timeout=30)
    return p.returncode, p.stdout, p.stderr


def read_cfg():
    with open(cfg_path) as f:
        return json.load(f)


base = {"prompt": "genel", "machine": "ofis", "apis": [
    {"api_base": CLAW, "projects": [
        {"name": "Okul İstem", "api_key": "dpk_a", "engine": "claude", "enabled": True},
        {"name": "Kod", "api_key": "dpk_b", "engine": "claude", "enabled": True, "mode": "code"}]},
    {"api_base": "https://baska.invalid/api/dev", "projects": [
        {"name": "Çift", "api_key": "dpk_c"}, {"name": "Garip", "api_key": "dpk_d", "mode": "promt"}]},
    {"api_base": CLAW, "projects": [{"name": "Çift", "api_key": "dpk_e"}]}]}
write_cfg(base)

rc, out, err = run("liste")
ok(rc == 0 and out.splitlines() == ["Okul İstem\tcode", "Kod\tcode", "Çift\tcode", "Garip\tpromt", "Çift\tcode"],
   "liste: ad<TAB>kip (alan yoksa code, geçersiz olduğu gibi)", out + err)

rc, out, err = run("Okul İstem", "prompt")
data = read_cfg()
ok(rc == 0 and "Okul İstem → prompt" in out, "kip prompt yapıldı", out + err)
ok(data["apis"][0]["projects"][0]["mode"] == "prompt", "ayar dosyasına yazıldı")
want = copy.deepcopy(base)
want["apis"][0]["projects"][0]["mode"] = "prompt"
ok(data == want, "başka hiçbir alan ve proje değişmedi")
ok(stat.S_IMODE(os.stat(cfg_path).st_mode) == 0o600, "dosya izni korundu (600; anahtarlar içerir)")
ok(not os.path.exists(lock_path), "komut bitince kilit bırakıldı")
ok(not [n for n in os.listdir(scripts) if n.endswith(".tmp")], "yarım geçici dosya kalmadı (atomik yazım)")

rc, out, err = run("Okul İstem", "code")
ok(rc == 0 and read_cfg()["apis"][0]["projects"][0]["mode"] == "code", "geri code yapılabilir (yalnız komut satırından)")

for args, label in [(("Yok", "prompt"), "olmayan ad"), (("Çift", "prompt"), "birden çok eşleşen ad"),
                    (("Kod", "kod"), "geçersiz kip"), (("Kod",), "eksik argüman"), ((), "argümansız"),
                    (("Kod", "prompt", "fazla"), "fazla argüman")]:
    before = read_cfg()
    rc, out, err = run(*args)
    ok(rc == 2 and read_cfg() == before, label + " → hata (2), dosya değişmedi", (rc, out, err))
rc, out, err = run("Çift", "prompt")
ok("2 proje" in err, "çift ad iletisi neden söyler", err)

print("── komut satırı: runner'ın ajan oturumundan yazılmaz (Astra, 13.12.2026)")
before = read_cfg()
rc, out, err = run("Kod", "prompt", runner=True)
ok(rc != 0 and "ACR_CLAW_RUNNER=1" in err, "ACR_CLAW_RUNNER=1 iken kip yazımı reddedilir (Türkçe ileti)", (rc, err))
ok(read_cfg() == before and not os.path.exists(lock_path), "dosya değişmedi, kilit alınmadı")
rc, out, err = run("liste", runner=True)
ok(rc == 0 and "Kod\tcode" in out, "ACR_CLAW_RUNNER=1 iken liste serbest", (rc, out, err))

print("── komut satırı: ekran açıkken yazılmaz")
gui = subprocess.Popen([sys.executable, "-c", "import time; time.sleep(30)", "config-manager.py"])
try:
    with open(lock_path, "w") as f:
        f.write(str(gui.pid))
    before = read_cfg()
    rc, out, err = run("Kod", "prompt")
    ok(rc == 2 and "penceresi açık" in err, "canlı ekran kilidi → hata", (rc, err))
    ok(read_cfg() == before, "ekran açıkken dosya değişmedi")
    with open(lock_path) as f:
        ok(f.read().strip() == str(gui.pid), "ekranın kilidine dokunulmadı")
    rc, out, err = run("liste")
    ok(rc == 0, "liste ekran açıkken de çalışır (yalnız okur)")
finally:
    gui.kill()
    gui.wait()
dead = subprocess.Popen(["true"])
dead.wait()
with open(lock_path, "w") as f:
    f.write(str(dead.pid))
rc, out, err = run("Kod", "prompt")
ok(rc == 0 and read_cfg()["apis"][0]["projects"][1]["mode"] == "prompt", "bayat kilit (ölü PID) yazmayı engellemez", err)
ok(not os.path.exists(lock_path), "bayat kilit temizlendi")

print("── komut satırı: ayar dosyası yoksa ya da bozuksa")
os.remove(cfg_path)
rc, out, err = run("liste")
ok(rc == 2 and "okunamadı" in err, "dosya yok → liste hata", err)
rc, out, err = run("Kod", "prompt")
ok(rc == 2 and not os.path.exists(cfg_path), "dosya yok → yazım hatası, dosya oluşturulmaz", err)
with open(cfg_path, "w") as f:
    f.write("{bozuk")
rc, out, err = run("Kod", "prompt")
with open(cfg_path) as f:
    ok(rc == 2 and f.read() == "{bozuk", "bozuk dosyanın üzerine yazılmaz")

print(f"\n{PASS} geçti, {FAIL} kaldı")
sys.exit(1 if FAIL else 0)
