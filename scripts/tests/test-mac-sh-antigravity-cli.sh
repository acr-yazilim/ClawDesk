#!/bin/bash
# =============================================================================
# ACR-Claw — scripts/mac.sh Antigravity CLI (agy) testleri
#
# Kullanim:  bash scripts/tests/test-mac-sh-antigravity-cli.sh
# Cikis:     0 = hepsi yesil, 1 = en az bir test kirmizi
# =============================================================================

set -uo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO_ROOT="$(cd "$SCRIPT_DIR/../.." && pwd)"
MAC_SH="$REPO_ROOT/scripts/mac.sh"

PASS=0
FAIL=0

ok()   { PASS=$((PASS + 1)); printf '  \033[32m✓\033[0m %s\n' "$1"; }
ko()   { FAIL=$((FAIL + 1)); printf '  \033[31m✗\033[0m %s\n' "$1"; }

assert_eq() {
    if [ "$1" = "$2" ]; then ok "$3"; else ko "$3 — beklenen: '$1', gelen: '$2'"; fi
}
assert_contains() {
    if printf '%s' "$2" | grep -Fq -- "$1"; then ok "$3"; else ko "$3 — icermiyor: '$1'"; fi
}
assert_not_contains() {
    if printf '%s' "$2" | grep -Fq -- "$1"; then ko "$3 — icermemeliydi: '$1'"; else ok "$3"; fi
}

TMP_DIR="$(mktemp -d)"
trap 'rm -rf "$TMP_DIR"' EXIT

echo "=== mac.sh — Antigravity CLI (agy) testleri ==="

echo; echo "1) Sozdizimi ve source guvenligi"
if syn_out=$(bash -n "$MAC_SH" 2>&1); then
    ok "bash -n scripts/mac.sh temiz"
else
    ko "bash -n hata: $syn_out"
fi

export ACR_CLAW_CLAUDE_RESOLVER=""
# shellcheck source=/dev/null
source "$MAC_SH"
source_rc=$?
set +eu
assert_eq 0 "$source_rc" "source scripts/mac.sh -> 0"

LOG_FILE="$TMP_DIR/runner.log"
LOCK_ROOT="$TMP_DIR/locks"
CONFIG_FILE="$TMP_DIR/projects.json"
PROJECT_DIR="$TMP_DIR/proj"
mkdir -p "$LOCK_ROOT" "$PROJECT_DIR"
PROMPT="Test sistem istemi {project_name} {api_base} {api_key}"

FAKE_AGY="$TMP_DIR/fake-agy"
AGY_LOG="$TMP_DIR/agy-calls.log"
cat > "$FAKE_AGY" <<'EOF'
#!/bin/sh
echo "ARGV:$*" >> "$TEST_AGY_LOG"
echo "CWD:$(pwd)" >> "$TEST_AGY_LOG"
echo "ENV_RO:${ACR_CLAW_READONLY:-}" >> "$TEST_AGY_LOG"
if [ "${TEST_AGY_MODE:-ok}" = "fail" ]; then
    echo "hata olustu dpa_hamgizli12345" >&2
    exit 1
fi
if [ "${TEST_AGY_MODE:-ok}" = "quota" ]; then
    echo "Error 429 RESOURCE_EXHAUSTED: quota limit reached" >&2
    exit 1
fi
if [ "${TEST_AGY_MODE:-ok}" = "estimate" ]; then
    printf '{"dakika": 45, "plan": ["Incele", "Uygula"]}\n'
    exit 0
fi
echo "is tamam dpa_hamgizli12345 dpk_baskagizli999"
exit 0
EOF
chmod +x "$FAKE_AGY"
export TEST_AGY_LOG="$AGY_LOG"

echo; echo "2) resolve_agy_bin"
CLAUDE_STATUS="dokunma"
ACR_CLAW_AGY_BIN="$FAKE_AGY" resolve_agy_bin
assert_eq 0 $? "sahte ACR_CLAW_AGY_BIN bulundu"
assert_eq "$FAKE_AGY" "$AGY_BIN_PATH" "AGY_BIN_PATH dogru"
assert_eq "ok" "$AGY_STATUS" "AGY_STATUS ok"
assert_eq "dokunma" "$CLAUDE_STATUS" "CLAUDE_STATUS degismedi"

