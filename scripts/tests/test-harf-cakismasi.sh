#!/bin/bash
# =============================================================================
# ACR-Claw — depoda büyük/küçük harf çakışması bekçisi (29.10.2026)
#
# Kapsam:
#   - git'te izlenen iki yol yalnız harf büyüklüğüyle ya da Unicode yazımıyla ayrılıyorsa kırmızı.
#     macOS diski harf duyarsızdır: scripts/ACRClaw.app ile scripts/AcrClaw.app aynı klasöre düşüyordu;
#     her macOS checkout'unda biri "izlenmeyen", öteki "silinmiş" görünüyordu (29.10.2026'da 4 worktree).
#   - Denetleyicinin kendisi örnek listelerle sınanır: klasör çakışması, dosya çakışması, aynı harfin
#     birleşik ve ayrık Unicode yazımı; noktasız ı ile i ayrı harftir, çakışma sayılmaz.
#
# Kullanım:  bash scripts/tests/test-harf-cakismasi.sh
# =============================================================================

set -uo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO_ROOT="$(cd "$SCRIPT_DIR/../.." && pwd)"

PASS=0
FAIL=0
ok()   { PASS=$((PASS + 1)); printf '  \033[32m✓\033[0m %s\n' "$1"; }
ko()   { FAIL=$((FAIL + 1)); printf '  \033[31m✗\033[0m %s\n' "$1"; }

# Girdi: NUL ile ayrılmış yollar. Her yolun her öneki (klasörler ve dosyanın kendisi) harf ve Unicode
# biçimi katlanarak gruplanır; bir grupta birden çok yazım varsa çakışmadır ve basılır. Çakışma yoksa 0.
denetle() {
    python3 -c '
import sys, unicodedata

def katla(s):
    return unicodedata.normalize("NFD", unicodedata.normalize("NFD", s).casefold())

gruplar = {}
for yol in sys.stdin.buffer.read().decode("utf-8", "surrogateescape").split("\0"):
    if not yol:
        continue
    parcalar = yol.split("/")
    for i in range(1, len(parcalar) + 1):
        onek = "/".join(parcalar[:i])
        gruplar.setdefault(katla(onek), set()).add(onek)
cakisan = sorted(sorted(y) for y in gruplar.values() if len(y) > 1)
for y in cakisan:
    print("çakışma: " + " | ".join(y))
sys.exit(1 if cakisan else 0)
'
}

echo "=== Harf çakışması bekçisi ==="

echo
echo "1) Denetleyici örnek listelerle"
printf '%s\0' scripts/AcrClaw.app/Contents/Info.plist scripts/mac.sh docs/MAC-IMZA.md | denetle >/dev/null \
    && ok "çakışmasız liste geçer" || ko "çakışmasız liste kırmızı verdi"
out=$(printf '%s\0' scripts/ACRClaw.app/Contents/Info.plist scripts/AcrClaw.app/Contents/Resources/AppIcon.icns | denetle)
[ $? -eq 1 ] && grep -q 'scripts/ACRClaw.app | scripts/AcrClaw.app' <<< "$out" \
    && ok "dosyaları farklı olsa da klasör adı çakışması yakalanır" || ko "klasör çakışması kaçtı: $out"
printf '%s\0' README.md readme.md | denetle >/dev/null
[ $? -eq 1 ] && ok "dosya adı çakışması yakalanır" || ko "dosya adı çakışması kaçtı"
printf '%s\0' $'ya\xc5\x9f.txt' $'yas\xcc\xa7.txt' | denetle >/dev/null
[ $? -eq 1 ] && ok "aynı harfin birleşik ve ayrık Unicode yazımı yakalanır" || ko "Unicode yazım çakışması kaçtı"
printf '%s\0' $'kal\xc4\xb1p.txt' kalip.txt | denetle >/dev/null \
    && ok "noktasız ı ile i çakışma sayılmaz" || ko "ı ile i yanlışlıkla çakışma sayıldı"

echo
echo "2) Depodaki izlenen yollar"
if out=$(git -C "$REPO_ROOT" ls-files -z | denetle); then
    ok "git'te yalnız harfle ayrılan iki yol yok"
else
    ko "git'te harf çakışması var (macOS'ta ikisi aynı yola düşer):"
    sed 's/^/      /' <<< "$out"
fi

echo
echo "Sonuç: $PASS geçti, $FAIL kaldı"
[ "$FAIL" -eq 0 ] || exit 1
exit 0
