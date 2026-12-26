#!/bin/bash
# ACR-Claw runner'ını bir Linux makinesine kurar (07.11.2026; ilk kurulum: geliştirme VM'i, reklam projesi).
#
# Güvenlik düzeni (Astra denetimi, 07.11.2026, iki tur):
#   - Kod /opt/acr-claw altında, root'a aittir; claw değiştiremez. Root, claw'ın yazabildiği hiçbir klasöre YAZMAZ
#     (claw bir klasörü sembolik bağla sistem dizinine çevirip root'u oraya yazdırmasın).
#   - Claude ikilisi de root'a ait kopyadır (/opt/acr-claw/claude/claude); kendi kendini güncellemez. Güvenilir kaynak
#     --claude-resmi'dir: resmî kurulum betiği, claw'ın erişemediği geçici bir evde nobody kullanıcısıyla koşar.
#     --claude <ikili> yalnız root denetimindeki bir dosya için kullanılır. İkili root olarak HİÇ çalıştırılmaz
#     (sürüm denetimi nobody ile).
#   - Runner her proje için KENDİ klonunda çalışır (sahibi claw). Başka kullanıcının çalışma ağacı runner'a açılmaz:
#     .git kancası ya da betik değiştirerek o kullanıcının yetkisine geçmek mümkün olurdu.
#   - systemd birimi dosya sistemini salt-okur yapar; claw'ın evinden yalnız gereken klasörler ve --proje klasörleri
#     yazılabilir. Guard, birimin içinde yönetilen Claude ayarıyla da zorunlu çalışır.
#   - claw'ın kabuğu nologin: birim dışında claw olarak oturum açılmaz.
#   - Codex ayrı kullanıcının (clawcodex) ayrı biriminde koşar (Codex köprüsü, 08.11.2026). claw birimlerinde `codex`
#     köprü istemcisidir; Codex'in oturumu ve ayarı clawcodex'in evindedir, claw göremez ve değiştiremez. Uzak ajan
#     birimleri ayrı birincil grupla (clawajan) koşar: runner ajanın süreçlerine /proc üzerinden giremez.
#
# Ne yapar (tekrar koşulabilir; root ister):
#   1. claw kullanıcısını açar; sudo/wheel/docker/adm grubundaysa durur.
#   2. Runner kodunu ve Claude ikilisini /opt/acr-claw'a kopyalar.
#   3. systemd birimini, zamanlayıcıyı ve proje klasörleri için ek ayarı (projeler.conf) kurar.
#   4. Zamanlayıcıyı yalnız --etkinlestir ile açar; sonunda GERÇEK durumu yazar.
#   5. Codex güncellik zamanlayıcısını (acr-claw-codex-guncel.timer) her kurulumda açar.
#   6. Codex köprüsünü kurar: clawcodex kullanıcısı, Codex'in evi, soket ve hizmet birimi, istemci (/opt/acr-claw/bin/codex).
#      Codex oturumu yeni evde yoksa claw'ınkinden BİR KEZ taşınır (claw okur, clawcodex yazar; root iki eve de yazmaz).
#      Eski kopya kur.sh tarafından silinmez: sınamalar geçince claw olarak elle silinir (docs/SUNUCU-GELISTIRME-ALANI.md).
#
# Yapmaz: Claude girişini yapmaz, proje anahtarını yazmaz, klonu açmaz (claw kendisi yapar).
# Kullanım: sudo bash scripts/linux/kur.sh [--claude-resmi | --claude <ikili>] [--proje <claw'a ait klasör>]... [--etkinlestir]
set -euo pipefail

KAYNAK="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"   # depodaki scripts/
KULLANICI=claw
KODEX=clawcodex
KODEX_EV=/var/lib/acr-claw-codex/ev
KOD=/opt/acr-claw
BIRIM_DIZIN=/etc/systemd/system
CLAUDE_KAYNAK=""; CLAUDE_RESMI=0; ETKIN=0; PROJELER=(); GECICI=""
while [ $# -gt 0 ]; do
    case "$1" in
        --claude) CLAUDE_KAYNAK="${2:?--claude ikili ister}"; shift 2 ;;
        --claude-resmi) CLAUDE_RESMI=1; shift ;;
        --proje) PROJELER+=("${2:?--proje klasör ister}"); shift 2 ;;
        --etkinlestir) ETKIN=1; shift ;;
        *) echo "HATA: bilinmeyen seçenek: $1" >&2; exit 2 ;;
    esac
