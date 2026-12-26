#!/bin/bash
# =============================================================================
# ACR-Claw — scripts/mac.sh KİMLİK HAVUZU testleri (docs/KIMLIK-HAVUZU.md, Faz 2)
#
# Kapsam: load_pool, engine_set_cool/engine_cool_until, pick_engine, classify_session
#         (sabit "şimdi" ile sıfırlanma saati), pool_after_session, pool_can_retry,
#         stream-format.py özeti ve kiralanan işin sıradaki kimlikle yeniden denenmesi.
#
# Yöntem: mac.sh source edilir; curl / send_to_claude / uuidgen gölgelenir. Gerçek
#         ~/scripts dosyalarına ve gerçek Claude kimliklerine dokunulmaz.
#
# Kullanım:  bash scripts/tests/test-mac-sh-pool.sh
# =============================================================================

set -uo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO_ROOT="$(cd "$SCRIPT_DIR/../.." && pwd)"
MAC_SH="$REPO_ROOT/scripts/mac.sh"
FORMATTER="$REPO_ROOT/scripts/stream-format.py"

PASS=0
FAIL=0
ok() { PASS=$((PASS + 1)); printf '  \033[32m✓\033[0m %s\n' "$1"; }
ko() { FAIL=$((FAIL + 1)); printf '  \033[31m✗\033[0m %s\n' "$1"; }
assert_eq() { if [ "$1" = "$2" ]; then ok "$3"; else ko "$3 — beklenen: '$1', gelen: '$2'"; fi; }
assert_contains() { case "$2" in *"$1"*) ok "$3" ;; *) ko "$3 — '$1' yok" ;; esac; }
assert_not_contains() { case "$2" in *"$1"*) ko "$3 — '$1' VAR ama olmamalıydı" ;; *) ok "$3" ;; esac; }

echo "=== mac.sh — kimlik havuzu testleri ==="

# Gerçek Claude çözücüsü (~/.claude/scripts/claude-runner-yolu.sh) testte ÇAĞRILMAZ: gerçek
# ikiliyi seçip çalıştırırdı. İkili seçimi test-mac-sh-resolver.sh'nin konusudur.
export ACR_CLAW_CLAUDE_RESOLVER=""
# shellcheck source=/dev/null
source "$MAC_SH"
set +eu
CLAUDE_STATUS=ok   # Claude ikilisi seçilmiş say (send_to_claude gölgeli; seçim test-mac-sh-resolver.sh'de)

TMP_DIR="$(mktemp -d "${TMPDIR:-/tmp}/acr-claw-pool-test.XXXXXX")"
trap 'rm -rf "$TMP_DIR"' EXIT
export TMPDIR="$TMP_DIR"
LOG_FILE="$TMP_DIR/acr-claw.log"; : > "$LOG_FILE"
SESSION_STATE_DIR="$TMP_DIR/sessions"
RUNNER_ID_FILE="$TMP_DIR/runner-id"
ENGINE_STATE_FILE="$TMP_DIR/engine-state"
ENGINES_FILE="$TMP_DIR/yok-engines.json"
PROJECT_DIR="$TMP_DIR/proje"; mkdir -p "$PROJECT_DIR"
D1="$TMP_DIR/claude-runner"; D2="$TMP_DIR/claude-runner-2"; mkdir -p "$D1" "$D2"
CLAUDE_CFG_DIR="$D1"
PROMPT='Görev: {project_name} · Anahtar: {api_key} · İş: {todo_id}'
unset ACR_CLAW_LEASE

# ─────────────────────────────────────────────────────────────────────────────
echo; echo "1) load_pool"
CFG="$TMP_DIR/cfg.json"
printf '{"prompt":"x"}' > "$CFG"
load_pool "$CFG"
assert_eq "1|claude-1|$D1" "${#POOL_IDS[@]}|${POOL_IDS[0]}|${POOL_DIRS[0]}" "liste yoksa bugünkü tek kimlik"
cat > "$CFG" <<EOF
{"prompt":"x","engines":[
 {"id":"claude-1","type":"claude","config_dir":"$D1"},
 {"id":"codex","type":"codex","home":"~/.codex-runner"},
 {"id":"kötü ad!","type":"claude","config_dir":"$D2"},
 {"id":"claude-2","config_dir":"$D2"},
 {"id":"claude-2","type":"claude","config_dir":"/baska"}]}
