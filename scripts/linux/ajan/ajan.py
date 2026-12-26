#!/usr/bin/env python3
"""ACR-Claw uzak ajan köprüsü (07.11.2026, Aydın: "claw kullanmadan ... alt ajanı gibi").

Mac'teki Claude oturumu işi tarif eder; bu köprü işi geliştirme VM'indeki Claude'a, runner'la AYNI kısıtlar altında
yaptırır. Mac yalnız tarif ve iş numarası gönderir: komut, klasör, ortam ya da systemd ayarı seçemez.

Üç rol, tek dosya:
  kopru      SSH zorlanmış komutu, `ajankopru` kullanıcısı (yetkisiz). İsteği diske yazar; durumu, akışı ve işin
             klasöründeki dosyaları okur.
  baslatici  root, systemd .path ve 30 sn'lik yedek zamanlayıcı tetikler. İsteği güvenli okur, doğrular, sıraya koyar,
             root'a ait DEĞİŞMEZ kopyasını alır, `acr-claw-ajan@<zincir>.service` başlatır ya da durdurur.
  calistir   claw, `acr-claw-ajan@<zincir>.service` içinde. Yalnız root'un kopyasını okur; Claude'u işin kendi git
             worktree'sinde koşturur, akışı ve sonucu yazar.

Paralel işler (08.11.2026, Aydın: "sunucuda birden fazla ajan çalışabilir geç kalıyoruz"):
  - İş zinciri = bir `baslat` ve ona gelen `devam`lar. Zincirin adı `<proje>_<8 hex>`; systemd birimi, git worktree'si
    (`AJAN_ISLER/<zincir>`), çıktı klasörü (`cikti/<zincir>/`) ve Claude oturumu zincire aittir. Birim yalnız kendi
    worktree'sine ve kendi çıktı klasörüne yazabilir (mount ad alanı); ana klon salt-okurdur, .git ortaktır.
  - Aynı anda en çok `en_cok` iş (varsayılan 2), bunların en çok `en_cok_agir`'i ağır render (varsayılan 1). Dolu olunca
    istek reddedilmez, sırada bekler (eskiden yeniye; ağır sınırına takılan iş arkasındaki hafif işi bekletmez).
  - Eski tek birimli işler (zincir adı = proje adı, çalışma klasörü ana klon) devam edebilir: aynı kurallarla sıraya girer.

Kilit = zincir başına systemd birimi: systemd çalışan birimi ikinci kez başlatmaz ve birimi ancak bütün süreçleri bitince
"inactive" sayar. Sonuç ya da durum dosyası kilit kanıtı DEĞİLDİR. İş bağlantıdan bağımsızdır; aynı `istek_kimligi`
ikinci işi açmaz.

Klasörler (AJAN_KOK, varsayılan /var/lib/acr-claw-ajan):
  istek/<id>/              ajankopru yazar (güvenilmez):   istek.json, istem.md, [durdur]
  istek/.tetik             ajankopru yazar; .path birimi bunu izler
  kabul/<id>/              root yazar, claw okur:          istek.json (doğrulanmış; zincir, ağır, yuva), istem.md (kopya)
  kabul/zincir-<z>.json    root yazar:                     zincirin en son kabul edilen işi
  kabul/proje-<ad>.json    eski düzen (08.11.2026 öncesi): projenin en son işi; yalnız okunur
  durum/<id>.json          root yazar:                     {"durum": kabul|ret, "neden", "durduruldu"}
  durum/kuyruk.json        root yazar:                     sıradaki işler ve bekleme nedenleri
  cikti/<z>/<id>/          claw yazar, ajankopru okur:     akis.jsonl (stream-json), sonuc.json, hata.log
  cikti/<id>/              eski düzenin çıktıları (yalnız okunur)
"""
import datetime
import json
import os
import re
import secrets
import signal
import stat
import subprocess
import sys
import time
import urllib.parse
import uuid

KOK = os.environ.get("AJAN_KOK", "/var/lib/acr-claw-ajan")
PROJELER = os.environ.get("AJAN_PROJELER", "/opt/acr-claw/ajan-projeler.json")
SINIR = os.environ.get("AJAN_SINIR", "/opt/acr-claw/ajan-sinir.json")
ISLER = os.environ.get("AJAN_ISLER", "/srv/projeler/claw/isler")   # zincirlerin worktree'leri (root'a ait üst klasör)
SYSTEMCTL = os.environ.get("AJAN_SYSTEMCTL", "/usr/bin/systemctl")
CLAUDE = os.environ.get("AJAN_CLAUDE", "/opt/acr-claw/claude/claude")
GIT = os.environ.get("AJAN_GIT", "git")
GENEL_ISTEM = os.environ.get("AJAN_GENEL_ISTEM", "/opt/acr-claw/istemler/istem-ajan-genel.md")
CLAW = os.environ.get("AJAN_CLAW", "claw")
KOPRU_GRUBU = os.environ.get("AJAN_KOPRU_GRUBU", "ajankopru")
AGIR_KILIT = "/run/acr-claw/agir.lock"   # `agir <komut>` (sinama ve istem): makinede aynı anda tek ağır render
BIRIM = "acr-claw-ajan@{}.service"

ID = re.compile(r"\d{8}-\d{6}-[0-9a-f]{8}")
PROJE = re.compile(r"[a-z0-9][a-z0-9-]{0,39}")
# Zincir adı: yeni düzende <proje>_<8 hex> (alt çizgi proje adında olamaz: eski ve yeni ad karışmaz); eski düzende proje.
ZINCIR = re.compile(r"[a-z0-9][a-z0-9-]{0,39}(?:_[0-9a-f]{8})?")
ISTEK_KIMLIGI = re.compile(r"[0-9a-f-]{8,64}")
OTURUM = re.compile(r"[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}")
# Bayrak verilmese de tarifte bu sözler geçerse iş ağır sayılır (yanlış "ağır" yalnız bekletir; yanlış "hafif" iki
# render'ı birden koşturur). Asıl yol istemcinin --agir bayrağıdır.
AGIR_SOZ = re.compile(r"remotion|render|whisper|after effects", re.IGNORECASE)
EN_COK_ISTEM = 200_000
EN_COK_JSON = 65_536
EN_COK_DOSYA = 4 * 1024 ** 3
EN_COK_ISTEK = 2_000          # istek klasöründe en çok bu kadar iş (disk dolmasın)
DAKIKADA_EN_COK = int(os.environ.get("AJAN_DAKIKADA_EN_COK", "20"))   # tetik seli izleyiciyi yormasın
IZLE_BEKLE = float(os.environ.get("AJAN_IZLE_BEKLE", "25"))
CALISIYOR = ("active", "activating", "deactivating", "reloading")
PORT_TABANI = 20000           # yuva n → 20000 + n*1000 … +999 (iş başına ayrı port aralığı)


class Gecersiz(Exception):
    pass


def yol(*p):
    return os.path.join(KOK, *p)


def simdi():
    return datetime.datetime.now().astimezone().isoformat(timespec="seconds")


def guvenli_oku(dizin, ad, sinir):
    """Güvenilmeyen dosyayı okur: dizin tanıtıcısına göre, bağ izlemeden, bloklamadan (FIFO askıda bırakmaz), yalnız
    normal dosya ve en çok `sinir` bayt. `dizin` kök (root'a ait) içindeki göreli yol parçalarıdır."""
    fd = os.open(KOK, os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW)
    try:
        for parca in dizin:
            yeni = os.open(parca, os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW, dir_fd=fd)
            os.close(fd)
            fd = yeni
        dosya = os.open(ad, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK, dir_fd=fd)
    finally:
        os.close(fd)
    try:
        st = os.fstat(dosya)
        if not stat.S_ISREG(st.st_mode) or st.st_size > sinir:
            raise Gecersiz("normal dosya değil ya da çok büyük")
        parcalar, kalan = [], sinir + 1
        while kalan > 0:
            b = os.read(dosya, min(kalan, 1 << 16))
            if not b:
                break
            parcalar.append(b)
            kalan -= len(b)
        veri = b"".join(parcalar)
        if len(veri) > sinir:
            raise Gecersiz("dosya çok büyük")
        return veri
    finally:
        os.close(dosya)