ACR_CLAW_AGY_BIN="$TMP_DIR/olmayan-agy" resolve_agy_bin
assert_eq 1 $? "olmayan ACR_CLAW_AGY_BIN fail-closed 1"
assert_eq "bulunamadi" "$AGY_STATUS" "AGY_STATUS bulunamadi"
assert_eq "" "$AGY_BIN_PATH" "AGY_BIN_PATH bos"

echo; echo "3) build_agy_cmd"
AGY_BIN_PATH="$FAKE_AGY"
build_agy_cmd "normal gorev" "" "sid-1234"
assert_eq 0 $? "normal build_agy_cmd -> 0"
norm_str="${AGY_CMD[*]}"
assert_contains "--model gemini-4-neon-high" "$norm_str" "varsayilan model gemini-4-neon-high"
assert_contains "--mode auto" "$norm_str" "normal kipte --mode auto"
assert_contains "--dangerously-skip-permissions" "$norm_str" "normal kipte skip permissions"
assert_contains "--print-timeout" "$norm_str" "--print-timeout mevcut"
assert_not_contains "--disable-slash-commands" "$norm_str" "--disable-slash-commands yok"
last_arg="${AGY_CMD[${#AGY_CMD[@]}-1]}"
assert_contains "-p=normal gorev" "$last_arg" "son arguman bitisik -p="
assert_contains "<!-- acr-claw-sid:sid-1234 -->" "$last_arg" "sid etiketi eklendi"

build_agy_cmd "tahmin gorevi" "1" "sid-5678"
assert_eq 0 $? "salt-okur build_agy_cmd -> 0"
ro_str="${AGY_CMD[*]}"
assert_contains "--mode plan" "$ro_str" "salt-okur kipte --mode plan"
assert_contains "--sandbox" "$ro_str" "salt-okur kipte --sandbox"
assert_not_contains "--dangerously-skip-permissions" "$ro_str" "salt-okur kipte skip permissions yok"
assert_not_contains "--disable-slash-commands" "$ro_str" "salt-okur kipte --disable-slash-commands yok"
ro_last="${AGY_CMD[${#AGY_CMD[@]}-1]}"
assert_contains "run_command" "$ro_last" "salt-okur istemde run_command yasagi var"
assert_contains "read_file" "$ro_last" "salt-okur istemde read_file kurali var"

echo; echo "4) send_to_antigravity_cli + anahtar maskeleme"
: > "$LOG_FILE"; : > "$AGY_LOG"
ACR_CLAW_AGY_BIN="$FAKE_AGY" TEST_AGY_MODE=ok send_to_antigravity_cli "merhaba" "$PROJECT_DIR" "sid-ok"
assert_eq 0 $? "basarili cagri -> 0"
assert_contains "is tamam" "$LAST_RESULT" "LAST_RESULT doldu"
assert_not_contains "dpa_hamgizli12345" "$(cat "$LOG_FILE")" "dpa_ anahtari logda maskelendi"
assert_not_contains "dpk_baskagizli999" "$(cat "$LOG_FILE")" "dpk_ anahtari logda maskelendi"

: > "$LOG_FILE"; : > "$AGY_LOG"
ACR_CLAW_AGY_BIN="$FAKE_AGY" TEST_AGY_MODE=fail send_to_antigravity_cli "bozuk" "$PROJECT_DIR" "sid-fail"
assert_eq 1 $? "hatali cagri -> 1"
assert_not_contains "dpa_hamgizli12345" "$(cat "$LOG_FILE")" "hata ciktisinda dpa_ maskelendi"

echo; echo "5) check_project + lease_run_project (antigravity)"
CURL_LOG="$TMP_DIR/curl.log"
API_BASE="https://ornek.invalid/api/dev"
PROJECT_KEY="dpk_proje_anahtari"
JOB_KEY="dpa_0123456789abcdef0123456789abcdef0123456789abcdef"
CLAIM_BODY=""
CLAIM_CODE="200"

