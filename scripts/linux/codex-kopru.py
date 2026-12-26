#!/usr/bin/python3 -I
# -*- coding: utf-8 -*-
"""ACR-Claw Codex köprüsü (08.11.2026; Aydın: "Onay, B2 ile").

Claude'un birimleri (runner ve uzak ajan) Codex'i kendileri çalıştırmaz. Codex ayrı bir kullanıcının (clawcodex) ayrı
biriminde (acr-claw-codex@.service) kendi kum havuzuyla koşar. claw birimlerinde PATH'teki `codex` bu dosyanın
istemcisidir (/opt/acr-claw/bin/codex). Neden: Codex'in kum havuzu ad alanı ve mount izni ister; bu izin artık yalnız
Codex biriminde var, Claude birimleri eski sertliğe döndü. claw, Codex'in oturumunu, ayarını ve kancalarını göremez.

İki rol, tek dosya:
  istemci  claw birimlerinde koşar. Codex'in komut satırını okur ve YALNIZ tanıdığı biçimleri sabit alanlı bir isteğe
           çevirir. Dosyaları (referans resim, şema, salt-okur kip için klasör) claw olarak okur, bayt olarak yollar.
           Dönen günlüğü, son mesajı (-o) ve resimleri claw olarak yazar.
  hizmet   Codex biriminde (clawcodex) koşar. İsteği güvenilmez sayar ve doğrular (fail-closed). Codex'in komut satırını
           kendi şablonundan kurar: istemciden komut satırı, ayar ya da yol (doğrulanmış kök dışında) ALMAZ.

Kipler (istemcinin tanıdığı Codex biçimi → hizmetin kurduğu çağrı):
  ciz     codex exec -s workspace-write …  → codex exec --sandbox workspace-write -C /tmp/is/calisma (BOŞ klasör);
          Codex bitince klasördeki resimler (png/jpg/jpeg/webp) istemcinin -C klasörüne aynı göreli yolla geri gelir.
  oku     codex [--search] exec -s read-only …  → codex exec --sandbox read-only -C <kök>. Kök /srv/projeler/claw/
          altındaysa Codex onu doğrudan salt-okur görür; değilse (ör. /tmp'de geçici klasör) istemci içeriğini paketler,
          hizmet /tmp/is/kok'a açar. -o son mesajı istemciye döner.
  surum   codex --version
  oturum  codex login status

Protokol: her ileti bir çerçevedir: 1 bayt tür + 4 bayt uzunluk (büyük uçlu) + veri.
  istemci → hizmet: Q (istek başlığı, JSON) · G (görev metni) · I (referans resim, her biri) · S (şema) ·
                    P (paket girdisi, JSON) + B (dosya parçaları) · Z (istek sonu)
  hizmet → istemci: H (ret iletisi; bağlantı kapanır) · A (başladı: doğrulama geçti, Codex başlıyor) ·
                    O / E (Codex'in standart çıktısı / hata çıktısı) · F (resim, JSON) + B · K (-o çıktısı, JSON) + B ·
                    X (çıkış kodu, JSON)
İstemci A gelmeden kopan bağlantıyı "istek işlenmedi" sayar ve bekleyip yeniden dener. A'dan sonra kopan bağlantıda
YENİDEN DENEMEZ (çıkış 70, "belirsiz"): mükerrer çağrı = mükerrer maliyet. İstemci ölürse hizmet Codex'i durdurur.
Çıkış kodları (istemci): Codex'in kodu · 2 reddedildi · 70 belirsiz · 74 Codex bitti ama dosya teslim edilemedi ·
75 köprüye ulaşılamadı (istek gitmedi).

Ayrıntı: docs/SUNUCU-GELISTIRME-ALANI.md → "Codex köprüsü". Test: scripts/tests/test-linux-codex-kopru.py.
"""
import errno
import fcntl
import json
import os
import re
import selectors
import signal
import socket
import stat
import struct
import sys
import time

SURUM = 1
SOKET = "/run/acr-claw-codex/kopru.sock"
AYAR_YOLU = "/opt/acr-claw/codex-kopru.json"
IZINLI_KOK = "/srv/projeler/claw/"
CODEX = "/opt/acr-claw/codex/guncel/bin/codex"   # codex-kur.sh: sabit klasör, etkin sürüm `guncel` bağıyla
IS_KOK = "/tmp/is"
# Codex sürüm kilidi (codex-kur.sh): hizmet Codex'i PAYLAŞIMLI kilitle koşturur, codex-kur.sh sürümü ÖZEL kilitle değiştirir.
# Kurulum sürerken başlayan istek bekler; Codex çalışırken kurulum ertelenir (Astra 3. tur).
KILIT = "/opt/acr-claw/codex/.kilit"
KILIT_BEKLEME = 60
ISTEMCI_KULLANICI = "claw"

KiB, MiB = 1024, 1024 * 1024
EN_COK_BASLIK = 64 * KiB
EN_COK_GOREV = 2 * MiB
EN_COK_REF = 16
EN_COK_REF_BOYUT = 32 * MiB
EN_COK_REF_TOPLAM = 128 * MiB
EN_COK_SEMA = 1 * MiB
PARCA = 4 * MiB                      # B çerçevesinin en büyük verisi
EN_COK_CERCEVE = EN_COK_REF_BOYUT    # en büyük tek çerçeve (referans resim)
PAKET_TOPLAM = 1024 * MiB
PAKET_GIRDI = 100000
PAKET_DOSYA = 256 * MiB
PAKET_DERINLIK = 64
YOL_UZUNLUK = 4096
GUNLUK_SINIRI = 8 * MiB
CIKTI_SINIRI = 16 * MiB
RESIM_SAYI = 8
RESIM_BOYUT = 64 * MiB
RESIM_DERINLIK = 4
OKUMA_ZAMANI = 120                   # hizmet: isteğin bir parçası en çok bu kadar sn bekler
ISTEK_SURESI = 600                   # hizmet: isteğin TAMAMI en çok bu kadar sn sürer (bayt bayt gönderen istemci yuva tutmasın)
YAZMA_ZAMANI = 300                   # hizmet: istemci okumazsa bu kadar sn sonra "gitti" sayılır
BEKLEME_SINIRI = 600                 # istemci: istek işlenmediyse en çok bu kadar sn yeniden dener

KIPLER = ("ciz", "oku", "surum", "oturum")
EFFORTLAR = ("low", "medium", "high", "xhigh")
MODEL_BICIMI = re.compile(r"[a-z0-9][a-z0-9.-]{0,63}")
RESIM_UZANTI = (".png", ".jpg", ".jpeg", ".webp")
AD_BICIMI = re.compile(r"[A-Za-z0-9][A-Za-z0-9._-]{0,127}")


class Red(Exception):
    """İstek reddedildi (kalıcı: yeniden denenmez)."""


class Kopma(Exception):
    """Bağlantı beklenmedik anda koptu."""


class Islenmedi(Exception):
    """İstek hizmete ulaşmadı ya da hizmet başlamadan koptu: yeniden denenebilir."""


# ── ortak: çerçeveler ────────────────────────────────────────────────────────────────────────────────────────────────

def cerceve_yaz(sock, tur, veri=b""):
    sock.sendall(struct.pack("!cI", tur, len(veri)))
    if veri:
        sock.sendall(veri)


def json_cerceve(sock, tur, nesne):
    cerceve_yaz(sock, tur, json.dumps(nesne, ensure_ascii=False).encode("utf-8"))


def tam_oku(sock, n):
    tampon = bytearray(n)
    gorunum = memoryview(tampon)
    alinan = 0
    while alinan < n:
        k = sock.recv_into(gorunum[alinan:], n - alinan)
        if k == 0:
            raise Kopma("bağlantı çerçevenin ortasında koptu")
        alinan += k
    return bytes(tampon)


