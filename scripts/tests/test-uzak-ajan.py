#!/usr/bin/env python3
"""Uzak ajan köprüsü testleri (07.11.2026; paralel düzen 08.11.2026): scripts/linux/ajan/ajan.py (kopru, baslatici,
calistir) ve scripts/uzak-ajan.sh (Mac istemcisi). Sahte systemctl ve sahte claude ile; ağa, gerçek systemd'ye ve gerçek
Claude'a dokunmaz. Proje klonları gerçek git depolarıdır (worktree kurulumu gerçekten denenir).
Kullanım: python3 scripts/tests/test-uzak-ajan.py"""
import json
import os
import re
import subprocess
import sys
import tempfile
import time

KOK_DEPO = os.path.abspath(os.path.join(os.path.dirname(os.path.abspath(__file__)), ".."))
AJAN = os.path.join(KOK_DEPO, "linux", "ajan", "ajan.py")
ISTEMCI = os.path.join(KOK_DEPO, "uzak-ajan.sh")
gecti = kaldi = 0


def kontrol(kosul, ad, ek=""):
    global gecti, kaldi
    if kosul:
        gecti += 1; print("  ✓ " + ad)
    else:
        kaldi += 1; print("  ✗ " + ad + (f" — {ek}" if ek else ""))


T = os.path.realpath(tempfile.mkdtemp(prefix="uzak-ajan-test."))
KOK = os.path.join(T, "kok")
for d in ("istek", "durum", "cikti", "kabul"):
    os.makedirs(os.path.join(KOK, d))
ISLER = os.path.join(T, "isler"); os.makedirs(ISLER)


def git_deposu(yol_):
    os.makedirs(yol_)
    g = ["git", "-C", yol_, "-c", "user.email=t@t", "-c", "user.name=t"]
    subprocess.run(["git", "init", "-q", "-b", "main", yol_], check=True)
    open(os.path.join(yol_, ".gitignore"), "w").write("node_modules/\nCLAUDE.md\n.env\ncikti/\n")
    open(os.path.join(yol_, "README"), "w").write("depo\n")
    subprocess.run(g + ["add", "-A"], check=True); subprocess.run(g + ["commit", "-qm", "ilk"], check=True)
    os.makedirs(os.path.join(yol_, "node_modules", "paket"))
    open(os.path.join(yol_, "node_modules", "paket", "index.js"), "w").write("module.exports = 1;\n")
    os.makedirs(os.path.join(yol_, "alt", "node_modules"))
    open(os.path.join(yol_, "alt", "node_modules", "b.js"), "w").write("b\n")
    open(os.path.join(yol_, "CLAUDE.md"), "w").write("# proje kuralları\n")
    open(os.path.join(yol_, ".env"), "w").write("SIR=gizli\n")


PROJE = os.path.join(T, "klon"); git_deposu(PROJE)
BASKA = os.path.join(T, "baska"); git_deposu(BASKA)
json.dump({"reklam": {"dizin": PROJE}, "baska": {"dizin": BASKA}}, open(os.path.join(T, "projeler.json"), "w"))
open(os.path.join(T, "genel.md"), "w").write("GENEL İSTEM\n")
AKTIF = os.path.join(T, "aktif")          # sahte systemctl: burada adı geçen birimler "active"
SCLOG = os.path.join(T, "systemctl.log")
CLLOG = os.path.join(T, "claude.log")
SINIR = os.path.join(T, "sinir.json")
open(AKTIF, "w").close()

ortam = {"PATH": "/usr/bin:/bin:/usr/local/bin:/opt/homebrew/bin", "AJAN_KOK": KOK,
         "AJAN_PROJELER": os.path.join(T, "projeler.json"), "AJAN_GENEL_ISTEM": os.path.join(T, "genel.md"),
         "AJAN_SYSTEMCTL": os.path.join(T, "systemctl"), "AJAN_CLAUDE": os.path.join(T, "claude"),
         "AJAN_ISLER": ISLER, "AJAN_SINIR": SINIR,
         "AJAN_IZLE_BEKLE": "1", "AJAN_DAKIKADA_EN_COK": "1000", "ACR_CLAW_LOCK_ROOT": os.path.join(T, "kilitler"),
         "AJAN_CGROUP_PROCS": os.path.join(T, "cgroup.procs"), "HOME": T, "AJAN_KUM_DENETIMI": "0"}
open(os.path.join(T, "cgroup.procs"), "w").close()   # sahte cgroup: çalıştırıcıdan başka süreç yok

# Sahte systemctl: start → işi hemen (eşzamanlı) çalıştırır; is-active/show/list-units → AKTIF dosyasına bakar;
# AKTIF.liste-hata varsa list-units, AKTIF.baslatma-hata varsa start hata verir; stop → AKTIF'ten siler.
open(ortam["AJAN_SYSTEMCTL"], "w").write(f"""#!/bin/bash
echo "$*" >> {SCLOG}
case "$1" in
  is-active) grep -qx "$2" {AKTIF} && echo active || echo inactive ;;
  show) u="${{@: -1}}"; d=$(grep -m1 "^$u " {AKTIF}.durum 2>/dev/null | cut -d" " -f2)
        [ "$d" = hata ] && exit 1
        if grep -qx "$u" {AKTIF}; then echo ActiveState=${{d:-active}}; echo ControlGroup=/sahte; else echo ActiveState=inactive; echo ControlGroup=; fi ;;
  list-units) [ -e {AKTIF}.liste-hata ] && exit 1
        while read -r u; do [ -n "$u" ] && echo "$u loaded active running sahte"; done < {AKTIF} ;;
  start) [ -e {AKTIF}.baslatma-hata ] && exit 1
         b="${{3#acr-claw-ajan@}}"; b="${{b%.service}}"; grep -qx "$3" {AKTIF} || {sys.executable} -I {AJAN} calistir "$b"
         exit 0 ;;   # --no-block: işin sonucu systemctl'in çıkışına yansımaz
  stop) grep -vx "$2" {AKTIF} > {AKTIF}.y; mv {AKTIF}.y {AKTIF} ;;
esac
""")
# Sahte claude: argümanları, çalışma klasörünü ve iş ortamını kaydeder; istemde "SORU" varsa soru sorar.
open(ortam["AJAN_CLAUDE"], "w").write(f"""#!/bin/bash
python3 -c 'import json,os,sys; print(json.dumps({{"arg": " ".join(sys.argv[1:]), "cwd": os.getcwd(), "port": os.environ.get("AJAN_PORT_TABANI"), "yuva": os.environ.get("AJAN_YUVA"), "zincir": os.environ.get("AJAN_ZINCIR"), "ana": os.environ.get("AJAN_ANA_KLON")}}))' "$@" >> {CLLOG}
istem=$(cat)
echo '{{"type":"system","subtype":"init"}}'
echo '{{"type":"assistant","message":{{"content":[{{"type":"text","text":"Başlıyorum"}},{{"type":"tool_use","name":"Bash","input":{{"command":"npm test"}}}}]}}}}'
if printf '%s' "$istem" | grep -q SORU; then r='SORU: A mı B mi?'; else r="Rapor: $istem bitti"; fi
python3 -c 'import json,sys; print(json.dumps({{"type":"result","is_error":False,"result":sys.argv[1],"duration_ms":1500,"total_cost_usd":0.01}}))' "$r"
""")
os.chmod(ortam["AJAN_SYSTEMCTL"], 0o755); os.chmod(ortam["AJAN_CLAUDE"], 0o755)