curl() {
    local w_fmt="" url="" method="GET" data=""
    while [ $# -gt 0 ]; do
        case "$1" in
            -w) w_fmt="$2"; shift 2 ;;
            -X) method="$2"; shift 2 ;;
            -d) data="$2"; shift 2 ;;
            -K|-H|-o|--connect-timeout|--max-time) shift 2 ;;
            -s|-S|-f) shift ;;
            http*) url="$1"; shift ;;
            *) shift ;;
        esac
    done
    [ "$method" = "GET" ] && [ -n "$data" ] && method="POST"
    echo "$method $url $data" >> "$CURL_LOG"
    case "$url" in
        */claim)
            if [ -n "$w_fmt" ]; then
                printf '%s\n%s' "$CLAIM_BODY" "$CLAIM_CODE"
            else
                printf '%s' "$CLAIM_BODY"
            fi ;;
        */attempts/release) printf '{}' ;;
        */attempts/renew) [ -n "$w_fmt" ] && printf '200' || printf '{}' ;;
        */todos/*/estimate) [ -n "$w_fmt" ] && printf '200' || printf '{}' ;;
        */todos?status=open*) printf '{"todos":[{"id":1,"title":"T"}]}' ;;
        *) printf '{"todos":[]}' ;;
    esac
    return 0
}
resolve_claude_bin() { echo "CLAUDE_CAGRI" >> "$CURL_LOG"; return 1; }
export -f curl

# 5a) Normal kiralanan is (done)
: > "$CURL_LOG"; : > "$LOG_FILE"; : > "$AGY_LOG"
CLAIM_CODE="200"
CLAIM_BODY='{"claimed":true,"kind":"work","todo":{"id":42,"title":"Ders uret"},"attempt":{"key":"'"$JOB_KEY"'","lease_seconds":600,"renew_seconds":600}}'
ACR_CLAW_AGY_BIN="$FAKE_AGY" TEST_AGY_MODE=ok check_project "kanal" "$PROJECT_KEY" "$API_BASE" "w" "$PROJECT_DIR" "true" "antigravity" ""
assert_eq 0 $? "antigravity kiralama isi -> 0"
assert_contains "/claim" "$(cat "$CURL_LOG")" "POST /claim atildi"
assert_contains "$JOB_KEY" "$(cat "$AGY_LOG")" "dpa_ is anahtari agy'ye iletildi"
assert_contains "/attempts/release" "$(cat "$CURL_LOG")" "release cagrildi"
assert_contains '"reason":"done"' "$(cat "$CURL_LOG")" "release reason=done"
assert_not_contains "CLAUDE_CAGRI" "$(cat "$CURL_LOG")" "Claude cozucu cagrilmadi"

# 5b) Hatali kiralanan is (claude_failed)
: > "$CURL_LOG"; : > "$LOG_FILE"; : > "$AGY_LOG"
ACR_CLAW_AGY_BIN="$FAKE_AGY" TEST_AGY_MODE=fail check_project "kanal" "$PROJECT_KEY" "$API_BASE" "w" "$PROJECT_DIR" "true" "antigravity" ""
assert_eq 1 $? "hatali antigravity kiralama -> 1"
assert_contains '"reason":"claude_failed"' "$(cat "$CURL_LOG")" "hata release reason=claude_failed"

# 5c) Decision isi
: > "$CURL_LOG"; : > "$LOG_FILE"; : > "$AGY_LOG"
CLAIM_BODY='{"claimed":true,"kind":"decision","todo":{"id":77,"title":"Karar isi","decision_answer":"Secenek B","decision_session_id":"eski-sid"},"decision":{"answer":"Secenek B","session_id":"eski-sid"},"attempt":{"key":"'"$JOB_KEY"'","lease_seconds":600,"renew_seconds":600}}'
ACR_CLAW_AGY_BIN="$FAKE_AGY" TEST_AGY_MODE=ok check_project "kanal" "$PROJECT_KEY" "$API_BASE" "w" "$PROJECT_DIR" "true" "antigravity" ""
assert_eq 0 $? "decision isi -> 0"
assert_contains "Secenek B" "$(cat "$AGY_LOG")" "kullanici karari agy'ye iletildi"
assert_contains '"reason":"done"' "$(cat "$CURL_LOG")" "decision release done"