def guvenli_json(dizin, ad, varsayilan=None):
    try:
        d = json.loads(guvenli_oku(dizin, ad, EN_COK_JSON).decode("utf-8"))
    except (OSError, ValueError, UnicodeDecodeError, Gecersiz):
        return varsayilan
    return d if isinstance(d, dict) else varsayilan


def json_yaz(p, d, izin=0o640):
    g = p + ".yeni"
    fd = os.open(g, os.O_WRONLY | os.O_CREAT | os.O_TRUNC | os.O_NOFOLLOW, izin)
    with os.fdopen(fd, "w", encoding="utf-8") as f:
        json.dump(d, f, ensure_ascii=False)
    os.replace(g, p)


def hata(mesaj, kod=2):
    print(f"HATA: {mesaj}", file=sys.stderr)
    sys.exit(kod)


def projeler():
    try:
        with open(PROJELER, encoding="utf-8") as f:
            d = json.load(f)
    except (OSError, ValueError):
        return {}
    return d if isinstance(d, dict) else {}


def sinirlar():
    """(en çok iş, en çok ağır iş, worktree saklama günü). Dosya root'a aittir (kur-ajan.sh yazar); okunamazsa 2/1/14."""
    try:
        with open(SINIR, encoding="utf-8") as f:
            d = json.load(f)
    except (OSError, ValueError):
        d = {}
    d = d if isinstance(d, dict) else {}

    def sayi(ad, varsayilan, alt, ust):
        x = d.get(ad, varsayilan)
        return min(max(x, alt), ust) if isinstance(x, int) and not isinstance(x, bool) else varsayilan
    en_cok = sayi("en_cok", 2, 1, 8)
    return en_cok, sayi("en_cok_agir", 1, 1, en_cok), sayi("sakla_gun", 14, 1, 365)


def birim_durumu(zincir):
    try:
        r = subprocess.run([SYSTEMCTL, "is-active", BIRIM.format(zincir)], capture_output=True, text=True, timeout=10)
        return r.stdout.strip() or "bilinmiyor"
    except (OSError, subprocess.SubprocessError):
        return "bilinmiyor"


# ------------------------------------------------------------------ kayıtlar (root'un kabul klasörü)
def kabul_kaydi(i):
    return guvenli_json(("kabul", i), "istek.json", {})


def zincir_adi(kayit):
    """İşin zinciri. Eski kayıtta alan yoktur: zincir = proje (tek birim, ana klon)."""
    z = kayit.get("zincir") or kayit.get("proje")
    return z if isinstance(z, str) and ZINCIR.fullmatch(z) else None


def son_is(zincir):
    """Zincirin en son kabul edilen işi (root kaydı). Eski düzende proje-<ad>.json."""
    d = guvenli_json(("kabul",), f"zincir-{zincir}.json")
    if d is None and PROJE.fullmatch(zincir):
        d = guvenli_json(("kabul",), f"proje-{zincir}.json")
    i = (d or {}).get("is")
    return i if isinstance(i, str) and ID.fullmatch(i) else None


def cikti_yolu(i, kayit):
    """İşin çıktı klasörü (KOK'a göre parçalar): yeni düzende cikti/<zincir>/<iş>, eskide cikti/<iş>."""
    z = kayit.get("zincir")
    return ("cikti", z, i) if isinstance(z, str) and ZINCIR.fullmatch(z) else ("cikti", i)


def eski_zincir_mi(zincir, proje):
    """Zincir adı proje adına eşitse iş ana klonda çalışır (08.11.2026 öncesi düzenin devamı)."""
    return zincir == proje


# ------------------------------------------------------------------ klon kilidi (runner ile ORTAK)
LOCK_ROOT = os.environ.get("ACR_CLAW_LOCK_ROOT", "/run/acr-claw/locks")


def _cksum(veri):
    """POSIX `cksum` (mac.sh lock_key aynı değeri `printf %s "$key" | cksum` ile üretir)."""
    crc = 0
    for b in veri:
        crc ^= b << 24
        for _ in range(8):
            crc = ((crc << 1) ^ 0x04C11DB7) & 0xFFFFFFFF if crc & 0x80000000 else (crc << 1) & 0xFFFFFFFF
    n = len(veri)
    while n:
        crc ^= (n & 0xFF) << 24
        for _ in range(8):
            crc = ((crc << 1) ^ 0x04C11DB7) & 0xFFFFFFFF if crc & 0x80000000 else (crc << 1) & 0xFFFFFFFF
        n >>= 8
    return (~crc) & 0xFFFFFFFF


def klon_anahtari(dizin):
    """mac.sh lock_key ile birebir: "ino:<aygıt>:<inode>" → "<cksum>-<uzunluk>"."""
    st = os.stat(dizin)
    k = f"ino:{st.st_dev}:{st.st_ino}".encode()
    return f"{_cksum(k)}-{len(k)}"


def _sahip_canli(pid):
    try:
        pid = int(pid)
        os.kill(pid, 0)
    except (ValueError, OSError):
        return False
    try:
        with open(f"/proc/{pid}/cmdline", "rb") as f:
            komut = f.read().replace(b"\0", b" ").decode("utf-8", "replace")
    except OSError:
        return True   # okunamadı → temkinli: kilidi koru (mac.sh ile aynı)
    return "mac.sh" in komut or "/ajan.py calistir " in komut


def _alt_surecler():
    """/proc'tan {pid: ebeveyn} (aynı kullanıcının süreçleri görünür)."""
    eb = {}
    for ad in os.listdir("/proc"):
        if ad.isdigit():
            try:
                with open(f"/proc/{ad}/stat", "rb") as f:
                    alanlar = f.read().rsplit(b")", 1)[1].split()
                eb[int(ad)] = int(alanlar[1])
            except (OSError, IndexError, ValueError):
                pass
    return eb


def _oturum_durdur(sid):
    """mac.sh session_stop_wait ile aynı: oturum kimliğini taşıyan süreçler ve BÜTÜN alt ağaçları; TERM, en çok 10 sn,
    kalana KILL, en çok 2 sn. Dönüş: True = hiçbiri kalmadı."""
    if not os.path.isdir("/proc"):
        return True
    eb = _alt_surecler()
    kokler = []
    for pid in eb:
        try:
            with open(f"/proc/{pid}/cmdline", "rb") as f:
                if sid.encode() in f.read():
                    kokler.append(pid)
        except OSError:
            pass
    hepsi, yigin = set(), list(kokler)
    while yigin:
        p = yigin.pop()
        if p not in hepsi:
            hepsi.add(p)
            yigin.extend(c for c, e in eb.items() if e == p)
    hepsi.discard(os.getpid())

    def canli():
        kalan = []
        for p in hepsi:
            try:
                os.kill(p, 0)
                kalan.append(p)
            except OSError:
                pass
        return kalan
    for sinyal, bekle in ((signal.SIGTERM, 10), (signal.SIGKILL, 2)):
        for p in canli():
            try:
                os.kill(p, sinyal)
            except OSError:
                pass
        son = time.monotonic() + bekle
        while canli() and time.monotonic() < son:
            time.sleep(0.5)
        if not canli():
            return True
    return False


def birim_bos(ad):
    """True YALNIZ birim durmuş (inactive/failed) VE cgroup'unda süreç kalmadığı kanıtlanırsa. Belirsizlik = dolu."""
    try:
        r = subprocess.run([SYSTEMCTL, "show", "-p", "ActiveState", "-p", "ControlGroup", ad],
                           capture_output=True, text=True, timeout=10)
    except (OSError, subprocess.SubprocessError):
        return False
    if r.returncode != 0:
        return False
    alan = dict(x.split("=", 1) for x in r.stdout.splitlines() if "=" in x)
    if alan.get("ActiveState") not in ("inactive", "failed"):
        return False
    cg = alan.get("ControlGroup", "")
    if not cg:
        return True
    try:
        with open(f"/sys/fs/cgroup{cg}/cgroup.procs") as f:
            return not f.read().strip()
    except FileNotFoundError:
        return True   # cgroup kaldırılmış: süreç yok
    except OSError:
        return False


