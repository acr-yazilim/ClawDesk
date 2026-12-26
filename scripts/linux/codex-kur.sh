#!/bin/bash
# root: Codex CLI'yi nobody ile geçici yerde npm'den indirir (paket betikleri root'ta koşmaz), root'a ait /opt'a koyar.
# Kullanım: sudo bash scripts/linux/codex-kur.sh <sürüm>  (ör. 0.167.0; Mac'teki ~/.claude/durum/codex-cli.md "Son" satırı)
# Codex kendini güncellemez; yeni sürümü acr-claw-codex-guncel.timer günde bir bu betikle kurar (codex-guncel.sh).
# Codex yalnız Codex biriminde (acr-claw-codex@.service, clawcodex) koşar; oturumu /var/lib/acr-claw-codex/ev/.codex'te.
#
# Düzen (08.11.2026): /opt/acr-claw/codex SABİT bir klasördür ve hiç yeniden adlandırılmaz. Sürümler surumler/<sürüm>
# altındadır; etkin sürümü `guncel` bağı seçer (bağ atomik değişir). Neden: Claude birimleri bu klasörü InaccessiblePaths
# ile gizler; klasörün kendisi değişseydi gizleme eski klasörde kalırdı (Astra). Eski düzeni (klasörün kendisi npm öneki)
# yalnız kur.sh çevirir, kurulum penceresinde (başlama yolları kapalı, çalışan birim yok); bu betik eski düzende durur.
# Sürüm kilidi: <klasör>/.kilit. Köprü hizmeti Codex'i PAYLAŞIMLI kilitle koşturur; bu betik sürümleri ve bağı ÖZEL
# kilitle değiştirir. Codex çalışıyorsa kurulum ertelenir (çıkış 3), kurulum sürerken başlayan istek bekler (Astra 3. tur).
# ÇIKIŞ: 0 kuruldu · 2 kullanım · 3 kurulamadı · 4 ertelendi (Codex çalışıyor: sürüm kilidi)
set -euo pipefail
SURUM="${1:-}"
printf '%s' "$SURUM" | grep -Eq '^[0-9]+(\.[0-9]+)+$' || { echo "HATA: sürüm sayı.sayı.sayı olmalı: '$SURUM'" >&2; exit 2; }
H=/opt/acr-claw/codex
[ ! -L "$H" ] || { echo "HATA: $H bir bağ." >&2; exit 3; }
if [ -e "$H" ] && [ ! -e "$H/surumler" ]; then
    echo "HATA: $H eski düzende; düzeni kur.sh çevirir (kurulum penceresinde). Önce scripts/linux/kur.sh koşun." >&2; exit 3
fi
install -d -o root -g root -m 755 "$H" "$H/surumler"
[ -f "$H/.kilit" ] && [ ! -L "$H/.kilit" ] || install -o root -g root -m 644 /dev/null "$H/.kilit"
exec 8<"$H/.kilit"
flock -n -x 8 || { echo "codex-kur: Codex şu an çalışıyor (sürüm kilidi); kurulum ertelendi." >&2; exit 4; }
nobody_surum() { runuser -u nobody -- env -i PATH=/usr/local/bin:/usr/bin:/bin HOME=/nonexistent "$1" --version 2>/dev/null | awk '{print $NF; exit}'; }
Y="$H/surumler/$SURUM"
if [ -d "$Y" ] && [ ! -L "$Y" ] && [ "$(nobody_surum "$Y/bin/codex")" = "$SURUM" ]; then
    echo "Codex $SURUM zaten kurulu; yalnız etkin sürüm bağı yenilenir."
else
    G="$(mktemp -d /var/tmp/acr-codex-kur.XXXXXX)"; chown nobody:nogroup "$G"; chmod 700 "$G"
    trap 'rm -rf -- "$G"' EXIT
    runuser -u nobody -- env -i PATH=/usr/local/bin:/usr/bin:/bin HOME="$G" \
        npm install --prefix "$G/codex" --no-audit --no-fund -g "@openai/codex@$SURUM" >/dev/null 2>&1
    [ -x "$G/codex/bin/codex" ] || { echo "HATA: codex kurulmadı"; exit 3; }
    rm -rf -- "$Y" "$Y.yeni"
    cp -a "$G/codex" "$Y.yeni"; chown -R root:root "$Y.yeni"; chmod -R go-w "$Y.yeni"
    mv "$Y.yeni" "$Y"
fi
ln -sfn "surumler/$SURUM" "$H/.guncel.yeni"
mv -Tf "$H/.guncel.yeni" "$H/guncel"
# Eski sürümler: özel kilit tutulurken hiçbir Codex isteği çalışmaz; etkin olmayanlar silinir.
for d in "$H"/surumler/*; do
    [ "$d" = "$Y" ] || rm -rf -- "$d"
done
runuser -u nobody -- env -i PATH=/usr/local/bin:/usr/bin:/bin HOME=/nonexistent "$H/guncel/bin/codex" --version