# 5d) Estimate isi (salt-okur)
: > "$CURL_LOG"; : > "$LOG_FILE"; : > "$AGY_LOG"
CLAIM_BODY='{"claimed":true,"kind":"estimate","todo":{"id":88,"title":"Tahmin isi"},"estimate":{"prompt":"Sure tahmini yap"},"attempt":{"key":"'"$JOB_KEY"'","lease_seconds":600,"renew_seconds":600}}'
ACR_CLAW_AGY_BIN="$FAKE_AGY" TEST_AGY_MODE=estimate check_project "kanal" "$PROJECT_KEY" "$API_BASE" "w" "$PROJECT_DIR" "true" "antigravity" ""
assert_eq 0 $? "estimate isi -> 0"
assert_contains "--mode plan" "$(cat "$AGY_LOG")" "estimate --mode plan ile kostu"
assert_contains "--sandbox" "$(cat "$AGY_LOG")" "estimate --sandbox ile kostu"
assert_contains "/todos/88/estimate" "$(cat "$CURL_LOG")" "estimate sonucu sunucuya gonderildi"
assert_contains '"minutes": 45' "$(cat "$CURL_LOG")" "estimate dakikasi dogru"

# 5e) ACR_CLAW_LEASE=0 -> legacy open + agy CLI
: > "$CURL_LOG"; : > "$LOG_FILE"; : > "$AGY_LOG"
ACR_CLAW_LEASE=0 ACR_CLAW_AGY_BIN="$FAKE_AGY" TEST_AGY_MODE=ok check_project "kanal" "$PROJECT_KEY" "$API_BASE" "w" "$PROJECT_DIR" "true" "antigravity" ""
assert_eq 0 $? "legacy antigravity -> 0"
assert_not_contains "/claim" "$(cat "$CURL_LOG")" "ACR_CLAW_LEASE=0 iken /claim yok"
assert_contains "todos?status=open" "$(cat "$CURL_LOG")" "legacy todos?status=open cagrildi"
assert_contains "CWD:$PROJECT_DIR" "$(cat "$AGY_LOG")" "agy proje dizininde kostu"

# 5f) Eksik AGY ikilisi -> fail-closed, claim yok
: > "$CURL_LOG"; : > "$LOG_FILE"; : > "$AGY_LOG"
ACR_CLAW_AGY_BIN="$TMP_DIR/yok-agy" check_project "kanal" "$PROJECT_KEY" "$API_BASE" "w" "$PROJECT_DIR" "true" "antigravity" ""
assert_eq 1 $? "eksik agy -> 1"
assert_not_contains "/claim" "$(cat "$CURL_LOG")" "eksik agy iken /claim atilmaz"

echo; echo "6) worker_run paralel (antigravity-gui kilidi olmadan)"
mkdir -p "$TMP_DIR/pA" "$TMP_DIR/pB"
python3 - "$CONFIG_FILE" "$TMP_DIR" <<'PYEOF'
import json, sys
cfg, tmp = sys.argv[1], sys.argv[2]
json.dump({"prompt": "p", "apis": [{"api_base": "https://ornek.invalid/api/dev", "projects": [
    {"name": "A", "api_key": "dpk_a", "project_dir": tmp + "/pA", "engine": "antigravity"},
    {"name": "B", "api_key": "dpk_b", "project_dir": tmp + "/pB", "engine": "antigravity"}]}]}, open(cfg, "w"))
PYEOF
mkdir -p "$LOCK_ROOT/antigravity-gui.lock"
echo "$$" > "$LOCK_ROOT/antigravity-gui.lock/pid"
: > "$TMP_DIR/checked"
( check_project() { echo "$1|$7" >> "$TMP_DIR/checked"; return 0; }; worker_run 0 ); rA=$?
( check_project() { echo "$1|$7" >> "$TMP_DIR/checked"; return 0; }; worker_run 1 ); rB=$?
assert_eq 0 "$rA" "antigravity CLI isci A gui kilidine takilmadi"
assert_eq 0 "$rB" "antigravity CLI isci B gui kilidine takilmadi"
assert_contains "A|antigravity" "$(cat "$TMP_DIR/checked")" "isci A kostu"
assert_contains "B|antigravity" "$(cat "$TMP_DIR/checked")" "isci B kostu"

echo; echo "7) agy_is_quota_error"
for qtxt in \
    "Error 429 too many requests" \
    "RESOURCE_EXHAUSTED" \
    "You have hit your usage limit" \
    "rate-limit exceeded" \
    "rate limit hit" \
    "Quota exceeded for model" \
    "limit reached resets 5pm" \
    "out of extra usage"; do
    agy_is_quota_error "$qtxt"
    assert_eq 0 $? "kota hatasi tanindi: $qtxt"
