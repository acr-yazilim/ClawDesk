#!/bin/bash
# =============================================================================
# ACR-Claw — scripts/mac.sh PLATFORM katmanı testleri (07.11.2026)
#
# Runner aynı betikle macOS'ta ve Linux'ta koşar. Platform farkı yalnız şu yardımcılardadır:
#   ACR_LOCALE, ACR_STAT_GNU, file_mtime, dir_identity, epoch_fmt.
# Bu test iki platformda da AYNI beklentiyle koşar (Mac'te ve geliştirme VM'inde).
#
# Kullanım:  bash scripts/tests/test-mac-sh-platform.sh
# =============================================================================

set -uo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO_ROOT="$(cd "$SCRIPT_DIR/../.." && pwd)"
MAC_SH="$REPO_ROOT/scripts/mac.sh"

PASS=0
FAIL=0
ok() { PASS=$((PASS + 1)); printf '  \033[32m✓\033[0m %s\n' "$1"; }
ko() { FAIL=$((FAIL + 1)); printf '  \033[31m✗\033[0m %s\n' "$1"; }
assert_eq() { if [ "$1" = "$2" ]; then ok "$3"; else ko "$3 — beklenen: '$1', gelen: '$2'"; fi; }

echo "=== mac.sh — platform katmanı ($(uname -s)) ==="

export ACR_CLAW_CLAUDE_RESOLVER=""
TMP="$(mktemp -d "${TMPDIR:-/tmp}/acr-claw-platform-test.XXXXXX")"
export ACR_CLAW_RUNNER_ID_FILE="$TMP/runner-id" ACR_CLAW_SESSION_DIR="$TMP/oturumlar" ACR_CLAW_RR_STATE="$TMP/rr"
export ACR_CLAW_ENGINE_STATE="$TMP/engine-state" ACR_CLAW_LOCK_ROOT="$TMP/locks" ACR_CLAW_ENGINES_FILE="$TMP/yok.json"
export ACR_CLAW_LOCK_FILE="$TMP/genel.lock"
# shellcheck source=/dev/null
source "$MAC_SH"
set +eu
trap 'rm -rf "$TMP"' EXIT

# 1. Dil ayarı: seçilen değer sistemde vardır; alt kabuk uyarı basmaz.
uyari=$(bash -c 'true' 2>&1)
assert_eq "" "$uyari" "alt kabuk setlocale uyarısı basmaz (LC_ALL=$LC_ALL)"
case "$ACR_LOCALE" in en_US.UTF-8|C.UTF-8) ok "dil ayarı bilinen iki değerden biri ($ACR_LOCALE)" ;; *) ko "beklenmeyen dil ayarı: $ACR_LOCALE" ;; esac

# 2. stat türü doğru seçildi.
if [ "$(uname -s)" = Linux ]; then assert_eq 1 "$ACR_STAT_GNU" "Linux'ta GNU stat seçilir"
elif [ "$(uname -s)" = Darwin ]; then
    if stat --version >/dev/null 2>&1; then assert_eq 1 "$ACR_STAT_GNU" "macOS'ta PATH'teki GNU stat tanınır"
    else assert_eq 0 "$ACR_STAT_GNU" "macOS'ta BSD stat seçilir"; fi
fi

# 3. file_mtime: bilinen bir zamanı geri okur (Linux'ta `stat -f` tuzağına düşmez).
f="$TMP/dosya"; : > "$f"; touch -t 202601020304.05 "$f"
beklenen=$(python3 -c 'import os,sys; print(int(os.path.getmtime(sys.argv[1])))' "$f")
assert_eq "$beklenen" "$(file_mtime "$f")" "file_mtime bilinen değişme zamanını verir"
file_mtime "$TMP/olmayan" >/dev/null; [ $? -ne 0 ] && ok "olmayan dosyada file_mtime hata döner" || ko "olmayan dosyada başarı döndü"