RUNNER_BIRIMI = "acr-claw-runner.service"
BIRIM_ADI = re.compile(r"acr-claw-(runner|ajan@[a-z0-9][a-z0-9-]{0,39}(?:_[0-9a-f]{8})?)\.service")


def _birim_suruyor(ad):
    """Birim çalışıyor mu? Boş olduğu kanıtlanamazsa EVET (temkinli)."""
    if not ad or not BIRIM_ADI.fullmatch(ad):
        return False
    return not birim_bos(ad)


def _kilit_oku(d, ad, n=80):
    try:
        with open(os.path.join(d, ad)) as f:
            return f.read(n).strip()
    except OSError:
        return ""


def _devral(d, gorulen, kendi_birim=""):
    """mac.sh dir_lock_takeover ile BİREBİR: bayat kilidi tek elden temizle (<kilit>.devral kilidiyle); kilit hâlâ
    gördüğümüz PID'i taşıyorsa ve sahibi ölmüşse, önce ölen sahibin oturumunu durdur; durmazsa DEVRETME."""
    t = d + ".devral"
    try:
        os.mkdir(t)
    except OSError:
        return   # başka biri temizliyor
    try:
        cur = _kilit_oku(d, "pid")
        if cur != gorulen:
            return
        if cur:
            if _sahip_canli(cur):
                return
            # Ölen sahibin süreçleri ancak kendi birimi boşalınca kesin biter (systemd, birimi bütün süreçleri ölmeden
            # "inactive" saymaz). Runner birimi çalışıyorsa ya da kilidi tutan birim hâlâ sürüyorsa DEVRALMA.
            # Kilit KENDİ birimimizin önceki koşusundansa güvenlidir: systemd birimi, önceki koşunun bütün süreçleri
            # bitmeden yeniden başlatmaz.
            obirim = _kilit_oku(d, "birim")
            if _birim_suruyor(RUNNER_BIRIMI) or (obirim != kendi_birim and _birim_suruyor(obirim)):
                return
            osid = _kilit_oku(d, "sid")
            if OTURUM.fullmatch(osid) and not _oturum_durdur(osid):
                return   # süreç kapanmadı: iki yazar olmasın
            _dizin_sil(d)
        else:
            try:
                if time.time() - os.stat(d).st_mtime >= 5:
                    _dizin_sil(d)
            except OSError:
                pass
    finally:
        try:
            os.rmdir(t)
        except OSError:
            pass


def _dizin_sil(d):
    try:
        for ad in os.listdir(d):
            os.unlink(os.path.join(d, ad))
        os.rmdir(d)
    except OSError:
        pass


def klon_kilidi_al(dizin, oturum="", birim=""):
    """mac.sh dir_lock_acquire ile aynı mkdir kilidi ve devral protokolü. Dönüş: kilit dizini ya da None (başkasında)."""
    try:
        os.makedirs(LOCK_ROOT, mode=0o700, exist_ok=True)
        d = os.path.join(LOCK_ROOT, klon_anahtari(dizin) + ".lock")
    except OSError:
        return None
    for _ in range(2):
        try:
            os.mkdir(d, 0o700)
        except FileExistsError:
            # Kilit KENDİ birimimizin önceki koşusundansa bayattır: systemd birimi, önceki koşunun bütün süreçleri
            # bitmeden yeniden başlatmaz. (Birim kendi PID ad alanında koştuğu için PID her koşuda aynıdır; PID'e
            # bakılsaydı bayat kilit canlı görünürdü.)
            if birim and _kilit_oku(d, "birim") == birim:
                _dizin_sil(d)
                continue
            pid = _kilit_oku(d, "pid")
            if pid and _sahip_canli(pid):
                return None
            _devral(d, pid, birim)
            continue
        except OSError:
            return None
        with open(os.path.join(d, "pid"), "w") as f:
            f.write(str(os.getpid()))
        if oturum:   # ajan ölürse runner'ın devral'ı bu oturumu durdurabilsin
            with open(os.path.join(d, "sid"), "w") as f:
                f.write(oturum)
        if birim:    # runner, bu birim sürdükçe kilidi devralmaz
            with open(os.path.join(d, "birim"), "w") as f:
                f.write(birim)
        return d
    return None


def _cgroup_temizle():
    """Kendi cgroup'umuzdaki öteki süreçleri (Claude'un bıraktığı alt süreçler) durdurur. True = yalnız biz kaldık.
    Klon kilidi ancak böyle bırakılır: aksi hâlde runner, süren bir yazıcı varken klona girebilirdi."""
    procs = os.environ.get("AJAN_CGROUP_PROCS")   # yalnız testler (systemd'siz ortam)
    if not procs:
        try:
            with open("/proc/self/cgroup") as f:
                yolu = f.read().strip().split("::", 1)[1]
            procs = f"/sys/fs/cgroup{yolu}/cgroup.procs"
        except (OSError, IndexError):
            return False

    def otekiler():
        try:
            with open(procs) as f:
                return [int(x) for x in f.read().split() if int(x) != os.getpid()]
        except (OSError, ValueError):
            return None
    for sinyal, bekle in ((signal.SIGTERM, 10), (signal.SIGKILL, 2)):
        kalan = otekiler()
        if kalan is None:
            return False
        if not kalan:
            return True
        for p in kalan:
            try:
                os.kill(p, sinyal)
            except OSError:
                pass
        son = time.monotonic() + bekle
        while otekiler() and time.monotonic() < son:
            time.sleep(0.5)
    return otekiler() == []


def klon_kilidi_birak(d):
    try:
        with open(os.path.join(d, "pid")) as f:
            if f.read().strip() != str(os.getpid()):
                return
        _dizin_sil(d)
    except OSError:
        pass


# ------------------------------------------------------------------ kopru (ajankopru, yetkisiz)
def _yeni_id():
    return datetime.datetime.now().strftime("%Y%m%d-%H%M%S") + "-" + secrets.token_hex(4)


def _istem_oku():
    veri = sys.stdin.buffer.read(EN_COK_ISTEM + 1)
    if len(veri) > EN_COK_ISTEM:
        hata(f"tarif çok uzun (en çok {EN_COK_ISTEM} bayt)")
    metin = veri.decode("utf-8", errors="replace").strip()
    if not metin:
        hata("tarif boş")
    return metin


def _isler(en_cok=EN_COK_ISTEK * 2):
    """İş numaraları (sıralı). Klasör doğrudan yazılarak şişirilse de en çok `en_cok` ad okunur (sınırlı tarama)."""
    try:
        with os.scandir(yol("istek")) as it:
            adlar = [e.name for _, e in zip(range(en_cok * 4), it) if ID.fullmatch(e.name)]
    except OSError:
        return []
    return sorted(adlar)[:en_cok]


def _var_olan(istek_kimligi):
    """Aynı istek kimliğiyle açılmış iş varsa numarasını döner (yeniden denemede çift iş açılmaz)."""
    if istek_kimligi:
        for ad in _isler():
            if guvenli_json(("istek", ad), "istek.json", {}).get("istek_kimligi") == istek_kimligi:
                return ad
    return None


def _istek_ac(veri, istem):
    import fcntl
    kilit = os.open(yol("istek", ".kota"), os.O_RDWR | os.O_CREAT | os.O_NOFOLLOW, 0o640)
    try:
        fcntl.flock(kilit, fcntl.LOCK_EX)   # sayım ve oluşturma tek parça (eşzamanlı çağrılar kotayı aşamaz)
        return _istek_ac_kilitli(veri, istem)
    finally:
        os.close(kilit)