def cerceve_oku(sock, en_cok):
    """(tür, veri) ya da bağlantı çerçeve sınırında kapandıysa None."""
    bas = b""
    while len(bas) < 5:
        k = sock.recv(5 - len(bas))
        if not k:
            if bas:
                raise Kopma("bağlantı çerçeve başlığının ortasında koptu")
            return None
        bas += k
    tur, n = struct.unpack("!cI", bas)
    if n > en_cok:
        raise Red(f"çerçeve çok büyük ({n} bayt)")
    return tur, tam_oku(sock, n) if n else b""


def resim_turu(bas):
    """Dosyanın ilk baytlarından resim türü; resim değilse None."""
    if bas.startswith(b"\x89PNG\r\n\x1a\n"):
        return "png"
    if bas.startswith(b"\xff\xd8\xff"):
        return "jpeg"
    if bas[:6] in (b"GIF87a", b"GIF89a"):
        return "gif"
    if len(bas) >= 12 and bas[:4] == b"RIFF" and bas[8:12] == b"WEBP":
        return "webp"
    return None


def goreli_yol_dogru(yol, derinlik=PAKET_DERINLIK):
    """Göreli yol güvenli mi: mutlak değil, boş, '.', '..' bileşeni ve NUL yok; uzunluk ve derinlik sınırında."""
    if not isinstance(yol, str) or not yol or len(yol.encode("utf-8", "surrogatepass")) > YOL_UZUNLUK:
        return False
    if yol.startswith("/") or "\x00" in yol:
        return False
    parcalar = yol.split("/")
    return len(parcalar) <= derinlik and all(p not in ("", ".", "..") for p in parcalar)


# ── istemci: komut satırı ────────────────────────────────────────────────────────────────────────────────────────────

DESTEK = ("köprü yalnız şu biçimleri geçirir: `codex --version`, `codex login status`, "
          "`codex [--search] exec [-s workspace-write|read-only] [-C <klasör>] [-m <model>] [-c model=…] "
          "[-c model_reasoning_effort=…] [-c service_tier=\"default\"] [-i <resim>]… [-o <dosya>] "
          "[--output-schema <dosya>] [--skip-git-repo-check] [--ephemeral] [--color …] [--] [<görev>|-]`")
YASAK_BAYRAK = {
    "--dangerously-bypass-approvals-and-sandbox": "kum havuzunu kapatan bayrak köprüden geçmez",
    "--yolo": "kum havuzunu kapatan bayrak köprüden geçmez",
    "--full-auto": "--full-auto köprüden geçmez; -s workspace-write kullanın",
}
DEGERLI = {"-s": "sandbox", "--sandbox": "sandbox", "-C": "cd", "--cd": "cd", "-m": "model", "--model": "model",
           "-c": "config", "--config": "config", "-i": "image", "--image": "image", "-o": "cikti",
           "--output-last-message": "cikti", "--output-schema": "sema", "--color": "color"}
UST_DUZEY = ("sandbox", "model", "config", "cd")   # `exec`ten önce de yazılabilir (Codex'in üst düzey seçenekleri)
BAYRAK = {"--skip-git-repo-check", "--ephemeral", "--search"}
ALT_KOMUT_GIBI = {"resume", "review", "help", "login", "logout", "mcp", "apply", "sandbox", "proto", "completion"}


def _config(deger, d):
    if "=" not in deger:
        raise Red(f"-c anahtar=değer biçiminde olmalı: {deger!r}")
    k, v = (x.strip() for x in deger.split("=", 1))
    if len(v) >= 2 and v[0] == v[-1] and v[0] in "\"'":
        v = v[1:-1]
    if k == "model":
        d["model"] = v
    elif k == "model_reasoning_effort":
        d["effort"] = v
    elif k == "service_tier":
        if v != "default":
            raise Red(f"service_tier yalnız \"default\" olabilir (global kural: normal hız): {v!r}")
    else:
        raise Red(f"-c {k} köprüden geçmez; yalnız model, model_reasoning_effort ve service_tier")


def ayristir(argv, cwd, izinli=IZINLI_KOK):
    """Codex komut satırı → istek sözlüğü. Tanınmayan her şey Red (fail-closed)."""
    a = list(argv)
    if a in (["--version"], ["-V"]):
        return {"kip": "surum"}
    if a == ["login", "status"]:
        return {"kip": "oturum"}
    d = {"model": None, "effort": None, "arama": False, "sandbox": None, "cd": None, "refs": [], "cikti": None,
         "sema": None, "gorev": None}
    exec_var = False
    i = 0
    while i < len(a):
        x = a[i]
        if x == "exec" and not exec_var:
            exec_var = True
            i += 1
            continue
        if x in YASAK_BAYRAK or x.split("=", 1)[0] in YASAK_BAYRAK:
            raise Red(YASAK_BAYRAK[x.split("=", 1)[0]])
        if exec_var and x == "--":
            kalan = a[i + 1:]
            if len(kalan) != 1 or d["gorev"] is not None:
                raise Red("`--` ardından tek görev metni beklenir")
            d["gorev"] = kalan[0]
            break
        if x in BAYRAK:
            if x == "--search":
                d["arama"] = True
            elif not exec_var:
                raise Red(f"{x} yalnız `exec`ten sonra yazılır")
            i += 1
            continue
        ad, deger = x, None
        if x.startswith("--") and "=" in x:
            ad, deger = x.split("=", 1)
        if ad in DEGERLI:
            alan = DEGERLI[ad]
            if not exec_var and alan not in UST_DUZEY:
                raise Red(f"{ad} yalnız `exec`ten sonra yazılır")
            if deger is None:
                if i + 1 >= len(a):
                    raise Red(f"{ad} bir değer ister")
                deger = a[i + 1]
                i += 2
            else:
                i += 1
            if alan == "config":
                _config(deger, d)
            elif alan == "image":
                d["refs"].extend(p for p in deger.split(",") if p)
            elif alan == "color":
                if deger not in ("never", "auto", "always"):
                    raise Red(f"--color değeri geçersiz: {deger!r}")
            else:
                d[alan] = deger
            continue
        if not exec_var:
            raise Red(f"tanınmayan komut ya da seçenek: {x!r}. {DESTEK}")
        if x != "-" and x.startswith("-"):
            raise Red(f"tanınmayan seçenek: {x!r}. {DESTEK}")
        if d["gorev"] is not None:
            raise Red("tek görev metni verilir (ikinci konumsal argüman)")
        if x in ALT_KOMUT_GIBI:
            raise Red(f"`codex exec {x}` köprüden geçmez")
        d["gorev"] = x
        i += 1
    if not exec_var:
        raise Red(DESTEK)
    if d["sandbox"] in ("danger-full-access",):
        raise Red("danger-full-access köprüden geçmez: Codex yalnız kendi kum havuzunda koşar (-s workspace-write)")
    if d["sandbox"] not in (None, "workspace-write", "read-only"):
        raise Red(f"bilinmeyen kum havuzu kipi: {d['sandbox']!r}")
    kip = "ciz" if d["sandbox"] == "workspace-write" else "oku"   # Codex'in varsayılanı read-only
    if d["arama"] and kip != "oku":
        raise Red("--search yalnız salt-okur kipte (-s read-only) geçer")
    if d["model"] is not None and not MODEL_BICIMI.fullmatch(d["model"]):
        raise Red(f"model adı geçersiz: {d['model']!r}")
    if d["effort"] is not None and d["effort"] not in EFFORTLAR:
        raise Red(f"model_reasoning_effort yalnız {', '.join(EFFORTLAR)} olabilir: {d['effort']!r}")
    mutlak = lambda p: os.path.abspath(os.path.join(cwd, p))   # noqa: E731 (Codex de yolları çağıranın klasörüne göre çözer)
    istek = {"kip": kip, "model": d["model"], "effort": d["effort"], "arama": d["arama"],
             "dizin": mutlak(d["cd"] or "."), "refs": [mutlak(p) for p in d["refs"]],
             "cikti": mutlak(d["cikti"]) if d["cikti"] else None, "sema": mutlak(d["sema"]) if d["sema"] else None,
             "gorev": d["gorev"]}
    if not os.path.isdir(istek["dizin"]):
        raise Red(f"-C klasörü yok: {istek['dizin']}")
    if len(istek["refs"]) > EN_COK_REF:
        raise Red(f"en çok {EN_COK_REF} referans resim")
    if kip == "oku":
        kok = os.path.realpath(istek["dizin"])
        istek["kok"] = kok if kok.startswith(izinli) else None   # None: içerik paketlenir
    return istek