done
[ "$(id -u)" = 0 ] || { echo "HATA: root ile koşulmalı." >&2; exit 2; }
trap '[ -n "$GECICI" ] && rm -rf -- "$GECICI"' EXIT

# 0. Eski kısıtlarla süren birim varken HİÇBİR ŞEY değişmez (Astra, 08.11.2026): daemon-reload çalışan sürecin grubunu,
#    sistem çağrısı süzgecini ve bağlamalarını değiştirmez, yeni kod ise çalışan birimin PATH'inde hemen görünür.
#    Sıra yarışsızdır: (a) yeni işin bütün başlama yolları kapanır (Codex soketi, runner zamanlayıcısı, uzak ajan kabulü
#    için root'a ait bakım işareti; başlatıcı çalışır, durdurmalar işlenir, bekleyenler sırada kalır), (b) bakımı görmeden
#    başlamış başlatıcı turu beklenir, (c) ANCAK sonra süren birim aranır. Süren varsa açılanlar eski hâline döner, çıkış 3.
#    Kurulum sonunda soket doğrulamadan sonra açılır, zamanlayıcı eski durumuna döner; kur-ajan.sh bakımı kaldırır.
BAKIM=/var/lib/acr-claw-ajan/kabul/.bakim; BAKIM_KOYDUM=0; SOKET_ACIKTI=0; ZAMANLAYICI_ACIKTI=0
geri_ac() { # her adım denenir, hata toplanır (biri takılınca öteki atlanmaz)
    local h=0
    if [ "$BAKIM_KOYDUM" = 1 ]; then rm -f "$BAKIM" || h=1; fi
    if [ "$ZAMANLAYICI_ACIKTI" = 1 ]; then systemctl start acr-claw-runner.timer || h=1; fi
    if [ "$SOKET_ACIKTI" = 1 ]; then systemctl start acr-claw-codex.socket || h=1; fi
    [ "$h" = 0 ] || echo "UYARI: eski hâle dönüş tam değil (bakım işareti, runner zamanlayıcısı, Codex soketi); elle bakın." >&2
    return 0
}
# Birimin durumu: sorgu başarısızsa ya da boşsa belirsiz (1). Yalnız açıkça "inactive"/"failed" kapalı sayılır; olmayan
# birim systemd'de "inactive" görünür (Astra 4. tur: sorgu hatası "kapalı" sayılmasın).
durum_oku() { local st; st="$(systemctl show -p ActiveState --value "$1" 2>/dev/null)" || return 1; [ -n "$st" ] || return 1; printf '%s' "$st"; }
kapat() { # <birim> <bayrak değişkeni> — açıksa durdurur ve kapandığını doğrular
    local st
    st="$(durum_oku "$1")" || { geri_ac; echo "HATA: $1 durumu okunamadı; kurulum yapılmadı." >&2; exit 3; }
    case "$st" in inactive|failed) return 0 ;; esac
    printf -v "$2" 1
    systemctl stop "$1" || true
    st="$(durum_oku "$1")" || { geri_ac; echo "HATA: $1 durumu okunamadı; kurulum yapılmadı." >&2; exit 3; }
    case "$st" in inactive|failed) ;; *) geri_ac; echo "HATA: $1 durdurulamadı ($st)." >&2; exit 3 ;; esac
}
kapat acr-claw-codex.socket SOKET_ACIKTI
kapat acr-claw-runner.timer ZAMANLAYICI_ACIKTI
if [ -d /var/lib/acr-claw-ajan/kabul ] && [ ! -L /var/lib/acr-claw-ajan/kabul ] && [ "$(stat -c %U /var/lib/acr-claw-ajan/kabul)" = root ]; then
    [ -e "$BAKIM" ] || BAKIM_KOYDUM=1
    date -Is > "$BAKIM"
    echo "uzak ajan yeni iş kabulü bakımda (kur-ajan.sh doğrulayınca açar)"
