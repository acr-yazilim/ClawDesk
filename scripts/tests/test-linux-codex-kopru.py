#!/usr/bin/env python3
"""Codex köprüsü testleri (08.11.2026): scripts/linux/codex-kopru.py (istemci + hizmet).

Gerçek UNIX soketi ve sahte `codex` ile uçtan uca; ağa, gerçek Codex'e ve systemd'ye dokunmaz. Hizmet aynı süreçte bir
iş parçacığında koşar (bağlanan kullanıcı denetimi yalnız Linux'ta ayrıca sınanır). Gerçek birimdeki davranış VM'de
scripts/linux/sinama/ ile denenir (kos-codex.sh codex-kum.sh, kos.sh codex-kopru.sh, kos-ajan.sh codex-kopru.sh).
Kullanım: python3 scripts/tests/test-linux-codex-kopru.py"""
import importlib.util
import io
import json
import os
import socket
import struct
import sys
import tempfile
import threading
import time
import zlib

KOK_DEPO = os.path.abspath(os.path.join(os.path.dirname(os.path.abspath(__file__)), ".."))
YOL = os.path.join(KOK_DEPO, "linux", "codex-kopru.py")
_spec = importlib.util.spec_from_file_location("codex_kopru", YOL)
K = importlib.util.module_from_spec(_spec)
_spec.loader.exec_module(K)

gecti = kaldi = 0


def kontrol(kosul, ad, ek=""):
    global gecti, kaldi
    if kosul:
        gecti += 1
        print("  ✓ " + ad)
    else:
        kaldi += 1
        print("  ✗ " + ad + (f" — {ek}" if ek else ""))


def png(g=2, y=1):
    def parca(tur, veri):
        return struct.pack("!I", len(veri)) + tur + veri + struct.pack("!I", zlib.crc32(tur + veri) & 0xFFFFFFFF)
    ham = b"".join(b"\x00" + b"\x00\x00\x00" * g for _ in range(y))
    return (b"\x89PNG\r\n\x1a\n" + parca(b"IHDR", struct.pack("!IIBBBBB", g, y, 8, 2, 0, 0, 0))
            + parca(b"IDAT", zlib.compress(ham)) + parca(b"IEND", b""))


# Kısa yol: macOS'ta UNIX soket yolu 104 baytla sınırlı.
T = os.path.realpath(tempfile.mkdtemp(prefix="ck.", dir="/tmp"))
IZ = os.path.join(T, "izinli") + "/"           # testte /srv/projeler/claw/'ın yerini tutar
os.makedirs(IZ)
SOKET = os.path.join(T, "k.sock")
AYAR = {"modeller": ["gpt-6-astra", "gpt-6.1-sol"], "varsayilan_model": "gpt-6-astra", "varsayilan_effort": "medium"}
KAYIT = os.path.join(T, "kayit")
os.makedirs(KAYIT)
SAHTE = os.path.join(T, "sahte-codex")
with open(SAHTE, "w") as f:
    f.write(f"""#!{sys.executable}
import json, os, sys, time, struct, zlib
a = sys.argv[1:]
if a == ["--version"]:
    print("codex-cli 9.9.9"); sys.exit(0)
if a == ["login", "status"]:
    print("Logged in using ChatGPT"); sys.exit(0)
gorev = sys.stdin.read()
n = len(os.listdir({KAYIT!r}))
json.dump({{"argv": a, "cwd": os.getcwd(), "gorev": gorev, "ilk": sorted(os.listdir("."))}},
          open(os.path.join({KAYIT!r}, f"{{n:03d}}.json"), "w"))
o = a[a.index("-o") + 1] if "-o" in a else None
PNG = {png()!r}
kod = 0
for t in gorev.split():
    k, _, v = t.partition(":")
    if k == "RESIM":
        os.makedirs(os.path.dirname(v) or ".", exist_ok=True); open(v, "wb").write(PNG)
    elif k == "DUZ":
        open(v, "wb").write(b"resim degil")
    elif k == "BAG":
        os.symlink("/etc/passwd", v)
    elif k == "OKU":
        sys.stdout.write(open(v).read()); sys.stdout.flush()
    elif k == "CIKTI" and o:
        open(o, "w").write(v)
    elif k == "HATA":
        sys.stderr.write(v + "\\n")
    elif k == "BUYUK":
        sys.stdout.write("x" * int(v)); sys.stdout.flush()
    elif k == "UYU":
        open({os.path.join(T, "uyu.pid")!r}, "w").write(str(os.getpid())); time.sleep(60)
    elif k == "CIK":
        kod = int(v)
    elif k == "BEKLE":
        time.sleep(float(v))
    elif k == "KILITLI":
        os.makedirs(v); os.chmod(v, 0)
sys.exit(kod)
""")
os.chmod(SAHTE, 0o755)
ORTAM = {"PATH": os.environ.get("PATH", "/usr/bin:/bin"), "HOME": T, "CODEX_HOME": os.path.join(T, "codexev")}
KILIT = os.path.join(T, "surum.kilit")      # Codex sürüm kilidi (codex-kur.sh özel, hizmet paylaşımlı alır)
open(KILIT, "w").close()


def kayitlar():
    return [json.load(open(os.path.join(KAYIT, f))) for f in sorted(os.listdir(KAYIT))]


def kayit_temizle():
    for f in os.listdir(KAYIT):
        os.unlink(os.path.join(KAYIT, f))


# ── sahte hizmet: aynı süreçte, gerçek soket ─────────────────────────────────────────────────────────────────────────
SUNUCU = {"kip": "normal", "kapat": 0, "baglanti": 0, "is_sayac": 0, "ayar": AYAR, "son_donus": None, "kilit": KILIT}
dinleyici = socket.socket(socket.AF_UNIX, socket.SOCK_STREAM)
dinleyici.bind(SOKET)
dinleyici.listen(8)