# ── istemci: istek ───────────────────────────────────────────────────────────────────────────────────────────────────

def _dosya_oku(yol, en_cok, ne):
    try:
        fd = os.open(yol, os.O_RDONLY | os.O_NONBLOCK | os.O_NOCTTY)
    except OSError as e:
        raise Red(f"{ne} okunamadı: {yol} ({e.strerror})")
    try:
        st = os.fstat(fd)
        if not stat.S_ISREG(st.st_mode):
            raise Red(f"{ne} düz dosya değil: {yol}")
        if st.st_size > en_cok:
            raise Red(f"{ne} çok büyük ({st.st_size} bayt, sınır {en_cok}): {yol}")
        with os.fdopen(fd, "rb", closefd=False) as f:
            veri = f.read(en_cok + 1)
    finally:
        os.close(fd)
    if len(veri) > en_cok:
        raise Red(f"{ne} çok büyük: {yol}")
    return veri


def istek_hazirla(istek, stdin):
    """Başlık ve bellekteki parçalar (görev, referanslar, şema). Paket ayrıca, gönderirken okunur."""
    kip = istek["kip"]
    if kip in ("surum", "oturum"):
        return {"surum": SURUM, "kip": kip}, b"", [], None
    if istek["gorev"] is None or istek["gorev"] == "-":
        gorev = stdin.read(EN_COK_GOREV + 1) if stdin is not None else b""
    else:
        gorev = istek["gorev"].encode("utf-8", "surrogateescape")
    if not gorev.strip():
        raise Red("görev metni boş (argüman ya da standart girdi)")
    if len(gorev) > EN_COK_GOREV:
        raise Red(f"görev metni {EN_COK_GOREV} baytı aşıyor")
    refs = []
    for p in istek["refs"]:
        veri = _dosya_oku(p, EN_COK_REF_BOYUT, "referans resim")
        if not resim_turu(veri[:16]):
            raise Red(f"referans resim değil (png, jpeg, webp, gif): {p}")
        refs.append((os.path.basename(p), veri))
    if sum(len(v) for _, v in refs) > EN_COK_REF_TOPLAM:
        raise Red(f"referansların toplamı {EN_COK_REF_TOPLAM} baytı aşıyor")
    sema = None
    if istek["sema"]:
        sema = _dosya_oku(istek["sema"], EN_COK_SEMA, "şema")
        try:
            if not isinstance(json.loads(sema.decode("utf-8")), dict):
                raise ValueError
        except ValueError:
            raise Red(f"şema geçerli bir JSON nesnesi değil: {istek['sema']}")
    baslik = {"surum": SURUM, "kip": kip, "model": istek["model"], "effort": istek["effort"],
              "arama": istek["arama"], "gorev": len(gorev),
              "referanslar": [{"ad": a, "boyut": len(v)} for a, v in refs],
              "sema": len(sema) if sema is not None else None, "cikti": istek["cikti"] is not None,
              "kok": istek.get("kok"), "paket": kip == "oku" and istek.get("kok") is None}
    return baslik, gorev, refs, sema


def paket_girdileri(kok):
    """Kökün içeriği, sembolik bağlar izlenerek: (göreli yol, 'd'|'f', tam yol). Önce klasör, sonra içi.
    Kırık bağ ve özel dosya (fifo, soket, aygıt) atlanır; döngü ve sınır aşımı Red."""
    sayi = 0
    k = os.stat(kok)
    yigin = [("", kok, 1, ((k.st_dev, k.st_ino),))]
    while yigin:
        rel, tam, derinlik, ata = yigin.pop()
        try:
            adlar = sorted(os.listdir(tam), reverse=True)
        except OSError as e:
            raise Red(f"klasör okunamadı: {tam} ({e.strerror})")
        for ad in adlar:
            try:
                ad.encode("utf-8")
            except UnicodeEncodeError:
                raise Red(f"UTF-8 olmayan dosya adı paketlenemez: {os.path.join(tam, ad)!r}")
            r = f"{rel}/{ad}" if rel else ad
            p = os.path.join(tam, ad)
            try:
                st = os.stat(p)
            except OSError:
                continue
            sayi += 1
            if sayi > PAKET_GIRDI:
                raise Red(f"klasörde {PAKET_GIRDI}'den çok girdi var: {kok}")
            if not goreli_yol_dogru(r):
                raise Red(f"paketlenemeyen yol: {r!r}")
            if stat.S_ISDIR(st.st_mode):
                if (st.st_dev, st.st_ino) in ata:
                    raise Red(f"sembolik bağ döngüsü: {p}")
                if derinlik >= PAKET_DERINLIK:
                    raise Red(f"klasör çok derin: {p}")
                yield r, "d", p
                yigin.append((r, p, derinlik + 1, ata + ((st.st_dev, st.st_ino),)))
            elif stat.S_ISREG(st.st_mode):
                yield r, "f", p


def paket_gonder(sock, kok):
    toplam = 0
    for rel, tur, p in paket_girdileri(kok):
        if tur == "d":
            json_cerceve(sock, b"P", {"yol": rel, "tur": "d"})
            continue
        try:
            fd = os.open(p, os.O_RDONLY | os.O_NONBLOCK | os.O_NOCTTY)
        except OSError as e:
            if e.errno in (errno.ENOENT, errno.EACCES):
                continue   # okunamayan dosya Codex'in de göremeyeceği dosyadır
            raise Red(f"dosya açılamadı: {p} ({e.strerror})")
        try:
            st = os.fstat(fd)
            if not stat.S_ISREG(st.st_mode):
                continue
            if st.st_size > PAKET_DOSYA:
                raise Red(f"pakette dosya çok büyük ({st.st_size} bayt, sınır {PAKET_DOSYA}): {p}")
            toplam += st.st_size
            if toplam > PAKET_TOPLAM:
                raise Red(f"klasörün toplamı {PAKET_TOPLAM} baytı aşıyor: {kok}")
            json_cerceve(sock, b"P", {"yol": rel, "tur": "f", "boyut": st.st_size})
            kalan = st.st_size
            while kalan:
                parca = os.read(fd, min(PARCA, kalan))
                if not parca:
                    raise Red(f"dosya okunurken küçüldü: {p}")
                cerceve_yaz(sock, b"B", parca)
                kalan -= len(parca)
        finally:
            os.close(fd)


# ── istemci: dönen dosyalar ──────────────────────────────────────────────────────────────────────────────────────────

def _alt_klasor(ust_fd, parcalar):
    """ust_fd altında parçaları bağ izlemeden açar (yoksa kurar); son klasörün fd'si."""
    fd = os.dup(ust_fd)
    try:
        for p in parcalar:
            try:
                os.mkdir(p, 0o777, dir_fd=fd)
            except FileExistsError:
                pass
            yeni = os.open(p, os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW, dir_fd=fd)
            os.close(fd)
            fd = yeni
        return fd
    except BaseException:
        os.close(fd)
        raise