fi
# Başlatıcı bakımı tur başında bir kez okur. İşaret yazıldıktan SONRA başlayan tur onu görür; ÖNCE başlamış tur şu an
# çalışıyordur (activating): o turun bitmesi beklenir. Bitiş doğrulanamazsa (süre doldu, durum okunamadı) kurulmaz.
basl_bitti=0
for _ in $(seq 1 120); do
    if ! st="$(systemctl show -p ActiveState --value acr-claw-ajan-baslatici.service 2>/dev/null)"; then break; fi
    case "$st" in
        activating|deactivating|reloading) sleep 1 ;;
        *) basl_bitti=1; break ;;
    esac
done
if [ "$basl_bitti" != 1 ]; then
    geri_ac; echo "HATA: uzak ajan başlatıcısının turu bitmedi ya da durumu okunamadı; kurulum yapılmadı." >&2; exit 3
fi
if ! liste="$(systemctl list-units --no-legend --plain --state=active,activating,deactivating,reloading \
        'acr-claw-runner.service' 'acr-claw-ajan@*.service' 'acr-claw-codex@*.service')"; then
    geri_ac; echo "HATA: birimler listelenemedi; kurulum yapılmadı." >&2; exit 3
fi
calisan="$(printf '%s\n' "$liste" | awk 'NF {print $1}' | grep -v '@sinama_' || true)"
if [ -n "$calisan" ]; then
    geri_ac
    echo "HATA: süren birim var; bitince yeniden koşun: $(printf '%s ' $calisan)" >&2; exit 3
fi

# root'a ait, sembolik bağ olmayan, başkasının yazamadığı dizin: değilse dur.
root_dizini_mi() { # <yol>
    [ -d "$1" ] && [ ! -L "$1" ] && [ "$(stat -c %u "$1")" = 0 ] && [ $(( 0$(stat -c %a "$1") & 022 )) = 0 ]
}
# Güvenilmeyen ikiliyi root yetkisiyle çalıştırmamak için.
nobody_olarak() { runuser -u nobody -- env -i PATH=/usr/bin:/bin HOME=/nonexistent "$@"; }

# 1. Kullanıcı
if ! id "$KULLANICI" >/dev/null 2>&1; then
    useradd --create-home --shell /usr/sbin/nologin --user-group "$KULLANICI"
    echo "kullanıcı açıldı: $KULLANICI"
fi
usermod -s /usr/sbin/nologin "$KULLANICI"
for g in sudo wheel docker adm; do
    if id -nG "$KULLANICI" | tr ' ' '\n' | grep -qx "$g"; then
        echo "HATA: $KULLANICI '$g' grubunda; runner bu yetkiyle kurulmaz." >&2; exit 3
    fi
done
# 1b. Uzak ajan birimlerinin birincil grubu ve Codex'in kullanıcısı (08.11.2026).
getent group clawajan >/dev/null || groupadd --system clawajan
if ! id "$KODEX" >/dev/null 2>&1; then
    useradd --system --home-dir "$KODEX_EV" --no-create-home --shell /usr/sbin/nologin --user-group "$KODEX"
    echo "kullanıcı açıldı: $KODEX"
fi
usermod -s /usr/sbin/nologin -d "$KODEX_EV" "$KODEX"
# claw ve clawajan gruplarını Codex yalnız kendi biriminde alır (SupplementaryGroups); /etc/group'ta üye olmaz.
for g in sudo wheel docker adm claw clawajan; do
    if id -nG "$KODEX" | tr ' ' '\n' | grep -qx "$g"; then
        echo "HATA: $KODEX '$g' grubunda; Codex bu yetkiyle kurulmaz." >&2; exit 3
    fi
done