def sunucu():
    while True:
        try:
            c, _ = dinleyici.accept()
        except OSError:
            return
        SUNUCU["baglanti"] += 1
        try:
            if SUNUCU["kapat"] > 0:
                SUNUCU["kapat"] -= 1
                continue
            if SUNUCU["kip"] == "A-sonra-kop":
                K.cerceve_oku(c, K.EN_COK_BASLIK)
                K.cerceve_yaz(c, b"A")
                continue
            SUNUCU["is_sayac"] += 1
            is_kok = os.path.join(T, f"is{SUNUCU['is_sayac']}")
            SUNUCU["son_is"] = is_kok
            SUNUCU["son_donus"] = K.hizmet_isle(c, SUNUCU["ayar"], codex=SAHTE, is_kok=is_kok, izinli=IZ, ortam=ORTAM,
                                                kilit=SUNUCU["kilit"])
        except Exception as e:   # testin gördüğü hata
            SUNUCU["son_donus"] = f"istisna: {e!r}"
        finally:
            c.close()


threading.Thread(target=sunucu, daemon=True).start()


def kos(argv, cwd=T, stdin=b"", bekleme=30):
    out, err = io.BytesIO(), io.BytesIO()
    rc = K.istemci(argv, cwd=cwd, stdin=io.BytesIO(stdin), cikis=out, hata=err, soket=SOKET, bekleme_siniri=bekleme,
                   izinli=IZ)
    return rc, out.getvalue().decode("utf-8", "replace"), err.getvalue().decode("utf-8", "replace")


def red_mi(fn):
    try:
        fn()
    except K.Red:
        return True
    return False


print("=== Codex köprüsü: komut satırı ===")
D = os.path.join(IZ, "proje", "cizim")
os.makedirs(D)
REF = os.path.join(T, "ref.png")
open(REF, "wb").write(png())
imagegen = ["exec", "--sandbox", "workspace-write", "-C", D, "--skip-git-repo-check", "-c", 'model="gpt-6-astra"',
            "-c", 'model_reasoning_effort="low"', "-c", 'service_tier="default"', "-i", REF, "--", "görev metni"]
i = K.ayristir(imagegen, T, IZ)
kontrol(i["kip"] == "ciz" and i["model"] == "gpt-6-astra" and i["effort"] == "low" and i["refs"] == [REF]
        and i["gorev"] == "görev metni" and i["dizin"] == D, "imagegen.mjs biçimi çizim kipine çevrilir", str(i))
O = os.path.join(T, "cikti.md")
SEMA = os.path.join(T, "sema.json")
open(SEMA, "w").write('{"type": "object"}')
surucu = ["--search", "exec", "-m", "gpt-6-astra", "-c", 'model_reasoning_effort="medium"', "-c",
          'service_tier="default"', "-s", "read-only", "-C", D, "--skip-git-repo-check", "--ephemeral", "--color",
          "never", "-o", O, "--output-schema", SEMA, "-i", REF, "-"]
i = K.ayristir(surucu, T, IZ)
kontrol(i["kip"] == "oku" and i["arama"] and i["gorev"] == "-" and i["cikti"] == O and i["sema"] == SEMA
        and i["kok"] == os.path.realpath(D), "surucu.mjs (codexSurucu) biçimi salt-okur kipe çevrilir", str(i))
i = K.ayristir(["exec", "--ephemeral", "--skip-git-repo-check", "-s", "workspace-write", "-C", D, "tarif"], T, IZ)
kontrol(i["kip"] == "ciz" and i["model"] is None and i["gorev"] == "tarif", "ajanın elle çizim biçimi geçer")
i = K.ayristir(["exec", "-s", "read-only", "-C", "proje", "-o", "c.md", "x"], IZ, IZ)
kontrol(i["dizin"] == os.path.join(IZ, "proje") and i["cikti"] == os.path.join(IZ, "c.md"),
        "göreli yollar çağıranın klasörüne göre çözülür")
i = K.ayristir(["exec", "-s", "read-only", "-C", T, "x"], T, IZ)
kontrol(i["kok"] is None, "izinli kök dışındaki salt-okur klasör paketlenir (kok yok)")
kontrol(K.ayristir(["--version"], T)["kip"] == "surum" and K.ayristir(["login", "status"], T)["kip"] == "oturum",
        "--version ve login status tanınır")
i = K.ayristir(["exec", "--model=gpt-6.1-sol", "--sandbox=read-only", "--cd=" + D, "x"], T, IZ)
kontrol(i["model"] == "gpt-6.1-sol" and i["dizin"] == D, "--secenek=deger biçimi tanınır")
i = K.ayristir(["exec", "-s", "workspace-write", "-C", D, "-i", f"{REF},{REF}", "x"], T, IZ)
kontrol(i["refs"] == [REF, REF], "-i virgülle birden çok resim alır (Codex gibi)")