EOF
load_pool "$CFG"
assert_eq "2|claude-1 claude-2|$D1 $D2" "${#POOL_IDS[@]}|${POOL_IDS[*]}|${POOL_DIRS[*]}" "sıra korunur; codex (Faz 3), geçersiz ad ve tekrar atlanır"

EF="$TMP_DIR/engines.json"; ENGINES_FILE="$EF"
printf '{"engines":[{"id":"ayri-2","type":"claude","config_dir":"%s"},{"id":"ayri-1","type":"claude","config_dir":"%s"}]}' "$D2" "$D1" > "$EF"
load_pool "$CFG"
assert_eq "ayri-2 ayri-1" "${POOL_IDS[*]}" "ayrı kimlik dosyası proje ayarından ÖNCE okunur"
printf '{"engines":[]}' > "$EF"
load_pool "$CFG"
assert_eq "claude-1 claude-2" "${POOL_IDS[*]}" "kimlik dosyası boşsa proje ayarına düşülür"
rm -f "$EF"
load_pool "$CFG"

# ─────────────────────────────────────────────────────────────────────────────
echo; echo "2) Bekletme ve seçim"
NOW=$(date +%s)
pick_engine; assert_eq "0|claude-1|$D1" "$?|$ENGINE_ID|$CLAUDE_CFG_DIR" "ilk uygun kimlik seçilir"
engine_set_cool claude-1 $((NOW + 100)) limit
assert_eq "$((NOW + 100))" "$(engine_cool_until claude-1)" "bekleme kaydı yazıldı"
pick_engine; assert_eq "0|claude-2|$D2" "$?|$ENGINE_ID|$CLAUDE_CFG_DIR" "beklemedeki atlanır → claude-2"
engine_set_cool claude-2 $((NOW + 50)) auth
pick_engine; rc=$?
assert_eq "1|1" "$rc|$POOL_EXHAUSTED" "hepsi beklemede → seçim yok"
if [ -n "$(pool_next_open)" ]; then ok "en erken açılış saati yazılır ($(pool_next_open))"; else ko "en erken açılış boş"; fi
engine_set_cool claude-1 $((NOW - 10)) limit
pick_engine; assert_eq "0|claude-1|0" "$?|$ENGINE_ID|$POOL_EXHAUSTED" "süresi geçen bekleme kalkar"
assert_eq "1" "$(grep -c '^claude-1' "$ENGINE_STATE_FILE")" "aynı kimliğin tek kaydı tutulur"
rm -f "$ENGINE_STATE_FILE"
rmdir "$D1"
pick_engine; assert_eq "claude-2" "$ENGINE_ID" "kurulu olmayan dizin atlanır"
mkdir -p "$D1"

# ─────────────────────────────────────────────────────────────────────────────
echo; echo "2b) Kimliğe başka hesapla girilirse bekleme kalkar"
hesap_yaz() { python3 -c 'import json,os,sys; json.dump({"oauthAccount": {"emailAddress": sys.argv[2]}}, open(os.path.join(sys.argv[1], ".clau" + "de.json"), "w"))' "$1" "$2"; }
rm -f "$ENGINE_STATE_FILE"
hesap_yaz "$D1" "birinci@ornek.test"
assert_eq "birinci@ornek.test" "$(engine_account "$D1")" "kimliğin hesabı okunur"
pick_engine
engine_set_cool claude-1 $((NOW + 3600)) limit "$(engine_account "$D1")"
pick_engine; assert_eq "claude-2" "$ENGINE_ID" "aynı hesap → bekleme sürer"
hesap_yaz "$D1" "ikinci@ornek.test"
pick_engine; assert_eq "claude-1" "$ENGINE_ID" "hesap değişti → bekleme kalktı, claude-1 yeniden uygun"
rm -f "$D1/.clau""de.json"
pick_engine; assert_eq "claude-2" "$ENGINE_ID" "hesap okunamıyorsa bekleme sürer (fail-safe)"
rm -f "$ENGINE_STATE_FILE"