# 2. Kod (root'a ait). Üst dizin de root'a ait olmalı.
root_dizini_mi /opt || { echo "HATA: /opt root'a ait ve başkasına kapalı değil." >&2; exit 3; }
install -d -o root -g root -m 755 "$KOD" "$KOD/claude"
root_dizini_mi "$KOD" && root_dizini_mi "$KOD/claude" || { echo "HATA: $KOD güvenli değil (sahip/izin/bağ)." >&2; exit 3; }
kopyala() { # <kaynak> <hedef> <izin> — geçici ada kopyala, sonra yeniden adlandır (koşan bash bozulmaz)
    local gecici; gecici="$(dirname "$2")/.$(basename "$2").yeni"
    install -o root -g root -m "$3" "$1" "$gecici"
    mv -f "$gecici" "$2"
}
kopyala "$KAYNAK/mac.sh" "$KOD/mac.sh" 755
kopyala "$KAYNAK/claude-guard.py" "$KOD/claude-guard.py" 755
kopyala "$KAYNAK/stream-format.py" "$KOD/stream-format.py" 755
kopyala "$KAYNAK/config-manager.py" "$KOD/config-manager.py" 755
kopyala "$KAYNAK/linux/claude-runner-yolu.sh" "$KOD/claude-runner-yolu.sh" 755
kopyala "$KAYNAK/linux/claude-yonetimli.json" "$KOD/claude-yonetimli.json" 644
kopyala "$KAYNAK/linux/runner-ayar.py" "$KOD/runner-ayar.py" 755
kopyala "$KAYNAK/linux/ajan/ajan.py" "$KOD/ajan.py" 755
install -d -o root -g root -m 755 "$KOD/bin"
kopyala "$KAYNAK/linux/ajan/agir.sh" "$KOD/bin/agir" 755
kopyala "$KAYNAK/linux/codex-kur.sh" "$KOD/codex-kur.sh" 755
kopyala "$KAYNAK/linux/codex-guncel.sh" "$KOD/codex-guncel.sh" 755
# Codex köprüsü: hizmet ve istemci tek dosya; izin listesi root'a ait; claw birimlerinde PATH'teki `codex` istemcidir.
kopyala "$KAYNAK/linux/codex-kopru.py" "$KOD/codex-kopru.py" 755
kopyala "$KAYNAK/linux/codex-kopru.json" "$KOD/codex-kopru.json" 644
kopyala "$KAYNAK/linux/codex-istemci.sh" "$KOD/bin/codex" 755
# Codex düzeni: sabit klasör, etkin sürüm `guncel` bağı, sürüm kilidi .kilit (codex-kur.sh). Eski düzende (klasörün kendisi
# npm öneki) Claude birimlerinin gizlemesi güncellemede delinirdi. Çevrim BURADA, kurulum penceresinde yapılır (başlama
# yolları kapalı, çalışan birim yok): kurulu sürüm indirilmeden surumler/<sürüm>'e taşınır. Klasör yoksa boş açılır:
# gizleme her zaman kurulu bir klasöre uygulanır (sertlik.conf'ta gizleme isteğe bağlı değildir).
# Çevrim kesintiye dayanıklıdır: yeni düzen önce hazırlık klasöründe (.codex-yeni.*) kurulur, tek mv ile yerine konur.
# Yarım kalan hazırlık sonraki koşuda tamamlanır; içinde kurulum olan hazırlık hiçbir zaman silinmez (Astra 4. tur).
[ ! -L "$KOD/codex" ] || { echo "HATA: $KOD/codex bir bağ." >&2; exit 3; }
for e in "$KOD"/.codex-yeni.*; do
    [ -e "$e" ] || continue
    [ -d "$e" ] && [ ! -L "$e" ] || { echo "HATA: $e beklenmeyen tür; elle bakın." >&2; exit 3; }
    # İçerik okunamazsa hiçbir şey silinmez (Astra 5. tur): yok, okunmuş boş ve okuma hatası ayrı.
    if [ ! -e "$e/surumler" ]; then
        icerik=""
    elif ! icerik="$(ls -A -- "$e/surumler")"; then
        echo "HATA: yarım kalmış Codex çevrimi okunamadı ($e); elle bakın." >&2; exit 3
    fi
    if [ -z "$icerik" ]; then
        rm -rf -- "$e"   # içinde kurulum yok: kesinti ilk taşımadan önce olmuş
    elif [ ! -e "$KOD/codex" ] && [ "$(printf '%s\n' "$icerik" | wc -l)" = 1 ]; then
        [ -L "$e/guncel" ] || ln -sfn "surumler/$icerik" "$e/guncel"
        mv "$e" "$KOD/codex"
        echo "yarım kalan Codex düzen çevrimi tamamlandı: $KOD/codex"
    else
        echo "HATA: yarım kalmış Codex çevrimi ($e) ve $KOD/codex birlikte var; elle bakın." >&2; exit 3
    fi