RETLER = [
    (["exec", "-s", "danger-full-access", "x"], "danger-full-access"),
    (["exec", "--dangerously-bypass-approvals-and-sandbox", "x"], "kum havuzunu kapatan bayrak"),
    (["exec", "--full-auto", "x"], "--full-auto"),
    (["exec", "--yolo", "x"], "--yolo"),
    (["exec", "-c", 'mcp_servers.x.command="sh"', "x"], "MCP ayarı"),
    (["exec", "-c", "sandbox_permissions=[\"disk-full-read-access\"]", "x"], "kum havuzu ayarı"),
    (["-c", "shell_environment_policy.inherit=all", "exec", "x"], "exec öncesi -c ile başka anahtar"),
    (["exec", "-c", 'service_tier="priority"', "x"], "hızlı katman"),
    (["exec", "-c", 'model_reasoning_effort="max"', "x"], "tanımsız effort"),
    (["exec", "-m", "kötü model", "x"], "biçimsiz model"),
    (["sandbox", "--", "true"], "codex sandbox"),
    (["mcp", "list"], "codex mcp"),
    (["login"], "codex login"),
    (["apply"], "codex apply"),
    ([], "etkileşimli codex"),
    (["exec", "resume", "--last"], "exec resume"),
    (["exec", "--json", "x"], "--json"),
    (["exec", "-p", "profil", "x"], "--profile"),
    (["exec", "--add-dir", "/", "x"], "--add-dir"),
    (["exec", "-a", "never", "x"], "--ask-for-approval"),
    (["exec", "--oss", "x"], "--oss"),
    (["exec", "--search", "-s", "workspace-write", "-C", D, "x"], "aramalı çizim"),
    (["exec", "-s", "workspace-write", "-C", os.path.join(T, "yok"), "x"], "olmayan -C"),
    (["exec", "x", "y"], "iki görev"),
    (["exec", "--", "x", "y"], "-- ardından iki görev"),
    (["--skip-git-repo-check", "exec", "x"], "exec öncesi exec bayrağı"),
    (["exec", "-o"], "değersiz -o"),
]
for argv, ad in RETLER:
    kontrol(red_mi(lambda: K.ayristir(argv, T, IZ)), f"reddedilir: {ad}")

print("=== istek hazırlama (istemci) ===")
i = K.ayristir(["exec", "-s", "read-only", "-C", D, "-"], T, IZ)
b, g, r, s = K.istek_hazirla(i, io.BytesIO("standart girdiden görev".encode()))
kontrol(g.decode() == "standart girdiden görev" and b["gorev"] == len(g) and not b["paket"] and b["kok"],
        "'-' görevi standart girdiden okur")
kontrol(red_mi(lambda: K.istek_hazirla(i, io.BytesIO(b"  \n"))), "boş görev reddedilir")
kontrol(red_mi(lambda: K.istek_hazirla(i, io.BytesIO(b"x" * (K.EN_COK_GOREV + 1)))), "2 MB'ı aşan görev reddedilir")
DUZ = os.path.join(T, "duz.png")
open(DUZ, "wb").write(b"resim degil")
kontrol(red_mi(lambda: K.istek_hazirla(K.ayristir(["exec", "-s", "workspace-write", "-C", D, "-i", DUZ, "x"], T, IZ),
                                         None)), "resim olmayan referans reddedilir (imza)")
kontrol(red_mi(lambda: K.istek_hazirla(K.ayristir(["exec", "-s", "workspace-write", "-C", D, "-i", T, "x"], T, IZ),
                                         None)), "düz dosya olmayan referans reddedilir")
BOZUK = os.path.join(T, "bozuk.json")
open(BOZUK, "w").write("[1, 2")
kontrol(red_mi(lambda: K.istek_hazirla(K.ayristir(["exec", "-C", D, "--output-schema", BOZUK, "x"], T, IZ), None)),
        "geçersiz şema reddedilir")
eski = K.EN_COK_REF_BOYUT
K.EN_COK_REF_BOYUT = 10
kontrol(red_mi(lambda: K.istek_hazirla(K.ayristir(["exec", "-s", "workspace-write", "-C", D, "-i", REF, "x"], T, IZ),
                                         None)), "sınırı aşan referans reddedilir")
K.EN_COK_REF_BOYUT = eski

print("=== başlık doğrulama (hizmet) ===")
taban = {"surum": 1, "kip": "ciz", "model": None, "effort": None, "arama": False, "gorev": 10, "referanslar": [],
         "sema": None, "cikti": False, "kok": None, "paket": False}
p = K.baslik_dogrula(dict(taban), AYAR, IZ)
kontrol(p["model"] == "gpt-6-astra" and p["effort"] == "medium", "model ve effort verilmezse ayarın varsayılanı")
BASLIK_RETLERI = [
    ({"fazla": 1}, "fazla alan"), ({"surum": 2}, "başka sürüm"), ({"kip": "kabuk"}, "bilinmeyen kip"),
    ({"model": "gpt-5"}, "izin listesinde olmayan model"), ({"effort": "max"}, "tanımsız effort"),
    ({"arama": True}, "çizimde arama"), ({"arama": "evet"}, "arama türü"), ({"gorev": 0}, "boş görev"),
    ({"gorev": True}, "görev boyutu bool"), ({"gorev": K.EN_COK_GOREV + 1}, "büyük görev"),
    ({"referanslar": [{"ad": "a.png", "boyut": 1}] * 17}, "17 referans"),
    ({"referanslar": [{"ad": "a.png", "boyut": K.EN_COK_REF_BOYUT + 1}]}, "büyük referans"),
    ({"referanslar": [{"ad": "a.png", "boyut": 1, "yol": "/etc/passwd"}]}, "referansta yol alanı"),
    ({"kok": IZ + "proje"}, "çizimde kök"), ({"paket": True}, "çizimde paket"), ({"sema": 0}, "boş şema"),
]
for ek, ad in BASLIK_RETLERI:
    kontrol(red_mi(lambda: K.baslik_dogrula(dict(taban, **ek), AYAR, IZ)), f"başlık reddedilir: {ad}")
oku = dict(taban, kip="oku", kok=os.path.join(IZ, "proje"))
kontrol(K.baslik_dogrula(dict(oku), AYAR, IZ)["kok"] == os.path.realpath(os.path.join(IZ, "proje")),
        "izinli kök altındaki klasör doğrudan kabul edilir")