def _istek_ac_kilitli(veri, istem):
    var = _var_olan(veri.get("istek_kimligi"))
    if var:
        print(var)
        return 0
    isler = _isler()
    if len(isler) >= EN_COK_ISTEK:
        hata("iş sınırı doldu; eski işler temizlenmeli")
    bu_dakika = datetime.datetime.now().strftime("%Y%m%d-%H%M")
    if sum(1 for x in isler if x.replace("-", "")[:12] == bu_dakika.replace("-", "")) >= DAKIKADA_EN_COK:
        hata("çok sık istek; bir dakika sonra yeniden dene")
    i = _yeni_id()
    gizli = yol("istek", f".hazirlaniyor-{i}")   # başlatıcı görmez (ad, iş numarası biçiminde değil)
    os.mkdir(gizli, 0o750)
    fd = os.open(os.path.join(gizli, "istem.md"), os.O_WRONLY | os.O_CREAT | os.O_EXCL | os.O_NOFOLLOW, 0o640)
    with os.fdopen(fd, "w", encoding="utf-8") as f:
        f.write(istem + "\n")
    json_yaz(os.path.join(gizli, "istek.json"), {**veri, "olusturma": simdi()})
    os.rename(gizli, yol("istek", i))             # tamamı tek adımda görünür
    _tetikle()
    print(i)
    return 0


def _tetikle():
    with open(yol("istek", ".tetik"), "w") as f:
        f.write(simdi() + "\n")


def _id_al(s):
    if not s or not ID.fullmatch(s):
        hata("iş numarası geçersiz")
    if not os.path.isdir(yol("istek", s)):
        hata("böyle bir iş yok", 3)
    return s


def _sira_nedeni(i):
    """Başlatıcının son taramada yazdığı bekleme nedeni (root'un kuyruk kaydı)."""
    for b in (guvenli_json(("durum",), "kuyruk.json", {}).get("bekleyen") or [])[:500]:
        if isinstance(b, dict) and b.get("is") == i and isinstance(b.get("neden"), str):
            return b["neden"][:300]
    return "sırada (başlatıcı henüz bakmadı)"


def _ozet(i):
    """İşin durumu. Güvenilir kaynaklar: kabul/ ve durum/ (root), birim durumu (systemd); sonuç claw'dandır."""
    kabul = kabul_kaydi(i)
    istek = kabul or guvenli_json(("istek", i), "istek.json", {})
    durum = guvenli_json(("durum",), i + ".json")
    o = {"is": i, "proje": istek.get("proje"), "zincir": kabul.get("zincir"), "devam": istek.get("devam"),
         "olusturma": istek.get("olusturma"), "agir": bool(kabul.get("agir", istek.get("agir"))),
         "durum": (durum or {}).get("durum"), "neden": (durum or {}).get("neden")}
    if durum is None:
        o["durum"], o["neden"] = "sirada", _sira_nedeni(i)
        return o
    if durum.get("durum") != "kabul":
        return o
    zincir = zincir_adi(kabul)
    birim = birim_durumu(zincir) if zincir and son_is(zincir) == i else "inactive"
    sonuc = guvenli_json(cikti_yolu(i, kabul), "sonuc.json")
    if birim in CALISIYOR:
        o["durum"] = "calisiyor"
    elif sonuc:
        o["durum"] = sonuc.get("durum") if sonuc.get("durum") in ("bitti", "hata", "durduruldu") else "hata"
        o["sonuc"] = sonuc
    elif durum.get("durduruldu"):
        o["durum"] = "durduruldu"
    elif os.path.isdir(yol(*cikti_yolu(i, kabul))) or birim == "failed":
        o["durum"], o["neden"] = "hata", f"iş sonuç yazmadan bitti (birim: {birim})"
    else:
        o["durum"], o["neden"] = "sirada", "kabul edildi, başlıyor"
    return o


def _akis_oku(parcalar, bas, en_cok=1 << 20):
    """akis.jsonl'den `bas` baytından en çok 1 MB, son tam satıra kadar; dönüş (veri, yeni konum). claw'ın yazdığı dosya
    güvenilmez: dizin tanıtıcısından bağ izlenmeden, bloklamadan, yalnız normal dosya; bütün okuma AYNI tanıtıcıyla."""
    try:
        fd = os.open(KOK, os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW)
        try:
            for parca in parcalar:
                yeni = os.open(parca, os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW, dir_fd=fd)
                os.close(fd)
                fd = yeni
            dosya = os.open("akis.jsonl", os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK, dir_fd=fd)
        finally:
            os.close(fd)
    except OSError:
        return b"", bas
    try:
        if not stat.S_ISREG(os.fstat(dosya).st_mode):
            return b"", bas
        os.lseek(dosya, bas, os.SEEK_SET)
        veri = os.read(dosya, en_cok)
        son_satir = veri.rfind(b"\n")
        if son_satir >= 0:
            return veri[:son_satir + 1], bas + son_satir + 1
        if len(veri) < en_cok:
            return b"", bas   # satır henüz yazılıyor
        # 1 MB'tan uzun tek satır: satır sonunu aynı tanıtıcıyla ara (en çok 64 MB), atla ve açıkça bildir.
        konum = bas + len(veri)
        while konum - bas < 64 * en_cok:
            parca = os.read(dosya, en_cok)
            if not parca:
                return b"", bas
            n = parca.find(b"\n")
            if n >= 0:
                konum += n + 1
                break
            konum += len(parca)
        return (json.dumps({"type": "_kesik", "atlanan_bayt": konum - bas}) + "\n").encode(), konum
    finally:
        os.close(dosya)


def _bitti_mi(o):
    return o["durum"] in ("bitti", "hata", "durduruldu", "ret")


def _getir_koku(hedef):
    """`getir`in okuyacağı klasör: iş numarası verildiyse o işin çalışma klasörü (zincirin worktree'si ya da eski
    işlerde ana klon), proje adı verildiyse ana klon. Yol root'un kayıtlarından ve izin listesinden kurulur."""
    if ID.fullmatch(hedef):
        if not os.path.isdir(yol("istek", hedef)):
            hata("böyle bir iş yok", 3)
        kayit = kabul_kaydi(hedef)
        p = projeler().get(kayit.get("proje")) if isinstance(kayit.get("proje"), str) else None
        if not kayit or not isinstance(p, dict) or not p.get("dizin"):
            hata("iş kabul edilmemiş ya da projesi izin listesinde yok", 3)
        z = kayit.get("zincir")
        if isinstance(z, str) and ZINCIR.fullmatch(z) and not eski_zincir_mi(z, kayit["proje"]):
            return os.path.join(ISLER, z)
        return p["dizin"]
    if not PROJE.fullmatch(hedef):
        hata("kullanım: getir <iş numarası | proje> <yüzde-kodlu göreli yol>")
    p = projeler().get(hedef)
    if not isinstance(p, dict) or not p.get("dizin"):
        hata("proje izin listesinde yok")
    return p["dizin"]


def _getir(a):
    """İşin klasöründen tek dosya (video, ses, görsel): yalnız okuma; .git ve .env* verilmez. Yol, klasörün dizin
    tanıtıcısından başlayarak bileşen bileşen ve bağ izlenmeden açılır (aradaki bileşen bağla değiştirilse de dışarı
    çıkılmaz); aktarılan bayt açılıştaki boyutla sınırlıdır."""
    if len(a) != 2:
        hata("kullanım: getir <iş numarası | proje> <yüzde-kodlu göreli yol>")
    kok = _getir_koku(a[0])
    goreli = urllib.parse.unquote(a[1])
    parcalar = [x for x in goreli.split("/") if x not in ("", ".")]
    if goreli.startswith("/") or not parcalar or ".." in parcalar:
        hata("yol proje klasörünün dışında")
    if ".git" in parcalar or any(x.startswith(".env") for x in parcalar):
        hata("bu dosya verilmez (.git ya da .env)")
    try:
        fd = os.open(kok, os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW)
        for parca in parcalar[:-1]:
            yeni = os.open(parca, os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW, dir_fd=fd)
            os.close(fd)
            fd = yeni
        dosya = os.open(parcalar[-1], os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK, dir_fd=fd)
        os.close(fd)
    except OSError:
        hata("dosya yok, okunamıyor ya da yolda bağ var", 3)
    with os.fdopen(dosya, "rb") as f:
        st = os.fstat(f.fileno())
        if not stat.S_ISREG(st.st_mode):
            hata("normal dosya değil", 3)
        kalan = st.st_size
        if kalan > EN_COK_DOSYA:
            hata("dosya çok büyük")
        while kalan > 0:
            b = f.read(min(kalan, 1 << 20))
            if not b:
                break
            sys.stdout.buffer.write(b)
            kalan -= len(b)
    return 0


