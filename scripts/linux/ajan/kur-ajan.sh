#!/bin/bash
# ACR-Claw uzak ajan köprüsünü kurar (07.11.2026). Önce scripts/linux/kur.sh koşmuş olmalı (kod /opt/acr-claw'da).
#
# Ne yapar (tekrar koşulabilir; root ister):
#   1. `ajankopru` sistem kullanıcısı: kabuğu /bin/sh (zorlanmış komut için), evi ve .ssh'ı root'a ait (kendi
#      authorized_keys satırını değiştiremez); sudo/docker grubunda olamaz; claw grubunda (klonu okumak için).
#   2. İş klasörleri: /var/lib/acr-claw-ajan/{istek (ajankopru yazar), kabul (root yazar, claw okur: doğrulanmış
#      değişmez kopya), durum (root yazar), cikti (root'a ait; her zincirin alt klasörünü root açar, claw yazar,
#      ajankopru okur)}. setgid ile grup kalıtılır. Zincirlerin worktree'leri: /srv/projeler/claw/isler (root'a ait).
#   3. Proje izin listesi /opt/acr-claw/ajan-projeler.json (--ajan ad:klasör[:istem dosyası]); klasör claw'a ait olmalı.
#      Eski düzenin işleri (zincir = proje) ana klonda sürer: o birime özel klon izni (acr-claw-ajan@<ad>.service.d).
#   4. Paralel iş sınırı /opt/acr-claw/ajan-sinir.json: --en-cok N (aynı anda iş, varsayılan 2), --en-cok-agir M (ağır
#      render, varsayılan 1), --sakla-gun G (biten zincirin worktree'si kaç gün kalır, varsayılan 14).
#   5. --anahtar <açık anahtar dosyası>: tek satır, `restrict,from="<kaynak>",command="…ajan.py kopru"` ile yazılır.
#   6. Başlatıcı birimi, .path izleyicisi ve 30 sn'lik zamanlayıcı; izleyici açılır.
# Kullanım: sudo bash scripts/linux/ajan/kur-ajan.sh --ajan reklam:/srv/projeler/claw/reklam:istem-reklam-gelistirme.md \
#              --anahtar /root/ajan-kopru.pub [--kaynak 192.168.152.1] [--en-cok 2] [--en-cok-agir 1] [--sakla-gun 14]
set -euo pipefail
K="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
KOD=/opt/acr-claw
KOK=/var/lib/acr-claw-ajan
EV=/var/lib/acr-claw-ajan-ev
KULLANICI=ajankopru
KAYNAK_IP=192.168.152.1
ISLER=/srv/projeler/claw/isler
ANAHTAR=""; AJANLAR=(); EN_COK=2; EN_COK_AGIR=1; SAKLA_GUN=14
while [ $# -gt 0 ]; do
    case "$1" in
        --en-cok) EN_COK="${2:?--en-cok sayı ister}"; shift 2 ;;
        --en-cok-agir) EN_COK_AGIR="${2:?--en-cok-agir sayı ister}"; shift 2 ;;
        --sakla-gun) SAKLA_GUN="${2:?--sakla-gun sayı ister}"; shift 2 ;;
        --ajan) AJANLAR+=("${2:?--ajan ad:klasör[:istem] ister}"); shift 2 ;;
        --anahtar) ANAHTAR="${2:?--anahtar dosya ister}"; shift 2 ;;
        --kaynak) KAYNAK_IP="${2:?--kaynak IP ister}"; shift 2 ;;
        *) echo "HATA: bilinmeyen seçenek: $1" >&2; exit 2 ;;
    esac
done
[ "$(id -u)" = 0 ] || { echo "HATA: root ile koşulmalı." >&2; exit 2; }
[ -f "$KOD/ajan.py" ] || { echo "HATA: önce scripts/linux/kur.sh koşun." >&2; exit 3; }
for n in "$EN_COK" "$EN_COK_AGIR" "$SAKLA_GUN"; do
    printf '%s' "$n" | grep -qE '^[1-9][0-9]{0,2}$' || { echo "HATA: sınırlar 1-999 arası tam sayı olmalı: $n" >&2; exit 2; }