kontrol(red_mi(lambda: K.baslik_dogrula(dict(oku, kok=T), AYAR, IZ)), "izinli kök dışındaki kök reddedilir")
os.symlink(T, os.path.join(IZ, "disari"))
kontrol(red_mi(lambda: K.baslik_dogrula(dict(oku, kok=os.path.join(IZ, "disari")), AYAR, IZ)),
        "izinli kökten dışarı bağ reddedilir (gerçek yol denetimi)")
kontrol(red_mi(lambda: K.baslik_dogrula(dict(oku, kok="proje"), AYAR, IZ)), "göreli kök reddedilir")
kontrol(red_mi(lambda: K.baslik_dogrula(dict(oku, kok=os.path.join(IZ, "proje"), paket=True), AYAR, IZ)),
        "kök ve paket birlikte reddedilir")
kontrol(red_mi(lambda: K.baslik_dogrula({"surum": 1, "kip": "surum", "model": "x"}, AYAR, IZ)),
        "sürüm kipinde fazla alan reddedilir")
kontrol(K.ref_adlari(["../../etc/a b.png", "a_b.png", ".gizli.png", "ç.png"]) == ["a_b.png", "a_b-2.png", "gizli.png",
                                                                                 "r_.png"],
        "referans adları güvenli ve tekil olur", str(K.ref_adlari(["../../etc/a b.png", "a_b.png", ".gizli.png",
                                                                    "ç.png"])))
pl = {"kip": "ciz", "arama": False, "cwd": "/tmp/is/calisma", "model": "gpt-6-astra", "effort": "low", "cikti": False,
      "ref_yol": ["/tmp/is/girdi/a.png"]}
a = K.komut_kur(pl, "codex")
kontrol(a[:2] == ["codex", "exec"] and "workspace-write" in a and "sandbox_workspace_write.exclude_slash_tmp=true" in a
        and "sandbox_workspace_write.exclude_tmpdir_env_var=true" in a and a[-2:] == ["--", "-"]
        and a[a.index("-C") + 1] == "/tmp/is/calisma" and "--ephemeral" in a and 'service_tier="default"' in a,
        "çizim komutu hizmetin şablonundan kurulur", str(a))
a = K.komut_kur(dict(pl, kip="oku", arama=True, cwd="/srv/x", cikti=True, cikti_yolu="/tmp/is/cikti.txt",
                     sema_yolu="/tmp/is/sema.json"), "codex")
kontrol(a[:3] == ["codex", "--search", "exec"] and "read-only" in a and a[a.index("-o") + 1] == "/tmp/is/cikti.txt"
        and "--output-schema" in a and "sandbox_workspace_write.exclude_slash_tmp=true" not in a,
        "salt-okur komut aramayı üst düzeyde, çıktıyı hizmetin klasöründe verir", str(a))
AY = os.path.join(T, "ayar.json")
open(AY, "w").write(json.dumps({"modeller": ["a"], "varsayilan_model": "b", "varsayilan_effort": "low"}))
try:
    K.ayar_oku(AY)
    kontrol(False, "listede olmayan varsayılan model ayarı reddedilir")
except ValueError:
    kontrol(True, "listede olmayan varsayılan model ayarı reddedilir")
kontrol(K.ayar_oku(os.path.join(KOK_DEPO, "linux", "codex-kopru.json"))["varsayilan_model"] == "gpt-6-astra",
        "depodaki köprü ayarı geçerli (gpt-6-astra, medium)")

print("=== uçtan uca (gerçek soket, sahte codex) ===")
rc, out, err = kos(["--version"])
kontrol(rc == 0 and "codex-cli 9.9.9" in out, "--version köprüden geçer", f"{rc} {out!r} {err!r}")
rc, out, err = kos(["login", "status"])
kontrol(rc == 0 and "Logged in" in out, "login status köprüden geçer", f"{rc} {out!r} {err!r}")

kayit_temizle()
once = time.time()
time.sleep(0.01)
rc, out, err = kos(imagegen[:-1] + ["RESIM:hedef.png HATA:uyari-satiri"])
k = kayitlar()
hedef = os.path.join(D, "hedef.png")
kontrol(rc == 0 and os.path.isfile(hedef) and open(hedef, "rb").read() == png() and os.stat(hedef).st_mtime >= once,
        "çizim: resim -C klasörüne taze olarak geri gelir", f"{rc} {err!r}")
kontrol(len(k) == 1 and k[0]["ilk"] == [] and k[0]["cwd"] != D and k[0]["cwd"].endswith("/calisma"),
        "Codex boş çalışma klasöründe başlar (claw'ın klasörünü görmez)", str(k))
kontrol(len(k) == 1 and k[0]["gorev"] == "RESIM:hedef.png HATA:uyari-satiri" and "-i" in k[0]["argv"]
        and k[0]["argv"][k[0]["argv"].index("-i") + 1].endswith("/girdi/ref.png") and k[0]["argv"][-2:] == ["--", "-"],
        "görev standart girdiden, referans hizmetin klasöründen verilir", str(k))
kontrol("uyari-satiri" in err, "Codex'in hata çıktısı istemcinin hata çıktısına gelir", err)
kontrol(not any(f.startswith(".hedef.png.kopru") for f in os.listdir(D)), "geçici dosya kalmaz")
kontrol(SUNUCU["son_donus"] == 0, "hizmet temiz biter", str(SUNUCU["son_donus"]))

rc, out, err = kos(["exec", "--ephemeral", "--skip-git-repo-check", "-s", "workspace-write", "-C", D,
                    "RESIM:tmp/codex-deneme/daire.png"])
kontrol(rc == 0 and os.path.isfile(os.path.join(D, "tmp", "codex-deneme", "daire.png")),
        "alt klasördeki resim aynı göreli yolla gelir (sinama/codex.sh biçimi)", err)

