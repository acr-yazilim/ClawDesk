#!/bin/bash
# =============================================================================
# ACR-Claw — AcrClaw başlatıcısı testleri (scripts/macos/AcrClaw.swift, runner 1.3.8, 23.10.2026)
#
# Kapsam:
#   - derleme: evrensel ikili (arm64 + x86_64); her dilimde en düşük macOS = Info.plist LSMinimumSystemVersion;
#     yalnız sistem kitaplıkları (paket başka Mac'te kitaplık aramaz)
#   - davranış (sahte ev klasörüyle; gerçek ~/scripts'e dokunulmaz), her dilimde ayrı:
#       Config Manager önce ~/miniforge3/bin/python3 ile, yoksa /usr/bin/python3 ile açılır ·
#       alt sürecin çıkış kodu geçer · config-manager.py yoksa 1 ile durur · --run mac.sh'i koşar ·
#       kilitte yabancı (config-manager olmayan) bir PID varken de pencere açılır — eski ikili burada takılıyordu
#   - x86_64 dilimi Rosetta ister; Rosetta yoksa o dilimin davranış testleri atlanır ve bu açıkça yazılır.
#
# Kullanım:  bash scripts/tests/test-acrclaw-launcher.sh
# =============================================================================

set -uo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO_ROOT="$(cd "$SCRIPT_DIR/../.." && pwd)"
PLIST="$REPO_ROOT/scripts/AcrClaw.app/Contents/Info.plist"

PASS=0
FAIL=0
SKIP=0
ok()   { PASS=$((PASS + 1)); printf '  \033[32m✓\033[0m %s\n' "$1"; }
ko()   { FAIL=$((FAIL + 1)); printf '  \033[31m✗\033[0m %s\n' "$1"; }
skip() { SKIP=$((SKIP + 1)); printf '  \033[33m~\033[0m %s (atlandı)\n' "$1"; }

TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT
BIN="$TMP/AcrClaw"

echo "=== AcrClaw başlatıcısı — testler ==="

echo
echo "1) Evrensel derleme"
if bash "$REPO_ROOT/scripts/macos/build-acrclaw.sh" "$BIN" "$PLIST" > "$TMP/derleme.log" 2>&1; then
    ok "kaynak derlendi"
else
    ko "derleme hata verdi: $(tail -5 "$TMP/derleme.log")"
fi
ARCHS=" $(lipo -archs "$BIN" 2>/dev/null) "
[[ "$ARCHS" == *" arm64 "* ]] && ok "Apple Silicon dilimi (arm64) var" || ko "arm64 dilimi yok:$ARCHS"
[[ "$ARCHS" == *" x86_64 "* ]] && ok "Intel dilimi (x86_64) var" || ko "x86_64 dilimi yok:$ARCHS"
WANT="$(plutil -extract LSMinimumSystemVersion raw "$PLIST")"
for a in arm64 x86_64; do
    minos="$(otool -arch "$a" -l "$BIN" 2>/dev/null | awk '/LC_BUILD_VERSION/{f=1} f && $1=="minos"{print $2; exit}')"
    [ -n "$WANT" ] && [ "$minos" = "$WANT" ] && ok "$a: en düşük macOS $minos = Info.plist" || ko "$a: minos '$minos', Info.plist '$WANT'"
    dis="$(otool -arch "$a" -L "$BIN" 2>/dev/null | tail -n +2 | awk '{print $1}' | grep -vE '^/(usr/lib|System/Library)/' || true)"
    [ -z "$dis" ] && ok "$a: yalnız sistem kitaplıkları" || ko "$a: sistem dışı kitaplık: $dis"
done