done
if [ -d "$KOD/codex" ] && [ ! -e "$KOD/codex/surumler" ]; then
    eski_surum="$(nobody_olarak env PATH=/usr/local/bin:/usr/bin:/bin "$KOD/codex/bin/codex" --version 2>/dev/null | awk '{print $NF; exit}')"
    printf '%s' "$eski_surum" | grep -Eq '^[0-9]+(\.[0-9]+)+$' \
        || { echo "HATA: eski düzendeki Codex'in sürümü okunamadı; codex-kur.sh ile yeniden kurun." >&2; exit 3; }
    hz="$KOD/.codex-yeni.$$"
    install -d -o root -g root -m 755 "$hz" "$hz/surumler"
    mv "$KOD/codex" "$hz/surumler/$eski_surum"
    ln -s "surumler/$eski_surum" "$hz/guncel"
    mv "$hz" "$KOD/codex"
    echo "Codex yeni düzene çevrildi: $KOD/codex/guncel → surumler/$eski_surum"
fi
install -d -o root -g root -m 755 "$KOD/codex" "$KOD/codex/surumler"
root_dizini_mi "$KOD/codex" || { echo "HATA: $KOD/codex güvenli değil (sahip/izin/bağ)." >&2; exit 3; }
# Kurulu sürüm varsa etkin sürüm bağı sağlam olmalı (yarım düzen hizmeti açmaz); hiç sürüm yoksa (ilk kurulum) uyarı.
surumler="$(ls -A -- "$KOD/codex/surumler")" || { echo "HATA: $KOD/codex/surumler okunamadı." >&2; exit 3; }
if [ -n "$surumler" ] && ! { [ -L "$KOD/codex/guncel" ] && [ -x "$KOD/codex/guncel/bin/codex" ]; }; then
    echo "HATA: $KOD/codex/surumler dolu ama etkin sürüm bağı (guncel) yok ya da bozuk; codex-kur.sh <sürüm> ile onarın." >&2; exit 3
fi
[ -f "$KOD/codex/.kilit" ] && [ ! -L "$KOD/codex/.kilit" ] || install -o root -g root -m 644 /dev/null "$KOD/codex/.kilit"
[ -x "$KOD/codex/guncel/bin/codex" ] || echo "UYARI: Codex kurulu değil (codex-kur.sh <sürüm>); köprü 'Codex başlatılamadı' der." >&2
install -d -o root -g root -m 755 "$KOD/istemler"
for f in "$KAYNAK"/linux/istem-*.md; do kopyala "$f" "$KOD/istemler/$(basename "$f")" 644; done

if [ "$CLAUDE_RESMI" = 1 ]; then
    # Resmî kurulum: geçici ev nobody'ye ait (700); claw bu klasöre erişemez.
    GECICI="$(mktemp -d /var/tmp/acr-claude-kur.XXXXXX)"
    chown nobody:nogroup "$GECICI"; chmod 700 "$GECICI"
    runuser -u nobody -- env -i PATH=/usr/bin:/bin HOME="$GECICI" bash -c \
        'cd "$HOME" && curl -fsSL https://claude.ai/install.sh -o kur.sh && bash kur.sh >/dev/null 2>&1'
    CLAUDE_KAYNAK="$(readlink -f "$GECICI/.local/bin/claude" 2>/dev/null || true)"
    [ -n "$CLAUDE_KAYNAK" ] || { echo "HATA: resmî kurulum Claude ikilisi üretmedi." >&2; exit 3; }
fi
if [ -n "$CLAUDE_KAYNAK" ]; then
    [ -f "$CLAUDE_KAYNAK" ] && [ -x "$CLAUDE_KAYNAK" ] || { echo "HATA: Claude ikilisi yok: $CLAUDE_KAYNAK" >&2; exit 2; }
    kopyala "$(readlink -f "$CLAUDE_KAYNAK")" "$KOD/claude/claude" 755