def _istek_secenekleri(a):
    """baslat/devam ek argümanları: [istek kimliği] [agir]."""
    ik, agir = None, False
    for x in a:
        if x == "agir" and not agir:
            agir = True
        elif ik is None and ISTEK_KIMLIGI.fullmatch(x):
            ik = x
        else:
            hata("istek kimliği ya da seçenek geçersiz")
    return ik, agir


def kopru():
    arg = os.environ.get("SSH_ORIGINAL_COMMAND", "").split()
    if not arg:
        hata("komut yok (baslat | devam | durum | izle | sonuc | liste | durdur | getir)")
    k, a = arg[0], arg[1:]
    if k == "baslat":
        if not a or not PROJE.fullmatch(a[0]):
            hata("proje adı geçersiz")
        ik, agir = _istek_secenekleri(a[1:])
        return _istek_ac({"tur": "baslat", "proje": a[0], "istek_kimligi": ik, "agir": agir}, _istem_oku())
    if k == "devam":
        onceki = _id_al(a[0] if a else None)
        ik, agir = _istek_secenekleri(a[1:])
        return _istek_ac({"tur": "devam", "devam": onceki, "istek_kimligi": ik, "agir": agir}, _istem_oku())
    if k == "durum":
        print(json.dumps(_ozet(_id_al(a[0] if a else None)), ensure_ascii=False))
        return 0
    if k == "sonuc":
        o = _ozet(_id_al(a[0] if a else None))
        print(json.dumps(o.get("sonuc") or {"durum": o["durum"], "neden": o.get("neden")}, ensure_ascii=False))
        return 0
    if k == "izle":
        i = _id_al(a[0] if a else None)
        try:
            bas = max(int(a[1]) if len(a) > 1 else 0, 0)
        except ValueError:
            hata("bayt konumu geçersiz")
        son = time.monotonic() + IZLE_BEKLE
        while True:
            o = _ozet(i)
            parca, yeni = _akis_oku(cikti_yolu(i, kabul_kaydi(i)), bas)
            if parca or _bitti_mi(o) or time.monotonic() >= son:
                sys.stdout.write(parca.decode("utf-8", "replace"))
                print(json.dumps({"_kopru": {"bayt": yeni, "durum": o["durum"], "neden": o.get("neden")}},
                                 ensure_ascii=False))
                return 0
            time.sleep(1)
    if k == "liste":
        for i in list(reversed(_isler()))[:20]:
            o = _ozet(i)
            ek = ("devam " + o["devam"]) if o.get("devam") else ""
            print(f'{i}\t{o["proje"]}\t{o["durum"]}{" (ağır)" if o.get("agir") else ""}\t{o.get("zincir") or "-"}\t{ek}')
        return 0
    if k == "getir":
        return _getir(a)
    if k == "durdur":
        i = _id_al(a[0] if a else None)
        if os.path.lexists(yol("istek", i, "durdur")):
            print(f"{i} için durdurma zaten istenmiş")
            return 0
        open(yol("istek", i, "durdur"), "w").close()
        _tetikle()
        print(f"{i} için durdurma istendi")
        return 0
    hata(f"bilinmeyen komut: {k}")


# ------------------------------------------------------------------ baslatici (root)
def _dogrula(i):
    """Geçersizse Gecersiz yükseltir; geçerliyse (zincir, kabul kaydı, tarif baytları). Kaynak sınırı burada DEĞİL,
    sırada denetlenir: dolu olmak ret nedeni değildir."""
    istek = guvenli_json(("istek", i), "istek.json")
    if not isinstance(istek, dict):
        raise Gecersiz("istek okunamadı")
    try:
        tarif = guvenli_oku(("istek", i), "istem.md", EN_COK_ISTEM + 2)
    except (OSError, Gecersiz):
        raise Gecersiz("tarif dosyası geçersiz")
    if not tarif.strip():
        raise Gecersiz("tarif boş")
    kayit = {"tur": istek.get("tur"), "olusturma": istek.get("olusturma"),
             "agir": istek.get("agir") is True or bool(AGIR_SOZ.search(tarif.decode("utf-8", "replace")))}
    if istek.get("tur") == "devam":
        onceki = istek.get("devam")
        if not isinstance(onceki, str) or not ID.fullmatch(onceki):
            raise Gecersiz("önceki iş numarası geçersiz")
        onceki_kabul = guvenli_json(("kabul", onceki), "istek.json")
        if not onceki_kabul:
            raise Gecersiz("önceki iş kabul edilmemiş")
        oturum = str(onceki_kabul.get("oturum", ""))
        onceki_sonuc = guvenli_json(cikti_yolu(onceki, onceki_kabul), "sonuc.json", {})
        if not OTURUM.fullmatch(oturum) or onceki_sonuc.get("durum") not in ("bitti", "hata", "durduruldu"):
            raise Gecersiz("önceki iş bitmemiş ya da oturumu yok")
        if onceki_sonuc.get("oturum") != oturum:
            raise Gecersiz("önceki işin sonucundaki oturum kabul kaydıyla uyuşmuyor")
        proje = onceki_kabul.get("proje")
        zincir = zincir_adi(onceki_kabul)
        if not zincir:
            raise Gecersiz("önceki işin zinciri geçersiz")
        # Eski düzende (zincir = proje) bütün oturumlar tek birimi paylaşır: zincirin son işi bir oturumun son işi
        # DEĞİLDİR. Orada "son iş" aynı Claude oturumunun en son KABUL edilen işidir (reddedilen istek sayılmaz).
        son = _oturumun_son_isi(oturum) if eski_zincir_mi(zincir, proje_adi(onceki_kabul)) else son_is(zincir)
        if son != onceki:
            raise Gecersiz(f"önceki iş zincirin son işi değil; devam en son işe verilir ({son or '?'})")
        kayit.update({"devam": onceki, "oturum": oturum})
        if onceki_kabul.get("agir") is not False:   # ağır zincirin devamı da ağırdır (eski kayıt: bilinmez → ağır)
            kayit["agir"] = True
    elif istek.get("tur") == "baslat":
        proje = istek.get("proje")
        zincir = f"{proje}_{i[-8:]}" if isinstance(proje, str) and PROJE.fullmatch(proje) else None
        kayit["oturum"] = str(uuid.uuid4())
    else:
        raise Gecersiz("istek türü geçersiz")
    p = projeler().get(proje) if isinstance(proje, str) and PROJE.fullmatch(proje) else None
    if not isinstance(p, dict) or not os.path.isdir(p.get("dizin", "")):
        raise Gecersiz("proje izin listesinde yok")
    if not zincir or not (eski_zincir_mi(zincir, proje) or zincir.startswith(proje + "_")):
        raise Gecersiz("iş zinciri adı geçersiz")
    if kayit["tur"] == "baslat" and (os.path.lexists(yol("kabul", f"zincir-{zincir}.json"))
                                     or os.path.lexists(yol("cikti", zincir))
                                     or os.path.lexists(os.path.join(ISLER, zincir))):
        raise Gecersiz("iş zinciri adı daha önce kullanılmış; yeni iş başlatın")
    if kayit["tur"] == "devam" and not eski_zincir_mi(zincir, proje) and not os.path.isdir(os.path.join(ISLER, zincir)):
        raise Gecersiz("iş zincirinin çalışma klasörü silinmiş (eski iş); yeni iş başlatın")
    kayit.update({"proje": proje, "zincir": zincir})
    return zincir, kayit, tarif


def proje_adi(kayit):
    p = kayit.get("proje")
    return p if isinstance(p, str) and PROJE.fullmatch(p) else None