class DosyaYazici:
    """Hizmetten gelen dosyayı geçici ada yazar, bitince yerine koyar (yarım dosya görünmez; varsa bağın kendisi
    değişir, bağın gösterdiği yere yazılmaz)."""

    def __init__(self, klasor_fd, ad, boyut):
        self.d, self.ad, self.kalan = klasor_fd, ad, boyut
        self.gecici = f".{ad}.kopru-{os.getpid()}-{time.monotonic_ns()}"
        self.fd = os.open(self.gecici, os.O_WRONLY | os.O_CREAT | os.O_EXCL | os.O_NOFOLLOW, 0o666, dir_fd=klasor_fd)

    def yaz(self, veri):
        if len(veri) > self.kalan:
            raise Kopma("dosya bildirilen boyuttan uzun")
        _hepsini_yaz(self.fd, veri)
        self.kalan -= len(veri)

    def bitir(self):
        os.close(self.fd)
        self.fd = None
        try:
            os.replace(self.gecici, self.ad, src_dir_fd=self.d, dst_dir_fd=self.d)
        except OSError:
            self.vazgec()
            raise

    def vazgec(self):
        if self.fd is not None:
            os.close(self.fd)
            self.fd = None
        try:
            os.unlink(self.gecici, dir_fd=self.d)
        except OSError:
            pass


def _hepsini_yaz(fd, veri):
    g = memoryview(veri)
    while g:
        n = os.write(fd, g)
        g = g[n:]


# ── istemci: çalıştırma ──────────────────────────────────────────────────────────────────────────────────────────────

def _tek_deneme(soket, baslik, gorev, refs, sema, istek, cikis, hata):
    s = socket.socket(socket.AF_UNIX, socket.SOCK_STREAM)
    try:
        try:
            s.connect(soket)
        except OSError as e:
            raise Islenmedi(f"köprüye bağlanılamadı ({e.strerror})")
        gonderim_hatasi = None
        try:
            json_cerceve(s, b"Q", baslik)
            if baslik["kip"] in ("ciz", "oku"):
                cerceve_yaz(s, b"G", gorev)
                for _, veri in refs:
                    cerceve_yaz(s, b"I", veri)
                if sema is not None:
                    cerceve_yaz(s, b"S", sema)
                if baslik.get("paket"):
                    paket_gonder(s, istek["dizin"])
            cerceve_yaz(s, b"Z")
        except OSError as e:
            gonderim_hatasi = e   # hizmet reddedip kapatmış olabilir: ret iletisi okunmaya çalışılır
        try:
            c = cerceve_oku(s, EN_COK_BASLIK)
        except (OSError, Kopma, Red):
            c = None
        if c is None:
            raise Islenmedi(f"hizmet başlamadan bağlantı koptu{f' ({gonderim_hatasi.strerror})' if gonderim_hatasi else ''}")
        if c[0] == b"H":
            raise Red(c[1].decode("utf-8", "replace"))
        if c[0] != b"A":
            raise Islenmedi("hizmetten beklenmeyen yanıt")
        # A geldiyse Codex başlamıştır: gönderimde hata olmuş olsa da yeniden denenmez (mükerrer çağrı olmasın).
        return _yanit_oku(s, istek, cikis, hata)
    finally:
        s.close()


def _yanit_oku(s, istek, cikis, hata):
    """A'dan sonrası: günlük, dosyalar, çıkış kodu. Kopma = belirsiz (70); yeniden denenmez. Codex 0 ile bitti ama bir
    dosya yazılamadıysa 74 (çağıran başarı sanmasın; yeniden üretim kararı çağıranındır)."""
    yazici = None
    klasor_fd = istek.get("dizin_fd")
    teslim = {"hata": False}
    try:
        while True:
            try:
                c = cerceve_oku(s, PARCA + EN_COK_BASLIK)
            except (OSError, Kopma, Red) as e:
                c = None
                neden = str(e)
            else:
                neden = "bağlantı kapandı"
            if c is None:
                hata.write(f"codex köprüsü: istek başladıktan sonra bağlantı koptu ({neden}); sonuç BELİRSİZ, yeniden "
                           f"denenmedi (mükerrer çağrı = mükerrer maliyet)\n".encode())
                hata.flush()
                return 70
            tur, veri = c
            if tur == b"O":
                cikis.write(veri)
                cikis.flush()
            elif tur == b"E":
                hata.write(veri)
                hata.flush()
            elif tur in (b"F", b"K"):
                bilgi = json.loads(veri.decode("utf-8"))
                boyut = bilgi.get("boyut")
                if not isinstance(boyut, int) or boyut < 0 or boyut > max(RESIM_BOYUT, CIKTI_SINIRI):
                    raise Kopma("dosya boyutu geçersiz")
                if tur == b"F":
                    yol = bilgi.get("yol")
                    if not goreli_yol_dogru(yol, RESIM_DERINLIK + 1) or not yol.lower().endswith(RESIM_UZANTI) \
                            or not all(AD_BICIMI.fullmatch(p) for p in yol.split("/")):
                        raise Kopma(f"geçersiz dosya yolu: {yol!r}")
                alt = None
                try:
                    if tur == b"F":
                        if klasor_fd is None:
                            raise OSError(errno.EBADF, "-C klasörü açık değil")
                        parcalar = yol.split("/")
                        alt = _alt_klasor(klasor_fd, parcalar[:-1])
                        ad = parcalar[-1]
                    else:
                        if not istek.get("cikti"):
                            raise Kopma("istenmeyen -o çıktısı")
                        alt = os.open(os.path.dirname(istek["cikti"]) or ".", os.O_RDONLY | os.O_DIRECTORY)
                        ad = os.path.basename(istek["cikti"])
                    yazici = DosyaYazici(alt, ad, boyut)
                    yazici.alt_fd = alt
                except OSError as e:
                    if alt is not None:
                        os.close(alt)
                    hata.write(f"codex köprüsü: dosya yazılamadı: {bilgi.get('yol') or istek.get('cikti')} "
                               f"({e.strerror})\n".encode())
                    teslim["hata"] = True
                    yazici = _Atici(boyut)
                if yazici.kalan == 0:
                    _yazici_bitir(yazici, hata, teslim)
                    yazici = None
            elif tur == b"B":
                if yazici is None:
                    raise Kopma("beklenmeyen dosya parçası")
                yazici.yaz(veri)
                if yazici.kalan == 0:
                    _yazici_bitir(yazici, hata, teslim)
                    yazici = None
            elif tur == b"X":
                kod = json.loads(veri.decode("utf-8")).get("kod")
                if not isinstance(kod, int) or not 0 <= kod <= 255:
                    return 70
                if kod == 0 and teslim["hata"]:
                    hata.write("codex köprüsü: Codex bitti ama dönen dosyalardan biri yazılamadı (çıkış 74)\n".encode())
                    return 74
                return kod
            else:
                raise Kopma(f"bilinmeyen çerçeve: {tur!r}")
    except (Kopma, ValueError) as e:
        hata.write(f"codex köprüsü: yanıt bozuk ({e}); sonuç BELİRSİZ\n".encode())
        return 70
    finally:
        if yazici is not None:
            yazici.vazgec()
            _alt_kapat(yazici)


class _Atici:
    """Yazılamayan dosyanın parçalarını tüketir (akış bozulmasın)."""

    def __init__(self, boyut):
        self.kalan = boyut

    def yaz(self, veri):
        self.kalan -= len(veri)

    def bitir(self):
        pass

    def vazgec(self):
        pass


def _alt_kapat(yazici):
    fd = getattr(yazici, "alt_fd", None)
    if fd is not None:
        os.close(fd)
        yazici.alt_fd = None


def _yazici_bitir(yazici, hata, teslim):
    try:
        yazici.bitir()
    except OSError as e:
        hata.write(f"codex köprüsü: dosya yerine konamadı: {yazici.ad} ({e.strerror})\n".encode())
        teslim["hata"] = True
    finally:
        _alt_kapat(yazici)