fi
if ! nobody_olarak CLAUDE_RUNNER_YOLU="$KOD/claude/claude" "$KOD/claude-runner-yolu.sh" >/dev/null; then
    echo "HATA: $KOD/claude/claude yok ya da eski; --claude-resmi ile güncel ikili kurun." >&2; exit 3
fi
echo "kod: $KOD (Claude $(nobody_olarak "$KOD/claude/claude" --version 2>/dev/null | awk '{print $1}'))"

# 3. systemd
# Birim dosyaları ATOMİK yerleşir: geçici ada yazılır, sonra yeniden adlandırılır. Kurulum yarıda kesilse de systemd yarım
# ya da eksik bir sertlik.conf görmez (Astra, 08.11.2026). Geçici ad ".conf" ile bitmez; systemd onu okumaz.
yerlestir() { # <kaynak> <hedef>
    install -m 644 "$1" "$(dirname "$2")/.$(basename "$2").yeni"
    mv -f "$(dirname "$2")/.$(basename "$2").yeni" "$2"
}
# Runner proje klonunun tamamına yazar. Uzak ajan işi ise kendi worktree'sinde çalışır (ajan@.service: …/isler/%i);
# klondan yalnız ORTAK .git klasörü yazılabilir (dallar, nesneler, worktree kayıtları). Eski düzenin işleri (zincir adı =
# proje) ana klonda sürer: o birimin klon izni kur-ajan.sh'in yazdığı birime özel klon.conf'tadır (08.11.2026).
for p in ${PROJELER[@]+"${PROJELER[@]}"}; do
    [ -d "$p" ] && [ ! -L "$p" ] || { echo "HATA: proje klasörü yok ya da bağ: $p" >&2; exit 2; }
    [ "$(stat -c %U "$p")" = "$KULLANICI" ] || { echo "HATA: $p claw'a ait değil; runner yalnız kendi klonunda çalışır." >&2; exit 3; }
    [ -d "$p/.git" ] && [ ! -L "$p/.git" ] || { echo "HATA: $p/.git yok ya da bağ (ajan worktree'leri ana klonun .git'ini paylaşır)." >&2; exit 2; }
done
projeler_conf() { # <ek yol> → projeler.conf içeriği
    echo "# kur.sh yazar; elle değiştirmeyin. Bu birimin yazabildiği proje klasörleri (sahibi claw)."
    echo "[Service]"
    for p in ${PROJELER[@]+"${PROJELER[@]}"}; do echo "ReadWritePaths=$p$1"; done
}
# Ortak sertlik İKİ birime de aynen konur (tek kaynak); proje klasörü izni birime göre.
for b in acr-claw-runner.service acr-claw-ajan@.service; do
    install -d -m 755 "$BIRIM_DIZIN/$b.d"
    yerlestir "$KAYNAK/linux/sertlik.conf" "$BIRIM_DIZIN/$b.d/sertlik.conf"
    if [ "$b" = acr-claw-runner.service ]; then projeler_conf "" ; else projeler_conf /.git; fi > "$KOD/.projeler.conf.yeni"
    yerlestir "$KOD/.projeler.conf.yeni" "$BIRIM_DIZIN/$b.d/projeler.conf"
done
rm -f "$KOD/.projeler.conf.yeni"
# Birim dosyaları drop-in'lerden SONRA konur (yarım kurulumda kısıtsız birim kalmasın).
yerlestir "$KAYNAK/linux/acr-claw-runner.service" "$BIRIM_DIZIN/acr-claw-runner.service"
yerlestir "$KAYNAK/linux/acr-claw-runner.timer" "$BIRIM_DIZIN/acr-claw-runner.timer"
yerlestir "$KAYNAK/linux/ajan/acr-claw-ajan@.service" "$BIRIM_DIZIN/acr-claw-ajan@.service"
yerlestir "$KAYNAK/linux/ajan/acr-claw-ajan.slice" "$BIRIM_DIZIN/acr-claw-ajan.slice"
yerlestir "$KAYNAK/linux/acr-claw-codex-guncel.service" "$BIRIM_DIZIN/acr-claw-codex-guncel.service"
yerlestir "$KAYNAK/linux/acr-claw-codex-guncel.timer" "$BIRIM_DIZIN/acr-claw-codex-guncel.timer"
yerlestir "$KAYNAK/linux/acr-claw-codex.slice" "$BIRIM_DIZIN/acr-claw-codex.slice"
yerlestir "$KAYNAK/linux/acr-claw-codex@.service" "$BIRIM_DIZIN/acr-claw-codex@.service"
yerlestir "$KAYNAK/linux/acr-claw-codex.socket" "$BIRIM_DIZIN/acr-claw-codex.socket"
# Ortak kilit klasörü /run/acr-claw (claw, 0700): birimler RuntimeDirectory ile değil tmpfiles ile kurulur.
install -d -m 755 /etc/tmpfiles.d
yerlestir "$KAYNAK/linux/acr-claw-tmpfiles.conf" /etc/tmpfiles.d/acr-claw.conf
systemd-tmpfiles --create /etc/tmpfiles.d/acr-claw.conf
[ "$(stat -c '%U %a' /run/acr-claw)" = "$KULLANICI 700" ] && [ ! -L /run/acr-claw ] \
    || { echo "HATA: /run/acr-claw claw'a ait 0700 klasör değil." >&2; exit 3; }
