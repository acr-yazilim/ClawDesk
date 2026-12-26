#!/bin/bash
# =============================================================================
# ACR-Claw — scripts/mac.sh CLAUDE İKİLİSİ SEÇİMİ testleri (runner 1.3.6, 21.10.2026)
#
# Kapsam: resolve_claude_bin (çözücü başarılı / hata / boş çıktı / çalıştırılamaz yol /
#         çözücü yok → eski arama / hiç claude yok / önbellek / KOTA_KAPISI=0),
#         pairs_have_claude, check_project kapısı (iş ALINMAZ, kira istenmez),
#         send_to_claude'un çözücünün seçtiği ikiliyi çalıştırması, nabız gövdesindeki
#         "claude" alanı ve X-Runner-Id başlığı, uçtan uca tur (mac.sh çalıştırma modu).
#
# Yöntem: sahte çözücü ve sahte claude ikilileri geçici dizinde üretilir. Gerçek
#         ~/.claude/scripts/claude-runner-yolu.sh ve gerçek claude ÇALIŞTIRILMAZ;
#         ağa çıkılmaz (curl gölgelenir ya da PATH'te sahtesi durur).
#
# Kullanım:  bash scripts/tests/test-mac-sh-resolver.sh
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
assert_contains() { case "$2" in *"$1"*) ok "$3" ;; *) ko "$3 — '$1' yok" ;; esac; }
assert_not_contains() { case "$2" in *"$1"*) ko "$3 — '$1' VAR ama olmamalıydı" ;; *) ok "$3" ;; esac; }
assert_absent() { if [ -e "$1" ]; then ko "$2 — $1 var"; else ok "$2"; fi; }

echo "=== mac.sh — Claude ikilisi seçimi testleri ==="

TMP_DIR="$(mktemp -d "${TMPDIR:-/tmp}/acr-claw-resolver-test.XXXXXX")"
trap 'rm -rf "$TMP_DIR"' EXIT

# Gerçek çözücü testte ÇAĞRILMAZ (her durum aşağıda açıkça kurulur).
export ACR_CLAW_CLAUDE_RESOLVER=""
# shellcheck source=/dev/null
source "$MAC_SH"
set +eu

LOG_FILE="$TMP_DIR/acr-claw.log"; : > "$LOG_FILE"
RUNNER_ID_FILE="$TMP_DIR/runner-id"
SESSION_STATE_DIR="$TMP_DIR/sessions"
CLAUDE_CFG_DIR="$TMP_DIR/cfg"; mkdir -p "$CLAUDE_CFG_DIR"
PROJ_DIR="$TMP_DIR/proje"; mkdir -p "$PROJ_DIR"

# ── Sahte ikililer ───────────────────────────────────────────────────────────
# Yeni claude: yolu BOŞLUK içerir (masaüstü uygulamasının "Application Support" klasörü gibi).
NEW_DIR="$TMP_DIR/Application Support/claude-code/9.9.9"
mkdir -p "$NEW_DIR"
NEW_CLAUDE="$NEW_DIR/claude"
cat > "$NEW_CLAUDE" <<STUB
#!/bin/bash
if [ "\${1:-}" = "--version" ]; then echo "9.9.9 (Claude Code)"; exit 0; fi
printf '%s\n' "\$@" > "$TMP_DIR/argv-new.txt"
exit 0
STUB
chmod +x "$NEW_CLAUDE"

# PATH'teki ESKİ claude: çalıştırılırsa iz bırakır (çözücü varken HİÇ çalışmamalı).
mkdir -p "$TMP_DIR/pathbin"
cat > "$TMP_DIR/pathbin/claude" <<STUB
#!/bin/bash
: > "$TMP_DIR/old-called"
if [ "\${1:-}" = "--version" ]; then echo "2.1.233 (Claude Code)"; exit 0; fi
exit 0
STUB
chmod +x "$TMP_DIR/pathbin/claude"

# Çözücüler
cat > "$TMP_DIR/cozucu-ok.sh" <<STUB
#!/bin/bash
echo x >> "$TMP_DIR/cozucu-cagri"
printf '%s' "\${KOTA_KAPISI-yok}" > "$TMP_DIR/cozucu-kota"
printf '%s\n' "$NEW_CLAUDE"
STUB
cat > "$TMP_DIR/cozucu-hata.sh" <<'STUB'
#!/bin/bash
echo "HATA: 2.1.280 ya da daha yeni bir claude bulunamadı (Opus 5.5 için gerekli). Eski runner ile koşulmaz." >&2
exit 1
STUB
cat > "$TMP_DIR/cozucu-bos.sh" <<'STUB'
#!/bin/bash
exit 0
STUB
NOEXEC="$TMP_DIR/noexec/claude"; mkdir -p "$TMP_DIR/noexec"; printf 'x' > "$NOEXEC"
cat > "$TMP_DIR/cozucu-noexec.sh" <<STUB
#!/bin/bash
printf '%s\n' "$NOEXEC"
STUB
chmod +x "$TMP_DIR"/cozucu-*.sh