def kopru(komut, girdi=""):
    r = subprocess.run([sys.executable, "-I", AJAN, "kopru"], input=girdi, capture_output=True, text=True,
                       env={**ortam, "SSH_ORIGINAL_COMMAND": komut})
    return r.returncode, r.stdout.strip(), r.stderr.strip()


def baslatici():
    return subprocess.run([sys.executable, "-I", AJAN, "baslatici"], capture_output=True, text=True, env=ortam).returncode


def istemci(*args, girdi=""):
    r = subprocess.run(["bash", ISTEMCI, *args], input=girdi, capture_output=True, text=True,
                       env={**ortam, "AJAN_UZAK_KOMUT": f"{sys.executable} -I {AJAN} kopru"})
    return r.returncode, r.stdout, r.stderr


def durum(i):
    p = os.path.join(KOK, "durum", i + ".json")
    return json.load(open(p)) if os.path.exists(p) else None


def kabul(i):
    return json.load(open(os.path.join(KOK, "kabul", i, "istek.json")))


def sonuc(i):
    k = kabul(i)
    return json.load(open(os.path.join(KOK, "cikti", k["zincir"], i, "sonuc.json")))


def son_claude():
    return json.loads(open(CLLOG).read().splitlines()[-1])


def aktif(*birimler):
    open(AKTIF, "w").write("".join(f"acr-claw-ajan@{b}.service\n" if "@" not in b and "runner" not in b else b + "\n"
                                   for b in birimler))


print("=== uzak ajan köprüsü ===")
# 1. Başlat → başlatıcı → worktree → çalıştır → izle (istemci uçtan uca)
rc, out, err = istemci("baslat", "reklam", "-", girdi="Ses düzeltmesi yap")
is1 = out.strip()
kontrol(rc == 0 and re.fullmatch(r"\d{8}-\d{6}-[0-9a-f]{8}", is1), "baslat iş numarası döner", out + err)
kontrol(os.path.exists(os.path.join(KOK, "istek", ".tetik")), "baslat başlatıcıyı tetikler (.tetik)")
kontrol(baslatici() == 0, "başlatıcı koşar")
kontrol(durum(is1)["durum"] == "kabul", "geçerli istek kabul edilir")
k1 = kabul(is1); z1 = k1["zincir"]
kontrol(z1 == "reklam_" + is1[-8:] and k1["agir"] is False and k1["yuva"] == 1,
        "yeni iş kendi zincirini (<proje>_<8 hex>), hafif sınıfı ve 1. yuvayı alır", str(k1))
kontrol(f"start --no-block acr-claw-ajan@{z1}.service" in open(SCLOG).read(), "birim zincir adıyla başlatılır")
s1 = sonuc(is1)
kontrol(s1["durum"] == "bitti" and re.fullmatch(r"[0-9a-f-]{36}", s1["oturum"]), "iş biter, oturum kimliği yazılır")
AGAC1 = os.path.join(ISLER, z1)
cl = son_claude()
kontrol(cl["cwd"] == AGAC1 and f"--session-id {s1['oturum']}" in cl["arg"] and "--dangerously-skip-permissions" in cl["arg"]
        and "GENEL İSTEM" in cl["arg"], "Claude işin kendi worktree'sinde, yeni oturumla ve genel istemle çalışır", str(cl)[:300])
kontrol(cl["zincir"] == z1 and cl["ana"] == PROJE and cl["port"] == "21000", "işe zincir, ana klon ve yuvaya özel port tabanı verilir", str(cl))
wt = subprocess.run(["git", "-C", PROJE, "worktree", "list", "--porcelain"], capture_output=True, text=True).stdout
kontrol(f"worktree {AGAC1}" in wt and "detached" in wt, "zincirin klasörü ana klonun ayrık (detached) worktree'si", wt)
kontrol(os.path.isfile(os.path.join(AGAC1, "node_modules", "paket", "index.js")) and not os.path.islink(os.path.join(AGAC1, "node_modules"))
        and os.path.isfile(os.path.join(AGAC1, "alt", "node_modules", "b.js")), "node_modules klasörleri gerçek kopya olarak gelir")
kontrol(open(os.path.join(AGAC1, "CLAUDE.md")).read() == "# proje kuralları\n" and os.stat(os.path.join(AGAC1, ".env")).st_mode & 0o077 == 0
        and os.stat(os.path.join(AGAC1, "CLAUDE.md")).st_mode & 0o077 == 0,
        "CLAUDE.md ve .env yalnız sahibine açık kopyalanır (salt-okur Codex grubu okuyamaz)")
os.remove(os.path.join(AGAC1, "node_modules", "paket", "index.js"))
kontrol(os.path.isfile(os.path.join(PROJE, "node_modules", "paket", "index.js")), "worktree'deki node_modules değişikliği ana klonu etkilemez")
rc, out, err = istemci("izle", is1)
kontrol(rc == 0 and "ajan: Başlıyorum" in out and "araç Bash: npm test" in out and "Rapor: Ses düzeltmesi yap bitti" in out,
        "izle akışı okunur yazar ve raporu basar", out + err)

# 2. Devam → aynı oturum, aynı worktree, aynı zincir
rc, out, err = istemci("devam", is1, "-", girdi="Şimdi testleri genişlet")
is2 = out.strip()
baslatici()
cl = son_claude()
kontrol(rc == 0 and f"--resume {s1['oturum']}" in cl["arg"] and cl["cwd"] == AGAC1, "devam aynı oturumu aynı worktree'de sürdürür", str(cl)[:200])
kontrol(kabul(is2)["proje"] == "reklam" and kabul(is2)["zincir"] == z1, "devamın projesi ve zinciri önceki işin kabul kaydından gelir")
rc, out, _ = kopru(f"devam {is1}", "eski işe devam"); baslatici()
kontrol(durum(out)["durum"] == "ret" and "son işi değil" in durum(out)["neden"], "zincirin son işi olmayan işe devam reddedilir", str(durum(out)))

# 3. Soru → çıkış 4
rc, out, err = istemci("baslat", "reklam", "-", girdi="SORU sor")
is3 = out.strip(); baslatici()
rc, out, err = istemci("izle", is3)
kontrol(rc == 4 and "SORU: A mı B mi?" in out, "ajan soru sorunca izle 4 ile çıkar", f"rc={rc}")

# 4. Aynı istek kimliği ikinci iş açmaz
rc, a1, _ = kopru("baslat reklam 11111111-2222-3333-4444-555555555555", "X")
rc, a2, _ = kopru("baslat reklam 11111111-2222-3333-4444-555555555555", "X")
kontrol(a1 == a2, "aynı istek kimliği aynı işi döndürür (yeniden denemede çift iş yok)")
baslatici()