# ─────────────────────────────────────────────────────────────────────────────
echo; echo "3) Sınıflama (yalnız oturumun hata sonucu)"
summ() { # <is_error> <result> <tool_uses> [seen]
    python3 -c 'import json,sys; print(json.dumps({"seen_result": sys.argv[4]=="1", "is_error": sys.argv[1]=="1", "result": sys.argv[2], "tool_uses": int(sys.argv[3]), "num_turns": 1}))' "$1" "$2" "$3" "${4:-1}" > "$TMP_DIR/ozet.json"
}
ist() { python3 -c 'import sys; from datetime import datetime; from zoneinfo import ZoneInfo; print(int(datetime.strptime(sys.argv[1], "%Y-%m-%d %H:%M").replace(tzinfo=ZoneInfo("Europe/Istanbul")).timestamp()))' "$1"; }
export ACR_CLAW_NOW="$(ist '2026-10-17 15:41')"
summ 1 "You've hit your weekly limit · resets Oct 21 at 5pm (Europe/Istanbul)" 0
assert_eq "limit $(ist '2026-10-21 17:00') 0" "$(classify_session "$TMP_DIR/ozet.json" 1)" "haftalık sınır: Ekim 21 17:00 İstanbul"
summ 1 "You've hit your session limit · resets 5pm (Europe/Istanbul)" 0
assert_eq "limit $(ist '2026-10-17 17:00') 0" "$(classify_session "$TMP_DIR/ozet.json" 1)" "oturum sınırı: bugün 17:00"
export ACR_CLAW_NOW="$(ist '2026-10-17 18:00')"
assert_eq "limit $(ist '2026-10-18 17:00') 0" "$(classify_session "$TMP_DIR/ozet.json" 1)" "saat geçtiyse yarın 17:00"
summ 1 "Claude Code can't use your Claude subscription, usually because your plan has ended or a payment is past due · Pay or renew at https://claude.ai/settings/billing" 0
assert_eq "auth" "$(classify_session "$TMP_DIR/ozet.json" 1 | cut -d' ' -f1)" "abonelik kapalı: kimlik hatası sayılır, sıradaki kimliğe geçilir"
summ 1 "You've hit your limit · resets 10:30pm (Europe/Istanbul)" 0
assert_eq "limit $(ist '2026-10-17 22:30') 0" "$(classify_session "$TMP_DIR/ozet.json" 1)" "dakikalı saat (10:30pm)"
summ 1 "You're out of extra usage · resets whenever" 0
assert_eq "limit $((ACR_CLAW_NOW + 3600)) 0" "$(classify_session "$TMP_DIR/ozet.json" 1)" "saat okunamazsa 1 saat"
summ 1 "Not logged in · Please run /login" 0
assert_eq "auth $((ACR_CLAW_NOW + 3600)) 0" "$(classify_session "$TMP_DIR/ozet.json" 1)" "oturum açık değil → auth, 1 saat"
# 29.11.2026: süresi dolan oturum bu metinle bitti; tanınmadığı için kimlik beklemeye alınmadı, 7 iş düştü.
summ 1 'Failed to authenticate: this login reached its time limit and cannot be renewed. Run `claude auth login` to sign in again, or use `claude setup-token` and set CLAUDE_CODE_OAUTH_TOKEN' 0
assert_eq "auth $((ACR_CLAW_NOW + 3600)) 0" "$(classify_session "$TMP_DIR/ozet.json" 1)" "süresi dolan oturum (time limit) → auth, limit değil"
summ 1 "API Error: 500 Internal Server Error" 0
assert_eq "other 0 0" "$(classify_session "$TMP_DIR/ozet.json" 1)" "bilinmeyen hata → other (kimlik değişmez)"
summ 0 "Rapor: kullanıcı 'usage limit' ve 'hit your limit' yazdı" 7
assert_eq "ok 0 7" "$(classify_session "$TMP_DIR/ozet.json" 0)" "başarılı oturumun metnindeki 'limit' yanlış alarm vermez"
summ 0 "hit your limit" 3
assert_eq "other 0 3" "$(classify_session "$TMP_DIR/ozet.json" 1)" "is_error yoksa (çöküş) metin sınıflanmaz"
summ 1 "hit your limit" 0 0
assert_eq "other 0 0" "$(classify_session "$TMP_DIR/ozet.json" 1)" "sonuç olayı görülmediyse sınıflanmaz"
assert_eq "other 0 0" "$(classify_session "$TMP_DIR/yok.json" 1)" "özet yoksa other"
summ 1 "You've hit your weekly limit · resets Oct 21 at 5pm (Europe/Istanbul)" 4
assert_eq "4" "$(classify_session "$TMP_DIR/ozet.json" 1 | awk '{print $3}')" "araç sayısı taşınır"
unset ACR_CLAW_NOW

