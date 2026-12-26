#!/bin/bash
# Geliştirme VM'inde Codex CLI güncelliği — günde bir kez (07.11.2026, Aydın: "Evet, kur").
# Kural: ~/.claude/CLAUDE.md → "Codex CLI güncelliği". Mac'teki eşi ~/.claude/scripts/codex-guncellik.sh.
#
# NEDEN: Codex'in image_gen aracı modeli seçtirmez; güncel ImageGen'in tek yolu Codex CLI'yi güncel tutmaktır.
# VM'deki Codex root'a ait kopyadır (/opt/acr-claw/codex) ve kendini güncellemez; bu betik codex-kur.sh ile günceller.
#
# DAVRANIŞ (root, acr-claw-codex-guncel.timer saatte bir çağırır; iş günde bir kez yapılır):
#   - Codex kurulu değilse hiçbir şey yapmaz (çıkış 0).
#   - Durum dosyasındaki tarih bugünse ağa çıkmaz (çıkış 0).
#   - Kurulu sürümü npm'deki son sürümle karşılaştırır. Sürüm okuma ve npm sorgusu nobody kullanıcısıyla koşar.
#   - Kurulu sürüm eskiyse ve o an Codex çalışmıyorsa codex-kur.sh <son> ile kurar ve yeniden ölçer.
#   - Codex o an çalışıyorsa, kilit tutuluyorsa ya da son sürüm okunamazsa dosyaya DOKUNMAZ; bir saat sonra yeniden dener.
#   - Daha yeni bir kurulum (ör. elle kurulmuş) asla eski sürüme düşürülmez.
# SEÇENEK: --zorla (tarih bugün olsa da denetle)
# ÇIKIŞ: 0 güncel / kurulu değil · 1 eski kaldı (kurulum başarısız) · 2 ölçülemedi · 3 ertelendi (Codex çalışıyor ya da kilit)
# Durum dosyası: /var/lib/acr-claw/codex-cli.md (herkes okur; Mac'teki oturum ssh ile bakar).
# Test: scripts/tests/test-linux-codex-guncel.sh
set -u
KOD="${CODEX_GUNCEL_KOD:-/opt/acr-claw}"
DOSYA="${CODEX_GUNCEL_DOSYA:-/var/lib/acr-claw/codex-cli.md}"
# Codex'in evi clawcodex'tedir (Codex köprüsü, 08.11.2026); beceri dosyasını Codex kendisi kurar.
BECERI="${CODEX_GUNCEL_BECERI:-/var/lib/acr-claw-codex/ev/.codex/skills/.system/imagegen/SKILL.md}"
BUGUN="${CODEX_GUNCEL_BUGUN:-$(date +%Y-%m-%d)}"
# Kilit root'a ait klasörde durur: herkesin yazabildiği /run/lock'ta önceden konmuş bir bağ root'a başka dosyayı
# kestirebilirdi.
KILIT="${CODEX_GUNCEL_KILIT:-/var/lib/acr-claw/codex-guncel.kilit}"
KULLANICI="${CODEX_GUNCEL_KULLANICI-nobody}"   # boş = olduğu kullanıcıyla koş (yalnız test)
PAKET="@openai/codex"
CODEX="$KOD/codex/guncel/bin/codex"   # sabit klasör, etkin sürüm `guncel` bağı (codex-kur.sh)

ZORLA=0
for a in "$@"; do
    case "$a" in
        --zorla) ZORLA=1 ;;
        *) echo "codex-guncel: bilinmeyen seçenek: $a" >&2; exit 2 ;;
    esac
done

alan() { [ -f "$DOSYA" ] && sed -n "s/^$1: //p" "$DOSYA" | head -1; }
gecerli() { printf '%s' "$1" | grep -Eq '^[0-9]+(\.[0-9]+)+$'; }
eski_mi() { [ "$1" != "$2" ] && [ "$(printf '%s\n%s\n' "$1" "$2" | sort -V | head -1)" = "$1" ]; }
# Güvenilmeyen işi (paket ikilisi, npm) root yetkisiyle koşmamak için.
kos() { # <ev> <komut...>
    local ev="$1"; shift
    if [ -n "$KULLANICI" ]; then
        runuser -u "$KULLANICI" -- env -i PATH=/usr/local/bin:/usr/bin:/bin HOME="$ev" "$@"
    else
        env -i PATH="$PATH" HOME="$ev" "$@"
    fi
}
kurulu() { kos /nonexistent "$CODEX" --version 2>/dev/null | awk '{print $NF; exit}'; }