def istemci(argv, cwd=None, stdin=None, cikis=None, hata=None, soket=None, bekleme_siniri=BEKLEME_SINIRI,
            izinli=IZINLI_KOK):
    cwd = cwd or os.getcwd()
    cikis = cikis or sys.stdout.buffer
    hata = hata or sys.stderr.buffer
    soket = soket or os.environ.get("ACR_CLAW_CODEX_SOKET") or SOKET
    try:
        istek = ayristir(argv, cwd, izinli)
        baslik, gorev, refs, sema = istek_hazirla(istek, stdin if stdin is not None else sys.stdin.buffer)
    except Red as e:
        hata.write(f"codex köprüsü: {e}\n".encode())
        return 2
    if istek["kip"] == "ciz":
        # Resimler -C klasörüne yazılır: klasör başta açılıp sabitlenir (çağrı sürerken yolu değişse de aynı klasör).
        try:
            istek["dizin_fd"] = os.open(istek["dizin"], os.O_RDONLY | os.O_DIRECTORY)
        except OSError as e:
            hata.write(f"codex köprüsü: -C klasörü açılamadı: {istek['dizin']} ({e.strerror})\n".encode())
            return 2
    bitis = time.monotonic() + bekleme_siniri
    bekle = 0.5
    try:
        while True:
            try:
                return _tek_deneme(soket, baslik, gorev, refs, sema, istek, cikis, hata)
            except Red as e:
                hata.write(f"codex köprüsü: reddedildi: {e}\n".encode())
                return 2
            except Islenmedi as e:
                if time.monotonic() + bekle > bitis:
                    hata.write(f"codex köprüsü: istek işlenmedi ({e}); {bekleme_siniri} sn denendi\n".encode())
                    return 75
                time.sleep(bekle)
                bekle = min(bekle * 2, 15)
    finally:
        if istek.get("dizin_fd") is not None:
            os.close(istek["dizin_fd"])


# ── hizmet: ayar ve doğrulama ────────────────────────────────────────────────────────────────────────────────────────

def ayar_oku(yol=AYAR_YOLU):
    """Root'a ait köprü ayarı. Bozuksa ValueError (hizmet bütün istekleri reddeder)."""
    with open(yol, encoding="utf-8") as f:
        a = json.load(f)
    modeller = a.get("modeller")
    if not isinstance(modeller, list) or not modeller or not all(isinstance(m, str) and MODEL_BICIMI.fullmatch(m)
                                                                   for m in modeller):
        raise ValueError("modeller listesi geçersiz")
    if a.get("varsayilan_model") not in modeller or a.get("varsayilan_effort") not in EFFORTLAR:
        raise ValueError("varsayılan model ya da effort geçersiz")
    return {"modeller": list(modeller), "varsayilan_model": a["varsayilan_model"],
            "varsayilan_effort": a["varsayilan_effort"]}


BASLIK_ALANLARI = {"surum", "kip", "model", "effort", "arama", "gorev", "referanslar", "sema", "cikti", "kok", "paket"}


def baslik_dogrula(b, ayar, izinli):
    """Güvenilmeyen başlık → plan. Her alan türü ve sınırıyla denetlenir; eksik ya da fazla alan Red."""
    if not isinstance(b, dict) or not set(b) <= BASLIK_ALANLARI or b.get("surum") != SURUM:
        raise Red("istek başlığı geçersiz (sürüm ya da alanlar)")
    kip = b.get("kip")
    if kip not in KIPLER:
        raise Red("kip geçersiz")
    if kip in ("surum", "oturum"):
        if set(b) != {"surum", "kip"}:
            raise Red(f"{kip} kipinde başka alan olmaz")
        return {"kip": kip}
    model = b.get("model")
    model = ayar["varsayilan_model"] if model is None else model
    if model not in ayar["modeller"]:
        raise Red(f"model izinli değil: {model!r} (izinli: {', '.join(ayar['modeller'])})")
    effort = b.get("effort")
    effort = ayar["varsayilan_effort"] if effort is None else effort
    if effort not in EFFORTLAR:
        raise Red(f"effort geçersiz: {effort!r}")
    arama = b.get("arama", False)
    if not isinstance(arama, bool) or (arama and kip != "oku"):
        raise Red("arama yalnız salt-okur kipte")
    gorev = b.get("gorev")
    if not isinstance(gorev, int) or isinstance(gorev, bool) or not 0 < gorev <= EN_COK_GOREV:
        raise Red("görev boyutu geçersiz")
    refs = b.get("referanslar", [])
    if not isinstance(refs, list) or len(refs) > EN_COK_REF:
        raise Red("referans listesi geçersiz")
    toplam = 0
    adlar = []
    for r in refs:
        if not isinstance(r, dict) or set(r) != {"ad", "boyut"} or not isinstance(r["ad"], str) \
                or not isinstance(r["boyut"], int) or isinstance(r["boyut"], bool) \
                or not 0 < r["boyut"] <= EN_COK_REF_BOYUT:
            raise Red("referans girdisi geçersiz")
        toplam += r["boyut"]
        adlar.append(r["ad"])
    if toplam > EN_COK_REF_TOPLAM:
        raise Red("referansların toplamı sınırı aşıyor")
    sema = b.get("sema")
    if sema is not None and (not isinstance(sema, int) or isinstance(sema, bool) or not 0 < sema <= EN_COK_SEMA):
        raise Red("şema boyutu geçersiz")
    cikti = b.get("cikti", False)
    if not isinstance(cikti, bool):
        raise Red("cikti alanı geçersiz")
    kok, paket = b.get("kok"), b.get("paket", False)
    if not isinstance(paket, bool):
        raise Red("paket alanı geçersiz")
    if kip == "ciz":
        if kok is not None or paket:
            raise Red("çizim kipinde kök verilmez (Codex boş klasörde çizer)")
    elif paket:
        if kok is not None:
            raise Red("kök ya doğrudan ya paket olarak verilir")
    else:
        if not isinstance(kok, str) or not kok.startswith("/") or "\x00" in kok or len(kok) > YOL_UZUNLUK:
            raise Red("kök yolu geçersiz")
        gercek = os.path.realpath(kok)
        if not gercek.startswith(izinli) or not os.path.isdir(gercek):
            raise Red(f"kök {izinli} altında bir klasör değil: {kok}")
        kok = gercek
    return {"kip": kip, "model": model, "effort": effort, "arama": arama, "gorev": gorev, "ref_boyut":
            [r["boyut"] for r in refs], "ref_ad": ref_adlari(adlar), "sema": sema, "cikti": cikti, "kok": kok,
            "paket": paket}


def ref_adlari(adlar):
    """İstemcinin verdiği adlardan güvenli ve tekil dosya adları (uzantı korunur)."""
    sonuc, gorulen = [], set()
    for i, ad in enumerate(adlar, 1):
        temiz = re.sub(r"[^A-Za-z0-9._-]", "_", os.path.basename(ad))[:100].lstrip(".") or f"referans-{i}"
        if not temiz[0].isalnum():
            temiz = f"r{temiz}"
        kok, uz = os.path.splitext(temiz)
        aday, n = temiz, 2
        while aday.lower() in gorulen:
            aday = f"{kok}-{n}{uz}"
            n += 1
        gorulen.add(aday.lower())
        sonuc.append(aday)
    return sonuc


class SureliSoket:
    """İsteği alırken her okumaya kalan süreyi uygular: isteğin tamamı ISTEK_SURESI'ni aşamaz."""

    def __init__(self, sock, sure):
        self.sock, self.son = sock, time.monotonic() + sure

    def _ayarla(self):
        kalan = self.son - time.monotonic()
        if kalan <= 0:
            raise socket.timeout("istek süresi doldu")
        self.sock.settimeout(min(OKUMA_ZAMANI, kalan))

    def recv(self, n):
        self._ayarla()
        return self.sock.recv(n)

    def recv_into(self, tampon, n):
        self._ayarla()
        return self.sock.recv_into(tampon, n)


def _sirada(sock, beklenen, en_cok):
    c = cerceve_oku(sock, en_cok)
    if c is None:
        raise Kopma("istek tamamlanmadan bağlantı kapandı")
    if c[0] != beklenen:
        raise Red(f"çerçeve sırası bozuk: {beklenen!r} beklenirken {c[0]!r}")
    return c[1]


def _gizli_yaz(yol, veri):
    fd = os.open(yol, os.O_WRONLY | os.O_CREAT | os.O_EXCL | os.O_NOFOLLOW, 0o600)
    try:
        _hepsini_yaz(fd, veri)
    finally:
        os.close(fd)