# ─────────────────────────────────────────────────────────────────────────────
echo; echo "4) stream-format.py özeti"
printf '%s\n' \
  '{"type":"system","subtype":"init","model":"m"}' \
  '{"type":"assistant","message":{"content":[{"type":"tool_use","name":"Bash","input":{"command":"ls"}},{"type":"tool_use","name":"Read","input":{"file_path":"a"}}]}}' \
  '{"type":"result","is_error":true,"result":"You have hit your limit","num_turns":2}' \
  | ACR_CLAW_RESULT_FILE="$TMP_DIR/fmt.json" python3 "$FORMATTER" > /dev/null
assert_eq "True|True|2|2" "$(python3 -c 'import json,sys; d=json.load(open(sys.argv[1])); print(d["seen_result"], d["is_error"], d["tool_uses"], d["num_turns"], sep="|")' "$TMP_DIR/fmt.json")" "özet: sonuç, hata, araç ve tur sayısı"
printf '%s\n' '{"type":"assistant","message":{"content":[{"type":"tool_use","name":"Bash","input":{}}]}}' \
  | ACR_CLAW_RESULT_FILE="$TMP_DIR/fmt2.json" python3 "$FORMATTER" > /dev/null
assert_eq "False|1" "$(python3 -c 'import json,sys; d=json.load(open(sys.argv[1])); print(d["seen_result"], d["tool_uses"], sep="|")' "$TMP_DIR/fmt2.json")" "sonuç gelmeden biterse de özet kalır"

# ─────────────────────────────────────────────────────────────────────────────
echo; echo "5) pool_after_session"
load_pool "$CFG"; rm -f "$ENGINE_STATE_FILE"; pick_engine
summ 1 "You've hit your weekly limit · resets Oct 21 at 5pm (Europe/Istanbul)" 0
pool_after_session "$TMP_DIR/ozet.json" 1
assert_eq "limit|0|claude-2|$D2" "$LAST_FAIL_CLASS|$LAST_TOOL_USES|$ENGINE_ID|$CLAUDE_CFG_DIR" "kota → beklet ve sıradakine geç"
if pool_can_retry; then ok "araç çalışmadı → yeniden denenebilir"; else ko "yeniden deneme izni yok"; fi
summ 1 "You've hit your weekly limit · resets Oct 21 at 5pm (Europe/Istanbul)" 3
pool_after_session "$TMP_DIR/ozet.json" 1
assert_eq "1" "$POOL_EXHAUSTED" "ikinci kimlik de dolunca havuz tükendi"
if pool_can_retry; then ko "araç çalıştıysa yeniden denenmemeli"; else ok "araç çalıştıysa (ya da havuz bittiyse) yeniden deneme YOK"; fi
rm -f "$ENGINE_STATE_FILE"; pick_engine
summ 1 "API Error: 529 overloaded" 0
pool_after_session "$TMP_DIR/ozet.json" 1
assert_eq "other|claude-1" "$LAST_FAIL_CLASS|$ENGINE_ID" "bilinmeyen hata kimlik DEĞİŞTİRMEZ"
assert_eq "" "$(engine_cool_until claude-1)" "bilinmeyen hata bekletme yazmaz"