# 4. dir_identity: aynı klasör (sembolik bağla da) aynı kimlik; başka klasör başka kimlik.
mkdir -p "$TMP/k1" "$TMP/k2"; ln -s "$TMP/k1" "$TMP/bag"
i1=$(dir_identity "$TMP/k1"); ib=$(dir_identity "$TMP/bag"); i2=$(dir_identity "$TMP/k2")
case "$i1" in ino:[0-9]*:[0-9]*) ok "dir_identity biçimi ino:<aygıt>:<inode> ($i1)" ;; *) ko "dir_identity biçimi bozuk: '$i1'" ;; esac
assert_eq "$i1" "$ib" "sembolik bağ aynı kimliği verir"
[ "$i1" != "$i2" ] && ok "başka klasör başka kimlik" || ko "iki klasör aynı kimliği aldı"
beklenen_ino=$(python3 -c 'import os,sys; s=os.stat(sys.argv[1]); print("ino:%d:%d" % (s.st_dev, s.st_ino))' "$TMP/k1")
assert_eq "$beklenen_ino" "$i1" "dir_identity işletim sisteminin aygıt ve inode değeriyle aynı"

# 5. epoch_fmt: iki platformda aynı yerel saati biçimler.
e=1767312245   # 2026-01-02 00:04:05 UTC
beklenen=$(python3 -c 'import time,sys; print(time.strftime("%d.%m %H:%M", time.localtime(int(sys.argv[1]))))' "$e")
assert_eq "$beklenen" "$(epoch_fmt "$e" '+%d.%m %H:%M')" "epoch_fmt yerel saati biçimler"
sifirli=$(cd "$TMP" && : > 0 && epoch_fmt "$e" '+%d.%m %H:%M')
assert_eq "$beklenen" "$sifirli" "çalışma klasöründe '0' adlı dosya olsa da doğru biçimler"

# 6. Kullanıcının ~/.nvm yolu yalnız macOS'ta PATH'e girer (Linux'ta sahte python3 ile guard değiştirilemesin).
EV="$TMP/ev"; mkdir -p "$EV/.nvm/versions/node/v99.0.0/bin"
yol=$(env -i HOME="$EV" PATH=/usr/bin:/bin ACR_CLAW_CLAUDE_RESOLVER="" bash -c 'source "$1" >/dev/null 2>&1; printf %s "$PATH"' _ "$MAC_SH")
if [ "$(uname -s)" = Darwin ]; then
    case "$yol" in *"$EV/.nvm/versions/node/v99.0.0/bin"*) ok "macOS'ta nvm yolu PATH'e eklenir" ;; *) ko "macOS'ta nvm yolu eklenmedi: $yol" ;; esac
else
    case "$yol" in *"/.nvm/"*) ko "Linux'ta kullanıcı nvm yolu PATH'e girdi: $yol" ;; *) ok "Linux'ta kullanıcı nvm yolu PATH'e girmez" ;; esac
fi

# 6b. Klon kilidi uzak ajanla ORTAK: kilidin sahibi `ajan.py calistir` ise canlı sayılır (runner devralmaz).
bash -c "exec -a '/usr/bin/python3 -I /opt/acr-claw/ajan.py calistir reklam' sleep 30" & AJ=$!
sleep 0.3
lock_owner_alive "$AJ" && ok "uzak ajanın tuttuğu klon kilidi canlı sayılır" || ko "runner uzak ajanın kilidini bayat saydı"
kill "$AJ" 2>/dev/null; wait "$AJ" 2>/dev/null
bash -c "exec -a 'python3 baska-bir-is.py' sleep 30" & YB=$!
sleep 0.3
lock_owner_alive "$YB" && ko "ilgisiz süreç kilit sahibi sayıldı" || ok "ilgisiz süreç kilit sahibi sayılmaz"
kill "$YB" 2>/dev/null; wait "$YB" 2>/dev/null

# 7. Guard yorumlayıcısı: varsayılan python3; ortamdan mutlak ve yalıtılmış yol verilebilir.
assert_eq "python3" "$(env -i HOME="$EV" PATH=/usr/bin:/bin bash -c 'source "$1" >/dev/null 2>&1; printf %s "$GUARD_PYTHON"' _ "$MAC_SH")" "guard yorumlayıcısı varsayılanı python3"
assert_eq "/usr/bin/python3 -I" "$(env -i HOME="$EV" PATH=/usr/bin:/bin ACR_CLAW_GUARD_PYTHON='/usr/bin/python3 -I' bash -c 'source "$1" >/dev/null 2>&1; printf %s "$GUARD_PYTHON"' _ "$MAC_SH")" "guard yorumlayıcısı ortamdan verilir"

echo
echo "=== Sonuç: $PASS geçti, $FAIL kaldı ==="
[ "$FAIL" -eq 0 ]