def istek_al(sock, ayar, is_kok, izinli):
    """İsteği okur, doğrular, girdileri is_kok altına yazar. Döner: plan. Ret: Red; kopma: Kopma."""
    ham = _sirada(sock, b"Q", EN_COK_BASLIK)
    try:
        b = json.loads(ham.decode("utf-8"))
    except ValueError:
        raise Red("istek başlığı JSON değil")
    plan = baslik_dogrula(b, ayar, izinli)
    if plan["kip"] in ("surum", "oturum"):
        _sirada(sock, b"Z", 0)
        return plan
    os.makedirs(is_kok, mode=0o700)
    gorev = _sirada(sock, b"G", EN_COK_GOREV)
    if len(gorev) != plan["gorev"]:
        raise Red("görev boyutu başlıkla uyuşmuyor")
    try:
        metin = gorev.decode("utf-8")
    except UnicodeDecodeError:
        raise Red("görev metni UTF-8 değil")
    if "\x00" in metin or not metin.strip():
        raise Red("görev metni boş ya da NUL içeriyor")
    plan["gorev_yolu"] = os.path.join(is_kok, "gorev.txt")
    _gizli_yaz(plan["gorev_yolu"], gorev)
    girdi = os.path.join(is_kok, "girdi")
    os.mkdir(girdi, 0o700)
    plan["ref_yol"] = []
    for boyut, ad in zip(plan["ref_boyut"], plan["ref_ad"]):
        veri = _sirada(sock, b"I", EN_COK_REF_BOYUT)
        if len(veri) != boyut:
            raise Red("referans boyutu başlıkla uyuşmuyor")
        if not resim_turu(veri[:16]):
            raise Red(f"referans resim değil: {ad}")
        p = os.path.join(girdi, ad)
        _gizli_yaz(p, veri)
        plan["ref_yol"].append(p)
    if plan["sema"] is not None:
        veri = _sirada(sock, b"S", EN_COK_SEMA)
        if len(veri) != plan["sema"]:
            raise Red("şema boyutu başlıkla uyuşmuyor")
        try:
            if not isinstance(json.loads(veri.decode("utf-8")), dict):
                raise ValueError
        except ValueError:
            raise Red("şema geçerli bir JSON nesnesi değil")
        plan["sema_yolu"] = os.path.join(is_kok, "sema.json")
        _gizli_yaz(plan["sema_yolu"], veri)
    if plan["kip"] == "ciz":
        plan["cwd"] = os.path.join(is_kok, "calisma")
        os.mkdir(plan["cwd"], 0o700)
    elif plan["paket"]:
        plan["cwd"] = os.path.join(is_kok, "kok")
        os.mkdir(plan["cwd"], 0o700)
        paket_al(sock, plan["cwd"])   # Z çerçevesine kadar okur
        return plan
    else:
        plan["cwd"] = plan["kok"]
    _sirada(sock, b"Z", 0)
    return plan


def paket_al(sock, hedef):
    """Paket girdilerini hedef klasöre açar; Z çerçevesine kadar okur. Hizmet yalnız düz klasör ve dosya kurar (bağ yok)."""
    sayi = toplam = 0
    while True:
        c = cerceve_oku(sock, EN_COK_BASLIK)
        if c is None:
            raise Kopma("paket tamamlanmadan bağlantı kapandı")
        tur, veri = c
        if tur == b"Z":
            if veri:
                raise Red("Z çerçevesi boş olmalı")
            return
        if tur != b"P":
            raise Red(f"pakette beklenmeyen çerçeve: {tur!r}")
        try:
            g = json.loads(veri.decode("utf-8"))
        except ValueError:
            raise Red("paket girdisi JSON değil")
        sayi += 1
        if sayi > PAKET_GIRDI:
            raise Red("pakette çok fazla girdi")
        if not isinstance(g, dict) or g.get("tur") not in ("d", "f") or not goreli_yol_dogru(g.get("yol")):
            raise Red("paket girdisi geçersiz")
        p = os.path.join(hedef, g["yol"])
        ust = os.path.dirname(p)
        if g["tur"] == "d":
            if set(g) != {"yol", "tur"}:
                raise Red("paket girdisi geçersiz")
            try:
                os.makedirs(p, mode=0o700, exist_ok=True)
            except OSError as e:
                raise Red(f"paket klasörü kurulamadı: {g['yol']} ({e.strerror})")
            continue
        boyut = g.get("boyut")
        if set(g) != {"yol", "tur", "boyut"} or not isinstance(boyut, int) or isinstance(boyut, bool) \
                or not 0 <= boyut <= PAKET_DOSYA:
            raise Red("paket dosyası geçersiz")
        toplam += boyut
        if toplam > PAKET_TOPLAM:
            raise Red("paketin toplamı sınırı aşıyor")
        try:
            os.makedirs(ust, mode=0o700, exist_ok=True)
            fd = os.open(p, os.O_WRONLY | os.O_CREAT | os.O_EXCL | os.O_NOFOLLOW, 0o600)
        except OSError as e:
            raise Red(f"paket dosyası kurulamadı: {g['yol']} ({e.strerror})")
        try:
            kalan = boyut
            while kalan:
                parca = _sirada(sock, b"B", PARCA)
                if len(parca) > kalan or not parca:
                    raise Red("paket dosyasının parçaları boyutla uyuşmuyor")
                _hepsini_yaz(fd, parca)
                kalan -= len(parca)
        finally:
            os.close(fd)


def guvenilir_proje_var(codex_home):
    """Codex'in kendi ayarında güvenilir proje var mı? Codex, güvenilir projenin .codex/config.toml'unu (MCP sunucusu,
    kanca) yükler; köprüde proje klasörü claw'ındır (ölçüldü 08.11.2026, Codex 0.167.0). Okunamazsa True (fail-closed)."""
    yol = os.path.join(codex_home, "config.toml") if codex_home else ""
    if not yol:
        return False
    try:
        with open(yol, "rb") as f:
            metin = f.read(1000001).decode("utf-8", "replace")
    except FileNotFoundError:
        return False
    except OSError:
        return True
    return len(metin) > 1000000 or bool(re.search(r"^\s*\[\s*\[?\s*\"?projects\b", metin, re.M)) or "trust_level" in metin


def komut_kur(plan, codex=CODEX):
    """Codex'in komut satırı (yalnız hizmetin şablonu ve doğrulanmış değerler)."""
    kip = plan["kip"]
    if kip == "surum":
        return [codex, "--version"]
    if kip == "oturum":
        return [codex, "login", "status"]
    a = [codex] + (["--search"] if plan["arama"] else []) + [
        "exec", "--ephemeral", "--skip-git-repo-check", "--color", "never",
        "--sandbox", "workspace-write" if kip == "ciz" else "read-only", "-C", plan["cwd"],
        "-m", plan["model"], "-c", f'model_reasoning_effort="{plan["effort"]}"', "-c", 'service_tier="default"']
    if kip == "ciz":
        # Çizimde yazılabilir tek yer çalışma klasörüdür: /tmp ve $TMPDIR yazılabilir kök sayılmaz, ağ kapalı.
        a += ["-c", "sandbox_workspace_write.exclude_slash_tmp=true",
              "-c", "sandbox_workspace_write.exclude_tmpdir_env_var=true",
              "-c", "sandbox_workspace_write.network_access=false"]
    if plan["cikti"]:
        a += ["-o", plan["cikti_yolu"]]
    if plan.get("sema_yolu"):
        a += ["--output-schema", plan["sema_yolu"]]
    for r in plan["ref_yol"]:
        a += ["-i", r]
    return a + ["--", "-"]


# ── hizmet: Codex'i koşturma ─────────────────────────────────────────────────────────────────────────────────────────

DURDUR = {"istendi": False}


def _durdur_isareti(*_):
    DURDUR["istendi"] = True