done
for nqtxt in \
    "syntax error near unexpected token" \
    "file not found: foo.js" \
    "exit code 1"; do
    agy_is_quota_error "$nqtxt"
    assert_eq 1 $? "kota disi hata reddedildi: $nqtxt"
done

echo; echo "8) Antigravity kotasi dolunca yerel Claude Runner gecisi"
CLAUDE_FB_LOG="$TMP_DIR/claude-fb.log"
CFG1_DIR="$TMP_DIR/cfg1"
mkdir -p "$CFG1_DIR"
ENGINES_FILE="$TMP_DIR/engines.json"
ENGINE_STATE_FILE="$TMP_DIR/engine-state"
cat > "$ENGINES_FILE" <<EOF
{"engines":[{"id":"claude-1","type":"claude","config_dir":"$CFG1_DIR"}]}
EOF
: > "$ENGINE_STATE_FILE"
CLAUDE_STATUS=""
session_remember() { return 0; }
orphan_recover() { return 0; }
resolve_claude_bin() {
    CLAUDE_STATUS="ok"
    CLAUDE_BIN_PATH="$TMP_DIR/fake-claude"
    return 0
}
send_to_claude() {
    echo "CLAUDE_FB|engine=$ENGINE_ID|ro=${CLAUDE_READONLY:-0}|dir=$2|sid=${4:-}" >> "$CLAUDE_FB_LOG"
    if [ "${CLAUDE_READONLY:-}" = "1" ]; then
        LAST_RESULT='{"dakika": 30, "plan": ["Incele", "Tamamla"]}'
    else
        LAST_RESULT="claude fallback ok"
    fi
    return 0
}

# 8a) lease_run_project (work) + quota -> yerel Claude Runner devralir, done
: > "$CURL_LOG"; : > "$LOG_FILE"; : > "$AGY_LOG"; : > "$CLAUDE_FB_LOG"; : > "$ENGINE_STATE_FILE"
CLAIM_CODE="200"
CLAIM_BODY='{"claimed":true,"kind":"work","todo":{"id":91,"title":"Kota isi"},"attempt":{"key":"'"$JOB_KEY"'","lease_seconds":600,"renew_seconds":600}}'
ACR_CLAW_AGY_BIN="$FAKE_AGY" TEST_AGY_MODE=quota check_project "kanal" "$PROJECT_KEY" "$API_BASE" "w" "$PROJECT_DIR" "true" "antigravity" ""
assert_eq 0 $? "8a quota -> yerel Claude Runner devraldi -> 0"
assert_contains "CLAUDE_FB|engine=claude-1|ro=0|" "$(cat "$CLAUDE_FB_LOG")" "8a send_to_claude claude-1 ile cagrildi"
assert_contains '"reason":"done"' "$(cat "$CURL_LOG")" "8a release reason=done"

# 8b) estimate_turn + quota -> CLAUDE_READONLY=1 ile tahmin gonderilir
: > "$CURL_LOG"; : > "$LOG_FILE"; : > "$AGY_LOG"; : > "$CLAUDE_FB_LOG"; : > "$ENGINE_STATE_FILE"
CLAIM_BODY='{"claimed":true,"kind":"estimate","todo":{"id":88,"title":"Tahmin isi"},"estimate":{"prompt":"Sure tahmini yap"},"attempt":{"key":"'"$JOB_KEY"'","lease_seconds":600,"renew_seconds":600}}'
ACR_CLAW_AGY_BIN="$FAKE_AGY" TEST_AGY_MODE=quota check_project "kanal" "$PROJECT_KEY" "$API_BASE" "w" "$PROJECT_DIR" "true" "antigravity" ""
assert_eq 0 $? "8b estimate quota -> yerel Claude Runner -> 0"
assert_contains "CLAUDE_FB|engine=claude-1|ro=1|" "$(cat "$CLAUDE_FB_LOG")" "8b send_to_claude salt-okur cagrildi"
assert_contains "/todos/88/estimate" "$(cat "$CURL_LOG")" "8b estimate gonderildi"
assert_contains '"minutes": 30' "$(cat "$CURL_LOG")" "8b dakika 30 dogru"
assert_contains '"reason":"done"' "$(cat "$CURL_LOG")" "8b release reason=done"