reset_claude() { CLAUDE_STATUS=""; CLAUDE_BIN_PATH=""; CLAUDE_BIN_VERSION=""; CLAUDE_CMD=(); rm -f "$TMP_DIR/old-called" "$TMP_DIR/argv-new.txt" "$TMP_DIR/cozucu-cagri"; : > "$LOG_FILE"; }
OLD_PATH="$PATH"

# ─────────────────────────────────────────────────────────────────────────────
echo
echo "1) Çözücü başarılı: en yeni ikili, sürüm günlükte, PATH'teki eski claude çalışmaz"
# ─────────────────────────────────────────────────────────────────────────────
reset_claude
PATH="$TMP_DIR/pathbin:$OLD_PATH"
CLAUDE_RESOLVER="$TMP_DIR/cozucu-ok.sh"
export KOTA_KAPISI=1   # ortamda açık olsa bile runner kota sarmalayıcısını istememeli
resolve_claude_bin; rc=$?
unset KOTA_KAPISI
assert_eq 0 "$rc" "resolve_claude_bin → 0"
assert_eq "ok" "$CLAUDE_STATUS" "durum ok"
assert_eq "$NEW_CLAUDE" "$CLAUDE_BIN_PATH" "çözücünün verdiği yol (boşluklu) aynen kullanıldı"
assert_eq "9.9.9" "$CLAUDE_BIN_VERSION" "sürüm ikiliden okundu"
assert_eq "0" "$(cat "$TMP_DIR/cozucu-kota" 2>/dev/null)" "çözücü KOTA_KAPISI=0 ile çağrıldı"
assert_contains "🧭 Claude 9.9.9 — kaynak: çözücü" "$(cat "$LOG_FILE")" "günlükte sürüm ve kaynak yazıyor"
assert_absent "$TMP_DIR/old-called" "PATH'teki eski claude hiç çalıştırılmadı"

# Önbellek: aynı süreçte ikinci çağrı çözücüyü yeniden koşmaz
resolve_claude_bin; rc=$?
assert_eq 0 "$rc" "ikinci çağrı → 0"
assert_eq "1" "$(grep -c '' "$TMP_DIR/cozucu-cagri")" "çözücü turda bir kez çağrıldı"

# ─────────────────────────────────────────────────────────────────────────────
echo
echo "2) Çözücü hata verirse: iş yok, eskisine DÜŞÜLMEZ"
# ─────────────────────────────────────────────────────────────────────────────
reset_claude
CLAUDE_RESOLVER="$TMP_DIR/cozucu-hata.sh"
resolve_claude_bin; rc=$?
assert_eq 1 "$rc" "resolve_claude_bin → 1"
assert_eq "cozucu_hatasi" "$CLAUDE_STATUS" "durum cozucu_hatasi"
assert_eq "" "$CLAUDE_BIN_PATH" "yol boş"
assert_contains "Claude çözücüsü hata verdi (çıkış 1): HATA: 2.1.280" "$(cat "$LOG_FILE")" "çözücünün hata metni günlükte"
assert_absent "$TMP_DIR/old-called" "PATH'teki eski claude'a düşülmedi"
resolve_claude_bin; rc=$?
assert_eq 1 "$rc" "önbellekli ikinci çağrı da → 1"

reset_claude
CLAUDE_RESOLVER="$TMP_DIR/cozucu-bos.sh"
resolve_claude_bin; rc=$?
assert_eq "1 cozucu_hatasi" "$rc $CLAUDE_STATUS" "çözücü 0 döndü ama yol vermedi → cozucu_hatasi"
assert_absent "$TMP_DIR/old-called" "boş çıktıda da eskisine düşülmedi"

reset_claude
CLAUDE_RESOLVER="$TMP_DIR/cozucu-noexec.sh"
resolve_claude_bin; rc=$?
assert_eq "1 calistirilamiyor" "$rc $CLAUDE_STATUS" "çalıştırılamaz yol → calistirilamiyor"