def _topla(cocuk, durum):
    """Biten süreçleri toplar (PID 1 olarak yetimler de bize kalır). Codex'in çıkış durumunu kaydeder."""
    while True:
        try:
            pid, st = os.waitpid(-1, os.WNOHANG)
        except ChildProcessError:
            return
        if pid == 0:
            return
        if pid == cocuk:
            durum["kod"] = os.waitstatus_to_exitcode(st) if hasattr(os, "waitstatus_to_exitcode") else (
                os.WEXITSTATUS(st) if os.WIFEXITED(st) else -os.WTERMSIG(st))


def _grubu_durdur(pgid, cocuk, durum, sure=10):
    for sinyal_ in (signal.SIGTERM, signal.SIGKILL):
        try:
            os.killpg(pgid, sinyal_)
        except (ProcessLookupError, PermissionError):
            pass
        bitis = time.monotonic() + sure
        while "kod" not in durum and time.monotonic() < bitis:
            _topla(cocuk, durum)
            time.sleep(0.05)
        if "kod" in durum:
            break
    try:
        os.killpg(pgid, signal.SIGKILL)   # Codex bitti; geride süreç kalmasın
    except (ProcessLookupError, PermissionError):
        pass


def codex_kos(sock, argv, cwd, stdin_yolu, ortam):
    """Codex'i ayrı süreç grubunda koşturur, çıktısını çerçeve olarak iletir. Döner: (çıkış kodu, istemci_gitti)."""
    import subprocess
    stdin = open(stdin_yolu, "rb") if stdin_yolu else open(os.devnull, "rb")
    try:
        p = subprocess.Popen(argv, cwd=cwd, env=ortam, stdin=stdin, stdout=subprocess.PIPE, stderr=subprocess.PIPE,
                             start_new_session=True, close_fds=True)
    except OSError as e:
        stdin.close()
        cerceve_yaz(sock, b"E", f"codex köprüsü: Codex başlatılamadı ({e.strerror})\n".encode())
        return 127, False
    stdin.close()
    durum = {}
    gitti = False
    gonderilen = 0
    sel = selectors.DefaultSelector()
    sel.register(p.stdout, selectors.EVENT_READ, b"O")
    sel.register(p.stderr, selectors.EVENT_READ, b"E")
    sel.register(sock, selectors.EVENT_READ, None)
    acik = 2
    bitti_an = None
    try:
        # Döngü Codex çıkana kadar sürer: borular erken kapansa da istemcinin kopuşu ve durdurma isteği izlenir.
        while True:
            if DURDUR["istendi"] and not gitti:
                gitti = True
                _grubu_durdur(p.pid, p.pid, durum)
            _topla(p.pid, durum)
            if "kod" in durum:
                if acik == 0:
                    break
                # Codex bitti; çıktıyı devralan bir alt süreç boruyu açık tutabilir: 5 sn sonra beklenmez.
                if bitti_an is None:
                    bitti_an = time.monotonic()
                    try:
                        os.killpg(p.pid, signal.SIGKILL)
                    except (ProcessLookupError, PermissionError):
                        pass
                elif time.monotonic() - bitti_an > 5:
                    break
            olaylar = sel.select(timeout=1.0) if sel.get_map() else []
            if not sel.get_map():
                time.sleep(0.1)
            for anahtar, _ in olaylar:
                if anahtar.data is None:
                    # İstemci istek bittikten sonra bir şey yollamaz: okunabilir olması kapandığı demektir.
                    try:
                        sock.recv(1)
                    except OSError:
                        pass
                    sel.unregister(sock)
                    if not gitti:
                        gitti = True
                        _grubu_durdur(p.pid, p.pid, durum)
                    continue
                parca = os.read(anahtar.fileobj.fileno(), 65536)
                if not parca:
                    sel.unregister(anahtar.fileobj)
                    acik -= 1
                    continue
                if gitti or gonderilen >= GUNLUK_SINIRI:
                    continue
                parca = parca[:GUNLUK_SINIRI - gonderilen]
                gonderilen += len(parca)
                try:
                    cerceve_yaz(sock, anahtar.data, parca)
                except OSError:
                    gitti = True
                    _grubu_durdur(p.pid, p.pid, durum)
                    continue
                if gonderilen >= GUNLUK_SINIRI:
                    try:
                        cerceve_yaz(sock, b"E", "\ncodex köprüsü: günlük 8 MB'ı aştı; kalanı gönderilmedi\n".encode())
                    except OSError:
                        gitti = True
    finally:
        if "kod" not in durum:
            _grubu_durdur(p.pid, p.pid, durum)
        try:
            os.killpg(p.pid, signal.SIGKILL)
        except (ProcessLookupError, PermissionError):
            pass
        p.stdout.close()
        p.stderr.close()
        p.returncode = durum.get("kod", -9)   # Popen'ın kendisi beklemesin (toplama burada yapıldı)
        sel.close()
    kod = durum.get("kod", -9)
    return (128 - kod if kod < 0 else kod), gitti


def resimleri_bul(calisma):
    """Çalışma klasöründeki resimler (bağ izlemeden, en çok RESIM_DERINLIK alt klasör): [(göreli yol, tam yol)]."""
    bulunan, notlar = [], []

    def gez(tam, rel, derinlik):
        try:
            girdiler = sorted(os.scandir(tam), key=lambda e: e.name)
        except OSError as hata_:
            # Taranamayan klasör eksik teslimdir (74): içinde istenen resim olabilir (Astra 4. tur).
            notlar.append(f"klasör taranamadı: {rel or '.'} ({hata_.strerror})")
            return
        for e in girdiler:
            r = f"{rel}/{e.name}" if rel else e.name
            if e.is_symlink():
                continue
            if e.is_dir(follow_symlinks=False):
                if derinlik < RESIM_DERINLIK:
                    gez(e.path, r, derinlik + 1)
                else:
                    notlar.append(f"derinlik sınırı ({RESIM_DERINLIK} alt klasör): {r} taranmadı")
                continue
            if not e.is_file(follow_symlinks=False) or not e.name.lower().endswith(RESIM_UZANTI):
                continue
            if not AD_BICIMI.fullmatch(e.name) or not goreli_yol_dogru(r, RESIM_DERINLIK + 1) \
                    or any(not AD_BICIMI.fullmatch(p) for p in r.split("/")):
                notlar.append(f"geçersiz adlı resim gönderilmedi: {r!r}")
                continue
            bulunan.append((r, e.path))

    gez(calisma, "", 0)
    if len(bulunan) > RESIM_SAYI:
        notlar.append(f"{len(bulunan)} resim var; yalnız ilk {RESIM_SAYI} gönderildi")
        bulunan = bulunan[:RESIM_SAYI]
    return bulunan, notlar


def dosya_gonder(sock, tur, bilgi, tam, sinir):
    """Düz dosyayı (bağ izlemeden) çerçevelerle yollar. Uygun değilse False."""
    try:
        fd = os.open(tam, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK)
    except OSError:
        return False
    try:
        st = os.fstat(fd)
        if not stat.S_ISREG(st.st_mode) or st.st_size > sinir:
            return False
        bas = os.pread(fd, 16, 0)
        if tur == b"F" and not resim_turu(bas):
            return False
        json_cerceve(sock, tur, dict(bilgi, boyut=st.st_size))
        kalan = st.st_size
        konum = 0
        while kalan:
            parca = os.pread(fd, min(PARCA, kalan), konum)
            if not parca:
                parca = b"\x00" * min(PARCA, kalan)   # dosya küçüldü: akış bozulmasın (bildirilen boyut tutulur)
            cerceve_yaz(sock, b"B", parca)
            kalan -= len(parca)
            konum += len(parca)
        return True
    finally:
        os.close(fd)


def codex_ortami(ortam=None):
    """Codex'e giden ortam: yalnız birimin verdiği yollar (istemciden ortam değişkeni gelmez)."""
    o = os.environ if ortam is None else ortam
    return {"PATH": o.get("PATH", "/usr/local/bin:/usr/bin:/bin"), "HOME": o.get("HOME", "/nonexistent"),
            "CODEX_HOME": o.get("CODEX_HOME", ""), "LANG": "C.UTF-8", "TMPDIR": "/tmp"}