done
[ "$EN_COK_AGIR" -le "$EN_COK" ] && [ "$EN_COK" -le 8 ] || { echo "HATA: --en-cok-agir ≤ --en-cok ≤ 8 olmalı." >&2; exit 2; }
printf '%s' "$KAYNAK_IP" | grep -qE '^[0-9]{1,3}(\.[0-9]{1,3}){3}$' || { echo "HATA: --kaynak IPv4 olmalı." >&2; exit 2; }

# 1. Kullanıcı
if ! id "$KULLANICI" >/dev/null 2>&1; then
    useradd --system --home-dir "$EV" --no-create-home --shell /bin/sh --user-group "$KULLANICI"
fi
usermod -s /bin/sh -d "$EV" "$KULLANICI"
# claw grubu: proje klonundaki dosyaları `getir` ile OKUYABİLSİN diye (klon 750, dosyalar 640/644; .env 600 kalır).
# clawajan: uzak ajan birimleri bu birincil grupla koşar (08.11.2026, B2); ajanın yazdığı dosyalar bu gruptadır.
getent group clawajan >/dev/null || { echo "HATA: clawajan grubu yok; önce scripts/linux/kur.sh koşun." >&2; exit 3; }
usermod -aG claw,clawajan "$KULLANICI"
for g in sudo wheel docker adm; do
    if id -nG "$KULLANICI" | tr ' ' '\n' | grep -qx "$g"; then
        echo "HATA: $KULLANICI '$g' grubunda; köprü bu yetkiyle kurulmaz." >&2; exit 3
    fi
done
install -d -o root -g root -m 755 "$EV" "$EV/.ssh"

# 2. İş klasörleri
install -d -o root -g root -m 755 "$KOK"
install -d -o "$KULLANICI" -g claw -m 2750 "$KOK/istek"
install -d -o root -g "$KULLANICI" -m 2750 "$KOK/durum"
install -d -o root -g claw -m 2750 "$KOK/kabul"
# cikti root'a aittir: claw yalnız kendi zincirinin alt klasörüne (root açar) yazar. Eski işlerin claw'a ait alt
# klasörleri yerinde kalır. claw için yalnız geçiş izni (--x), köprü için okuma.
install -d -o root -g "$KULLANICI" -m 2751 "$KOK/cikti"
chown root:"$KULLANICI" "$KOK/cikti"; chmod 2751 "$KOK/cikti"
# Zincir worktree'leri: üst klasör root'a ait (claw yeni klasör açamaz); köprü claw grubundan okur (getir).
[ "$(stat -c %U "$(dirname "$ISLER")")" = root ] && [ ! -L "$(dirname "$ISLER")" ] \
    || { echo "HATA: $(dirname "$ISLER") root'a ait değil ya da bağ; worktree üst klasörü güvenli değil." >&2; exit 3; }
install -d -o root -g claw -m 750 "$ISLER"
chown root:claw "$ISLER"; chmod 750 "$ISLER"
# Tetik dosyasını ajankopru kendisi açar: root, başkasının yazabildiği klasöre yazmaz.
runuser -u "$KULLANICI" -- sh -c "umask 027; : >> '$KOK/istek/.tetik'"

