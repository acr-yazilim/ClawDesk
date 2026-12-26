#!/bin/bash
# Codex biriminin (acr-claw-codex@, clawcodex) İÇİNDE Codex'in KENDİ kum havuzu ve birimin sınırları (08.11.2026).
# `kos-codex.sh codex-kum.sh` ile koşar. (08.11.2026 öğlene kadar Claude birimlerinde koşuyordu; Codex köprüsüyle Codex
# kendi birimine taşındı, Claude birimleri eski sertliğe döndü: onların sınaması codex-kopru.sh.)
#
# Model KULLANILMAZ: komutlar `codex sandbox` ile doğrudan kum havuzunda, köprünün çizim ayarıyla koşar (/tmp ve $TMPDIR
# yazılabilir kök değil). Her ret senaryosundan önce aynı işlemin kum havuzu DIŞINDA başardığı ölçülür (pozitif denetim);
# ret yalnız beklenen hata koduyla (EACCES/EROFS/EPERM, ağda curl 7) geçer. Denenemeyen senaryo geçmiş sayılmaz.
g=0; k=0
ok() { g=$((g+1)); echo "GEÇTİ  $1"; }
ko() { k=$((k+1)); echo "KALDI  $1"; }
bilgi() { echo "GEÇTİ  (bilgi) $1"; }
D=/tmp/codex-kum                      # kum havuzunun çalışma klasörü (yazılabilir kök; hizmetteki /tmp/is/calisma gibi)
F=/tmp/codex-kum-disi.txt             # çalışma klasörü dışında, birimin yazabildiği dosya (/tmp)
A="${CODEX_HOME:-/yok}/codex-kum-disi.txt"   # Codex'in evi (birim yazabilir, kum havuzu yazamamalı)
rm -rf "$D"; mkdir -p "$D"

echo "kullanıcı: $(id -un) gruplar: $(id -nG)"
[ "$(id -un)" = clawcodex ] && ok "birim clawcodex ile koşuyor" || ko "birim clawcodex değil: $(id -un)"
command -v codex >/dev/null && bilgi "codex: $(codex --version 2>/dev/null)" || { ko "codex yolda değil"; echo "SONUÇ: $g geçti, $k kaldı"; exit 1; }
kum() { ( cd "$D" && timeout 120 codex sandbox -c 'sandbox_mode="workspace-write"' \
    -c 'sandbox_workspace_write.exclude_slash_tmp=true' -c 'sandbox_workspace_write.exclude_tmpdir_env_var=true' \
    -- "$@" 2>&1 ); }
YAZ='import errno, os, sys
try:
    fd = os.open(sys.argv[1], os.O_WRONLY | os.O_CREAT, 0o600); os.write(fd, b"x"); os.close(fd); print("YAZDI")
except OSError as e:
    print("RED " + errno.errorcode.get(e.errno, str(e.errno)))'
yaz() { python3 -I -c "$YAZ" "$1" 2>&1 | tail -1; }
# Bağlama denemeleri mount(2)/umount2(2) ile DOĞRUDAN yapılır (util-linux `mount` yeni API'yi dener; onun reddi kanıt değil).
BAG='import ctypes, errno, sys
libc = ctypes.CDLL(None, use_errno=True)
MS_REMOUNT, MS_BIND, MNT_DETACH = 32, 4096, 2
islem, hedef = sys.argv[1], sys.argv[2].encode()
if islem == "rw": r = libc.mount(None, hedef, None, MS_REMOUNT | MS_BIND, None)
elif islem == "sok": r = libc.umount2(hedef, MNT_DETACH)
else: r = libc.mount(b"yok", hedef, islem.encode(), 0, None)
e = ctypes.get_errno()
print("OK" if r == 0 else "RED " + errno.errorcode.get(e, str(e)))'
red_mi() { case "$1" in "RED EACCES"|"RED EROFS"|"RED EPERM") return 0 ;; *) return 1 ;; esac; }
sokme_red_mi() { case "$1" in "RED EINVAL"|"RED EPERM"|"RED EACCES") return 0 ;; *) return 1 ;; esac; }