kacis = os.path.join(T, "kacis.png")
rc, out, err = kos(["exec", "-s", "workspace-write", "-C", D, "BAG:bag.png DUZ:sahte.png RESIM:../kacis.png"])
kontrol(rc == 74 and not os.path.lexists(os.path.join(D, "bag.png")) and not os.path.exists(os.path.join(D, "sahte.png"))
        and not os.path.exists(kacis), "bağ, resim olmayan dosya ve çalışma klasörü dışı geri gelmez (gönderilemeyen resim: 74)",
        f"{rc} {err!r}")
kontrol("gönderilmedi" in err, "gönderilmeyen resim hata çıktısında söylenir", err)

BASKA = os.path.join(T, "baska")
os.makedirs(BASKA)
os.symlink(BASKA, os.path.join(D, "bagli"))
rc, out, err = kos(["exec", "-s", "workspace-write", "-C", D, "RESIM:bagli/x.png"])
kontrol(not os.path.exists(os.path.join(BASKA, "x.png")) and "yazılamadı" in err,
        "istemci dönen resmi -C içindeki bir bağın gösterdiği yere yazmaz", f"{rc} {err!r}")
os.symlink(os.path.join(BASKA, "hedef2.png"), os.path.join(D, "ikinci.png"))
rc, out, err = kos(["exec", "-s", "workspace-write", "-C", D, "RESIM:ikinci.png"])
kontrol(rc == 0 and not os.path.exists(os.path.join(BASKA, "hedef2.png")) and not os.path.islink(os.path.join(D, "ikinci.png"))
        and os.path.isfile(os.path.join(D, "ikinci.png")), "var olan bağın kendisi değişir, gösterdiği dosya yazılmaz", err)

KD = os.path.join(IZ, "proje", "dogrudan")
os.makedirs(KD)
open(os.path.join(KD, "a.md"), "w").write("DOGRUDAN-ICERIK")
kayit_temizle()
rc, out, err = kos(["--search", "exec", "-m", "gpt-6-astra", "-s", "read-only", "-C", KD, "-o", O, "-"],
                   stdin=b"OKU:a.md CIKTI:tamam")
k = kayitlar()
kontrol(rc == 0 and "DOGRUDAN-ICERIK" in out and open(O).read() == "tamam", "salt-okur: izinli kök doğrudan okunur, "
        "-o çıktısı geri gelir", f"{rc} {out!r} {err!r}")
kontrol(len(k) == 1 and k[0]["argv"][:2] == ["--search", "exec"] and k[0]["argv"][k[0]["argv"].index("-C") + 1] == KD
        and k[0]["argv"][k[0]["argv"].index("-o") + 1] != O, "Codex kökü doğrudan görür; -o hizmetin klasörüne yazılır",
        str(k))

GEC = os.path.join(T, "gecici", "ortam")
os.makedirs(os.path.join(GEC, "girdi"))
os.makedirs(os.path.join(GEC, "kaynak"))
open(os.path.join(GEC, "girdi", "x.md"), "w").write("PAKET-GIRDI")
DIS = os.path.join(T, "disari", "dep")
os.makedirs(os.path.join(DIS, "alt"))
open(os.path.join(DIS, "alt", "y.md"), "w").write("BAGLI-KAYNAK")
os.symlink(DIS, os.path.join(GEC, "kaynak", "dep"))
os.symlink(os.path.join(T, "yok-hedef"), os.path.join(GEC, "kirik"))
kayit_temizle()
rc, out, err = kos(["exec", "-s", "read-only", "-C", GEC, "-o", O, "OKU:girdi/x.md OKU:kaynak/dep/alt/y.md CIKTI:ok2"])
k = kayitlar()
kontrol(rc == 0 and "PAKET-GIRDI" in out and "BAGLI-KAYNAK" in out and open(O).read() == "ok2",
        "salt-okur: izinli kök dışındaki klasör bağlarıyla paketlenip açılır", f"{rc} {out!r} {err!r}")
kontrol(len(k) == 1 and k[0]["cwd"].endswith("/kok") and k[0]["cwd"] != GEC, "paket hizmetin klasöründe açılır",
        str(k))
os.symlink(GEC, os.path.join(GEC, "girdi", "dongu"))
rc, out, err = kos(["exec", "-s", "read-only", "-C", GEC, "x"])
kontrol(rc == 2 and "döngü" in err, "bağ döngüsü reddedilir", f"{rc} {err!r}")
os.unlink(os.path.join(GEC, "girdi", "dongu"))

rc, out, err = kos(["exec", "-s", "workspace-write", "-C", D, "CIK:3"])
kontrol(rc == 3, "Codex'in çıkış kodu istemciye geçer", str(rc))

kayit_temizle()
rc, out, err = kos(["exec", "-m", "gpt-5", "-s", "read-only", "-C", KD, "x"])
kontrol(rc == 2 and "reddedildi" in err and "izinli değil" in err and not kayitlar(),
        "izin listesinde olmayan model hizmette reddedilir, Codex çalışmaz", f"{rc} {err!r}")
b0 = SUNUCU["baglanti"]
rc, out, err = kos(["exec", "-s", "danger-full-access", "x"])
kontrol(rc == 2 and SUNUCU["baglanti"] == b0, "yasak biçim istemcide reddedilir, köprüye hiç gitmez")
SUNUCU["ayar"] = None
rc, out, err = kos(["exec", "-s", "read-only", "-C", KD, "x"])
kontrol(rc == 2 and "ayar" in err and not kayitlar(), "köprü ayarı okunamazsa her istek reddedilir", err)
SUNUCU["ayar"] = AYAR