def surum_kilidi(yol, bekleme):
    """Codex sürüm kilidini paylaşımlı alır; fd döner. Dosya yoksa Red (kurulum eksik); süre dolarsa None (istek
    işlenmemiş sayılır, istemci bekleyip yeniden dener)."""
    try:
        fd = os.open(yol, os.O_RDONLY | os.O_NOFOLLOW)
    except OSError as e:
        raise Red(f"Codex kurulumu eksik: sürüm kilidi açılamadı ({e.strerror}); yöneticiye bildirin")
    bitis = time.monotonic() + bekleme
    while True:
        try:
            fcntl.flock(fd, fcntl.LOCK_SH | fcntl.LOCK_NB)
            return fd
        except BlockingIOError:
            if time.monotonic() >= bitis:
                os.close(fd)
                return None
            time.sleep(0.5)


def gunluk(ileti):
    sys.stderr.write(f"codex-kopru: {ileti}\n")
    sys.stderr.flush()


def hizmet_isle(sock, ayar, codex=CODEX, is_kok=IS_KOK, izinli=IZINLI_KOK, ortam=None, kilit=KILIT):
    """Tek bağlantıyı baştan sona işler. Döner: hizmetin çıkış kodu (0 = işlendi ya da reddedildi)."""
    bas = time.monotonic()
    sock.settimeout(OKUMA_ZAMANI)
    kilit_fd = None
    try:
        try:
            if ayar is None:
                raise Red("köprü ayarı okunamadı (/opt/acr-claw/codex-kopru.json); yöneticiye bildirin")
            plan = istek_al(SureliSoket(sock, ISTEK_SURESI), ayar, is_kok, izinli)
            if plan["kip"] in ("ciz", "oku") and guvenilir_proje_var((ortam or os.environ).get("CODEX_HOME", "")):
                raise Red("Codex ayarında güvenilir proje kaydı var (config.toml [projects]); projenin .codex ayarı "
                          "yüklenebilir. Kayıt silinmeden köprü çalışmaz")
            # Sürüm kilidi "başladı"dan ÖNCE: kurulum sürüyorsa istek işlenmemiş sayılır, istemci bekleyip yeniden dener.
            kilit_fd = surum_kilidi(kilit, KILIT_BEKLEME)
            if kilit_fd is None:
                gunluk("Codex kurulumu sürüyor (sürüm kilidi alınamadı); istek işlenmedi, istemci yeniden dener")
                return 0
        except Red as e:
            gunluk(f"reddedildi: {e}")
            try:
                cerceve_yaz(sock, b"H", str(e).encode("utf-8"))
                sock.shutdown(socket.SHUT_WR)
            except OSError:
                pass
            return 0
        except (Kopma, OSError) as e:
            gunluk(f"istek alınamadı: {e}")
            return 0
        return _calistir_ve_gonder(sock, plan, codex, is_kok, ortam, bas)
    finally:
        if kilit_fd is not None:
            os.close(kilit_fd)


def _calistir_ve_gonder(sock, plan, codex, is_kok, ortam, bas):
    if plan["kip"] in ("ciz", "oku") and plan["cikti"]:
        plan["cikti_yolu"] = os.path.join(is_kok, "cikti.txt")
    plan.setdefault("ref_yol", [])
    argv = komut_kur(plan, codex)
    gunluk(f"başladı: kip={plan['kip']} model={plan.get('model', '-')} effort={plan.get('effort', '-')} "
           f"referans={len(plan['ref_yol'])} paket={'evet' if plan.get('paket') else 'hayır'}")
    sock.settimeout(YAZMA_ZAMANI)
    try:
        cerceve_yaz(sock, b"A")
    except OSError:
        return 0
    kod, gitti = codex_kos(sock, argv, plan.get("cwd", is_kok if os.path.isdir(is_kok) else "/"),
                           plan.get("gorev_yolu"), codex_ortami(ortam))
    if gitti:
        gunluk(f"istemci gitti ya da durdurma istendi; Codex durduruldu (kod {kod}, {time.monotonic() - bas:.0f} sn)")
        return 0
    try:
        # Teslim eksikse (Codex 0 ile bitti ama istenen -o yok ya da gönderilemedi; bir resim elendi ya da
        # gönderilemedi) çıkış 74: çağıran eski bir dosyayı yeni sonuç sanmasın (Astra 2. ve 3. tur).
        eksik = False
        if plan["kip"] == "ciz":
            resimler, notlar = resimleri_bul(plan["cwd"])
            eksik = bool(notlar)
            for r, tam in resimler:
                if not dosya_gonder(sock, b"F", {"yol": r}, tam, RESIM_BOYUT):
                    notlar.append(f"resim gönderilmedi (boyut ya da tür): {r}")
                    eksik = True
            for n in notlar:
                cerceve_yaz(sock, b"E", f"codex köprüsü: {n}\n".encode())
        if plan.get("cikti_yolu"):
            if not os.path.lexists(plan["cikti_yolu"]):
                if kod == 0:
                    cerceve_yaz(sock, b"E", "codex köprüsü: -o istendi ama Codex son mesajı yazmadı\n".encode())
                    eksik = True
            elif not dosya_gonder(sock, b"K", {}, plan["cikti_yolu"], CIKTI_SINIRI):
                cerceve_yaz(sock, b"E", "codex köprüsü: -o çıktısı gönderilemedi (boyut ya da tür)\n".encode())
                eksik = True
        if kod == 0 and eksik:
            kod = 74
        json_cerceve(sock, b"X", {"kod": kod})
    except OSError as e:
        gunluk(f"sonuç gönderilemedi: {e}")
        return 0
    gunluk(f"bitti: kod {kod}, {time.monotonic() - bas:.0f} sn")
    return 0


def _istemci_uid(sock):
    import pwd
    ham = sock.getsockopt(socket.SOL_SOCKET, socket.SO_PEERCRED, struct.calcsize("3i"))
    _, uid, _ = struct.unpack("3i", ham)
    return uid, pwd.getpwnam(ISTEMCI_KULLANICI).pw_uid


def hizmet_main():
    if os.getuid() == 0:
        gunluk("hizmet root olarak koşmaz (birimde User=clawcodex eksik)")
        return 3
    signal.signal(signal.SIGTERM, _durdur_isareti)
    signal.signal(signal.SIGINT, _durdur_isareti)
    # Bağlantı 0 numaralı tanımlayıcıda (StandardInput=socket). Kopyası alınır, 0 /dev/null olur: Codex'e geçmez.
    sock = socket.socket(fileno=os.dup(0))
    nul = os.open(os.devnull, os.O_RDONLY)
    os.dup2(nul, 0)
    os.close(nul)
    try:
        gelen, beklenen = _istemci_uid(sock)
    except (OSError, KeyError) as e:
        gunluk(f"bağlanan doğrulanamadı: {e}")
        return 0
    if gelen != beklenen:
        gunluk(f"reddedildi: bağlanan kullanıcı {gelen} (yalnız {ISTEMCI_KULLANICI})")
        try:
            cerceve_yaz(sock, b"H", f"yalnız {ISTEMCI_KULLANICI} kullanıcısı bağlanır".encode())
        except OSError:
            pass
        return 0
    try:
        ayar = ayar_oku()
    except (OSError, ValueError) as e:
        gunluk(f"ayar okunamadı: {e}")
        ayar = None
    try:
        return hizmet_isle(sock, ayar)
    finally:
        sock.close()


def main(argv):
    if len(argv) >= 2 and argv[1] == "hizmet":
        return hizmet_main()
    if len(argv) >= 2 and argv[1] == "istemci":
        return istemci(argv[2:])
    sys.stderr.write("kullanım: codex-kopru.py istemci <codex argümanları> | hizmet\n")
    return 2


if __name__ == "__main__":
    sys.exit(main(sys.argv))