# Birimin evden bağladığı klasörler var olmalı; claw'ın evine root yazmaz, claw kendisi açar.
runuser -u "$KULLANICI" -- mkdir -p "/home/$KULLANICI/scripts" "/home/$KULLANICI/.claude-runner" "/home/$KULLANICI/.reklam"
# Codex'in evi: üst klasör root'a ait; ev clawcodex'in (0700). Root evin İÇİNE yazmaz, .codex'i clawcodex açar.
install -d -o root -g root -m 755 "$(dirname "$KODEX_EV")"
root_dizini_mi "$(dirname "$KODEX_EV")" || { echo "HATA: $(dirname "$KODEX_EV") güvenli değil (sahip/izin/bağ)." >&2; exit 3; }
[ ! -L "$KODEX_EV" ] || { echo "HATA: $KODEX_EV bir bağ." >&2; exit 3; }
install -d -o "$KODEX" -g "$KODEX" -m 700 "$KODEX_EV"
runuser -u "$KODEX" -- mkdir -p -m 700 "$KODEX_EV/.codex"
# Codex oturumunu bir kez taşı: claw okur, clawcodex doğrulayıp yazar (geçici ad + yeniden adlandırma); root yalnız boruyu tutar.
ESKI_OTURUM="/home/$KULLANICI/.codex/auth.json"
YENI_OTURUM="$KODEX_EV/.codex/auth.json"
if runuser -u "$KODEX" -- test -s "$YENI_OTURUM"; then
    echo "Codex oturumu: clawcodex'te var"
elif runuser -u "$KULLANICI" -- test -s "$ESKI_OTURUM"; then
    runuser -u "$KULLANICI" -- cat "$ESKI_OTURUM" | runuser -u "$KODEX" -- /usr/bin/python3 -I -c '
import json, os, sys
hedef = sys.argv[1]; gecici = hedef + ".yeni"
veri = sys.stdin.buffer.read(1000001)
if not veri or len(veri) > 1000000: sys.exit("oturum dosyası boş ya da çok büyük")
json.loads(veri.decode("utf-8"))
fd = os.open(gecici, os.O_WRONLY | os.O_CREAT | os.O_TRUNC | os.O_NOFOLLOW, 0o600)
os.write(fd, veri); os.fsync(fd); os.close(fd)
os.replace(gecici, hedef)' "$YENI_OTURUM"
    echo "Codex oturumu claw'dan clawcodex'e taşındı (eski kopya sınamalar geçince claw olarak silinir)"
else
    echo "UYARI: Codex oturumu yok; Codex köprüsü 'Not logged in' der (oturumu clawcodex olarak açın)." >&2
