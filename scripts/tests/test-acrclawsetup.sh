#!/bin/bash
# =============================================================================
# ACR-Claw — Mac kurulum sihirbazı (AcrClawSetup) testleri
#
# Kapsam: indirme paketindeki (.dmg) AcrClawSetup'ın dosya kurulumu —
#   - claude-guard.py + stream-format.py mac.sh ile birlikte kurulur
#     (mac.sh guard'sız claude'u HİÇ çalıştırmaz → eksikse runner ölü doğar)
#   - güncellemede dosyalar atomik değişir (koşan mac.sh yerinde ezilmez)
#   - paket eksikse (guard yok) kurulum hiç başlamaz
#   - kapanış penceresi runner girişini anlatır (tırnak kırığı yok)
#
# Gerçek sisteme dokunmaz: HOME ve uygulama dizini geçici dizine yönlenir;
# osascript / launchctl / open PATH'te sahte komutlarla değiştirilir.
#
# Kullanım:  bash scripts/tests/test-acrclawsetup.sh
# Çıkış kodu: 0 = hepsi yeşil, 1 = en az bir test kırmızı
# =============================================================================

set -uo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO_ROOT="$(cd "$SCRIPT_DIR/../.." && pwd)"
SETUP_SRC="$REPO_ROOT/scripts/AcrClawSetup.app/Contents/MacOS/AcrClawSetup"

PASS=0
FAIL=0

ok() { PASS=$((PASS + 1)); printf '  \033[32m✓\033[0m %s\n' "$1"; }
ko() { FAIL=$((FAIL + 1)); printf '  \033[31m✗\033[0m %s\n' "$1"; }

TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT

# Sahte paket (dmg içeriği) kurar: $1 = paket dizini, $2.. = atlanacak dosyalar
make_pkg() {
    local pkg="$1"; shift
    mkdir -p "$pkg/AcrClawSetup.app/Contents/MacOS" "$pkg/AcrClaw.app/Contents/MacOS"
    cp "$SETUP_SRC" "$pkg/AcrClawSetup.app/Contents/MacOS/AcrClawSetup"
    echo "binary" > "$pkg/AcrClaw.app/Contents/MacOS/AcrClaw"
    local f
    for f in mac.sh claude-guard.py stream-format.py config-manager.py; do
        echo "# yeni $f" > "$pkg/$f"
    done
    for f in "$@"; do rm -f "$pkg/$f"; done
}