def _oturumun_son_isi(oturum, en_cok=5000):
    """Bu Claude oturumunun en son kabul edilen işi (root'un kabul klasörü; reddedilen isteklerin kaydı yoktur).

    Sıra iş numarasından DEĞİL, zincirin kendisinden çıkar: son iş, oturumun öteki hiçbir işinin `devam` ettirmediği iştir.
    İş numarası saniye + rastgele ekten oluşur; aynı saniyede açılan iki işin sıralaması rastgeledir (08.11.2026, sınamada
    yarı yarıya yanlış işi "son" sanıyordu). Zincir çatallanmışsa (olmamalı) en yeni numaralı uç seçilir."""
    try:
        with os.scandir(yol("kabul")) as it:
            adlar = sorted((e.name for _, e in zip(range(en_cok * 2), it) if ID.fullmatch(e.name)), reverse=True)
    except OSError:
        return None
    isler, devam_edilen = [], set()
    for ad in adlar[:en_cok]:
        k = kabul_kaydi(ad)
        if str(k.get("oturum", "")) == oturum:
            isler.append(ad)
            if isinstance(k.get("devam"), str):
                devam_edilen.add(k["devam"])
    uclar = [ad for ad in isler if ad not in devam_edilen]
    return uclar[0] if uclar else (isler[0] if isler else None)


def _kabul_et(i, kayit, tarif):
    """Root'a ait değişmez kopya: çalıştırıcı yalnız bunu okur (kabulden sonra istek değiştirilse de etkisiz)."""
    d = yol("kabul", i)
    os.mkdir(d, 0o750)
    fd = os.open(os.path.join(d, "istem.md"), os.O_WRONLY | os.O_CREAT | os.O_EXCL | os.O_NOFOLLOW, 0o640)
    with os.fdopen(fd, "wb") as f:
        f.write(tarif)
    json_yaz(os.path.join(d, "istek.json"), kayit)


def _sahipler():
    """(claw uid, claw gid, köprü gid) ya da root değilsek None (testler: sahiplik değiştirilmez)."""
    if os.getuid() != 0:
        return None
    import grp
    import pwd
    k = pwd.getpwnam(CLAW)
    return k.pw_uid, k.pw_gid, grp.getgrnam(KOPRU_GRUBU).gr_gid


def _klasor_ac(ust, ad, sahip, grup, izin, var_olabilir):
    """Root'un `ust` (root'a ait) klasöründe `ad` alt klasörünü bağ izlemeden açar ve sahibini verir."""
    fd = os.open(ust, os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW)
    try:
        try:
            os.mkdir(ad, izin, dir_fd=fd)
        except FileExistsError:
            if not var_olabilir:
                raise Gecersiz(f"{ad} zaten var")
        alt = os.open(ad, os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW, dir_fd=fd)
        try:
            if sahip is not None:
                os.fchown(alt, sahip, grup)
                os.fchmod(alt, izin)
        finally:
            os.close(alt)
    finally:
        os.close(fd)


def _alan_hazirla(zincir, kayit):
    """Birim başlamadan root hazırlar: zincirin çıktı klasörü (claw:köprü, 2750) ve yeni zincirde boş worktree
    klasörü (claw, 750). Birim bu ikisine YALNIZ kendi adıyla yazabilir (ReadWritePaths=…/%i)."""
    s = _sahipler()
    _klasor_ac(yol("cikti"), zincir, s and s[0], s and s[2], 0o2750, kayit["tur"] == "devam")
    if not eski_zincir_mi(zincir, kayit["proje"]):
        _klasor_ac(ISLER, zincir, s and s[0], s and s[1], 0o750, kayit["tur"] == "devam")


BUTCE = 50   # bir taramada en çok bu kadar yeni istek doğrulanır (tetik seline karşı)


def _bekleyenler(en_cok=None):
    """Durumu henüz yazılmamış istekler, eskiden yeniye, en çok `en_cok` tane. Bütün klasör taranır (yeni istek, eski ya
    da geçersiz adların arkasında görünmez kalmasın) ama bellekte yalnız en eski `en_cok` ad tutulur (heap)."""
    import heapq
    en_cok = en_cok or BUTCE

    def adaylar():
        # Sıra anahtarı: adın saniyelik zamanı, sonra klasörün oluşma anı (aynı saniyedeki istekler rastgele ekle
        # değil, geliş sırasıyla dizilir; klasör tek adımda yeniden adlandırılarak görünür).
        try:
            with os.scandir(yol("istek")) as it:
                for e in it:
                    if ID.fullmatch(e.name) and not os.path.lexists(yol("durum", e.name + ".json")):
                        try:
                            ctime = e.stat(follow_symlinks=False).st_ctime_ns
                        except OSError:
                            ctime = 0
                        yield (e.name[:15], ctime, e.name)
        except OSError:
            return
    return [x[2] for x in heapq.nsmallest(en_cok, adaylar())]


def _durdurulacaklar():
    """Kabul edilmiş, henüz durdurulmamış ve durdurma istenmiş işler. Kaynak root'un durum klasörüdür."""
    sonuc = []
    try:
        with os.scandir(yol("durum")) as it:
            for e in it:
                ad = e.name[:-5] if e.name.endswith(".json") else ""
                if ID.fullmatch(ad) and os.path.lexists(yol("istek", ad, "durdur")):
                    d = guvenli_json(("durum",), e.name, {})
                    if d.get("durum") == "kabul" and not d.get("durduruldu"):
                        sonuc.append((ad, d))
    except OSError:
        pass
    return sonuc


def calisan_zincirler():
    """systemd'ye göre süren ajan birimlerinin zincirleri. None = ölçülemedi (başlatıcı o tur hiçbir iş başlatmaz)."""
    try:
        r = subprocess.run([SYSTEMCTL, "list-units", "--all", "--plain", "--no-legend", "--no-pager", "--type=service",
                            "acr-claw-ajan@*"], capture_output=True, text=True, timeout=20)
    except (OSError, subprocess.SubprocessError):
        return None
    if r.returncode != 0:
        return None
    zincirler = set()
    for satir in r.stdout.splitlines():
        alan = satir.split()
        if len(alan) < 3 or not alan[0].startswith("acr-claw-ajan@") or not alan[0].endswith(".service"):
            continue
        z = alan[0][len("acr-claw-ajan@"):-len(".service")]
        if alan[2] not in ("inactive", "failed"):
            if not ZINCIR.fullmatch(z):
                return None   # tanımadığımız bir ajan birimi çalışıyor: sayamıyoruz, dolu say
            zincirler.add(z)
    return zincirler


def _zincir_bilgisi(z):
    """Süren zincirin son işi ağır mı, hangi yuvada? Eski kaydın ağırlığı bilinmez: ağır sayılır (temkinli)."""
    k = kabul_kaydi(son_is(z) or "")
    return (k.get("agir") if "zincir" in k else True) is not False, k.get("yuva")


def _temizle(sakla_gun, calisan):
    """Son işi `sakla_gun`dan eski ve birimi boş zincirlerin worktree'sini siler (git dışı çıktılar dahil; dal ve
    commit'ler ortak .git'te kalır). Tarama başına en çok 3 klasör; bağ izlemeyen silme yoksa hiç silmez."""
    import shutil
    if not shutil.rmtree.avoids_symlink_attacks:
        return
    sinir = time.time() - sakla_gun * 86400
    silinen = 0
    try:
        with os.scandir(ISLER) as it:
            adlar = [e.name for _, e in zip(range(10_000), it)]
    except OSError:
        return
    for z in adlar:
        if silinen >= 3:
            break
        if "_" not in z or not ZINCIR.fullmatch(z) or z in calisan:
            continue
        try:
            if os.stat(yol("kabul", f"zincir-{z}.json")).st_mtime > sinir:
                continue
        except OSError:
            continue   # kaydı olmayan klasöre dokunulmaz
        if not birim_bos(BIRIM.format(z)):
            continue
        try:
            shutil.rmtree(os.path.join(ISLER, z))
            silinen += 1
            print(f"temizlendi: {z} (son iş {sakla_gun} günden eski)")
        except OSError:
            pass