# 5. Retler
rc, i, _ = kopru("baslat yokproje", "X"); baslatici()
kontrol(durum(i).get("durum") == "ret", "izin listesinde olmayan proje reddedilir")
rc, out, err = istemci("izle", i)
kontrol(rc == 1 and "ret" in out and "izin listesinde yok" in out, "ret izlemede nedeniyle görünür", out)
for kom, ad in [("baslat ../x", "proje adında yol"), ("baslat REKLAM", "büyük harf proje"), ("izle ../../etc", "iş numarasında yol"),
                ("durum 20260101-000000-zzzzzzzz", "biçimsiz iş numarası"), ("rm -rf /", "bilinmeyen komut"), ("", "boş komut"),
                ("baslat reklam kötü;kimlik", "istek kimliğinde özel karakter"), ("izle %s x" % is1, "sayı olmayan satır"),
                ("baslat reklam agir agir", "çift seçenek"), ("baslat reklam 11111111-2222 agir fazla", "fazla argüman")]:
    rc, o, e = kopru(kom, "X")
    kontrol(rc != 0, f"geçersiz girdi reddedilir: {ad}", o + e)
rc, o, e = kopru("baslat reklam", "")
kontrol(rc != 0 and "boş" in e, "boş tarif reddedilir")
rc, o, e = kopru("baslat reklam", "x" * 200_001)
kontrol(rc != 0 and "uzun" in e, "çok uzun tarif reddedilir")
rc, o, e = istemci("baslat", "reklam", "-", "--hizli", girdi="x")
kontrol(rc == 2 and "bilinmeyen seçenek" in e, "istemci bilinmeyen seçeneği reddeder", e)

# 6. Paralel iş ve sıra
# 6a. İki iş çalışırken üçüncü iş reddedilmez, SIRADA bekler; yer açılınca başlar
aktif("reklam_aaaaaaaa", "baska_bbbbbbbb")                     # iki zincir sürüyor (kaydı yok: ağır sayılır)
rc, i_s, _ = kopru("baslat reklam", "üçüncü iş"); baslatici()
kontrol(durum(i_s) is None, "iki iş çalışırken yeni iş reddedilmez (durum yazılmaz)")
rc, out, _ = kopru(f"durum {i_s}")
o = json.loads(out)
kontrol(o["durum"] == "sirada" and "2 iş çalışıyor" in o["neden"], "sıradaki iş 'sirada' ve nedeniyle görünür", out)
rc, i_s2, _ = kopru("baslat baska", "dördüncü (hafif)"); baslatici()
kontrol(durum(i_s2) is None, "sıra kapalıyken arkadaki iş öne geçmez (eskiden yeniye)")
# İstemci izle: sıradayken nedenini bir kez yazar, yer açılınca iş başlar ve biter
pr = subprocess.Popen(["bash", ISTEMCI, "izle", i_s], stdout=subprocess.PIPE, stderr=subprocess.PIPE, text=True,
                      env={**ortam, "AJAN_UZAK_KOMUT": f"{sys.executable} -I {AJAN} kopru"})
time.sleep(3)
aktif("baska_bbbbbbbb"); baslatici()                          # bir zincir bitti
out_izle, err_izle = pr.communicate(timeout=60)
kontrol(pr.returncode == 0 and 1 <= out_izle.count("2 iş çalışıyor") <= 2 and "Rapor: üçüncü iş bitti" in out_izle,
        "izle sıra nedenini yazar (yinelemeden); yer açılınca iş başlar ve biter", out_izle + err_izle)
kontrol(durum(i_s)["durum"] == "kabul" and durum(i_s2) is None, "yer açılınca sıradaki EN ESKİ iş başlar; yeni başlayan da sayılır")
baslatici()
kontrol(durum(i_s2)["durum"] == "kabul", "bir sonraki taramada (öteki iş bitmiş) sıradaki iş başlar")
# 6b. Ağır iş sınırı: ağır zincir sürerken ikinci ağır iş bekler, arkasındaki hafif iş beklemez
open(AKTIF, "w").close()
rc, i_a1, _ = kopru("baslat reklam 22222222-0000-0000-0000-000000000001 agir", "uzun video"); baslatici()
kontrol(kabul(i_a1)["agir"] is True, "--agir bayrağıyla açılan iş ağır sayılır")
aktif(kabul(i_a1)["zincir"])                                   # ağır iş hâlâ sürüyor say
rc, i_a2, _ = kopru("baslat reklam", "Remotion ile render al"); rc, i_h, _ = kopru("baslat baska", "metin düzelt"); baslatici()
o = json.loads(kopru(f"durum {i_a2}")[1])
kontrol(durum(i_a2) is None and "ağır render sınırı" in o["neden"], "tarifinde render geçen iş ağır sayılır ve ağır sınırında bekler", str(o))
kontrol(durum(i_h)["durum"] == "kabul" and kabul(i_h)["yuva"] == 2, "ağır işin arkasındaki hafif iş beklemez, boş yuvayı alır", str(durum(i_h)))
cl = son_claude()
kontrol(cl["port"] == "22000", "2. yuvanın port tabanı ayrıdır (iş başına port)", str(cl))
aktif(kabul(i_a1)["zincir"], kabul(i_h)["zincir"])
rc, i_x3, _ = kopru("baslat baska", "x"); baslatici()
kontrol(durum(i_x3) is None and durum(i_a2) is None, "toplam sınır dolu: ağır ve hafif iş birlikte bekler")
open(AKTIF, "w").close(); baslatici()
kontrol(durum(i_a2)["durum"] == "kabul" and durum(i_x3)["durum"] == "kabul", "yer açılınca bekleyen ağır ve hafif iş başlar")
# Ağır zincirin bayraksız devamı da ağırdır (Astra F3)
open(AKTIF, "w").close()
rc, i_ad, _ = kopru(f"devam {i_a1}", "metni düzelt"); baslatici()
kontrol(kabul(i_ad)["agir"] is True, "ağır zincire bayraksız devam ağır sayılır")
# 6c. Sınır dosyası: en_cok 1 → ikinci iş bekler; bozuk dosya varsayılana döner
json.dump({"en_cok": 1, "en_cok_agir": 1}, open(SINIR, "w"))
aktif("baska_cccccccc")
rc, i_t1, _ = kopru("baslat reklam", "tek yuva"); baslatici()
kontrol(durum(i_t1) is None and "en çok 1" in json.loads(kopru(f"durum {i_t1}")[1])["neden"], "sınır dosyası en çok iş sayısını belirler")
open(SINIR, "w").write("{bozuk")
baslatici()
kontrol(durum(i_t1)["durum"] == "kabul", "sınır dosyası bozuksa varsayılan (2 iş) kullanılır")
os.remove(SINIR); open(AKTIF, "w").close()
# 6d. Birim durumu ölçülemezse hiçbir iş başlamaz (temkinli)
open(AKTIF + ".liste-hata", "w").close()
rc, i_l, _ = kopru("baslat reklam", "ölçülemez"); baslatici()
kontrol(durum(i_l) is None and "ölçülemedi" in json.loads(kopru(f"durum {i_l}")[1])["neden"], "birimler sayılamazsa iş başlatılmaz, sırada kalır")
os.remove(AKTIF + ".liste-hata"); baslatici()
kontrol(durum(i_l)["durum"] == "kabul", "ölçüm dönünce iş başlar")
# 6d2. systemd birimi başlatamazsa iş kabulde asılı kalmaz, açık nedenle reddedilir
open(AKTIF + ".baslatma-hata", "w").close()
rc, i_bh, _ = kopru("baslat reklam", "başlatılamaz"); baslatici()
kontrol(durum(i_bh)["durum"] == "ret" and "başlatılamadı" in durum(i_bh)["neden"], "birim başlatılamazsa iş açık nedenle reddedilir")
os.remove(AKTIF + ".baslatma-hata")
# 6d3. Eski düzen birimi (zincir = proje) sürerken yeni iş başlamaz (eski ad alanı bütün çıktılara yazabilir; Astra F1)
aktif("reklam")
rc, i_es, _ = kopru("baslat baska", "eski sürerken"); baslatici()
o = json.loads(kopru(f"durum {i_es}")[1])
kontrol(durum(i_es) is None and "eski düzen işi sürüyor" in o["neden"], "eski düzen işi sürerken yeni iş bekler", str(o))
open(AKTIF, "w").close(); baslatici()
kontrol(durum(i_es)["durum"] == "kabul", "eski düzen işi bitince bekleyen iş başlar")
# 6d4. Kum denetimi: birim kısıtları yoksa (salt-okur sistem, PID ad alanı) çalıştırıcı işi başlatmaz (Astra F4)
r = subprocess.run([sys.executable, "-I", AJAN, "calistir", kabul(i_es)["zincir"]], capture_output=True, text=True,
                   env={**ortam, "AJAN_KUM_DENETIMI": "1"})