reset_claude
printf '#!/bin/bash\nprintf "%%s\\n" "%s"\n' "$NEW_CLAUDE" > "$TMP_DIR/cozucu-izinsiz.sh"   # +x YOK
CLAUDE_RESOLVER="$TMP_DIR/cozucu-izinsiz.sh"
resolve_claude_bin; rc=$?
assert_eq "1 cozucu_hatasi" "$rc $CLAUDE_STATUS" "çözücü var ama çalıştırılamıyor → cozucu_hatasi (eskisine düşülmez)"
assert_absent "$TMP_DIR/old-called" "izinsiz çözücüde de eskisine düşülmedi"

# ─────────────────────────────────────────────────────────────────────────────
echo
echo "3) Çözücü yoksa (çözücüsü olmayan kullanıcı): eski arama"
# ─────────────────────────────────────────────────────────────────────────────
reset_claude
CLAUDE_RESOLVER="$TMP_DIR/olmayan-cozucu.sh"
resolve_claude_bin; rc=$?
assert_eq "0 ok" "$rc $CLAUDE_STATUS" "PATH'teki claude kullanıldı"
assert_eq "$TMP_DIR/pathbin/claude" "$CLAUDE_BIN_PATH" "yol PATH'ten"
assert_contains "🧭 Claude 2.1.233 — kaynak: PATH (çözücü yok)" "$(cat "$LOG_FILE")" "günlükte eski aramanın kaynağı ve sürümü"

reset_claude
CLAUDE_RESOLVER=""   # boş değer çözücüyü kapatır
resolve_claude_bin; rc=$?
assert_eq "0 ok" "$rc $CLAUDE_STATUS" "boş CLAUDE_RESOLVER → eski arama"

reset_claude
SAVED_HOME="$HOME"
HOME="$TMP_DIR/bos-ev"; mkdir -p "$HOME"
PATH="/usr/bin:/bin"
CLAUDE_RESOLVER="$TMP_DIR/olmayan-cozucu.sh"
resolve_claude_bin; rc=$?
HOME="$SAVED_HOME"
PATH="$TMP_DIR/pathbin:$OLD_PATH"
if [ -e /usr/local/bin/claude ] || [ -e /opt/homebrew/bin/claude ]; then
    ok "hiç claude yok senaryosu atlandı (bu makinede sabit yolda claude var)"
else
    assert_eq "1 bulunamadi" "$rc $CLAUDE_STATUS" "çözücü yok, claude yok → bulunamadi"
fi

# ─────────────────────────────────────────────────────────────────────────────
echo
echo "4) pairs_have_claude"
# ─────────────────────────────────────────────────────────────────────────────
US=$'\x1f'
line() { printf '0%sbase%sad%sanahtar%spencere%sdizin%s%s%s%s%sb64\n' "$US" "$US" "$US" "$US" "$US" "$US" "$1" "$US" "$2" "$US"; }
pairs_have_claude <<< "$(line True claude)"; assert_eq 0 "$?" "etkin claude projesi → var"
pairs_have_claude <<< "$(line False claude)"; assert_eq 1 "$?" "devre dışı claude projesi → yok"
pairs_have_claude <<< "$(line True antigravity)"; assert_eq 1 "$?" "yalnız antigravity → yok"
pairs_have_claude <<< "$(line True antigravity; line true claude)"; assert_eq 0 "$?" "karışık liste → var"
pairs_have_claude <<< ""; assert_eq 1 "$?" "boş liste → yok"

# ─────────────────────────────────────────────────────────────────────────────
echo
echo "5) send_to_claude çözücünün seçtiği ikiliyi çalıştırır"
# ─────────────────────────────────────────────────────────────────────────────
reset_claude
CLAUDE_RESOLVER="$TMP_DIR/cozucu-ok.sh"
( send_to_claude "mesaj" "$PROJ_DIR" "" "11111111-2222-3333-4444-555555555555" ); rc=$?
assert_eq 0 "$rc" "send_to_claude → 0"
assert_contains "-p" "$(cat "$TMP_DIR/argv-new.txt" 2>/dev/null)" "yeni ikili -p ile çalıştı"
assert_contains "11111111-2222-3333-4444-555555555555" "$(cat "$TMP_DIR/argv-new.txt" 2>/dev/null)" "oturum kimliği geçti"
assert_absent "$TMP_DIR/old-called" "PATH'teki eski claude çalışmadı"

reset_claude
CLAUDE_RESOLVER="$TMP_DIR/cozucu-hata.sh"
( send_to_claude "mesaj" "$PROJ_DIR" "" "11111111-2222-3333-4444-555555555555" ); rc=$?
assert_eq 1 "$rc" "çözücü hatasında send_to_claude → 1"
assert_absent "$TMP_DIR/argv-new.txt" "hiçbir claude çalışmadı"
assert_absent "$TMP_DIR/old-called" "eski claude da çalışmadı"