# Sahte ev: scripts/config-manager.py açıldığında yanına işaret yazar; SAHTE_CIKIS ile çıkar.
yeni_ev() { # $1 = ad, $2 = "miniforge" ise sahte miniforge python'u da kurulur
    local h="$TMP/ev-$1"
    mkdir -p "$h/scripts"
    cat > "$h/scripts/config-manager.py" <<'PY'
import os, sys
here = os.path.dirname(os.path.abspath(__file__))
open(os.path.join(here, "acildi.txt"), "w").write("sistem " + " ".join(sys.argv) + "\n")
sys.exit(int(os.environ.get("SAHTE_CIKIS", "0")))
PY
    if [ "${2:-}" = miniforge ]; then
        mkdir -p "$h/miniforge3/bin"
        cat > "$h/miniforge3/bin/python3" <<'EOS'
#!/bin/bash
echo "miniforge $*" > "$(dirname "$0")/../../scripts/acildi.txt"
exit "${SAHTE_CIKIS:-0}"
EOS
        chmod +x "$h/miniforge3/bin/python3"
    fi
    cat > "$h/scripts/mac.sh" <<'EOS'
echo "mac.sh $*" > "$(dirname "$0")/kostu.txt"
exit 7
EOS
    echo "$h"
}
# $1 = dilim, $2 = ev, kalan = argümanlar. Temiz ortam: yalnız HOME/PATH/SAHTE_CIKIS (gerçek eve sızma yok).
calistir() {
    local a="$1" h="$2"
    shift 2
    env -i HOME="$h" PATH=/usr/bin:/bin SAHTE_CIKIS="${SAHTE_CIKIS:-0}" arch "-$a" "$BIN" "$@" 2> "$TMP/err"
}

SYSPY=0
/usr/bin/python3 -c pass >/dev/null 2>&1 && SYSPY=1

for a in arm64 x86_64; do
    echo
    echo "2.$a) Davranış — $a dilimi"
    if ! arch "-$a" /usr/bin/true 2>/dev/null; then
        skip "$a dilimi bu Mac'te çalıştırılamıyor (x86_64 için Rosetta gerekir)"
        continue
    fi
    h="$(yeni_ev "$a-mf" miniforge)"
    calistir "$a" "$h"; rc=$?
    [ "$rc" = 0 ] && grep -qx "miniforge $h/scripts/config-manager.py" "$h/scripts/acildi.txt" 2>/dev/null \
        && ok "Config Manager miniforge python'uyla açıldı" || ko "miniforge yolu: rc=$rc $(cat "$h/scripts/acildi.txt" 2>/dev/null) $(cat "$TMP/err")"
    rm -f "$h/scripts/acildi.txt"
    SAHTE_CIKIS=3 calistir "$a" "$h"; rc=$?
    [ "$rc" = 3 ] && ok "alt sürecin çıkış kodu (3) geçti" || ko "çıkış kodu geçmedi: $rc"

    echo "$$" > "$h/scripts/.config-manager.lock"   # yaşayan ama config-manager olmayan süreç (bu test)
    rm -f "$h/scripts/acildi.txt"
    calistir "$a" "$h"; rc=$?
    [ "$rc" = 0 ] && [ -s "$h/scripts/acildi.txt" ] \
        && ok "kilitte yabancı PID varken de pencere açıldı (tek kopya denetimi config-manager.py'de)" \
        || ko "yabancı kilitte açılmadı: rc=$rc"

    if [ "$SYSPY" = 1 ]; then
        h2="$(yeni_ev "$a-sys")"
        calistir "$a" "$h2"; rc=$?
        [ "$rc" = 0 ] && grep -q "^sistem $h2/scripts/config-manager.py" "$h2/scripts/acildi.txt" 2>/dev/null \
            && ok "miniforge yokken /usr/bin/python3 ile açıldı" || ko "sistem python yolu: rc=$rc $(cat "$TMP/err")"
    else
        skip "/usr/bin/python3 çalışmıyor — sistem python yolu denenemedi"
    fi

    h3="$(yeni_ev "$a-yok")"
    rm -f "$h3/scripts/config-manager.py"
    calistir "$a" "$h3"; rc=$?
    [ "$rc" = 1 ] && grep -qF "config-manager.py yok" "$TMP/err" && ok "config-manager.py yoksa 1 ile durur, nedenini yazar" \
        || ko "eksik betik: rc=$rc $(cat "$TMP/err")"

    calistir "$a" "$h" --run; rc=$?
    [ "$rc" = 7 ] && grep -qx "mac.sh " "$h/scripts/kostu.txt" 2>/dev/null \
        && ok "--run kipi mac.sh'i koştu, çıkış kodu (7) geçti" || ko "--run: rc=$rc $(cat "$h/scripts/kostu.txt" 2>/dev/null)"
done

[ ! -e "$HOME/scripts/acildi.txt" ] && [ ! -e "$HOME/scripts/kostu.txt" ] \
    && ok "gerçek ev klasörüne dokunulmadı" || ko "gerçek ~/scripts'e işaret yazıldı"

echo
echo "Sonuç: $PASS geçti, $FAIL kaldı, $SKIP atlandı"
[ "$FAIL" -eq 0 ] || exit 1
exit 0