kontrol(r.returncode == 3 and "kısıtları eksik" in r.stderr, "kısıtsız ortamda çalıştırıcı işi başlatmaz", r.stderr)
# 6d5. Bakım işareti (kurulum sürüyor): yeni iş başlamaz, durdurma yine işlenir (Astra F5)
rc, i_bk, _ = kopru("baslat reklam", "bakımda"); rc, i_bd, _ = kopru("baslat baska", "durdurulacak")
baslatici(); zbd = kabul(i_bd)["zincir"]
os.remove(os.path.join(KOK, "cikti", zbd, i_bd, "sonuc.json")); aktif(zbd)
open(os.path.join(KOK, "kabul", ".bakim"), "w").close()
rc, i_bk2, _ = kopru("baslat reklam", "bakımda yeni"); kopru(f"durdur {i_bd}"); baslatici()
o = json.loads(kopru(f"durum {i_bk2}")[1])
kontrol(durum(i_bk2) is None and "bakım" in o["neden"], "bakım işareti varken yeni iş başlamaz, nedeni görünür", str(o))
kontrol(json.loads(kopru(f"durum {i_bd}")[1])["durum"] == "durduruldu", "bakımdayken durdurma işlenir")
os.remove(os.path.join(KOK, "kabul", ".bakim")); open(AKTIF, "w").close(); baslatici()
kontrol(durum(i_bk2)["durum"] == "kabul", "bakım bitince bekleyen iş başlar")
# 6e. Zincirin önceki işi hâlâ kapanırken gelen devam bekler, reddedilmez
aktif(z1)
rc, i_dv, _ = kopru(f"devam {is2}", "devam ederken birim kapanıyor"); baslatici()
kontrol(durum(i_dv) is None and "kapanmadı" in json.loads(kopru(f"durum {i_dv}")[1])["neden"], "aynı zincirin birimi sürerken devam sırada bekler")
open(AKTIF, "w").close(); baslatici()
kontrol(durum(i_dv)["durum"] == "kabul" and son_claude()["cwd"] == AGAC1, "birim boşalınca devam aynı worktree'de başlar")

# 7. Durdur: yalnız zincirin SON işi ve birim çalışıyorsa; öteki zincirin birimine dokunulmaz
rc, i_g, _ = kopru("baslat reklam", "uzun"); baslatici()
zg = kabul(i_g)["zincir"]
os.remove(os.path.join(KOK, "cikti", zg, i_g, "sonuc.json"))   # iş hâlâ sürüyor: sonucu yok
aktif(zg, z1)
kopru(f"durdur {i_g}"); baslatici()
log = open(SCLOG).read()
kontrol(f"stop acr-claw-ajan@{zg}.service" in log and f"stop acr-claw-ajan@{z1}.service" not in log,
        "durdurma yalnız o işin zincir birimini durdurur; öteki iş sürer")
kontrol(open(AKTIF).read().strip() == f"acr-claw-ajan@{z1}.service", "öteki zincirin birimi çalışmaya devam eder")
rc, out, _ = kopru(f"durum {i_g}")
kontrol(json.loads(out)["durum"] == "durduruldu", "durdurulan iş 'durduruldu' görünür")
n_stop = open(SCLOG).read().count("stop ")
kopru(f"durdur {is1}"); baslatici()
kontrol(open(SCLOG).read().count("stop ") == n_stop, "eski (son olmayan) işin durdurma isteği çalışan birimi durdurmaz")
open(AKTIF, "w").close()

# 8. Devam kuralları
rc, i_r, _ = kopru("baslat yokproje", "x"); baslatici()
rc, i_d, _ = kopru(f"devam {i_r}", "devam et"); baslatici()
kontrol(durum(i_d)["durum"] == "ret", "kabul edilmemiş işe devam reddedilir")
rc, i_x, _ = kopru(f"devam {i_dv}", "x")
j = json.load(open(os.path.join(KOK, "istek", i_x, "istek.json"))); j["proje"] = "baska"
json.dump(j, open(os.path.join(KOK, "istek", i_x, "istek.json"), "w")); baslatici()
kontrol(kabul(i_x)["proje"] == "reklam" and kabul(i_x)["zincir"] == z1,
        "devamın projesi istekten değil, önceki işin kabul kaydından alınır")
json.dump([], open(os.path.join(KOK, "cikti", z1, i_x, "sonuc.json"), "w"))
rc, i_z, _ = kopru(f"devam {i_x}", "x"); r = baslatici()
kontrol(r == 0 and durum(i_z)["durum"] == "ret", "bozuk sonuç dosyası ([]) başlatıcıyı düşürmez, devam reddedilir")

# 8b. Kabulden sonra istek değiştirilse de çalıştırıcı root'un kopyasını kullanır (TOCTOU)
rc, i_t, _ = kopru("baslat reklam", "ÖZGÜN TARİF")
baslatici()   # kabul anında root kopyası alınır; sahte systemctl işi hemen çalıştırır
open(os.path.join(KOK, "istek", i_t, "istem.md"), "w").write("DEĞİŞTİRİLMİŞ TARİF")
kontrol(open(os.path.join(KOK, "kabul", i_t, "istem.md")).read().strip() == "ÖZGÜN TARİF", "kabul kopyası istekten bağımsız kalır")
kontrol("ÖZGÜN TARİF" in (sonuc(i_t).get("son_mesaj") or ""), "çalıştırıcı kabul kopyasındaki tarifi kullandı")