# ─────────────────────────────────────────────────────────────────────────────
echo
echo "6) check_project kapısı: Claude seçilemezse iş ALINMAZ (kira bile istenmez)"
# ─────────────────────────────────────────────────────────────────────────────
CURL_LOG="$TMP_DIR/curl.log"
SEND_LOG="$TMP_DIR/send.log"
curl() { printf '%s\n' "$*" >> "$CURL_LOG"; printf '{"todos":[]}'; return 0; }
send_to_claude() { echo "send $*" >> "$SEND_LOG"; return 0; }
pgrep() { return 1; }

reset_claude; : > "$CURL_LOG"; : > "$SEND_LOG"
POOL_EXHAUSTED=0
CLAUDE_RESOLVER="$TMP_DIR/cozucu-hata.sh"
check_project "p1" "anahtar" "https://ornek.invalid/api/dev" "p1" "$PROJ_DIR" "True" "claude" ""; rc=$?
assert_eq 1 "$rc" "check_project → 1"
assert_eq 0 "$(grep -c '' "$CURL_LOG")" "sunucuya hiç istek gitmedi (claim yok)"
assert_eq 0 "$(grep -c '' "$SEND_LOG")" "claude çalıştırılmadı"
assert_contains "[p1] Claude çalıştırılamıyor (cozucu_hatasi) — iş alınmıyor." "$(cat "$LOG_FILE")" "sebep günlükte"

reset_claude; : > "$CURL_LOG"
CLAUDE_RESOLVER="$TMP_DIR/cozucu-hata.sh"
ACR_CLAW_AGY_GUI=1 check_project "p2" "anahtar" "https://ornek.invalid/api/dev" "p2" "$PROJ_DIR" "True" "antigravity" ""
assert_contains "todos?status=open" "$(cat "$CURL_LOG")" "antigravity projesi kapıya takılmadı"
assert_eq "" "$CLAUDE_STATUS" "antigravity projesi Claude aramadı"

reset_claude; : > "$CURL_LOG"; : > "$SEND_LOG"
CLAUDE_RESOLVER="$TMP_DIR/cozucu-ok.sh"
check_project "p3" "anahtar" "https://ornek.invalid/api/dev" "p3" "$PROJ_DIR" "True" "claude" ""
assert_contains "/claim" "$(cat "$CURL_LOG")" "Claude seçilince kira istendi (eski davranış sürüyor)"
unset -f curl send_to_claude pgrep

# ─────────────────────────────────────────────────────────────────────────────
echo
echo "7) Nabız: claude durumu gövdede, X-Runner-Id başlıkta"
# ─────────────────────────────────────────────────────────────────────────────
HB_LOG="$TMP_DIR/hb.log"
curl() {
    local prev=""
    for a in "$@"; do
        [ "$prev" = "--data-binary" ] && printf 'BODY %s\n' "$a" >> "$HB_LOG"
        [ "$prev" = "-H" ] && printf 'HDR %s\n' "$a" >> "$HB_LOG"
        prev="$a"
    done
    printf '200'
}
CONFIG_FILE="$TMP_DIR/yok.json"
# 1.5.0: claude=ok iken nabız kimlik havuzuna da bakar (pool_state) — gerçek ~/scripts dosyaları okunmasın
ENGINES_FILE="$TMP_DIR/engines-yok.json"; ENGINE_STATE_FILE="$TMP_DIR/engine-state-yok"
hb_body() { grep '^BODY ' "$HB_LOG" | tail -1 | cut -c6-; }

: > "$HB_LOG"; CLAUDE_STATUS="cozucu_hatasi"
send_heartbeat "https://ornek.invalid/api/dev" "anahtar"; assert_eq 0 "$?" "nabız gönderildi"
assert_eq "cozucu_hatasi" "$(hb_body | python3 -c 'import json,sys; print(json.load(sys.stdin).get("claude", "YOK"))')" "gövdede claude=cozucu_hatasi"
assert_contains "HDR X-Runner-Id: " "$(cat "$HB_LOG")" "X-Runner-Id başlığı var"
assert_contains "HDR X-Runner-Version: $RUNNER_VERSION" "$(cat "$HB_LOG")" "X-Runner-Version başlığı var"

: > "$HB_LOG"; CLAUDE_STATUS="ok"
send_heartbeat "https://ornek.invalid/api/dev" "anahtar"
assert_eq "ok" "$(hb_body | python3 -c 'import json,sys; print(json.load(sys.stdin).get("claude", "YOK"))')" "gövdede claude=ok"