def baslatici():
    # 1) Durdurmalar önce ve ayrı: yeni isteklerin seli onları geciktiremez.
    for ad, d in _durdurulacaklar():
        try:
            z = zincir_adi(kabul_kaydi(ad))
            if z and son_is(z) == ad:   # sonuç dosyası claw'ındır: kanıt sayılmaz, birim durdurulur ve doğrulanır
                r = subprocess.run([SYSTEMCTL, "stop", BIRIM.format(z)], check=False, timeout=120)
                if r.returncode != 0 or not birim_bos(BIRIM.format(z)):
                    continue   # durduğu kanıtlanmadı: işaret yazılmaz, sonraki tur yeniden dener
            json_yaz(yol("durum", ad + ".json"), {**d, "durduruldu": simdi()})
        except Exception:
            continue
    # 2) Sıra: bekleyen istekler, eskiden yeniye, tarama başına en çok BUTCE.
    en_cok, en_cok_agir, sakla_gun = sinirlar()
    calisan = calisan_zincirler()
    bilgi = {z: _zincir_bilgisi(z) for z in (calisan or ())}
    sira_kapali = None if calisan is not None else "birim durumu ölçülemedi; bir sonraki taramada yeniden bakılır"
    if os.path.lexists(yol("kabul", ".bakim")):   # kurulum sürüyor: durdurmalar yukarıda işlendi, yeni iş kabul edilmez
        sira_kapali = "bakım: sunucuda kurulum sürüyor; bitince başlar"
    bekleyen = []
    for ad in _bekleyenler(BUTCE):
        dp = yol("durum", ad + ".json")
        try:
            if os.path.lexists(yol("istek", ad, "durdur")):
                json_yaz(dp, {"durum": "ret", "neden": "başlamadan durduruldu", "zaman": simdi()})
                continue
            try:
                zincir, kayit, tarif = _dogrula(ad)
            except Gecersiz as e:
                json_yaz(dp, {"durum": "ret", "neden": str(e), "zaman": simdi()})
                continue
            if sira_kapali:
                bekleyen.append({"is": ad, "neden": sira_kapali})
                continue
            if zincir in calisan or not birim_bos(BIRIM.format(zincir)):
                bekleyen.append({"is": ad, "neden": "aynı iş zincirinin önceki işi henüz kapanmadı"})
                continue
            # Eski düzen birimi (zincir = proje) ana klonun tamamına yazar; 08.11.2026 öncesi ayarla başlamışsa bütün
            # çıktı klasörüne de yazabilir (çalışan sürecin ad alanı daemon-reload ile değişmez). Bu yüzden eski düzen
            # işi YALNIZ çalışır: o sürerken yeni iş başlamaz, o da ancak makine boşken başlar (Astra, 08.11.2026).
            eski = sorted(x for x in calisan if "_" not in x)
            if eski or ("_" not in zincir and calisan):
                sira_kapali = (f"sırada: eski düzen işi sürüyor ({', '.join(eski)}); o bitince başlar" if eski
                               else "sırada: eski düzen işi ancak başka iş yokken başlar")
                bekleyen.append({"is": ad, "neden": sira_kapali})
                continue
            if len(calisan) >= en_cok:
                # Sıra burada kapanır: arkadaki işler bu işin önüne geçmez (ağır iş aç kalmaz).
                sira_kapali = f"sırada: {len(calisan)} iş çalışıyor (en çok {en_cok})"
                bekleyen.append({"is": ad, "neden": sira_kapali})
                continue
            agir_sayisi = sum(1 for a, _ in bilgi.values() if a)
            if kayit["agir"] and agir_sayisi >= en_cok_agir:
                bekleyen.append({"is": ad, "neden": f"sırada: ağır render sınırı dolu ({agir_sayisi}/{en_cok_agir})"})
                continue
            dolu_yuvalar = {y for _, y in bilgi.values()}
            kayit["yuva"] = next(n for n in range(1, en_cok + 2) if n not in dolu_yuvalar)
            kayit["kabul"] = simdi()
            _alan_hazirla(zincir, kayit)
            _kabul_et(ad, kayit, tarif)
            json_yaz(yol("kabul", f"zincir-{zincir}.json"), {"is": ad, "zaman": simdi()})
            json_yaz(dp, {"durum": "kabul", "zaman": simdi()})
            calisan.add(zincir)
            bilgi[zincir] = (kayit["agir"], kayit["yuva"])
            r = subprocess.run([SYSTEMCTL, "start", "--no-block", BIRIM.format(zincir)], check=False, timeout=60)
            if r.returncode != 0:
                json_yaz(dp, {"durum": "ret", "neden": "birim başlatılamadı (systemd)", "zaman": simdi()})
        except Exception as e:  # bir işin hatası ötekileri durdurmaz
            try:
                if not os.path.lexists(dp):
                    neden = str(e) if isinstance(e, Gecersiz) else f"doğrulama hatası: {type(e).__name__}"
                    json_yaz(dp, {"durum": "ret", "neden": neden, "zaman": simdi()})
            except Exception:
                pass
    try:
        json_yaz(yol("durum", "kuyruk.json"), {"zaman": simdi(), "calisan": sorted(calisan or ()),
                                               "sinir": {"en_cok": en_cok, "en_cok_agir": en_cok_agir},
                                               "bekleyen": bekleyen})
    except OSError:
        pass
    # 3) Eski worktree'ler (çalışan zincirlere dokunulmaz).
    if calisan is not None:
        _temizle(sakla_gun, calisan)
    return 0


# ------------------------------------------------------------------ calistir (claw, birimin içinde)
def _sonuc_yaz(cd, d):
    json_yaz(os.path.join(cd, "sonuc.json"), {**d, "bitis": simdi()})


def _son_sonuc(akis_yolu):
    son = None
    try:
        with open(akis_yolu, encoding="utf-8", errors="replace") as f:
            for s in f:
                try:
                    o = json.loads(s)
                except ValueError:
                    continue
                if isinstance(o, dict) and o.get("type") == "result":
                    son = o
    except OSError:
        pass
    return son


def _git(klon, *arg, gunluk=None, zaman=600):
    return subprocess.run([GIT, "-C", klon, *arg], stdout=subprocess.PIPE, stderr=gunluk or subprocess.DEVNULL,
                          timeout=zaman, check=False, env={**os.environ, "GIT_TERMINAL_PROMPT": "0"})


def _yetim_toplayici(ana, dur):
    """Birim kendi PID ad alanında koşar (PrivatePIDs): çalıştırıcı PID 1'dir ve sahipsiz kalan torunlar ona bağlanır.
    Onları 5 sn'de bir toplar (zombi birikmesin, TasksMax dolmasın); Claude'un kendi sürecine dokunmaz (onu
    proc.wait toplar, çıkış kodu kaybolmaz)."""
    while not dur.wait(5):
        while True:
            try:
                bilgi = os.waitid(os.P_ALL, 0, os.WEXITED | os.WNOHANG | os.WNOWAIT)
            except (ChildProcessError, OSError):
                break
            if bilgi is None or bilgi.si_pid == ana.pid:
                break
            try:
                os.waitpid(bilgi.si_pid, os.WNOHANG)
            except ChildProcessError:
                break