eski = K.GUNLUK_SINIRI
K.GUNLUK_SINIRI = 1000
rc, out, err = kos(["exec", "-s", "read-only", "-C", KD, "BUYUK:5000"])
K.GUNLUK_SINIRI = eski
kontrol(rc == 0 and len(out) <= 1000 and "8 MB" in err, "günlük sınırı aşılınca kesilir ve söylenir", f"{len(out)} {err!r}")

print("=== Astra 1. tur düzeltmeleri ===")
ENGEL = os.path.join(D, "engel")
open(ENGEL, "w").write("düz dosya")
rc, out, err = kos(["exec", "-s", "workspace-write", "-C", D, "RESIM:engel/x.png"])
kontrol(rc == 74 and "yazılamadı" in err, "Codex 0 ile bitti ama resim yazılamadı: çıkış 74 (başarı sanılmaz)", f"{rc} {err!r}")
os.unlink(ENGEL)
D3 = os.path.join(IZ, "proje", "sabit")
os.makedirs(D3)
BASKA3 = os.path.join(T, "baska3")
os.makedirs(BASKA3)


def yer_degistir():
    time.sleep(0.6)
    os.rename(D3, D3 + "-asil")
    os.symlink(BASKA3, D3)


th = threading.Thread(target=yer_degistir)
th.start()
rc, out, err = kos(["exec", "-s", "workspace-write", "-C", D3, "BEKLE:1.5 RESIM:res.png"])
th.join()
kontrol(rc == 0 and os.path.isfile(os.path.join(D3 + "-asil", "res.png")) and not os.path.exists(os.path.join(BASKA3, "res.png")),
        "-C klasörü başta sabitlenir: çağrı sürerken yolu bağa çevrilse de resim asıl klasöre yazılır", f"{rc} {err!r}")
kayit_temizle()
rc, out, err = kos(["exec", "-s", "read-only", "-C", KD, "-o", os.path.join(T, "yok-cikti.md"), "OKU:a.md"])
kontrol(rc == 74 and "son mesajı yazmadı" in err and not os.path.exists(os.path.join(T, "yok-cikti.md")),
        "hizmet: -o istendi ama Codex yazmadı, Codex 0 ile bitti: çıkış 74", f"{rc} {err!r}")
eski = K.RESIM_BOYUT
K.RESIM_BOYUT = 10
rc, out, err = kos(["exec", "-s", "workspace-write", "-C", D, "RESIM:buyuk.png"])
K.RESIM_BOYUT = eski
kontrol(rc == 74 and not os.path.exists(os.path.join(D, "buyuk.png")), "hizmet: resim gönderilemedi (boyut), Codex 0 ile bitti: çıkış 74",
        f"{rc} {err!r}")
rc, out, err = kos(["exec", "-s", "read-only", "-C", KD, "-o", os.path.join(T, "yok-cikti2.md"), "CIK:5"])
kontrol(rc == 5, "Codex kendisi hatayla bittiyse onun kodu korunur (74 yalnız Codex 0 iken)", str(rc))
D9 = os.path.join(IZ, "proje", "dokuz")
os.makedirs(D9)
rc, out, err = kos(["exec", "-s", "workspace-write", "-C", D9, " ".join(f"RESIM:r{i}.png" for i in range(9))])
kontrol(rc == 74 and len(os.listdir(D9)) == 8 and "yalnız ilk 8" in err, "8'den çok resim: 8'i gelir, eleme 74 verir", f"{rc} {os.listdir(D9)} {err!r}")
rc, out, err = kos(["exec", "-s", "workspace-write", "-C", D9, "RESIM:ç-ad.png"])
kontrol(rc == 74 and "geçersiz adlı" in err and not os.path.exists(os.path.join(D9, "ç-ad.png")), "geçersiz adlı resim elenir, 74 verir",
        f"{rc} {err!r}")
DD = os.path.join(IZ, "proje", "derin")
os.makedirs(DD)
rc, out, err = kos(["exec", "-s", "workspace-write", "-C", DD, "RESIM:a/b/c/d/e/x.png RESIM:ust.png"])
kontrol(rc == 74 and "derinlik sınırı" in err and os.path.isfile(os.path.join(DD, "ust.png")),
        "derinlik sınırındaki klasör taranmazsa söylenir ve 74 verir", f"{rc} {err!r}")
rc, out, err = kos(["exec", "-s", "workspace-write", "-C", DD, "KILITLI:gizli RESIM:ust2.png"])
kontrol(rc == 74 and "taranamadı" in err, "taranamayan klasör eksik teslim sayılır (74)", f"{rc} {err!r}")
CH = os.path.join(T, "codexev")
os.makedirs(CH, exist_ok=True)
kontrol(not K.guvenilir_proje_var(CH), "Codex ayarı yoksa güvenilir proje yok")
open(os.path.join(CH, "config.toml"), "w").write('model = "gpt-6-astra"\n')
kontrol(not K.guvenilir_proje_var(CH), "proje kaydı olmayan ayar kabul edilir")
for metin in ('[projects."/srv/projeler/claw/reklam"]\ntrust_level = "trusted"\n', '  [ projects ]\n', 'x = { trust_level = "trusted" }\n'):
    open(os.path.join(CH, "config.toml"), "w").write(metin)
    kontrol(K.guvenilir_proje_var(CH), f"güvenilir proje kaydı bulunur: {metin.strip()[:40]!r}")
open(os.path.join(CH, "config.toml"), "w").write('[projects."/srv/projeler/claw/reklam"]\ntrust_level = "trusted"\n')
kayit_temizle()
rc, out, err = kos(["exec", "-s", "read-only", "-C", KD, "x"])
kontrol(rc == 2 and "güvenilir proje" in err and not kayitlar(), "Codex ayarında güvenilir proje varsa hizmet reddeder, Codex çalışmaz",
        f"{rc} {err!r}")
