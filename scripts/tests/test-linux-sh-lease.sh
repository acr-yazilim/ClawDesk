#!/bin/bash
# =============================================================================
# ACR-Claw — scripts/linux.sh İŞ KİRASI (runner 1.3.0) testleri
#
# linux.sh source edilir (source-guard: ana döngü ve kilit koşmaz). `curl` kabuk
# fonksiyonuyla, `claude` ise PATH'e konan sahte bir betikle gölgelenir → ağa
# çıkılmaz, gerçek claude çalışmaz, gerçek ~/scripts dosyalarına dokunulmaz.
#
# Kullanım:  bash scripts/tests/test-linux-sh-lease.sh
# =============================================================================

set -uo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO_ROOT="$(cd "$SCRIPT_DIR/../.." && pwd)"
LINUX_SH="$REPO_ROOT/scripts/linux.sh"

PASS=0
FAIL=0
ok() { PASS=$((PASS + 1)); printf '  \033[32m✓\033[0m %s\n' "$1"; }
ko() { FAIL=$((FAIL + 1)); printf '  \033[31m✗\033[0m %s\n' "$1"; }
assert_eq() { if [ "$1" = "$2" ]; then ok "$3"; else ko "$3 — beklenen: '$1', gelen: '$2'"; fi; }
assert_contains() { case "$2" in *"$1"*) ok "$3" ;; *) ko "$3 — '$1' yok" ;; esac; }
assert_not_contains() { case "$2" in *"$1"*) ko "$3 — '$1' VAR ama olmamalıydı" ;; *) ok "$3" ;; esac; }

echo "=== linux.sh — iş kirası testleri ==="

if syn=$(bash -n "$LINUX_SH" 2>&1); then ok "bash -n scripts/linux.sh temiz"; else ko "bash -n hata: $syn"; fi
command -v jq >/dev/null 2>&1 || { echo "jq yok — test atlanıyor"; exit 0; }

TMP_DIR="$(mktemp -d "${TMPDIR:-/tmp}/acr-claw-linux-lease.XXXXXX")"
trap 'rm -rf "$TMP_DIR"' EXIT
export TMPDIR="$TMP_DIR"
export HOME_BACKUP="$HOME"

# Sahte claude: argümanları kaydeder, istenen kodla çıkar
mkdir -p "$TMP_DIR/bin"
cat > "$TMP_DIR/bin/claude" <<'EOF'
#!/bin/bash
printf '%s\n' "$@" > "$FAKE_CLAUDE_ARGS"
exit "${FAKE_CLAUDE_RC:-0}"
EOF
chmod +x "$TMP_DIR/bin/claude"
export PATH="$TMP_DIR/bin:$PATH"
export FAKE_CLAUDE_ARGS="$TMP_DIR/claude-args"

# shellcheck source=/dev/null
source "$LINUX_SH"
src_rc=$?
assert_eq 0 "$src_rc" "source scripts/linux.sh → 0 (ana döngü koşmadı)"
for fn in runner_id lease_claim lease_renew_loop lease_release lease_run send_to_claude; do
    if declare -f "$fn" >/dev/null 2>&1; then ok "$fn yüklendi"; else ko "$fn yüklenmedi"; fi
done
assert_eq "1.5.0" "$RUNNER_VERSION" "runner sürümü 1.5.0"

LOG_FILE="$TMP_DIR/acr-claw.log"; : > "$LOG_FILE"
RUNNER_ID_FILE="$TMP_DIR/runner-id"
PROJECT_DIR="$TMP_DIR/proje"; mkdir -p "$PROJECT_DIR"
API_BASE="https://ornek.invalid/api/dev"
PROJECT_KEY="dpk_projeanahtari"
JOB_KEY="dpa_$(printf 'b%.0s' $(seq 1 48))"
TMPL='Anahtar: {api_key} · Adres: {api_base} · Proje: {project_name} · İş: {todo_id}'

CURL_LOG="$TMP_DIR/curl.log"
CLAIM_CODE=200
CLAIM_BODY=''
RENEW_CODE=200
curl() {
    local url="" prev="" a="" headers="" data=""
    for a in "$@"; do
        case "$prev" in -H) headers="$headers|$a" ;; -d) data="$a" ;; esac
        case "$a" in http://*|https://*) url="$a" ;; esac
        prev="$a"
    done
    printf '%s %s %s\n' "$url" "$headers" "$data" >> "$CURL_LOG"
    case "$url" in
        */claim) printf '%s\n%s' "$CLAIM_BODY" "$CLAIM_CODE" ;;
        */attempts/renew) printf '%s' "$RENEW_CODE" ;;
    esac
    return 0
}
reset() { : > "$CURL_LOG"; : > "$LOG_FILE"; rm -f "$FAKE_CLAUDE_ARGS"; CLAIM_CODE=200; RENEW_CODE=200; export FAKE_CLAUDE_RC=0; }
claimed() { printf '{"claimed":true,"kind":"%s","todo":{"id":%s,"title":"Öneri","decision_answer":"%s"},"attempt":{"key":"%s","renew_seconds":60}}' "$1" "$2" "${3:-}" "$JOB_KEY"; }