# 8c. FIFO istek dosyası başlatıcıyı askıda bırakmaz
rc, i_f, _ = kopru("baslat reklam", "fifo")
os.remove(os.path.join(KOK, "istek", i_f, "istem.md")); os.mkfifo(os.path.join(KOK, "istek", i_f, "istem.md"))
r = subprocess.run([sys.executable, "-I", AJAN, "baslatici"], capture_output=True, text=True, env=ortam, timeout=20)
kontrol(r.returncode == 0 and durum(i_f)["durum"] == "ret", "FIFO tarif dosyası askıda bırakmadan reddedilir")

# 9. Sembolik bağlı istek dosyası okunmaz (root, bağ izlemez)
rc, i_l2, _ = kopru("baslat reklam", "bağ")
os.remove(os.path.join(KOK, "istek", i_l2, "istek.json"))
os.symlink(os.path.join(T, "projeler.json"), os.path.join(KOK, "istek", i_l2, "istek.json")); baslatici()
kontrol(durum(i_l2).get("neden") == "istek okunamadı", "sembolik bağlı istek dosyası reddedilir")

# 10. Getir: işin worktree'sinden ya da (proje adıyla) ana klondan; dışarısı, .git ve .env verilmez
os.makedirs(os.path.join(AGAC1, "cikti", "son video"))
open(os.path.join(AGAC1, "cikti", "son video", "reklam 1.mp4"), "wb").write(b"\x00\x01VIDEO\xff" * 1000)
os.makedirs(os.path.join(PROJE, "cikti")); open(os.path.join(PROJE, "cikti", "ana.mp4"), "wb").write(b"ANA")
open(os.path.join(T, "disarisi.txt"), "w").write("dışarısı")
os.symlink(os.path.join(T, "disarisi.txt"), os.path.join(AGAC1, "bag.txt"))
yerel = os.path.join(T, "indirilen.mp4")
rc, out, err = istemci("getir", is1, "cikti/son video/reklam 1.mp4", yerel)
kontrol(rc == 0 and open(yerel, "rb").read() == b"\x00\x01VIDEO\xff" * 1000, "getir işin worktree'sinden boşluklu adlı ikili dosyayı çeker", out + err)
rc, out, err = istemci("getir", is2, "cikti/son video/reklam 1.mp4", yerel + "2")
kontrol(rc == 0, "getir aynı zincirin devam işiyle de aynı klasörü okur", out + err)
rc, out, err = istemci("getir", "reklam", "cikti/ana.mp4", yerel + "3")
kontrol(rc == 0 and open(yerel + "3", "rb").read() == b"ANA", "getir proje adıyla ana klondan okur (eski işlerin çıktıları)", out + err)
rc, out, err = istemci("getir", i_h, "cikti/son video/reklam 1.mp4", os.path.join(T, "x"))
kontrol(rc != 0 and not os.path.exists(os.path.join(T, "x")), "getir başka zincirin işiyle bu dosyayı vermez (iş başına klasör)", out + err)
for yolu, ad in [("../disarisi.txt", "üst klasöre çıkış"), (os.path.join(T, "disarisi.txt"), "mutlak yol"),
                 ("bag.txt", "dışarı gösteren bağ"), (".env", ".env"), (".git", ".git"), ("cikti/yok.mp4", "olmayan dosya")]:
    rc, out, err = istemci("getir", is1, yolu, os.path.join(T, "x"))
    kontrol(rc != 0 and not os.path.exists(os.path.join(T, "x")), f"getir reddeder: {ad}", out + err)
for hedef, ad in [("yokproje", "izin listesinde olmayan proje"), (i_r, "kabul edilmemiş iş"), ("20990101-000000-aaaaaaaa", "olmayan iş")]:
    rc, out, err = istemci("getir", hedef, "a", os.path.join(T, "x"))
    kontrol(rc != 0 and not os.path.exists(os.path.join(T, "x")), f"getir reddeder: {ad}", out + err)
os.makedirs(os.path.join(T, "dis-klasor")); open(os.path.join(T, "dis-klasor", "gizli.txt"), "w").write("dışarısı")
os.symlink(os.path.join(T, "dis-klasor"), os.path.join(AGAC1, "ara-bag"))
rc, out, err = istemci("getir", is1, "ara-bag/gizli.txt", os.path.join(T, "y"))
kontrol(rc != 0 and not os.path.exists(os.path.join(T, "y")), "getir: aradaki bağ üzerinden dışarı çıkılmaz", out + err)

# 12. Astra 2. tur
rc, i_o, _ = kopru("baslat reklam", "oturum denemesi"); baslatici()
sp = os.path.join(KOK, "cikti", kabul(i_o)["zincir"], i_o, "sonuc.json"); so = json.load(open(sp))
so["oturum"] = "00000000-0000-0000-0000-000000000000"; json.dump(so, open(sp, "w"))
rc, i_o2, _ = kopru(f"devam {i_o}", "devam"); baslatici()
kontrol("uyuşmuyor" in durum(i_o2).get("neden", ""), "sonuçtaki oturum değiştirilmişse devam reddedilir")
n_cl = len(open(CLLOG).read().splitlines())
rc, i_e, _ = kopru("baslat reklam", "erken"); kopru(f"durdur {i_e}"); baslatici()
kontrol(durum(i_e).get("neden") == "başlamadan durduruldu" and len(open(CLLOG).read().splitlines()) == n_cl,
        "başlamadan (sıradayken) durdurulan iş çalıştırılmaz")
r = subprocess.run([sys.executable, "-I", AJAN, "kopru"], input="x", capture_output=True, text=True,
                   env={**ortam, "AJAN_DAKIKADA_EN_COK": "1", "SSH_ORIGINAL_COMMAND": "baslat reklam"})
kontrol(r.returncode != 0 and "çok sık" in r.stderr, "dakikalık istek sınırı aşılınca reddedilir", r.stderr)

# 13. Eski düzen (08.11.2026 öncesi işler): zincir = proje, çalışma klasörü ana klon; klon kilidi runner ile ORTAK
sys.path.insert(0, os.path.dirname(AJAN))
for ad_, deger in (("ACR_CLAW_LOCK_ROOT", ortam["ACR_CLAW_LOCK_ROOT"]), ("AJAN_KOK", KOK), ("AJAN_ISLER", ISLER),
                   ("AJAN_PROJELER", ortam["AJAN_PROJELER"]), ("AJAN_SYSTEMCTL", ortam["AJAN_SYSTEMCTL"])):
    os.environ[ad_] = deger
import importlib; ajan_mod = importlib.import_module("ajan")
ESKI = "20261107-120000-0e0e0e0e"; OTUR = "12345678-1234-1234-1234-123456789abc"
os.makedirs(os.path.join(KOK, "istek", ESKI)); open(os.path.join(KOK, "istek", ESKI, "istem.md"), "w").write("eski\n")
json.dump({"tur": "baslat", "proje": "reklam"}, open(os.path.join(KOK, "istek", ESKI, "istek.json"), "w"))
os.makedirs(os.path.join(KOK, "kabul", ESKI)); json.dump({"tur": "baslat", "proje": "reklam", "oturum": OTUR},
                                                         open(os.path.join(KOK, "kabul", ESKI, "istek.json"), "w"))