# 3. Proje izin listesi
python3 -I - "$KOD/ajan-projeler.json" ${AJANLAR[@]+"${AJANLAR[@]}"} <<'PY'
import json, os, pwd, re, sys
hedef, girdiler = sys.argv[1], sys.argv[2:]
d = {}
for g in girdiler:
    parca = g.split(":")
    if len(parca) not in (2, 3) or not re.fullmatch(r"[a-z0-9][a-z0-9-]{0,39}", parca[0]):
        sys.exit(f"HATA: --ajan biçimi ad:klasör[:istem]: {g}")
    ad, dizin = parca[0], os.path.realpath(parca[1])
    if not os.path.isdir(dizin) or pwd.getpwuid(os.stat(dizin).st_uid).pw_name != "claw":
        sys.exit(f"HATA: {dizin} yok ya da claw'a ait değil.")
    kayit = {"dizin": dizin}
    if len(parca) == 3:
        istem = os.path.join("/opt/acr-claw/istemler", os.path.basename(parca[2]))
        if not os.path.isfile(istem):
            sys.exit(f"HATA: istem dosyası yok: {istem}")
        kayit["istem"] = istem
    if any(x["dizin"] == dizin for x in d.values()):
        sys.exit(f"HATA: {dizin} başka bir ajan projesinde de kayıtlı; bir klonun tek yazarı olur.")
    d[ad] = kayit
# Runner ayarında aynı klon varsa reddet (runner ve ajan aynı klonda birlikte çalışmaz; Astra 07.11.2026).
try:
    fd = os.open("/home/claw/scripts/acr-claw-projects.json", os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK)
    with os.fdopen(fd, encoding="utf-8") as f:
        runner = json.loads(f.read(1_000_000))
    runner_dizinleri = {os.path.realpath(p.get("project_dir", "")) for a in runner.get("apis", []) for p in a.get("projects", [])}
except FileNotFoundError:
    runner_dizinleri = set()
except (OSError, ValueError, AttributeError):
    sys.exit("HATA: runner ayarı okunamadı; klonun tek yazarlığı doğrulanamadı, kayıt yapılmadı.")
cakisan = [ad for ad, x in d.items() if x["dizin"] in runner_dizinleri]
if cakisan:
    sys.exit(f"HATA: {', '.join(cakisan)} klonu runner ayarında da var; önce runner'dan çıkarın (runner-ayar.py cikar).")
gecici = hedef + ".yeni"
with open(gecici, "w", encoding="utf-8") as f:
    json.dump(d, f, ensure_ascii=False, indent=2)
os.chmod(gecici, 0o644)
os.replace(gecici, hedef)
print("ajan projeleri:", ", ".join(d) or "yok")
PY

# 3b. Paralel iş sınırı
printf '{"en_cok": %d, "en_cok_agir": %d, "sakla_gun": %d}\n' "$EN_COK" "$EN_COK_AGIR" "$SAKLA_GUN" > "$KOD/.ajan-sinir.json.yeni"
chown root:root "$KOD/.ajan-sinir.json.yeni"; chmod 644 "$KOD/.ajan-sinir.json.yeni"
mv -f "$KOD/.ajan-sinir.json.yeni" "$KOD/ajan-sinir.json"
echo "sınır: aynı anda en çok $EN_COK iş, en çok $EN_COK_AGIR ağır render; worktree $SAKLA_GUN gün"

# 3c. Eski düzenin birimi (zincir adı = proje adı): yalnız bu birim ana klonun TAMAMINA yazar (devam eden eski işler).
for kayit in $(python3 -I -c 'import json,sys; [print(a + "\t" + x["dizin"]) for a, x in json.load(open(sys.argv[1])).items()]' "$KOD/ajan-projeler.json" | tr '\t' '|'); do
    ad="${kayit%%|*}"; dizin="${kayit#*|}"
    install -d -m 755 "/etc/systemd/system/acr-claw-ajan@$ad.service.d"
    printf '# kur-ajan.sh yazar. Eski düzenin işleri (08.11.2026 öncesi zincirler) ana klonda sürer.\n[Service]\nReadWritePaths=%s\n' "$dizin" \
        > "/etc/systemd/system/acr-claw-ajan@$ad.service.d/.klon.conf.yeni"
    mv -f "/etc/systemd/system/acr-claw-ajan@$ad.service.d/.klon.conf.yeni" "/etc/systemd/system/acr-claw-ajan@$ad.service.d/klon.conf"
done