: > "$HB_LOG"; CLAUDE_STATUS=""
send_heartbeat "https://ornek.invalid/api/dev" "anahtar"
assert_eq "YOK" "$(hb_body | python3 -c 'import json,sys; print(json.load(sys.stdin).get("claude", "YOK"))')" "Claude aranmadıysa alan yok (eski gövde)"
unset -f curl

# ─────────────────────────────────────────────────────────────────────────────
echo
echo "8) Uçtan uca tur (mac.sh çalıştırma modu, kum havuzu)"
# ─────────────────────────────────────────────────────────────────────────────
run_tick() { # <çözücü> → kum havuzunda bir tur; çıktılar $SB altında
    SB="$TMP_DIR/sb-$1"
    rm -rf "$SB"; mkdir -p "$SB/home/scripts" "$SB/home/.claude-runner" "$SB/bin" "$SB/proje"
    sed 's#^LOCK_FILE=.*#LOCK_FILE="'"$SB"'/acr-claw.lock"#' "$MAC_SH" > "$SB/mac.sh"
    cp "$REPO_ROOT/scripts/claude-guard.py" "$REPO_ROOT/scripts/stream-format.py" "$SB/"
    python3 -c 'import json,sys; json.dump({"prompt": "test", "apis": [{"api_base": "https://ornek.invalid/api/dev",
        "projects": [{"name": "p", "api_key": "anahtar", "project_dir": sys.argv[1], "engine": "claude", "enabled": True}]}]},
        open(sys.argv[2], "w"))' "$SB/proje" "$SB/home/scripts/acr-claw-projects.json"
    # Sahte curl: her isteği yazar; nabız 200, claim 404 (eski akış), gerisi boş liste
    cat > "$SB/bin/curl" <<STUB
#!/bin/bash
prev=""; url=""
for a in "\$@"; do
    case "\$a" in http*) url="\$a" ;; esac
    [ "\$prev" = "--data-binary" ] && printf 'BODY %s\n' "\$a" >> "$SB/curl.log"
    prev="\$a"
done
printf 'URL %s\n' "\$url" >> "$SB/curl.log"
case "\$url" in
    */heartbeat) printf '200' ;;
    */claim) printf '{}\n404' ;;
    *) printf '{"todos":[]}' ;;
esac
STUB
    chmod +x "$SB/bin/curl"
    : > "$SB/curl.log"
    if grep -q '^LOCK_FILE="/tmp/acr-claw.lock"' "$SB/mac.sh"; then
        ko "kum havuzu kilidi ayrıştırılamadı — tur koşulmadı"; return 1
    fi
    HOME="$SB/home" PATH="$SB/bin:$OLD_PATH" ACR_CLAW_CLAUDE_RESOLVER="$2" bash "$SB/mac.sh"
}

run_tick hata "$TMP_DIR/cozucu-hata.sh"; rc=$?
assert_eq 0 "$rc" "çözücü hatalı tur 0 ile bitti"
SB_LOG="$(cat "$SB/home/scripts/acr-claw.log" 2>/dev/null)"
assert_contains "Claude çözücüsü hata verdi" "$SB_LOG" "günlükte çözücü hatası"
assert_contains "[p] Claude çalıştırılamıyor (cozucu_hatasi) — iş alınmıyor." "$SB_LOG" "proje iş almadı"
assert_eq "cozucu_hatasi" "$(grep '^BODY ' "$SB/curl.log" | head -1 | cut -c6- | python3 -c 'import json,sys; print(json.load(sys.stdin).get("claude"))')" "nabız sunucuya cozucu_hatasi götürdü"
assert_not_contains "/claim" "$(cat "$SB/curl.log")" "kira istenmedi"
assert_eq "1" "$(grep -c '^URL ' "$SB/curl.log")" "sunucuya yalnız nabız gitti"

run_tick ok "$TMP_DIR/cozucu-ok.sh"; rc=$?
assert_eq 0 "$rc" "çözücü başarılı tur 0 ile bitti"
SB_LOG="$(cat "$SB/home/scripts/acr-claw.log" 2>/dev/null)"
assert_contains "🧭 Claude 9.9.9 — kaynak: çözücü" "$SB_LOG" "günlükte çözücüden gelen sürüm"
assert_eq "ok" "$(grep '^BODY ' "$SB/curl.log" | head -1 | cut -c6- | python3 -c 'import json,sys; print(json.load(sys.stdin).get("claude"))')" "nabız claude=ok götürdü"
assert_contains "/claim" "$(cat "$SB/curl.log")" "proje kira istedi (iş akışı sürüyor)"

echo
printf 'Sonuç: %d yeşil, %d kırmızı\n' "$PASS" "$FAIL"
[ "$FAIL" -eq 0 ]