if [ ! -x "$CODEX" ]; then
    echo "codex-guncel: Codex kurulu değil ($CODEX); denetim yok."
    exit 0
fi
if [ "$ZORLA" = 0 ] && [ "$(alan Tarih)" = "$BUGUN" ]; then
    cat "$DOSYA"
    exit 0
fi
if command -v flock >/dev/null 2>&1; then
    mkdir -p "$(dirname "$KILIT")"
    exec 9>"$KILIT"
    flock -n 9 || { echo "codex-guncel: başka bir denetim sürüyor; ertelendi." >&2; exit 3; }
fi

k="$(kurulu)"
if ! gecerli "$k"; then
    echo "codex-guncel: kurulu Codex'in sürümü okunamadı; durum dosyası değişmedi." >&2
    exit 2
fi
# npm önbelleği için nobody'ye ait geçici ev; iş bitince silinir.
EV="$(mktemp -d "${TMPDIR:-/var/tmp}/acr-codex-guncel.XXXXXX")"
trap 'rm -rf -- "$EV"' EXIT
[ -n "$KULLANICI" ] && chown "$KULLANICI" "$EV"
chmod 700 "$EV"
son="$(kos "$EV" npm view "$PAKET" version 2>/dev/null | tail -1)"
if ! gecerli "$son"; then
    echo "codex-guncel: npm'deki son sürüm okunamadı (ağ?); durum dosyası değişmedi, bir saat sonra yeniden denenir." >&2
    exit 2
fi

kurulum="-"
if eski_mi "$k" "$son"; then
    if pgrep -f -- "$KOD/codex/" >/dev/null 2>&1; then
        echo "codex-guncel: Codex şu an çalışıyor; $k → $son kurulumu ertelendi." >&2
        exit 3
    fi
    bash "$KOD/codex-kur.sh" "$son" >/dev/null 2>&1; krc=$?
    if [ "$krc" = 4 ]; then
        # Codex o an başladı (sürüm kilidi, codex-kur.sh): kurulum ertelendi, durum dosyasına dokunulmaz.
        echo "codex-guncel: Codex şu an çalışıyor (sürüm kilidi); $k → $son kurulumu ertelendi." >&2
        exit 3
    fi
    if [ "$krc" = 0 ]; then
        yeni="$(kurulu)"
        if gecerli "$yeni" && ! eski_mi "$yeni" "$son"; then
            kurulum="$k → $yeni kuruldu"
        else
            kurulum="KURULUM BAŞARISIZ ($k → $son; ölçülen: ${yeni:-yok})"
        fi
        k="${yeni:-$k}"
    else
        kurulum="KURULUM BAŞARISIZ ($k → $son)"
    fi
fi
if gecerli "$k" && ! eski_mi "$k" "$son"; then durum="güncel"; cikis=0; else durum="ESKİ"; cikis=1; fi

model=""
[ -f "$BECERI" ] && model="$(sed -n 's/.*fallback CLI defaults to `\(gpt-image-[0-9a-z.-]*\)`.*/\1/p' "$BECERI" | head -1)"
[ -n "$model" ] || model="okunamadı"
onceki="$(alan 'Beceri modeli')"
if [ -n "$onceki" ] && [ "$onceki" != "$model" ]; then degisim="DEĞİŞTİ (önce: $onceki)"; else degisim="yok"; fi

mkdir -p "$(dirname "$DOSYA")"
gecici="$(mktemp "$DOSYA.XXXXXX")"
cat > "$gecici" <<EOF
# Codex CLI güncelliği — geliştirme VM'i
<!-- Bu dosyayı /opt/acr-claw/codex-guncel.sh yazar (acr-claw-codex-guncel.timer); elle düzenleme. -->
Tarih: $BUGUN
Kurulu: $k
Son: $son
Durum: $durum
Kurulum: $kurulum
Beceri modeli: $model
Beceri modeli değişimi: $degisim
Not: Yerleşik image_gen aracının modeli seçilemez ve raporlanmaz. "Beceri modeli", görsel becerisinin CLI yedeğinin varsayılanıdır.
EOF
chmod 644 "$gecici"
mv -f "$gecici" "$DOSYA"
cat "$DOSYA"
exit "$cikis"