fi
systemctl daemon-reload
# Codex güncellik denetimi her kurulumda açıktır: Codex kurulu değilse betik hiçbir şey yapmaz.
systemctl enable --now acr-claw-codex-guncel.timer >/dev/null 2>&1 || true
# Codex köprüsü: soket açılmadan önce hizmet biriminin kısıtları doğrulanır (yarım kurulumda gevşek Codex koşmasın).
for ozellik in User=clawcodex Group=clawcodex PrivatePIDs=yes ProtectSystem=strict ProtectHome=yes NoNewPrivileges=yes \
               StandardInput=socket Slice=acr-claw-codex.slice; do
    ad="${ozellik%%=*}"; deger="${ozellik#*=}"
    [ "$(systemctl show -p "$ad" --value acr-claw-codex@denetim.service)" = "$deger" ] \
        || { echo "HATA: acr-claw-codex@ biriminde $ozellik etkin değil; köprü açılmadı." >&2; exit 3; }
done
# Claude birimlerinde bağlama ad alanı kapalı olmalı (eski sertlik geri geldi).
for b in acr-claw-runner.service acr-claw-ajan@denetim_00000000.service; do
    rn="$(systemctl show -p RestrictNamespaces --value "$b" 2>/dev/null)" && [ -n "$rn" ] \
        || { echo "HATA: $b ad alanı kısıtı okunamadı; köprü açılmadı." >&2; exit 3; }
    ! printf '%s\n' "$rn" | grep -qwE 'mnt|no' \
        || { echo "HATA: $b bağlama ad alanı açabiliyor (sertlik.conf eski): $rn" >&2; exit 3; }
done
# Salt-okur Codex isteği /srv/projeler/claw'ı claw ve clawajan grubuyla okur: CLAUDE.md, deneme hesabı notu ve .env
# yalnız sahibine açık olmalı (eski worktree'lerde 0640 kalmış olabilir). İzni root değil claw değiştirir.
hassas_bul() {
    find /srv/projeler/claw \( -name node_modules -o -name .git \) -prune -o -type f \
        \( -name CLAUDE.md -o -name CLAUDE.local.md -o -name deneme-hesaplari.md -o -name .env -o -name '.env.*' \) \
        -perm /077 -print0 2>/dev/null
}
if [ -d /srv/projeler/claw ]; then
    while IFS= read -r -d '' f; do
        if [ "$(stat -c %U "$f")" = "$KULLANICI" ]; then runuser -u "$KULLANICI" -- chmod go= -- "$f"; fi
    done < <(hassas_bul)
    kalan="$(hassas_bul | tr '\0' '\n' | head -5)"
    [ -z "$kalan" ] || { echo "HATA: proje alanında grubun okuyabildiği hassas dosya kaldı (sahibi claw değil?): $kalan" >&2; exit 3; }
    # Hassas adlı sembolik bağ: hedefi başka adla grupça okunur olabilir (Astra 2. tur). Kurulum durur; elle bakılır.
    baglar="$(find /srv/projeler/claw \( -name node_modules -o -name .git \) -prune -o -type l \
        \( -name CLAUDE.md -o -name CLAUDE.local.md -o -name deneme-hesaplari.md -o -name .env -o -name '.env.*' \) -print 2>/dev/null | head -5)"
    [ -z "$baglar" ] || { echo "HATA: proje alanında hassas adlı sembolik bağ var (hedefi grupça okunabilir): $baglar" >&2; exit 3; }
fi
systemctl enable acr-claw-codex.socket >/dev/null 2>&1
systemctl restart acr-claw-codex.socket
systemctl is-active -q acr-claw-codex.socket || { echo "HATA: Codex soketi açılmadı." >&2; exit 3; }
echo "Codex köprüsü: $(systemctl is-active acr-claw-codex.socket) (soket /run/acr-claw-codex/kopru.sock)"
# Runner zamanlayıcısı EN SON açılır: bütün doğrulamalar ve soket geçtikten sonra (Astra 3. tur).
if [ "$ETKIN" = 1 ]; then systemctl enable --now acr-claw-runner.timer
elif [ "$ZAMANLAYICI_ACIKTI" = 1 ]; then systemctl start acr-claw-runner.timer; fi
echo "zamanlayıcı: $(systemctl is-enabled acr-claw-runner.timer 2>/dev/null || true) / $(systemctl is-active acr-claw-runner.timer 2>/dev/null || true)"
echo "Codex denetimi: $(systemctl is-active acr-claw-codex-guncel.timer 2>/dev/null || true) (durum: /var/lib/acr-claw/codex-cli.md)"
echo "proje klasörleri: ${PROJELER[*]:-yok}"