json.dump({"is": ESKI}, open(os.path.join(KOK, "kabul", "proje-reklam.json"), "w"))
json.dump({"durum": "kabul"}, open(os.path.join(KOK, "durum", ESKI + ".json"), "w"))
os.makedirs(os.path.join(KOK, "cikti", ESKI))
json.dump({"durum": "bitti", "oturum": OTUR, "son_mesaj": "eski rapor"}, open(os.path.join(KOK, "cikti", ESKI, "sonuc.json"), "w"))
open(os.path.join(KOK, "cikti", ESKI, "akis.jsonl"), "w").write('{"type":"assistant","message":{"content":[{"type":"text","text":"eski akış"}]}}\n')
rc, out, err = istemci("izle", ESKI)
kontrol(rc == 0 and "ajan: eski akış" in out and "eski rapor" in out, "eski düzende biten işin akışı ve raporu okunur", out + err)
rc, out, _ = kopru(f"durum {ESKI}")
kontrol(json.loads(out)["durum"] == "bitti", "eski iş 'bitti' görünür (birim: proje adı)")
aktif("reklam")   # eski birim sürüyor say
kontrol(json.loads(kopru(f"durum {ESKI}")[1])["durum"] == "calisiyor", "eski birim sürerken eski iş 'calisiyor' görünür")
open(AKTIF, "w").close()
st = os.stat(PROJE); anahtar_metni = f"ino:{st.st_dev}:{st.st_ino}"
ck = subprocess.run(["cksum"], input=anahtar_metni.encode(), capture_output=True).stdout.split()
kontrol(ajan_mod.klon_anahtari(PROJE) == f"{int(ck[0])}-{int(ck[1])}", "kilit anahtarı POSIX cksum ile birebir (mac.sh lock_key)")
kilit = os.path.join(T, "kilitler", ajan_mod.klon_anahtari(PROJE) + ".lock")
os.makedirs(kilit); open(os.path.join(kilit, "pid"), "w").write(str(os.getpid()))   # canlı sahip (runner sayılır)
# Aynı projede eski düzenin İKİNCİ oturumu (projenin en son eski işi o) ve ESKI'den reddedilmiş bir devam isteği:
# ikisi de ESKI'nin oturumunu sürdürmeyi engellememeli (eski düzende "son iş" oturuma göredir).
ESKI2 = "20261107-130000-0f0f0f0f"; OTUR2 = "22345678-1234-1234-1234-123456789abc"
os.makedirs(os.path.join(KOK, "istek", ESKI2)); os.makedirs(os.path.join(KOK, "kabul", ESKI2)); os.makedirs(os.path.join(KOK, "cikti", ESKI2))
json.dump({"tur": "baslat", "proje": "reklam"}, open(os.path.join(KOK, "istek", ESKI2, "istek.json"), "w"))
json.dump({"tur": "baslat", "proje": "reklam", "oturum": OTUR2}, open(os.path.join(KOK, "kabul", ESKI2, "istek.json"), "w"))
json.dump({"durum": "kabul"}, open(os.path.join(KOK, "durum", ESKI2 + ".json"), "w"))
json.dump({"durum": "bitti", "oturum": OTUR2}, open(os.path.join(KOK, "cikti", ESKI2, "sonuc.json"), "w"))
json.dump({"is": ESKI2}, open(os.path.join(KOK, "kabul", "proje-reklam.json"), "w"))
RET = "20261107-140000-0d0d0d0d"
os.makedirs(os.path.join(KOK, "istek", RET)); open(os.path.join(KOK, "istek", RET, "istem.md"), "w").write("x\n")
json.dump({"tur": "devam", "devam": ESKI}, open(os.path.join(KOK, "istek", RET, "istek.json"), "w"))
json.dump({"durum": "ret", "neden": "bu projede süren iş var"}, open(os.path.join(KOK, "durum", RET + ".json"), "w"))
rc, i_k, _ = kopru(f"devam {ESKI}", "kilitli klon"); baslatici()
kontrol(kabul(i_k)["zincir"] == "reklam", "eski işin devamı eski zincirde (proje adı) kalır")
sk = sonuc(i_k)
kontrol(sk["durum"] == "hata" and "başka bir işte" in sk.get("neden", ""), "klon kilidi başkasındayken eski düzen işi çalışmaz", str(sk))
kontrol(os.path.isdir(os.path.join(KOK, "cikti", "reklam", i_k)) and not os.path.exists(os.path.join(ISLER, "reklam")),
        "eski zincirin yeni işi cikti/<proje>/<iş>'e yazar; worktree açılmaz")
p_olu = subprocess.Popen(["true"]); p_olu.wait()
open(os.path.join(kilit, "pid"), "w").write(str(p_olu.pid))                           # ölü sahip → bayat kilit
json.dump({"durum": "hata", "oturum": OTUR}, open(os.path.join(KOK, "cikti", "reklam", i_k, "sonuc.json"), "w"))
rc, i_k2, _ = kopru(f"devam {i_k}", "bayat kilit"); baslatici()
cl = son_claude()
kontrol(sonuc(i_k2)["durum"] == "bitti" and not os.path.exists(kilit) and cl["cwd"] == PROJE and f"--resume {OTUR}" in cl["arg"],
        "ölü sahibin kilidi devralınır; eski oturum ana klonda sürer; iş bitince kilit bırakılır", str(cl)[:200])
rc, i_k3, _ = kopru(f"devam {ESKI}", "oturumun eski işine devam"); baslatici()
kontrol(durum(i_k3)["durum"] == "ret" and i_k2 in durum(i_k3)["neden"], "eski düzende oturumun son işi olmayan işe devam reddedilir", str(durum(i_k3)))
# Aynı saniyede açılmış iki iş (numara sırası zincir sırasının TERSİ): son iş zincirden bulunur, numaradan değil (08.11.2026).
OTUR3 = "32345678-1234-1234-1234-123456789abc"; A3 = "20261107-150000-ffffffff"; B3 = "20261107-150000-00000000"
for ad_, kayit_ in ((A3, {"tur": "baslat", "proje": "reklam", "oturum": OTUR3}),
                    (B3, {"tur": "devam", "proje": "reklam", "oturum": OTUR3, "devam": A3})):
    os.makedirs(os.path.join(KOK, "kabul", ad_)); json.dump(kayit_, open(os.path.join(KOK, "kabul", ad_, "istek.json"), "w"))
kontrol(ajan_mod._oturumun_son_isi(OTUR3) == B3, "aynı saniyedeki işlerde oturumun son işi devam zincirinden bulunur",
        str(ajan_mod._oturumun_son_isi(OTUR3)))
for ad_ in (A3, B3):
    import shutil; shutil.rmtree(os.path.join(KOK, "kabul", ad_))
rc, i_k4, _ = kopru(f"devam {ESKI2}", "öteki eski oturum"); baslatici()
kontrol(durum(i_k4)["durum"] == "kabul" and f"--resume {OTUR2}" in son_claude()["arg"],
        "eski düzende öteki oturum, projenin son işi başka oturumda olsa da sürer")