# ─────────────────────────────────────────────────────────────────────────────
echo; echo "6) Kiralanan iş sıradaki kimlikle yeniden denenir"
API_BASE="https://ornek.invalid/api/dev"
JOB_KEY="dpa_$(printf 'c%.0s' $(seq 1 48))"
CURL_LOG="$TMP_DIR/curl.log"
curl() {
    local url="" prev="" a="" headers="" data=""
    for a in "$@"; do
        case "$prev" in -H) headers="$headers|$a" ;; -d) data="$a" ;; esac
        case "$a" in http://*|https://*) url="$a" ;; esac
        prev="$a"
    done
    printf '%s %s %s\n' "$url" "$headers" "$data" >> "$CURL_LOG"
    case "$url" in
        */claim) printf '%s\n%s' "{\"claimed\":true,\"kind\":\"work\",\"todo\":{\"id\":42,\"title\":\"İş\"},\"attempt\":{\"key\":\"$JOB_KEY\",\"renew_seconds\":60,\"lease_seconds\":600}}" 200 ;;
        */attempts/renew) printf 200 ;;
        *status=in_progress*) printf '{"todos":[]}' ;;
    esac
    return 0
}
uuidgen() { printf '11111111-2222-3333-4444-%012d\n' "$RANDOM"; }
SEND_PLAN=""
SEND_LOG="$TMP_DIR/send.log"
send_to_claude() { # sahte: plan sırasındaki sonucu üretip gerçek sınıflamayı çağırır
    local step="${SEND_PLAN%%,*}"
    SEND_PLAN="${SEND_PLAN#*,}"
    printf '%s|%s\n' "$ENGINE_ID" "$CLAUDE_CFG_DIR" >> "$SEND_LOG"
    case "$step" in
        ok) summ 0 "bitti" 5; pool_after_session "$TMP_DIR/ozet.json" 0; return 0 ;;
        limit0) summ 1 "You've hit your weekly limit · resets Oct 21 at 5pm (Europe/Istanbul)" 0 ;;
        limit3) summ 1 "You've hit your weekly limit · resets Oct 21 at 5pm (Europe/Istanbul)" 3 ;;
        *) summ 1 "API Error: 500" 0 ;;
    esac
    pool_after_session "$TMP_DIR/ozet.json" 1
    return 1
}
run_turn() { : > "$CURL_LOG"; : > "$SEND_LOG"; rm -f "$ENGINE_STATE_FILE"; load_pool "$CFG"; pick_engine; SEND_PLAN="$1,"
    check_project "okul" "dpk_proje" "$API_BASE" "w" "$PROJECT_DIR" "true" "claude" ""; }

run_turn "limit0,ok"; rc=$?
assert_eq "0" "$rc" "ilk kimlik kotada, ikincisi bitirdi → başarılı"
assert_eq "claude-1|$D1 claude-2|$D2" "$(tr '\n' ' ' < "$SEND_LOG" | sed 's/ $//')" "aynı iş önce claude-1, sonra claude-2 ile"
assert_contains "X-Runner-Engine: claude-1" "$(grep /claim "$CURL_LOG")" "claim kimlik adını bildirir"
assert_eq "1" "$(grep -c '/claim' "$CURL_LOG")" "yeniden deneme YENİ iş almaz (tek claim, aynı kira)"
assert_contains '"reason":"done"' "$(grep /attempts/release "$CURL_LOG")" "iş bitince bırakıldı (done)"

run_turn "limit3,ok"; rc=$?
assert_eq "1|1" "$rc|$(wc -l < "$SEND_LOG" | tr -d ' ')" "araç çalıştıktan sonra kota → yeniden deneme YOK"
assert_contains '"reason":"claude_failed"' "$(grep /attempts/release "$CURL_LOG")" "iş sahibine sorulsun diye claude_failed"

run_turn "limit0,limit0,ok"; rc=$?
assert_eq "1|2" "$rc|$(wc -l < "$SEND_LOG" | tr -d ' ')" "iki kimlik de dolu → iki deneme, sonra dur"
assert_eq "1" "$POOL_EXHAUSTED" "havuz tükendi işaretlendi"

run_turn "other,ok"; rc=$?
assert_eq "1|1" "$rc|$(wc -l < "$SEND_LOG" | tr -d ' ')" "bilinmeyen hatada başka kimlikle deneme YOK"

: > "$CURL_LOG"; POOL_EXHAUSTED=1
check_project "okul" "dpk_proje" "$API_BASE" "w" "$PROJECT_DIR" "true" "claude" ""; rc=$?
assert_eq "1|0" "$rc|$(grep -c /claim "$CURL_LOG")" "havuz tükenince claude projesinde iş ALINMAZ"
assert_contains "Bütün Claude kimlikleri beklemede" "$(cat "$LOG_FILE")" "neden günlüğe yazıldı"

echo
echo "Sonuç: $PASS yeşil, $FAIL kırmızı"
[ "$FAIL" -eq 0 ]