def _agac_kur(klon, agac, gunluk):
    """Zincirin ilk işi: ana klondan ayrık (detached) worktree, güncel origin/main'den. Git dışı ama işin gerektirdiği
    dosyalar ana klondan GERÇEK kopya olarak gelir (bağ değil: tarayıcı testleri kök dışını reddeder; sert bağ da
    değil: bir işin değiştirdiği dosya ana klonu değiştirmesin): CLAUDE.md, .env, node_modules klasörleri."""
    import shutil
    _git(klon, "worktree", "prune", gunluk=gunluk)
    _git(klon, "fetch", "--quiet", "origin", gunluk=gunluk, zaman=180)   # ağ yoksa yerel origin/main ile sürer
    ref = "refs/remotes/origin/main" if _git(klon, "rev-parse", "--verify", "--quiet",
                                             "refs/remotes/origin/main").returncode == 0 else "HEAD"
    if _git(klon, "worktree", "add", "--detach", agac, ref, gunluk=gunluk).returncode != 0:
        return False
    for ad in ("CLAUDE.md", ".env"):
        kaynak = os.path.join(klon, ad)
        if os.path.isfile(kaynak) and not os.path.islink(kaynak):
            shutil.copyfile(kaynak, os.path.join(agac, ad))
            # Yalnız sahibine açık: CLAUDE.md deneme hesabı parolası taşıyabilir; salt-okur Codex isteği (köprü, claw
            # ve clawajan grubuyla okur) ikisini de göremez (08.11.2026).
            os.chmod(os.path.join(agac, ad), 0o600)
    r = _git(klon, "ls-files", "-z", "--others", "--ignored", "--exclude-standard", "--directory", gunluk=gunluk)
    for p in r.stdout.decode("utf-8", "replace").split("\0"):
        p = p.rstrip("/")
        parca = p.split("/")
        if parca[-1] != "node_modules" or len(parca) > 4 or ".." in parca:
            continue
        kaynak, hedef = os.path.join(klon, p), os.path.join(agac, p)
        if os.path.isdir(kaynak) and not os.path.islink(kaynak) and not os.path.lexists(hedef):
            os.makedirs(os.path.dirname(hedef), exist_ok=True)
            shutil.copytree(kaynak, hedef, symlinks=True)
    return True


def _kum_tamam():
    """Birimin kısıtları yerinde mi? Kurulum yarıda kalıp sertlik.conf eksik/yarım kalırsa iş BAŞLAMAZ (Astra, 08.11.2026):
    sistem klasörleri salt-okur bağlı (ProtectSystem=strict) ve süreç kendi PID ad alanında PID 1 (PrivatePIDs)."""
    try:
        return all(os.statvfs(d).f_flag & os.ST_RDONLY for d in ("/usr", "/etc", "/opt/acr-claw")) and os.getpid() == 1
    except OSError:
        return False


def calistir(zincir):
    if os.getuid() == 0:
        hata("çalıştırıcı root olarak koşmaz (birimde User=claw eksik)", 3)
    if not ZINCIR.fullmatch(zincir or ""):
        hata("zincir adı geçersiz")
    if os.environ.get("AJAN_KUM_DENETIMI", "1") != "0" and not _kum_tamam():
        hata("birim kısıtları eksik (salt-okur sistem ya da ayrı PID ad alanı yok); iş başlatılmadı", 3)
    i = son_is(zincir)
    if not i:
        hata("bu zincirde başlatılacak iş yok")
    kayit = kabul_kaydi(i)
    proje = kayit.get("proje")
    p = projeler().get(proje) if isinstance(proje, str) else None
    if kayit.get("zincir") != zincir or not isinstance(p, dict):
        hata("kabul kaydı ile zincir ya da proje uyuşmuyor")
    oturum = str(kayit.get("oturum", ""))
    if not OTURUM.fullmatch(oturum):
        hata("oturum kimliği yok")
    cd = yol(*cikti_yolu(i, kayit))
    os.makedirs(cd, mode=0o750, exist_ok=True)
    agac = p["dizin"] if eski_zincir_mi(zincir, proje) else os.path.join(ISLER, zincir)
    kilit = klon_kilidi_al(agac, oturum, BIRIM.format(zincir))
    if not kilit:
        _sonuc_yaz(cd, {"durum": "hata", "oturum": None, "son_mesaj": None,
                        "neden": "çalışma klasörü şu an başka bir işte (runner ya da ajan); biraz sonra yeniden dene"})
        return 1
    try:
        if not os.path.lexists(os.path.join(agac, ".git")):
            with open(os.path.join(cd, "hata.log"), "ab") as gunluk:
                try:
                    kuruldu = _agac_kur(p["dizin"], agac, gunluk)
                except (OSError, subprocess.SubprocessError) as e:
                    gunluk.write(f"worktree kurulumu: {type(e).__name__}: {e}\n".encode())
                    kuruldu = False
            if not kuruldu:
                _sonuc_yaz(cd, {"durum": "hata", "oturum": None, "son_mesaj": None,
                                "neden": "işin worktree'si kurulamadı (hata.log)"})
                return 1
        return _calistir_kilitli(i, p, kayit, oturum, cd, agac)
    finally:
        # Kilit yalnız birimde başka süreç kalmadığı kanıtlanınca bırakılır; kanıtlanamazsa kalır ve birim bitince
        # (systemd bütün süreçleri öldürür) aynı birimin sonraki koşusu onu bayat sayar.
        if _cgroup_temizle():
            klon_kilidi_birak(kilit)


def _calistir_kilitli(i, p, kayit, oturum, cd, agac):
    sistem = open(GENEL_ISTEM, encoding="utf-8").read()
    if p.get("istem") and os.path.isfile(p["istem"]):
        sistem += "\n\n## PROJE ÖZEL TALİMATLARI\n" + open(p["istem"], encoding="utf-8").read()
    ek = "--resume" if kayit.get("tur") == "devam" else "--session-id"
    komut = [CLAUDE, "-p", "--verbose", "--output-format", "stream-json", "--dangerously-skip-permissions",
             "--model", os.environ.get("AJAN_MODEL", "opus"), ek, oturum, "--append-system-prompt", sistem]
    yuva = kayit.get("yuva") if isinstance(kayit.get("yuva"), int) else 0
    ortam = {**os.environ, "ACR_CLAW_RUNNER": "1", "CLAUDE_PROJECT_DIR": agac, "AJAN_IS": i,
             "AJAN_ZINCIR": kayit["zincir"], "AJAN_ANA_KLON": p["dizin"], "AJAN_YUVA": str(yuva),
             "AJAN_PORT_TABANI": str(PORT_TABANI + yuva * 1000), "ACR_AGIR_KILIT": AGIR_KILIT,
             "AJAN_AGIR": "1" if kayit.get("agir") else "0"}
    akis = os.path.join(cd, "akis.jsonl")
    durdu = {"evet": False}
    with open(yol("kabul", i, "istem.md"), "rb") as girdi, open(akis, "ab") as cikti, \
            open(os.path.join(cd, "hata.log"), "ab") as hatalar:
        proc = subprocess.Popen(komut, stdin=girdi, stdout=cikti, stderr=hatalar, cwd=agac, env=ortam)
        dur = None
        if os.getpid() == 1 and hasattr(os, "waitid"):
            import threading
            dur = threading.Event()
            threading.Thread(target=_yetim_toplayici, args=(proc, dur), daemon=True).start()

        def durdur(*_):  # birim durduruluyor: Claude'un bitmesini bekle, sonra sonucu yaz (oturum devam için kalır)
            durdu["evet"] = True
            proc.terminate()
        signal.signal(signal.SIGTERM, durdur)
        try:
            rc = proc.wait(timeout=None)
        finally:
            if dur:
                dur.set()
            if proc.poll() is None:
                proc.kill()
                proc.wait()
    if durdu["evet"]:
        _sonuc_yaz(cd, {"durum": "durduruldu", "cikis": rc, "oturum": oturum, "son_mesaj": None})
        return 143
    son = _son_sonuc(akis) or {}
    _sonuc_yaz(cd, {"durum": "bitti" if rc == 0 and not son.get("is_error") else "hata", "cikis": rc,
                    "oturum": oturum, "son_mesaj": son.get("result"), "sure_ms": son.get("duration_ms"),
                    "maliyet_usd": son.get("total_cost_usd"), "calisma_klasoru": agac})
    return 0 if rc == 0 else 1


if __name__ == "__main__":
    rol = sys.argv[1] if len(sys.argv) > 1 else ""
    if rol == "kopru":
        sys.exit(kopru())
    if rol == "baslatici":
        sys.exit(baslatici())
    if rol == "calistir":
        sys.exit(calistir(sys.argv[2] if len(sys.argv) > 2 else ""))
    hata("rol: kopru | baslatici | calistir")