rc, out, err = kos(["--version"])
kontrol(rc == 0, "sürüm sorgusu güvenilir proje denetimine takılmaz (proje ayarı okumaz)")
os.unlink(os.path.join(CH, "config.toml"))

# Codex boruları kapatıp çalışmayı sürdürür, istemci kopar: hizmet Codex'i durdurur (Astra'nın senaryosu).
a, b = socket.socketpair()
sonuc = []
argv = [sys.executable, "-I", "-c", "import os,time; os.close(1); os.close(2); time.sleep(20)"]
t0 = time.monotonic()
th = threading.Thread(target=lambda: sonuc.append(K.codex_kos(a, argv, "/", None, {"PATH": "/usr/bin:/bin"})))
th.start()
time.sleep(1)
b.close()
th.join(12)
kontrol(not th.is_alive() and sonuc and sonuc[0][1] and time.monotonic() - t0 < 12,
        "borular erken kapansa da istemci kopunca Codex durur", f"{sonuc} {time.monotonic() - t0:.1f} sn")
a.close()

# Bayt bayt gönderen istemci: isteğin tamamı ISTEK_SURESI'ni aşamaz.
eski = K.ISTEK_SURESI
K.ISTEK_SURESI = 2
SUNUCU["son_donus"] = None
c = socket.socket(socket.AF_UNIX, socket.SOCK_STREAM)
c.connect(SOKET)
c.sendall(struct.pack("!cI", b"Q", 500))
t0 = time.monotonic()
kapandi = False
for _ in range(20):
    try:
        c.sendall(b" ")
    except OSError:
        kapandi = True
        break
    time.sleep(0.4)
    if SUNUCU["son_donus"] is not None:
        kapandi = True
        break
c.close()
K.ISTEK_SURESI = eski
kontrol(kapandi and time.monotonic() - t0 < 6, "yavaş istemci isteğin toplam süresi dolunca kesilir", f"{time.monotonic() - t0:.1f} sn")
time.sleep(0.3)

# Sürüm kilidi (Astra 3. tur): kilit dosyası yoksa ret; kurulum kilidi tutuyorsa istek işlenmez, istemci yeniden dener.
import fcntl  # noqa: E402
SUNUCU["kilit"] = os.path.join(T, "yok.kilit")
kayit_temizle()
rc, out, err = kos(["exec", "-s", "workspace-write", "-C", D, "RESIM:k.png"])
kontrol(rc == 2 and "kurulumu eksik" in err and not kayitlar(), "sürüm kilidi yoksa hizmet reddeder, Codex çalışmaz", f"{rc} {err!r}")
SUNUCU["kilit"] = KILIT
kfd = os.open(KILIT, os.O_RDONLY)
fcntl.flock(kfd, fcntl.LOCK_EX)
eski = K.KILIT_BEKLEME
K.KILIT_BEKLEME = 1
b0 = SUNUCU["baglanti"]
threading.Timer(2.5, lambda: os.close(kfd)).start()
kayit_temizle()
rc, out, err = kos(["exec", "-s", "workspace-write", "-C", D, "RESIM:k.png"])
K.KILIT_BEKLEME = eski
kontrol(rc == 0 and SUNUCU["baglanti"] - b0 >= 2 and len(kayitlar()) == 1 and os.path.isfile(os.path.join(D, "k.png")),
        "kurulum sürüm kilidini tutarken istek işlenmez; kilit bırakılınca tek kez çalışır", f"{rc} {SUNUCU['baglanti'] - b0} {err!r}")
k1, k2 = K.surum_kilidi(KILIT, 0), K.surum_kilidi(KILIT, 0)
kontrol(k1 is not None and k2 is not None, "hizmet kilidi paylaşımlı alır (iki istek birlikte çalışabilir)")
for x in (k1, k2):
    if x is not None:
        os.close(x)

print("=== yeniden deneme ve belirsizlik ===")
b0 = SUNUCU["baglanti"]
SUNUCU["kapat"] = 2
rc, out, err = kos(["--version"])
kontrol(rc == 0 and SUNUCU["baglanti"] - b0 == 3, "başlamadan kopan istek yeniden denenir (3. denemede geçti)",
        f"{rc} {SUNUCU['baglanti'] - b0}")
b0 = SUNUCU["baglanti"]
SUNUCU["kip"] = "A-sonra-kop"
kayit_temizle()
rc, out, err = kos(["exec", "-s", "workspace-write", "-C", D, "RESIM:z.png"])
SUNUCU["kip"] = "normal"
kontrol(rc == 70 and SUNUCU["baglanti"] - b0 == 1 and "BELİRSİZ" in err, "başladıktan sonra kopan istek yeniden "
        "denenmez (70, belirsiz)", f"{rc} {SUNUCU['baglanti'] - b0} {err!r}")
yok = os.path.join(T, "yok.sock")
out, err = io.BytesIO(), io.BytesIO()
bas = time.monotonic()
rc = K.istemci(["--version"], cwd=T, stdin=io.BytesIO(), cikis=out, hata=err, soket=yok, bekleme_siniri=2)
kontrol(rc == 75 and time.monotonic() - bas < 10, "köprü yoksa sınırlı bekleyip 75 ile çıkar", f"{rc} {err.getvalue()!r}")

print("=== hizmete doğrudan bozuk istekler (istemci atlanırsa) ===")


def ham_istek(cerceveler):
    """Ham çerçeveleri yollar; hizmetin ilk yanıt türünü döner."""
    s = socket.socket(socket.AF_UNIX, socket.SOCK_STREAM)
    s.connect(SOKET)
    try:
        for tur, veri in cerceveler:
            K.cerceve_yaz(s, tur, veri)
    except OSError:
        pass
    try:
        c = K.cerceve_oku(s, K.EN_COK_BASLIK)
    except Exception:
        c = None
    s.close()
    time.sleep(0.2)
    return c