# 4. Anahtar
if [ -n "$ANAHTAR" ]; then
    satir="$(head -1 "$ANAHTAR")"
    printf '%s' "$satir" | grep -qE '^ssh-ed25519 [A-Za-z0-9+/=]{60,}( [^,"]*)?$' || { echo "HATA: anahtar ed25519 açık anahtarı değil." >&2; exit 2; }
    printf 'restrict,from="%s",command="/usr/bin/python3 -I %s/ajan.py kopru" %s\n' "$KAYNAK_IP" "$KOD" "$satir" > "$EV/.ssh/.authorized_keys.yeni"
    chown root:root "$EV/.ssh/.authorized_keys.yeni"; chmod 644 "$EV/.ssh/.authorized_keys.yeni"
    mv -f "$EV/.ssh/.authorized_keys.yeni" "$EV/.ssh/authorized_keys"
    echo "anahtar yazıldı (kaynak $KAYNAK_IP)"
fi

# 5. Birimler — önce iş biriminin kısıtlarının yerinde olduğunu doğrula (kur.sh'in drop-in'leri).
for f in sertlik.conf projeler.conf; do
    [ -f "/etc/systemd/system/acr-claw-ajan@.service.d/$f" ] || { echo "HATA: acr-claw-ajan@.service.d/$f yok; önce kur.sh koşun." >&2; exit 3; }
done
[ -f /etc/systemd/system/acr-claw-ajan.slice ] || { echo "HATA: acr-claw-ajan.slice yok; önce kur.sh koşun." >&2; exit 3; }
systemctl daemon-reload
for ozellik in User=claw Group=clawajan SupplementaryGroups=claw ProtectSystem=strict NoNewPrivileges=yes PrivatePIDs=yes \
               Slice=acr-claw-ajan.slice; do
    ad="${ozellik%%=*}"; deger="${ozellik#*=}"
    [ "$(systemctl show -p "$ad" --value acr-claw-ajan@denetim_00000000.service)" = "$deger" ] \
        || { echo "HATA: acr-claw-ajan@ biriminde $ozellik etkin değil; izleyici açılmadı." >&2; exit 3; }
done
# Yeni zincir birimi ana klonun çalışma ağacına YAZAMAZ (yalnız .git); toplam bellek sınırı dilimde.
izinler="$(systemctl show -p ReadWritePaths --value acr-claw-ajan@denetim_00000000.service | tr ' ' '\n' | sed 's/^-//')"
printf '%s\n' "$izinler" | grep -qx "$ISLER/denetim_00000000" \
    || { echo "HATA: zincir birimi kendi worktree izniyle kurulmadı." >&2; exit 3; }
for dizin in $(python3 -I -c 'import json,sys; [print(x["dizin"]) for x in json.load(open(sys.argv[1])).values()]' "$KOD/ajan-projeler.json"); do
    ! printf '%s\n' "$izinler" | grep -qx "$dizin" \
        || { echo "HATA: zincir birimi ana klonun tamamına yazabiliyor ($dizin); projeler.conf eski. Önce kur.sh koşun." >&2; exit 3; }
done
[ "$(systemctl show -p MemoryMax --value acr-claw-ajan.slice)" != infinity ] || { echo "HATA: ajan diliminde bellek sınırı yok." >&2; exit 3; }
for f in acr-claw-ajan-baslatici.service acr-claw-ajan-baslatici.path acr-claw-ajan-baslatici.timer; do
    install -m 644 "$K/$f" "/etc/systemd/system/.$f.yeni"; mv -f "/etc/systemd/system/.$f.yeni" "/etc/systemd/system/$f"
done
systemctl daemon-reload
systemctl enable --now acr-claw-ajan-baslatici.path acr-claw-ajan-baslatici.timer >/dev/null 2>&1
rm -f "$KOK/kabul/.bakim"   # kur.sh'in bakım işareti: bütün doğrulamalar geçti, yeni iş kabulü açılır
systemctl start --no-block acr-claw-ajan-baslatici.service
echo "izleyici: $(systemctl is-active acr-claw-ajan-baslatici.path) · yedek zamanlayıcı: $(systemctl is-active acr-claw-ajan-baslatici.timer)"