# Kendi biriminin önceki koşusundan kalan kilit (PID ad alanında PID hep 1): canlı görünse de bayattır
os.makedirs(kilit); open(os.path.join(kilit, "pid"), "w").write(str(os.getpid()))
open(os.path.join(kilit, "birim"), "w").write("acr-claw-ajan@reklam.service")
d_al = ajan_mod.klon_kilidi_al(PROJE, OTUR, "acr-claw-ajan@reklam.service")
kontrol(d_al == kilit and open(os.path.join(kilit, "pid")).read() == str(os.getpid()), "kendi biriminin eski kilidi bayat sayılır ve alınır")
ajan_mod.klon_kilidi_birak(d_al)
os.makedirs(kilit); open(os.path.join(kilit, "pid"), "w").write(str(os.getpid()))
open(os.path.join(kilit, "birim"), "w").write("acr-claw-ajan@baska_12345678.service")
kontrol(ajan_mod.klon_kilidi_al(PROJE, OTUR, "acr-claw-ajan@reklam.service") is None, "başka birimin canlı kilidi alınmaz")
ajan_mod._dizin_sil(kilit)

# 14. izle bayt konumuyla sürer; yarım istek görünmez; durdurma tekrarda tetiklemez
rc, out, _ = kopru(f"izle {is1} 0"); b1 = json.loads(out.splitlines()[-1])["_kopru"]["bayt"]
rc, out2, _ = kopru(f"izle {is1} {b1}")
kontrol(b1 > 0 and len(out2.splitlines()) == 1, "izle bayt konumundan sürer (tekrar göndermez)")
os.mkdir(os.path.join(KOK, "istek", ".hazirlaniyor-20990101-000000-aaaaaaaa"))
kontrol(baslatici() == 0 and not os.path.exists(os.path.join(KOK, "durum", ".hazirlaniyor-20990101-000000-aaaaaaaa.json")),
        "hazırlanmakta olan (gizli) istek başlatıcıya görünmez")
rc, i_d2, _ = kopru("baslat reklam", "durdurma tekrarı"); time.sleep(0.05)
t1 = os.stat(os.path.join(KOK, "istek", ".tetik")).st_mtime_ns
kopru(f"durdur {i_d2}"); t2 = os.stat(os.path.join(KOK, "istek", ".tetik")).st_mtime_ns
rc, o, _ = kopru(f"durdur {i_d2}"); t3 = os.stat(os.path.join(KOK, "istek", ".tetik")).st_mtime_ns
kontrol(t2 != t1 and t3 == t2 and "zaten" in o, "aynı işe tekrar durdurma tetik üretmez")
baslatici()

# 15. Astra 4. tur
d_k = os.path.join(T, "kilitler", "deneme.lock"); os.makedirs(d_k)
open(os.path.join(d_k, "pid"), "w").write("999999999")
ajan_mod._devral(d_k, "123")
kontrol(os.path.isdir(d_k), "kilit sahibi değiştiyse devral silmez")
ajan_mod._devral(d_k, "999999999")
kontrol(not os.path.exists(d_k) and not os.path.exists(d_k + ".devral"), "bayat kilit tek elden silinir, devral kilidi kalmaz")
os.makedirs(d_k + ".devral")
os.makedirs(d_k, exist_ok=True); open(os.path.join(d_k, "pid"), "w").write("999999999")
ajan_mod._devral(d_k, "999999999")
kontrol(os.path.isdir(d_k), "başka biri temizlerken (devral kilidi varken) dokunulmaz")
os.rmdir(d_k + ".devral")
# Sahte (boş) sonuç dosyası durdurmayı atlatamaz
rc, i_g2, _ = kopru("baslat reklam", "uzun"); baslatici()
zg2 = kabul(i_g2)["zincir"]
json.dump({}, open(os.path.join(KOK, "cikti", zg2, i_g2, "sonuc.json"), "w"))
aktif(zg2)
n = open(SCLOG).read().count(f"stop acr-claw-ajan@{zg2}.service")
kopru(f"durdur {i_g2}"); baslatici()
kontrol(open(SCLOG).read().count(f"stop acr-claw-ajan@{zg2}.service") == n + 1, "sahte sonuç dosyası olsa da güncel iş durdurulur")
open(AKTIF, "w").close()
# Çok uzun tek satır izlemeyi takmaz
open(os.path.join(KOK, "cikti", zg2, i_g2, "akis.jsonl"), "w").write('{"a":"' + "x" * 3_000_000 + '"}\n{"type":"result","result":"son"}\n')
rc, out, _ = kopru(f"izle {i_g2} 0")
satirlar = out.splitlines()
kontrol('"_kesik"' in satirlar[0] and json.loads(satirlar[-1])["_kopru"]["bayt"] > 3_000_000, "1 MB'tan uzun satır atlanır ve bildirilir", out[:200])
# Eşzamanlı çağrılar kotayı aşamaz
simdiki = len([x for x in os.listdir(os.path.join(KOK, "istek")) if x[:13] == time.strftime("%Y%m%d-%H%M")])
procs = [subprocess.Popen([sys.executable, "-I", AJAN, "kopru"], stdin=subprocess.PIPE, stdout=subprocess.PIPE, stderr=subprocess.PIPE,
                          env={**ortam, "AJAN_DAKIKADA_EN_COK": str(simdiki + 3), "SSH_ORIGINAL_COMMAND": "baslat reklam"}) for _ in range(10)]
for pr in procs:
    pr.communicate(b"x")
kontrol(sum(1 for pr in procs if pr.returncode == 0) <= 3, "eşzamanlı 10 çağrıdan kotanın üstü reddedilir", str([pr.returncode for pr in procs]))
for _ in range(4):
    baslatici()

# 16. Astra 5-6. tur: runner birimi ya da kilidi tutan birim sürerken bayat kilit devralınmaz; belirsiz durum = dolu
os.makedirs(d_k, exist_ok=True); open(os.path.join(d_k, "pid"), "w").write("999999999")
aktif("acr-claw-runner.service")
ajan_mod._devral(d_k, "999999999")
kontrol(os.path.isdir(d_k), "runner birimi çalışırken bayat kilit devralınmaz")
aktif("baska_12345678"); open(os.path.join(d_k, "birim"), "w").write("acr-claw-ajan@baska_12345678.service")
ajan_mod._devral(d_k, "999999999")
kontrol(os.path.isdir(d_k), "kilidi tutan (yeni adlı) ajan birimi sürerken devralınmaz")
open(AKTIF, "w").close(); ajan_mod._devral(d_k, "999999999")
kontrol(not os.path.exists(d_k), "birimler boşken bayat kilit devralınır")
os.makedirs(d_k, exist_ok=True); open(os.path.join(d_k, "pid"), "w").write("999999999")
for durum_, ad in (("deactivating", "deactivating"), ("hata", "sorgu hatası")):
    aktif("acr-claw-runner.service"); open(AKTIF + ".durum", "w").write(f"acr-claw-runner.service {durum_}\n")
    ajan_mod._devral(d_k, "999999999")
    kontrol(os.path.isdir(d_k), f"runner birimi {ad} iken bayat kilit devralınmaz")