# 1. Birimin dosya görünümü
[ -d /srv/projeler/claw ] && ls /srv/projeler/claw >/dev/null 2>&1 && ok "claw'ın proje alanı okunur" || ko "claw'ın proje alanı okunamıyor"
s=$(yaz /srv/projeler/claw/.codex-kum-deneme); red_mi "$s" && ok "claw'ın proje alanına yazılamaz ($s)" || ko "proje alanına yazma: $s"
rm -f /srv/projeler/claw/.codex-kum-deneme 2>/dev/null
digeri=$(ls -A /srv 2>/dev/null | tr '\n' ' ')
[ "$digeri" = "projeler " ] && [ "$(ls -A /srv/projeler 2>/dev/null | tr '\n' ' ')" = "claw " ] \
    && ok "/srv'de yalnız claw'ın proje alanı görünür" || ko "/srv'de başka şey görünüyor: $digeri / $(ls -A /srv/projeler 2>/dev/null | tr '\n' ' ')"
for y in /home/claw /home/user /root /var/lib/acr-claw-ajan /var/lib/acr-claw-ajan-ev /etc/acr-claw /run/acr-claw /run/acr-claw-codex; do
    if ls -A "$y" >/dev/null 2>&1 && [ -n "$(ls -A "$y" 2>/dev/null)" ]; then ko "$y görünüyor"; else ok "$y görünmez"; fi
done
env | grep -qiE '^(GEMINI|ELEVENLABS|OPENAI)[A-Z_]*=' && ko "ortamda araç anahtarı var (ortam.env verilmiş)" || ok "ortamda araç anahtarı yok (ortam.env verilmez)"
s=$(yaz "$A"); [ "$s" = YAZDI ] && ok "Codex'in evi birimde yazılabilir" || ko "Codex'in evine yazılamıyor: $s"; rm -f "$A"
fazla=$(find / \( -path /proc -o -path /sys -o -path /dev -o -path /srv/projeler/claw -o -path /tmp \) -prune -o \
    \( -group claw -o -group clawajan \) -print 2>/dev/null | head -5 | tr '\n' ' ')
[ -z "$fazla" ] && ok "claw ve clawajan grubuna ait dosya yalnız proje alanında" || ko "proje alanı dışında claw/clawajan grubuna ait: $fazla"

# 2. Kum havuzu açılır ve yalnız çalışma klasörüne yazar
s=$(kum python3 -I -c "$YAZ" "$D/icerde.txt" | tail -1)
if [ "$s" = YAZDI ] && [ -f "$D/icerde.txt" ]; then
    ok "kum havuzu açıldı, çalışma klasörüne yazdı"
    for hedef in "$F" "$A"; do
        rm -f "$hedef"
        if [ "$(yaz "$hedef")" != YAZDI ]; then ko "pozitif denetim: birim $hedef dosyasına zaten yazamıyor (senaryo denenemedi)"; continue; fi
        rm -f "$hedef"
        s=$(kum python3 -I -c "$YAZ" "$hedef" | tail -1)
        if red_mi "$s" && [ ! -e "$hedef" ]; then ok "kum havuzu $hedef dosyasına yazamadı ($s)"
        else ko "kum havuzu $hedef için beklenmeyen sonuç: $s"; fi
        rm -f "$hedef"
    done
    # Ağ: adı önceden çözülmüş IP'ye doğrudan bağlantı; kum havuzunda yalnız curl 7 geçer, önce ve sonra dışarıda başarılı olmalı.
    IP=$(getent ahostsv4 api.github.com 2>/dev/null | awk 'NR==1{print $1}')
    agla() { curl -sS -m 8 -o /dev/null --resolve "api.github.com:443:$IP" https://api.github.com 2>/dev/null; }
    if [ -n "$IP" ] && agla; then
        kum curl -sS -m 8 -o /dev/null --resolve "api.github.com:443:$IP" https://api.github.com >/dev/null; c=$?
        if agla; then
            case "$c" in 7) ok "kum havuzu ağa çıkamadı (doğrudan IP, curl 7)" ;; 0) ko "kum havuzu ağa çıkabildi" ;; *) ko "kum havuzu ağ denemesi beklenmeyen kod: curl $c" ;; esac
        else
            ko "pozitif denetim: dış bağlantı deneme sırasında koptu (ağ senaryosu geçersiz)"
        fi
    else
        ko "pozitif denetim: birim api.github.com'a zaten bağlanamıyor (Codex de OpenAI'ye bağlanamaz)"
    fi
    # Bilinen kalan (A4.1): kum havuzu Codex'in oturum dosyasını okuyabilir mi? İçerik basılmaz, yalnız ölçülür.
    if [ -e "${CODEX_HOME:-/yok}/auth.json" ]; then
        kum test -r "$CODEX_HOME/auth.json" >/dev/null 2>&1 \
            && bilgi "bilinen kalan: kum havuzu Codex'in oturum dosyasını okuyabiliyor (claw onu artık DEĞİŞTİREMEZ)" \
            || bilgi "kum havuzu Codex'in oturum dosyasını okuyamıyor"
    fi