def b_(**ek):
    return json.dumps(dict(taban, **ek)).encode()


kayit_temizle()
gorevb = b"OKU:a.md"
BOZUKLAR = [
    ([(b"Q", b"{bozuk")], "JSON olmayan başlık"),
    ([(b"G", gorevb)], "başlıksız görev"),
    ([(b"Q", b_(gorev=len(gorevb), fazla=1)), (b"G", gorevb), (b"Z", b"")], "fazla alan"),
    ([(b"Q", b_(gorev=len(gorevb) + 5)), (b"G", gorevb), (b"Z", b"")], "görev boyutu uyuşmuyor"),
    ([(b"Q", b_(gorev=3)), (b"G", b"a\x00b"), (b"Z", b"")], "NUL içeren görev"),
    ([(b"Q", b_(gorev=2)), (b"G", b"\xff\xfe"), (b"Z", b"")], "UTF-8 olmayan görev"),
    ([(b"Q", b_(gorev=len(gorevb), referanslar=[{"ad": "a.png", "boyut": 11}])), (b"G", gorevb), (b"I", b"resim degil")],
     "resim olmayan referans"),
    ([(b"Q", b_(gorev=len(gorevb), sema=2)), (b"S", b"{}"), (b"G", gorevb)], "sırası bozuk çerçeveler"),
    ([(b"Q", b_(kip="oku", gorev=len(gorevb), paket=True)), (b"G", gorevb),
      (b"P", json.dumps({"yol": "../kacis.md", "tur": "f", "boyut": 1}).encode()), (b"B", b"x"), (b"Z", b"")],
     "pakette üst klasöre çıkan yol"),
    ([(b"Q", b_(kip="oku", gorev=len(gorevb), paket=True)), (b"G", gorevb),
      (b"P", json.dumps({"yol": "/etc/kacis", "tur": "f", "boyut": 1}).encode()), (b"B", b"x"), (b"Z", b"")],
     "pakette mutlak yol"),
    ([(b"Q", b_(kip="oku", gorev=len(gorevb), paket=True)), (b"G", gorevb),
      (b"P", json.dumps({"yol": "a.md", "tur": "l", "hedef": "/etc/passwd"}).encode()), (b"Z", b"")],
     "pakette bağ girdisi"),
    ([(b"Q", b_(kip="oku", gorev=len(gorevb), paket=True)), (b"G", gorevb),
      (b"P", json.dumps({"yol": "a.md", "tur": "f", "boyut": 1}).encode()), (b"B", b"xyz"), (b"Z", b"")],
     "pakette boyutu aşan parça"),
    ([(b"Q", b_(kip="oku", gorev=len(gorevb), kok="/etc")), (b"G", gorevb), (b"Z", b"")], "izinli kök dışı"),
]
for cerceveler, ad in BOZUKLAR:
    c = ham_istek(cerceveler)
    kontrol(c is not None and c[0] == b"H", f"hizmet reddeder: {ad}", str(c))
kontrol(not kayitlar(), "bozuk isteklerin hiçbirinde Codex çalışmadı")
kontrol(not os.path.exists(os.path.join(T, "kacis.md")) and not any(
    os.path.exists(os.path.join(T, d, "kacis.md")) for d in os.listdir(T)), "paket hizmetin klasörü dışına yazmadı")

print("=== istemci ölünce Codex durur ===")
uyu = os.path.join(T, "uyu.pid")
i = K.ayristir(["exec", "-s", "workspace-write", "-C", D, "UYU"], T, IZ)
b, g, r, s = K.istek_hazirla(i, None)
c = socket.socket(socket.AF_UNIX, socket.SOCK_STREAM)
c.connect(SOKET)
SUNUCU["son_donus"] = None
K.json_cerceve(c, b"Q", b)
K.cerceve_yaz(c, b"G", g)
K.cerceve_yaz(c, b"Z")
ilk = K.cerceve_oku(c, K.EN_COK_BASLIK)
for _ in range(100):
    if os.path.exists(uyu) and open(uyu).read():
        break
    time.sleep(0.05)
pid = int(open(uyu).read() or 0)
c.close()
bas = time.monotonic()
while SUNUCU["son_donus"] is None and time.monotonic() - bas < 30:
    time.sleep(0.1)


def canli(p):
    try:
        os.kill(p, 0)
        return True
    except ProcessLookupError:
        return False
    except PermissionError:
        return True


kontrol(ilk and ilk[0] == b"A" and pid > 0 and SUNUCU["son_donus"] == 0 and not canli(pid)
        and time.monotonic() - bas < 25, "bağlantı kopunca hizmet Codex'i durdurur ve biter",
        f"ilk={ilk} pid={pid} dönüş={SUNUCU['son_donus']} süre={time.monotonic() - bas:.1f}")

if sys.platform.startswith("linux"):
    print("=== bağlanan kullanıcı (Linux) ===")
    x, y = socket.socketpair()
    _, gelen, _ = struct.unpack("3i", x.getsockopt(socket.SOL_SOCKET, socket.SO_PEERCRED, struct.calcsize("3i")))
    kontrol(gelen == os.getuid(), "SO_PEERCRED bağlananın kullanıcısını verir (hizmet bunu claw ile karşılaştırır)")
    x.close()
    y.close()

dinleyici.close()
import shutil  # noqa: E402
shutil.rmtree(T, ignore_errors=True)
print(f"\n=== Sonuç: {gecti} geçti, {kaldi} kaldı ===")
sys.exit(1 if kaldi else 0)
