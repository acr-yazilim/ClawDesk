#!/bin/bash
# =============================================================================
# ACR-Claw — setup-ubuntu.sh orkestratör dosya kurulumu testleri
#
# setup-ubuntu.sh bir bütün olarak root yetkisiyle sistem kurar (apt, kullanıcı,
# xrdp) — testte koşulamaz. Bu yüzden yalnız "# >>> orchestrator-files" ile
# "# <<< orchestrator-files" işaretleri arasındaki blok çıkarılıp geçici
# dizinlerde koşulur. Kapsam:
#   - indirme paketi düzeni (acr-claw.sh) ve repo düzeni (linux.sh) kabul edilir
#   - claude-guard.py orkestratörün yanına kurulur (yoksa hook her aracı düşürür)
#   - kurulum dizininden koşulunca dosya kendi üstüne kopyalanmaz
#
# Kullanım:  bash scripts/tests/test-setup-ubuntu-files.sh
# =============================================================================

set -uo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO_ROOT="$(cd "$SCRIPT_DIR/../.." && pwd)"
SETUP="$REPO_ROOT/scripts/setup-ubuntu.sh"

PASS=0
FAIL=0
ok_() { PASS=$((PASS + 1)); printf '  \033[32m✓\033[0m %s\n' "$1"; }
ko_() { FAIL=$((FAIL + 1)); printf '  \033[31m✗\033[0m %s\n' "$1"; }

TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT

BLOCK="$TMP/block.sh"
sed -n '/^# >>> orchestrator-files/,/^# <<< orchestrator-files/p' "$SETUP" > "$BLOCK"

run_block() { # <kaynak dizin> <kurulum dizini> → çıktı stdout
    SETUP_SOURCE_DIR="$1" SCRIPT_DIR="$2" bash -c '
        set -e
        ok()  { echo "OK: $1"; }
        warn(){ echo "WARN: $1"; }
        source "$0"
    ' "$BLOCK" 2>&1
}

echo "=== setup-ubuntu.sh — orkestratör dosyaları ==="

echo
echo "1) Blok bulundu"
if [ -s "$BLOCK" ] && grep -q "claude-guard.py" "$BLOCK"; then ok_ "işaretli blok çıkarıldı"; else ko_ "işaretli blok yok ya da guard kurmuyor"; fi
if out=$(bash -n "$SETUP" 2>&1); then ok_ "bash -n setup-ubuntu.sh temiz"; else ko_ "bash -n hata: $out"; fi

echo
echo "2) İndirme paketi düzeni (acr-claw.sh + claude-guard.py)"
SRC="$TMP/paket"; DST="$TMP/kurulum1"; mkdir -p "$SRC" "$DST"
echo "# paket orkestratör" > "$SRC/acr-claw.sh"
echo "# guard" > "$SRC/claude-guard.py"
out=$(run_block "$SRC" "$DST"); rc=$?
[ "$rc" -eq 0 ] && ok_ "blok hatasız bitti" || ko_ "blok $rc ile çıktı: $out"
grep -q "paket orkestratör" "$DST/acr-claw.sh" 2>/dev/null && ok_ "acr-claw.sh kuruldu" || ko_ "acr-claw.sh KURULMADI"
grep -q "# guard" "$DST/claude-guard.py" 2>/dev/null && ok_ "claude-guard.py kuruldu" || ko_ "claude-guard.py KURULMADI"
[ ! -e "$DST/acr-claw.sh.new" ] && ok_ "geçici dosya artakalmadı" || ko_ "acr-claw.sh.new artakaldı"

echo
echo "3) Repo düzeni (linux.sh) — linux.sh öncelikli"
SRC2="$TMP/repo"; DST2="$TMP/kurulum2"; mkdir -p "$SRC2" "$DST2"
echo "# repo linux" > "$SRC2/linux.sh"
echo "# eski ad" > "$SRC2/acr-claw.sh"
echo "# guard" > "$SRC2/claude-guard.py"
run_block "$SRC2" "$DST2" >/dev/null
grep -q "repo linux" "$DST2/acr-claw.sh" 2>/dev/null && ok_ "linux.sh → acr-claw.sh" || ko_ "linux.sh kopyalanmadı"

echo
echo "4) Kurulum dizininin içinden koşum — kendi üstüne kopya yok"
DST3="$TMP/kurulum3"; mkdir -p "$DST3"
echo "# yerinde" > "$DST3/acr-claw.sh"
echo "# guard" > "$DST3/claude-guard.py"
out=$(run_block "$DST3" "$DST3"); rc=$?
[ "$rc" -eq 0 ] && ok_ "hatasız bitti" || ko_ "kendi üstüne kopyada hata ($rc): $out"
grep -q "# yerinde" "$DST3/acr-claw.sh" && ok_ "acr-claw.sh korundu" || ko_ "acr-claw.sh bozuldu"
grep -q "# guard" "$DST3/claude-guard.py" && ok_ "claude-guard.py korundu" || ko_ "claude-guard.py bozuldu"

echo
echo "5) Guard eksik — kurulum sürer ama açıkça uyarır"
SRC4="$TMP/eksik"; DST4="$TMP/kurulum4"; mkdir -p "$SRC4" "$DST4"
echo "# orkestratör" > "$SRC4/acr-claw.sh"
out=$(run_block "$SRC4" "$DST4")
echo "$out" | grep -q "WARN: claude-guard.py BULUNAMADI" && ok_ "eksik guard için uyarı verildi" || ko_ "uyarı yok: $out"

echo
echo "6) linux.sh claude çağrısı — runner işareti ve kapı kapsamı"
LINUX_SH="$REPO_ROOT/scripts/linux.sh"
grep -q 'ACR_CLAW_RUNNER=1 $CLAUDE_BIN -p' "$LINUX_SH" && ok_ "claude runner işaretiyle başlatılıyor" || ko_ "ACR_CLAW_RUNNER=1 yok"
grep -q '"matcher":"Bash|Write|Edit|NotebookEdit|Read|Grep|Glob"' "$LINUX_SH" && ok_ "kapı okuma araçlarını da kapsıyor" || ko_ "kapı Read/Grep/Glob'u kapsamıyor"
if out=$(bash -n "$LINUX_SH" 2>&1); then ok_ "bash -n linux.sh temiz"; else ko_ "bash -n linux.sh: $out"; fi

echo
echo "Sonuç: $PASS geçti, $FAIL kaldı"
[ "$FAIL" -eq 0 ] || exit 1
exit 0