# 8c) legacy (ACR_CLAW_LEASE=0) + quota -> yerel Claude Runner
: > "$CURL_LOG"; : > "$LOG_FILE"; : > "$AGY_LOG"; : > "$CLAUDE_FB_LOG"; : > "$ENGINE_STATE_FILE"
ACR_CLAW_LEASE=0 ACR_CLAW_AGY_BIN="$FAKE_AGY" TEST_AGY_MODE=quota check_project "kanal" "$PROJECT_KEY" "$API_BASE" "w" "$PROJECT_DIR" "true" "antigravity" ""
assert_eq 0 $? "8c legacy quota -> yerel Claude Runner -> 0"
assert_contains "CLAUDE_FB|engine=claude-1|ro=0|" "$(cat "$CLAUDE_FB_LOG")" "8c legacy send_to_claude cagrildi"

# 8d) kota disi hata -> Claude gecisi YOK
: > "$CURL_LOG"; : > "$LOG_FILE"; : > "$AGY_LOG"; : > "$CLAUDE_FB_LOG"; : > "$ENGINE_STATE_FILE"
CLAIM_BODY='{"claimed":true,"kind":"work","todo":{"id":92,"title":"Normal hata"},"attempt":{"key":"'"$JOB_KEY"'","lease_seconds":600,"renew_seconds":600}}'
ACR_CLAW_AGY_BIN="$FAKE_AGY" TEST_AGY_MODE=fail check_project "kanal" "$PROJECT_KEY" "$API_BASE" "w" "$PROJECT_DIR" "true" "antigravity" ""
assert_eq 1 $? "8d kota disi hata -> 1"
assert_not_contains "CLAUDE_FB|" "$(cat "$CLAUDE_FB_LOG")" "8d kota disi hatada send_to_claude cagrilmadi"
assert_contains '"reason":"claude_failed"' "$(cat "$CURL_LOG")" "8d release reason=claude_failed"

# 8e) tum yerel Claude kimlikleri beklemede + quota -> gecis yapilamaz
: > "$CURL_LOG"; : > "$LOG_FILE"; : > "$AGY_LOG"; : > "$CLAUDE_FB_LOG"
future_ts=$(( $(date +%s) + 7200 ))
printf 'claude-1\t%s\tlimit\ttest@example.com\n' "$future_ts" > "$ENGINE_STATE_FILE"
ACR_CLAW_AGY_BIN="$FAKE_AGY" TEST_AGY_MODE=quota check_project "kanal" "$PROJECT_KEY" "$API_BASE" "w" "$PROJECT_DIR" "true" "antigravity" ""
assert_eq 1 $? "8e havuz beklemede -> 1"
assert_not_contains "CLAUDE_FB|" "$(cat "$CLAUDE_FB_LOG")" "8e havuz beklemedeyken send_to_claude cagrilmadi"
assert_contains "beklemede" "$(cat "$LOG_FILE")" "8e logda havuz beklemede notu"
assert_contains '"reason":"claude_failed"' "$(cat "$CURL_LOG")" "8e release reason=claude_failed"

# 8f) ACR_CLAW_AGY_CLAUDE_FALLBACK=0 + quota -> gecis kapali
: > "$CURL_LOG"; : > "$LOG_FILE"; : > "$AGY_LOG"; : > "$CLAUDE_FB_LOG"; : > "$ENGINE_STATE_FILE"
ACR_CLAW_AGY_CLAUDE_FALLBACK=0 ACR_CLAW_AGY_BIN="$FAKE_AGY" TEST_AGY_MODE=quota check_project "kanal" "$PROJECT_KEY" "$API_BASE" "w" "$PROJECT_DIR" "true" "antigravity" ""
assert_eq 1 $? "8f fallback kapali -> 1"
assert_not_contains "CLAUDE_FB|" "$(cat "$CLAUDE_FB_LOG")" "8f fallback=0 iken send_to_claude cagrilmadi"
assert_contains '"reason":"claude_failed"' "$(cat "$CURL_LOG")" "8f release reason=claude_failed"

echo
echo "SONUC: $PASS gecti, $FAIL basarisiz"
[ "$FAIL" -eq 0 ]