echo; echo "1) Kimlik ve claim"
rid="$(runner_id)"
if printf '%s' "$rid" | grep -Eq '^[A-Za-z0-9_-]{16,64}$'; then ok "runner kimliği biçimi"; else ko "kimlik: $rid"; fi
assert_eq "$rid" "$(runner_id)" "kimlik kalıcı"
reset; CLAIM_BODY="$(claimed work 5)"
lease_claim "$API_BASE" "$PROJECT_KEY"; assert_eq 0 "$?" "iş alındı → 0"
assert_eq "work|5|$JOB_KEY" "$CLAIM_KIND|$CLAIM_TODO_ID|$CLAIM_KEY" "alanlar"
reset; CLAIM_BODY='{"claimed":false}'; lease_claim "$API_BASE" "$PROJECT_KEY"; assert_eq 3 "$?" "iş yok → 3"
reset; CLAIM_CODE=404; CLAIM_BODY='{}'; lease_claim "$API_BASE" "$PROJECT_KEY"; assert_eq 2 "$?" "404 → eski akış"
reset; CLAIM_CODE=503; CLAIM_BODY='x'; lease_claim "$API_BASE" "$PROJECT_KEY"; assert_eq 4 "$?" "503 → geçici"
reset; CLAIM_BODY='{"claimed":true,"kind":"work","todo":{"id":5},"attempt":{"key":"dpa_;reboot"}}'
lease_claim "$API_BASE" "$PROJECT_KEY"; assert_eq 4 "$?" "bozuk anahtar reddedilir"

echo; echo "2) lease_run"
reset; CLAIM_BODY="$(claimed work 5)"
lease_run "okul" "$PROJECT_KEY" "$API_BASE" "$PROJECT_DIR" "$TMPL"; rc=$?
assert_eq 0 "$rc" "claude başarılı → 0"
args="$(cat "$FAKE_CLAUDE_ARGS" 2>/dev/null)"
assert_contains "Anahtar: $JOB_KEY" "$args" "istemde iş anahtarı"
assert_contains "İş: 5" "$args" "{todo_id}"
assert_not_contains "$PROJECT_KEY" "$args" "proje anahtarı ajana verilmedi"
assert_contains "Bu turda sana verilen iş: #5" "$args" "iş ajana söylendi"
assert_contains '"reason":"done"' "$(cat "$CURL_LOG")" "iş bırakıldı (done)"
assert_contains "Claude CLI bitti" "$(cat "$LOG_FILE")" "claude ÖN PLANDA beklendi"

reset; CLAIM_BODY="$(claimed work 5)"; export FAKE_CLAUDE_RC=3
lease_run "okul" "$PROJECT_KEY" "$API_BASE" "$PROJECT_DIR" "$TMPL"; rc=$?
assert_eq 1 "$rc" "claude başarısız → 1"
assert_contains '"reason":"claude_failed"' "$(cat "$CURL_LOG")" "bırakma nedeni claude_failed"

reset; CLAIM_BODY="$(claimed decision 9 "Evet, devam")"
lease_run "okul" "$PROJECT_KEY" "$API_BASE" "$PROJECT_DIR" "$TMPL"
args="$(cat "$FAKE_CLAUDE_ARGS" 2>/dev/null)"
assert_contains "kullanıcı kararını verdi: Evet, devam" "$args" "karar metni yeni oturuma"
assert_contains "$JOB_KEY" "$args" "karar oturumunda iş anahtarı"

echo; echo "3) Kira kaybı"
alive() { kill -0 "$1" 2>/dev/null && echo yes || echo no; }
reset; RENEW_CODE=409
bash -c 'sleep 30 & wait' & victim=$!; sleep 0.3; vchild=$(pgrep -P "$victim" | head -1)
lease_renew_loop "$API_BASE" "$JOB_KEY" "$victim" "$TMP_DIR/lost" 0.1 540
sleep 0.3
assert_eq "yes" "$([ -e "$TMP_DIR/lost" ] && echo yes || echo no)" "409 → kayıp işareti"
assert_eq "no|no" "$(alive "$victim")|$(alive "${vchild:-0}")" "409 → claude ve alt süreci durduruldu"
rm -f "$TMP_DIR/lost"

reset; RENEW_CODE=503
bash -c 'sleep 30 & wait' & victim=$!; sleep 0.3; vchild=$(pgrep -P "$victim" | head -1)
lease_renew_loop "$API_BASE" "$JOB_KEY" "$victim" "$TMP_DIR/lost" 0.2 1
sleep 0.3
assert_eq "yes" "$([ -e "$TMP_DIR/lost" ] && echo yes || echo no)" "ağ hatası yerel sınırı aşınca → kayıp (zombi yok)"
assert_eq "no|no" "$(alive "$victim")|$(alive "${vchild:-0}")" "yerel sınır → claude ağacı durduruldu"

echo; echo "4) Yenileme döngüsü durdurulunca ana betiğin EXIT tuzağı ÇALIŞMAZ"
reset; : > "$TMP_DIR/kilit"
trap 'rm -f "$TMP_DIR/kilit"; rm -rf "$TMP_DIR"' EXIT
start_renew_loop "$API_BASE" "$JOB_KEY" "999999" "$TMP_DIR/lost2" 30
rp="$RENEW_PID"
kill "$rp"   # ANINDA: alt kabuk tuzağı sıfırlamaya fırsat bulmadan; wait "$rp" 2>/dev/null
assert_eq "yes" "$([ -e "$TMP_DIR/kilit" ] && echo yes || echo no)" "kilit/geçici dizin yerinde"

echo
echo "Sonuç: $PASS yeşil, $FAIL kırmızı"
[ "$FAIL" -eq 0 ]