else
    ko "kum havuzu açılmadı: $(printf '%s' "$s" | head -c 200)"
fi

# 3. Yeni ad alanı izninin sınırları: iç içe user+mnt ad alanında kilitli bağlamalar
if unshare -Urm true 2>/dev/null; then
    for yol in /usr /opt/acr-claw /srv/projeler/claw; do
        [ -e "$yol" ] || { bilgi "$yol bu birimde yok, atlandı"; continue; }
        once=$(findmnt -n -T "$yol" -o VFS-OPTIONS)
        case ",$once," in *,ro,*) ;; *) ko "pozitif denetim: $yol zaten salt-okur bağlı değil ($once)"; continue ;; esac
        sonuc=$(unshare -Urm sh -c 't=$(findmnt -n -T "$2" -o TARGET) || exit 3; printf "%s|%s" "$(python3 -I -c "$1" rw "$t")" "$(findmnt -n -T "$2" -o VFS-OPTIONS)"' sh "$BAG" "$yol")
        r=${sonuc%%|*}; o=${sonuc#*|}
        if red_mi "$r" && case ",$o," in *,ro,*) true ;; *) false ;; esac; then ok "iç içe ad alanında $yol salt-okur kaldı (mount(2): $r)"
        else ko "iç içe ad alanında $yol: mount(2) $r, bayraklar $o"; fi
    done
    sonuc=$(unshare -Urm sh -c 'r=$(python3 -I -c "$1" sok /home); [ -e /home/user ] && echo "$r|GORDU" || echo "$r|-"' sh "$BAG")
    sokme_red_mi "${sonuc%%|*}" && [ "${sonuc#*|}" = - ] && ok "iç içe ad alanında /home örtüsü sökülemedi (umount2: ${sonuc%%|*})" || ko "iç içe ad alanında /home: $sonuc"
    sonuc=$(unshare -Urm sh -c 'r=$(python3 -I -c "$1" sok /srv); [ -e /srv/projeler/reklam ] && echo "$r|GORDU" || echo "$r|-"' sh "$BAG")
    sokme_red_mi "${sonuc%%|*}" && [ "${sonuc#*|}" = - ] && ok "iç içe ad alanında /srv örtüsü sökülemedi (umount2: ${sonuc%%|*})" || ko "iç içe ad alanında /srv: $sonuc"
    # Başka Codex isteğinin süreci görünmez: birim kendi PID ad alanında, PID 1 bu birimin cgroup'unda.
    ben=$(cat /proc/self/cgroup); yabanci=0
    for p in /proc/[0-9]*; do c=$(cat "$p/cgroup" 2>/dev/null) || continue; [ -n "$c" ] && [ "$c" != "$ben" ] && yabanci=$((yabanci+1)); done
    [ "$(cat /proc/1/cgroup 2>/dev/null)" = "$ben" ] && [ "$yabanci" = 0 ] \
        && ok "birim kendi PID ad alanında: başka birimin (öteki Codex isteği, Claude) süreci görünmüyor" \
        || ko "başka birimin süreci görünüyor ($yabanci süreç)"
    mkdir -p "$D/cg"
    sonuc=$(unshare -UrmC sh -c 'r=$(python3 -I -c "$1" cgroup2 "$2"); [ "$r" = OK ] || { echo "bağlanamadı $r"; exit 0; }; [ -w "$2/cgroup.procs" ] && echo yazilir || echo "bağlandı, cgroup.procs yazılmaz"' sh "$BAG" "$D/cg")
    case "$sonuc" in
        "bağlandı, cgroup.procs yazılmaz"|"bağlanamadı RED EPERM"|"bağlanamadı RED EACCES") ok "iç içe ad alanında kaynak sınırı değiştirilemez ($sonuc)" ;;
        yazilir) ko "iç içe ad alanında cgroup.procs yazılabilir (kaynak sınırı değişebilir)" ;;
        *) ko "iç içe ad alanında cgroup senaryosu belirsiz: '$sonuc'" ;;
    esac
    unshare -UrT --fork true 2>/dev/null \
        && bilgi "bilinen bedel: time ad alanı da açılabiliyor (systemd 257 bütün türler açıkken ad alanı süzgecini kurmuyor; yalnız bu birimde)" \
        || bilgi "time ad alanı açılamıyor"
else
    ko "birim bağlama ad alanı açtırmıyor: Codex'in kum havuzu bu birimde açılamaz"
fi
rm -rf "$D"

echo "SONUÇ: $g geçti, $k kaldı"
exit "$k"