# Sahte komutlar: osascript her çağrıyı kaydeder ve "Kur" döner
BIN="$TMP/bin"
mkdir -p "$BIN"
cat > "$BIN/osascript" <<'EOF'
#!/bin/bash
printf '%s\n---\n' "$*" >> "$STUB_LOG"
echo "button returned:Kur"
EOF
cat > "$BIN/launchctl" <<'EOF'
#!/bin/bash
echo "launchctl $*" >> "$STUB_LOG"
EOF
cat > "$BIN/open" <<'EOF'
#!/bin/bash
echo "open $*" >> "$STUB_LOG"
EOF
chmod +x "$BIN"/*

run_setup() { # <paket> <home> <log>
    local pkg="$1" home="$2" log="$3"
    mkdir -p "$home" "$TMP/Applications"
    : > "$log"
    HOME="$home" STUB_LOG="$log" ACR_CLAW_APPS_DIR="$TMP/Applications" PATH="$BIN:$PATH" \
        bash "$pkg/AcrClawSetup.app/Contents/MacOS/AcrClawSetup" >/dev/null 2>&1
}

echo "=== AcrClawSetup — kurulum testleri ==="

echo
echo "1) Sözdizimi"
if out=$(bash -n "$SETUP_SRC" 2>&1); then ok "bash -n temiz"; else ko "bash -n hata: $out"; fi

echo
echo "2) Temiz kurulum — guard ve biçimleyici mac.sh ile birlikte"
PKG="$TMP/pkg1"; H="$TMP/home1"; LOG="$TMP/log1"
make_pkg "$PKG"
run_setup "$PKG" "$H" "$LOG"; rc=$?
[ "$rc" -eq 0 ] && ok "çıkış kodu 0" || ko "çıkış kodu $rc"
for f in mac.sh claude-guard.py stream-format.py config-manager.py; do
    if [ -f "$H/scripts/$f" ] && grep -q "yeni $f" "$H/scripts/$f"; then
        ok "~/scripts/$f kuruldu"
    else
        ko "~/scripts/$f KURULMADI"
    fi
done
[ -x "$H/scripts/mac.sh" ] && ok "mac.sh çalıştırılabilir" || ko "mac.sh çalıştırılabilir değil"
if ls -A "$H/scripts" | grep -q '\.new\.'; then ko "geçici .new dosyası artakaldı"; else ok "geçici dosya artakalmadı"; fi
[ -f "$TMP/Applications/AcrClaw.app/Contents/MacOS/AcrClaw" ] && ok "AcrClaw.app uygulama dizinine kopyalandı" || ko "AcrClaw.app kopyalanmadı"
PLIST="$H/Library/LaunchAgents/com.acr-claw.agent.plist"
if [ -f "$PLIST" ] && grep -q "$H/scripts/mac.sh" "$PLIST"; then ok "LaunchAgent plist mac.sh'ı gösteriyor"; else ko "plist yok ya da yanlış"; fi
grep -q "launchctl load $PLIST" "$LOG" && ok "LaunchAgent yüklendi" || ko "launchctl load çağrılmadı"
grep -q "CLAUDE_CONFIG_DIR=~/.claude-runner claude" "$LOG" && ok "kapanış penceresi runner girişini anlatıyor" || ko "runner giriş notu kapanış penceresinde YOK (tırnak kırığı?)"
grep -q "open $TMP/Applications/AcrClaw.app" "$LOG" && ok "kurulan uygulama açıldı" || ko "uygulama açılmadı"

echo
echo "3) Güncelleme — mevcut dosyalar atomik değişir, kullanıcı ayarı korunur"
PKG2="$TMP/pkg2"
make_pkg "$PKG2"
echo "# eski mac.sh" > "$H/scripts/mac.sh"
echo '{"kullanici":"ayari"}' > "$H/scripts/acr-claw-projects.json"
old_inode=$(stat -f %i "$H/scripts/mac.sh")
# Koşan bir mac.sh'ı taklit et: dosyayı açık tut
exec 9<"$H/scripts/mac.sh"
run_setup "$PKG2" "$H" "$TMP/log2"
new_inode=$(stat -f %i "$H/scripts/mac.sh")
[ "$old_inode" != "$new_inode" ] && ok "mac.sh yeni inode ile değişti (yerinde ezilmedi)" || ko "mac.sh yerinde ezildi (koşan betik bozulur)"
held=$(cat <&9); exec 9<&-
[ "$held" = "# eski mac.sh" ] && ok "açık tutulan eski dosya bozulmadı" || ko "açık eski dosya bozuldu: '$held'"
grep -q "yeni mac.sh" "$H/scripts/mac.sh" && ok "yeni mac.sh yerinde" || ko "yeni mac.sh yok"
grep -q '"kullanici":"ayari"' "$H/scripts/acr-claw-projects.json" && ok "kullanıcı ayarı korundu" || ko "kullanıcı ayarı ezildi"

echo
echo "4) Eksik paket — guard yoksa kurulum hiç başlamaz"
PKG3="$TMP/pkg3"; H3="$TMP/home3"; LOG3="$TMP/log3"
make_pkg "$PKG3" claude-guard.py
run_setup "$PKG3" "$H3" "$LOG3"; rc=$?
[ "$rc" -ne 0 ] && ok "sıfırdan farklı çıkış ($rc)" || ko "eksik pakete rağmen 0 döndü"
[ ! -e "$H3/scripts/mac.sh" ] && ok "mac.sh kurulmadı" || ko "guard'sız mac.sh kuruldu"
grep -q "launchctl" "$LOG3" && ko "zamanlayıcı yine de yüklendi" || ok "zamanlayıcı yüklenmedi"
grep -q "claude-guard.py bulunamad" "$LOG3" && ok "kullanıcıya eksik dosya söylendi" || ko "hata penceresi gösterilmedi"

echo
echo "Sonuç: $PASS geçti, $FAIL kaldı"
[ "$FAIL" -eq 0 ] || exit 1
exit 0