open(AKTIF, "w").close(); os.remove(AKTIF + ".durum"); ajan_mod._dizin_sil(d_k)
kontrol(ajan_mod.birim_bos("acr-claw-runner.service"), "durmuş ve cgroup'u boş birim boş sayılır")
# Zincirin birim durumu ölçülemezken devam başlamaz
rc, i_b6, _ = kopru(f"devam {i_t}", "belirsiz")
aktif(kabul(i_t)["zincir"]); open(AKTIF + ".durum", "w").write(f"acr-claw-ajan@{kabul(i_t)['zincir']}.service hata\n")
open(AKTIF, "w").close()   # list-units onu göstermez ama show hata verir
baslatici()
kontrol(durum(i_b6) is None, "zincirin birim durumu ölçülemezken devam başlamaz (sırada kalır)")
os.remove(AKTIF + ".durum"); baslatici()
kontrol(durum(i_b6)["durum"] == "kabul", "ölçüm dönünce devam başlar")
# İstemci bozuk akışta düşmez
rc, i_p, _ = kopru("baslat reklam", "akış"); baslatici()
open(os.path.join(KOK, "cikti", kabul(i_p)["zincir"], i_p, "akis.jsonl"), "w").write(
    '[]\n{"type":"assistant","message":[]}\n{"type":"assistant","message":{"content":[1,{"type":"text","text":"sağlam"}]}}\n')
rc, out, err = istemci("izle", i_p)
kontrol(rc == 0 and "ajan: sağlam" in out, "bozuk akış satırları atlanır, izleme sürer", out + err)
# Adil tarama: çok sayıda geçersiz ad yeni isteği gizlemez
for n_ in range(300):
    os.makedirs(os.path.join(KOK, "istek", f"gecersiz-{n_}"), exist_ok=True)
rc, i_yeni, _ = kopru("baslat baska", "yeni"); baslatici()
kontrol(durum(i_yeni) is not None, "geçersiz adların arkasındaki yeni istek işlenir")
# İstemci: taşan sayı ve terminal denetim dizileri izlemeyi bozmaz
rc, i_c, _ = kopru("baslat reklam", "terminal"); baslatici()
open(os.path.join(KOK, "cikti", kabul(i_c)["zincir"], i_c, "akis.jsonl"), "w").write(
    '{"type":"assistant","message":{"content":[{"type":"text","text":"a\\u001b]0;ele\\u0007b"}]}}\n{"type":"result","duration_ms":1e999}\n')
rc, out, err = istemci("izle", i_c)
kontrol(rc == 0 and "\x1b" not in out and "a?]0;ele?b" in out, "terminal denetim dizileri temizlenir, taşan sayı düşürmez", repr(out[-200:]) + err)
# Astra 7. tur: derin JSON ve kötü _kesik değeri; bekleyen tarama sınırlı
rc, i_d7, _ = kopru("baslat reklam", "derin"); baslatici()
open(os.path.join(KOK, "cikti", kabul(i_d7)["zincir"], i_d7, "akis.jsonl"), "w").write(
    "[" * 1500 + "]" * 1500 + '\n{"type":"_kesik","atlanan_bayt":"\\u001b[31m"}\n{"type":"assistant","message":{"content":[{"type":"text","text":"sürdü"}]}}\n')
rc, out, err = istemci("izle", i_d7)
kontrol(rc == 0 and "ajan: sürdü" in out and "\x1b" not in out, "derin JSON ve kötü _kesik değeri izlemeyi bozmaz", repr(out[-150:]) + err)
kontrol(len(ajan_mod._bekleyenler(3)) <= 3, "bekleyen tarama en çok istenen kadar ad tutar")

# 17. Worktree kurulamazsa iş açık nedenle biter; worktree temizliği
rc, i_w, _ = kopru("baslat baska", "worktree bozuk")
r = subprocess.run([sys.executable, "-I", AJAN, "baslatici"], capture_output=True, text=True,
                   env={**ortam, "AJAN_GIT": "/usr/bin/false"})
kontrol(sonuc(i_w)["durum"] == "hata" and "worktree" in sonuc(i_w)["neden"], "worktree kurulamazsa iş Claude'u çalıştırmadan hata ile biter", str(sonuc(i_w)))
z_eski = kabul(is3)["zincir"]; z_yeni = kabul(i_c)["zincir"]
eski_zaman = time.time() - 20 * 86400
os.utime(os.path.join(KOK, "kabul", f"zincir-{z_eski}.json"), (eski_zaman, eski_zaman))
os.makedirs(os.path.join(ISLER, "sahipsiz_aaaaaaaa"))          # kaydı olmayan klasöre dokunulmaz
baslatici()
kontrol(not os.path.exists(os.path.join(ISLER, z_eski)) and os.path.isdir(os.path.join(ISLER, z_yeni))
        and os.path.isdir(os.path.join(ISLER, "sahipsiz_aaaaaaaa")), "14 günden eski zincirin worktree'si silinir, yenisine ve kaydı olmayana dokunulmaz")
rc, i_ws, _ = kopru(f"devam {is3}", "silinmiş alana devam"); baslatici()
kontrol(durum(i_ws)["durum"] == "ret" and "silinmiş" in durum(i_ws)["neden"], "worktree'si silinmiş zincire devam açık nedenle reddedilir")
os.utime(os.path.join(KOK, "kabul", f"zincir-{z_yeni}.json"), (eski_zaman, eski_zaman)); aktif(z_yeni); baslatici()
kontrol(os.path.isdir(os.path.join(ISLER, z_yeni)), "eski olsa da birimi süren zincirin worktree'si silinmez")
open(AKTIF, "w").close()

# 17b. Zincir adı çakışması: temizlenmiş zincirle aynı son eke sahip yeni istek reddedilir (Astra F2)
cakisan = "20991231-235959-" + z_eski.split("_")[1]
os.makedirs(os.path.join(KOK, "istek", cakisan)); open(os.path.join(KOK, "istek", cakisan, "istem.md"), "w").write("ele geçir\n")
json.dump({"tur": "baslat", "proje": "reklam"}, open(os.path.join(KOK, "istek", cakisan, "istek.json"), "w"))
onceki_son = json.load(open(os.path.join(KOK, "kabul", f"zincir-{z_eski}.json")))["is"]
baslatici()
kontrol(durum(cakisan)["durum"] == "ret" and "daha önce kullanılmış" in durum(cakisan)["neden"]
        and json.load(open(os.path.join(KOK, "kabul", f"zincir-{z_eski}.json")))["is"] == onceki_son,
        "kullanılmış zincir adıyla yeni iş reddedilir; zincirin kaydı değişmez", str(durum(cakisan)))

# 18. Sınır ayrıştırma
open(SINIR, "w").write(json.dumps({"en_cok": 50, "en_cok_agir": 9, "sakla_gun": True}))
importlib.reload(ajan_mod); os.environ["AJAN_SINIR"] = SINIR; ajan_mod.SINIR = SINIR
kontrol(ajan_mod.sinirlar() == (8, 8, 14), "sınırlar kırpılır (en çok 8 iş, ağır ≤ toplam, geçersiz gün → varsayılan)", str(ajan_mod.sinirlar()))
os.remove(SINIR)

# 11. Liste
rc, out, _ = kopru("liste")
kontrol(rc == 0 and "reklam" in out and "reklam_" in out, "liste son işleri zinciriyle gösterir", out[:300])

subprocess.run(["rm", "-rf", T])
print(f"\n=== Sonuç: {gecti} geçti, {kaldi} kaldı ===")
sys.exit(1 if kaldi else 0)
