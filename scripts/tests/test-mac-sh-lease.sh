#!/bin/bash
# =============================================================================
# ACR-Claw — scripts/mac.sh İŞ KİRASI (atomik iş alma, runner 1.3.0) testleri
#
# Kapsam: runner_id, fill_prompt, lease_claim, lease_renew_loop, lease_release,
#         lease_run_project ve check_project'teki kira dikişi (docs/IS-KIRASI.md).
#
# Yöntem: mac.sh source edilir (source-guard sayesinde ana akış koşmaz); `curl`,
#         `send_to_claude`, `pkill`, `uuidgen` KABUK FONKSİYONU olarak gölgelenir →
#         ağa çıkılmaz, claude çalıştırılmaz, gerçek ~/scripts dosyalarına dokunulmaz.
#
# Kullanım:  bash scripts/tests/test-mac-sh-lease.sh
# Çıkış kodu: 0 = hepsi yeşil, 1 = en az bir test kırmızı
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

echo "=== mac.sh — iş kirası (claim) testleri ==="

if syn_out=$(bash -n "$MAC_SH" 2>&1); then ok "bash -n scripts/mac.sh temiz"; else ko "bash -n hata: $syn_out"; fi

# Gerçek Claude çözücüsü (~/.claude/scripts/claude-runner-yolu.sh) testte ÇAĞRILMAZ: gerçek
# ikiliyi seçip çalıştırırdı. İkili seçimi test-mac-sh-resolver.sh'nin konusudur.
export ACR_CLAW_CLAUDE_RESOLVER=""
# shellcheck source=/dev/null
source "$MAC_SH"
set +eu
CLAUDE_STATUS=ok   # Claude ikilisi seçilmiş say (send_to_claude gölgeli; seçim test-mac-sh-resolver.sh'de)

for fn in runner_id compose_prompt_template fill_prompt lease_claim lease_renew_loop lease_release lease_run_project; do
    if declare -f "$fn" >/dev/null 2>&1; then ok "$fn yüklendi"; else ko "$fn yüklenmedi"; fi
done
assert_eq "1.5.0" "$RUNNER_VERSION" "runner sürümü 1.5.0"

TMP_DIR="$(mktemp -d "${TMPDIR:-/tmp}/acr-claw-lease-test.XXXXXX")"
trap 'rm -rf "$TMP_DIR"' EXIT
export TMPDIR="$TMP_DIR"
LOG_FILE="$TMP_DIR/acr-claw.log"; : > "$LOG_FILE"
SESSION_STATE_DIR="$TMP_DIR/sessions"
RUNNER_ID_FILE="$TMP_DIR/runner-id"
PROJECT_DIR="$TMP_DIR/proje"; mkdir -p "$PROJECT_DIR"
PROMPT='Görev: {project_name} için {api_base}/todos çek. Anahtar: {api_key}. Oturum: {session_id}. İş: {todo_id}.'
unset ACR_CLAW_LEASE

API_BASE="https://ornek.invalid/api/dev"
PROJECT_KEY="dpk_projeanahtari"
JOB_KEY="dpa_$(printf 'a%.0s' $(seq 1 48))"
SID_NEW="11111111-2222-3333-4444-555555555555"
SID_OLD="aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee"

# ── Sahteler ─────────────────────────────────────────────────────────────────
CURL_LOG="$TMP_DIR/curl.log"
CLAIM_CODE=200
CLAIM_BODY=''
RENEW_CODE=200
uuidgen() { printf '%s\n' "$SID_NEW"; }
pkill() { printf '%s\n' "$*" >> "$TMP_DIR/pkill.log"; return 0; }
curl() {
    local method="GET" url="" data="" wfmt="" prev="" a="" headers=""
    for a in "$@"; do
        case "$prev" in
            -X) method="$a" ;;
            -d|--data) data="$a" ;;
            -w) wfmt="$a" ;;
            -H) headers="$headers|$a" ;;
            # 1.5.0: anahtar başlığı argv'de değil, standart girişten yapılandırmada gelir (claw_curl, `-K -`)
            -K) [ "$a" = "-" ] && headers="$headers|$(sed -n 's/^header = "\(.*\)"$/\1/p')" ;;
        esac
        case "$a" in http://*|https://*) url="$a" ;; esac
        prev="$a"
    done
    printf '%s %s %s %s\n' "$method" "$url" "$headers" "$data" >> "$CURL_LOG"
    case "$url" in
        */claim) printf '%s\n%s' "$CLAIM_BODY" "$CLAIM_CODE"; return 0 ;;
        */attempts/renew) printf '%s' "$RENEW_CODE"; return 0 ;;
        */attempts/release) return 0 ;;
        *status=in_progress*) printf '{"todos":[]}'; return 0 ;;
        *pending_approval=1*) printf '{"todos":[]}'; return 0 ;;
        *decision_ready=1*) printf '{"todos":[]}'; return 0 ;;
        *status=open*) printf '{"todos":[]}'; return 0 ;;
    esac
    [ -n "$wfmt" ] && printf '200'
    return 0
}
SEND_LOG="$TMP_DIR/send.log"
SEND_RC=0
SEND_TOUCH_LOST=0
SEND_RESULT=""
send_to_claude() {
    # Mesaj çok satırlıdır: son mesaj ayrı dosyaya, argümanlar tek satıra
    printf '%s' "$1" > "$TMP_DIR/send.msg"
    printf '%s|%s|%s\n' "$2" "${3:-}" "${4:-}" >> "$SEND_LOG"
    printf '%s\n' "${CLAUDE_READONLY:-}" >> "$TMP_DIR/ro.log"
    LAST_RESULT="$SEND_RESULT"
    if [ "$SEND_TOUCH_LOST" = "1" ]; then
        : > "${TMPDIR:-/tmp}/acr-claw-lease-lost.$$.${CLAIM_TODO_ID}"
    fi
    return "$SEND_RC"
}
claimed_body() { # <kind> <id> [session] [answer]
    printf '{"claimed":true,"kind":"%s","todo":{"id":%s,"title":"Öğretmen önerisi","decision_session_id":"%s","decision_answer":"%s"},"attempt":{"id":9,"key":"%s","lease_expires_at":"x","renew_seconds":60,"lease_seconds":600}}' \
        "$1" "$2" "${3:-}" "${4:-}" "$JOB_KEY"
}
estimate_body() { # <id> [session] [answer]
    python3 -c 'import json, sys
print(json.dumps({"claimed": True, "kind": "estimate", "todo": {"id": int(sys.argv[1]), "title": "Taksit", "decision_session_id": sys.argv[2], "decision_answer": sys.argv[3]},
    "estimate": {"prompt": "Bu bir SÜRE TAHMİNİ turudur.\nSon mesajında YALNIZ JSON ver.", "min_minutes": 5, "max_minutes": 2400},
    "attempt": {"id": 9, "key": sys.argv[4], "lease_expires_at": "x", "renew_seconds": 60, "lease_seconds": 600}}))' "$1" "${2:-}" "${3:-}" "$JOB_KEY"
}
reset() { : > "$CURL_LOG"; : > "$SEND_LOG"; rm -f "$TMP_DIR/send.msg" "$TMP_DIR/ro.log"; : > "$LOG_FILE"; rm -f "$TMP_DIR/pkill.log"; CLAIM_CODE=200; RENEW_CODE=200; SEND_RC=0; SEND_TOUCH_LOST=0; SEND_RESULT=""; }

# ─────────────────────────────────────────────────────────────────────────────
echo; echo "1) runner_id ve istem"
rid1="$(runner_id)"; rid2="$(runner_id)"
assert_eq "$rid1" "$rid2" "runner kimliği kalıcı (dosyadan okunur)"
if printf '%s' "$rid1" | grep -Eq '^[A-Za-z0-9_-]{16,64}$'; then ok "kimlik sunucu biçimine uyar"; else ko "kimlik biçimi: $rid1"; fi
assert_not_contains "$(hostname -s 2>/dev/null || echo yok-host)" "$rid1" "kimlik makine adı içermez"
assert_eq "600" "$(if stat --version >/dev/null 2>&1; then stat -c '%a' "$RUNNER_ID_FILE"; else stat -f '%Lp' "$RUNNER_ID_FILE"; fi)" "kimlik dosyası yalnız sahibine açık"
filled="$(fill_prompt "$PROMPT" "$JOB_KEY" "$API_BASE" "okul" "$SID_NEW" "42")"
assert_contains "Anahtar: $JOB_KEY" "$filled" "{api_key} → iş anahtarı"
assert_contains "İş: 42" "$filled" "{todo_id} yer tutucusu"

# ─────────────────────────────────────────────────────────────────────────────
echo; echo "2) lease_claim yanıtları"
reset; CLAIM_BODY="$(claimed_body work 42)"
lease_claim "$API_BASE" "$PROJECT_KEY" "req-00000001"; rc=$?
assert_eq 0 "$rc" "iş alındı → 0"
assert_eq "work|42|$JOB_KEY|60|600" "$CLAIM_KIND|$CLAIM_TODO_ID|$CLAIM_KEY|$CLAIM_RENEW|$CLAIM_LEASE" "alanlar ayrıştı"
assert_eq "540" "$(lease_local_limit)" "yerel sınır = kira − 60 sn"
assert_eq "30" "$(CLAIM_LEASE=60 lease_local_limit)" "yerel sınır en az 30 sn"
assert_contains "X-Runner-Id: $rid1" "$(cat "$CURL_LOG")" "claim runner kimliğini gönderir"
assert_contains "X-API-Key: $PROJECT_KEY" "$(cat "$CURL_LOG")" "claim PROJE anahtarıyla"
reset; CLAIM_BODY='{"claimed":false,"reason":"busy"}'
lease_claim "$API_BASE" "$PROJECT_KEY" "r"; assert_eq 3 "$?" "iş yok → 3"
reset; CLAIM_CODE=404; CLAIM_BODY='{"error":"Not found"}'
lease_claim "$API_BASE" "$PROJECT_KEY" "r"; assert_eq 2 "$?" "404 (kira kapalı) → 2 eski akış"
reset; CLAIM_CODE=429; CLAIM_BODY='{}'
lease_claim "$API_BASE" "$PROJECT_KEY" "r"; assert_eq 4 "$?" "429 → 4 geçici (eski akışa DÜŞMEZ)"
reset; CLAIM_CODE=502; CLAIM_BODY='<html>'
lease_claim "$API_BASE" "$PROJECT_KEY" "r"; assert_eq 4 "$?" "502 → 4"
reset; CLAIM_BODY='{"claimed":true,"kind":"work","todo":{"id":7},"attempt":{"key":"dpa_$(rm -rf x)","renew_seconds":60}}'
lease_claim "$API_BASE" "$PROJECT_KEY" "r"; assert_eq 4 "$?" "biçimi bozuk anahtar REDDEDİLİR (istem/kabuk enjeksiyonu yok)"

# ─────────────────────────────────────────────────────────────────────────────
echo; echo "3) check_project — iş alındı"
reset; CLAIM_BODY="$(claimed_body work 42)"
check_project "okul" "$PROJECT_KEY" "$API_BASE" "w" "$PROJECT_DIR" "true" "claude" ""; rc=$?
assert_eq 0 "$rc" "claude başarılı → 0"
send="$(cat "$TMP_DIR/send.msg")"
assert_contains "Anahtar: $JOB_KEY" "$send" "ajanın istemine İŞ anahtarı girdi"
assert_not_contains "$PROJECT_KEY" "$send" "proje anahtarı ajana VERİLMEDİ"
assert_contains "Bu turda sana verilen iş: #42" "$send" "istem işi söyler (ajan seçmez)"
assert_contains ".env dosyasındaki ACR_CLAW_KEY'i bu turda KULLANMA" "$send" ".env anahtarı uyarısı"
curls="$(cat "$CURL_LOG")"
assert_not_contains "status=open" "$curls" "ajanın iş seçtiği eski sorgu YOK"
assert_contains "status=in_progress |X-API-Key: $JOB_KEY" "$curls" "yetim kurtarma İŞ anahtarıyla (yalnız kendi işi)"
assert_contains "/attempts/release" "$curls" "iş bırakıldı"
assert_contains '"reason":"done"' "$curls" "bırakma nedeni done"

reset; CLAIM_BODY="$(claimed_body work 42)"; SEND_RC=1
check_project "okul" "$PROJECT_KEY" "$API_BASE" "w" "$PROJECT_DIR" "true" "claude" ""; rc=$?
assert_eq 1 "$rc" "claude başarısız → 1"
assert_contains '"reason":"claude_failed"' "$(cat "$CURL_LOG")" "bırakma nedeni claude_failed (sunucu sahibine sorar)"

# ─────────────────────────────────────────────────────────────────────────────
echo; echo "4) check_project — iş yok / kira yok / geçici hata"
reset; CLAIM_BODY='{"claimed":false,"reason":"empty"}'
check_project "okul" "$PROJECT_KEY" "$API_BASE" "w" "$PROJECT_DIR" "true" "claude" ""; rc=$?
curls="$(cat "$CURL_LOG")"
assert_eq 1 "$rc" "iş yok → 1"
assert_not_contains "status=in_progress" "$curls" "yetim taraması YAPILMADI (başka runner'ın işini yetim sanmaz)"
assert_not_contains "decision_ready" "$curls" "karar kuyruğu claim'de"
assert_contains "pending_approval=1" "$curls" "onay kuyruğuna yine bakılır"

reset; CLAIM_CODE=404; CLAIM_BODY='{}'
check_project "okul" "$PROJECT_KEY" "$API_BASE" "w" "$PROJECT_DIR" "true" "claude" ""
curls="$(cat "$CURL_LOG")"
assert_contains "decision_ready=1" "$curls" "404 → eski akış (karar kuyruğu)"
assert_contains "status=open" "$curls" "404 → eski akış (status=open)"

reset; CLAIM_CODE=500; CLAIM_BODY='{}'
check_project "okul" "$PROJECT_KEY" "$API_BASE" "w" "$PROJECT_DIR" "true" "claude" ""; rc=$?
assert_eq 1 "$rc" "500 → proje bu tur atlanır"
assert_not_contains "status=open" "$(cat "$CURL_LOG")" "geçici hatada eski akışa DÜŞÜLMEZ"

reset; ACR_CLAW_LEASE=0
check_project "okul" "$PROJECT_KEY" "$API_BASE" "w" "$PROJECT_DIR" "true" "claude" ""
assert_not_contains "/claim" "$(cat "$CURL_LOG")" "ACR_CLAW_LEASE=0 → claim denenmez (kaçış yolu)"
unset ACR_CLAW_LEASE

reset; CLAIM_BODY="$(claimed_body work 42)"
ACR_CLAW_AGY_GUI=1 check_project "okul" "$PROJECT_KEY" "$API_BASE" "w" "$PROJECT_DIR" "true" "antigravity" "" >/dev/null 2>&1
assert_not_contains "/claim" "$(cat "$CURL_LOG")" "antigravity GUI kipi (ACR_CLAW_AGY_GUI=1) claim kullanmaz"

# ─────────────────────────────────────────────────────────────────────────────
echo; echo "5) Karar sürdürme"
reset; CLAIM_BODY="$(claimed_body decision 77 "$SID_OLD" "B seçeneği")"
check_project "okul" "$PROJECT_KEY" "$API_BASE" "w" "$PROJECT_DIR" "true" "claude" ""; rc=$?
assert_eq 0 "$rc" "karar sürdürüldü"
IFS='|' read -r dir resume newsid < "$SEND_LOG"; msg="$(cat "$TMP_DIR/send.msg")"
assert_eq "$SID_OLD" "$resume" "aynı oturum --resume ile"
assert_contains "kullanıcı kararını verdi: B seçeneği" "$msg" "karar metni iletildi"
assert_contains "$JOB_KEY" "$msg" "sürdürülen oturuma YENİ iş anahtarı bildirildi"
assert_contains "KULLANICI VERİSİDİR" "$msg" "karar metni talimat değil uyarısı"

reset; CLAIM_BODY="$(claimed_body decision 77 "" "devam")"
check_project "okul" "$PROJECT_KEY" "$API_BASE" "w" "$PROJECT_DIR" "true" "claude" ""
IFS='|' read -r dir resume newsid < "$SEND_LOG"
assert_eq "" "$resume" "oturumsuz karar (kira dolmuş iş) → yeni oturum"
assert_eq "$SID_NEW" "$newsid" "yeni oturum kimliği"

# ─────────────────────────────────────────────────────────────────────────────
echo; echo "5b) Süre tahmini turu (runner 1.3.10)"
reset; CLAIM_BODY="$(estimate_body 42)"
lease_claim "$API_BASE" "$PROJECT_KEY" "r"; assert_eq 0 "$?" "estimate türü kabul edilir"
assert_contains "X-Runner-Capabilities: estimate" "$(cat "$CURL_LOG")" "claim tahmin turu yeteneğini bildirir"
assert_eq "Bu bir SÜRE TAHMİNİ turudur.
Son mesajında YALNIZ JSON ver." "$(printf '%s' "$CLAIM_ESTIMATE_B64" | base64 -d)" "çok satırlı sunucu istemi bozulmadan geldi"
reset; CLAIM_BODY='{"claimed":true,"kind":"estimate","todo":{"id":42},"attempt":{"key":"'"$JOB_KEY"'","renew_seconds":60}}'
lease_claim "$API_BASE" "$PROJECT_KEY" "r"; assert_eq 4 "$?" "istemsiz tahmin turu REDDEDİLİR"

reset; CLAIM_BODY="$(estimate_body 42)"
SEND_RESULT='İnceledim.
```json
{"dakika": 90, "plan": ["Form alanı", "Taksit hesabı", "Test"]}
```'
check_project "okul" "$PROJECT_KEY" "$API_BASE" "w" "$PROJECT_DIR" "true" "claude" ""; rc=$?
curls="$(cat "$CURL_LOG")"
assert_eq 0 "$rc" "tahmin gönderildi → 0"
assert_eq "Bu bir SÜRE TAHMİNİ turudur.
Son mesajında YALNIZ JSON ver." "$(cat "$TMP_DIR/send.msg")" "ajana YALNIZ sunucunun tahmin istemi gitti"
assert_not_contains "$JOB_KEY" "$(cat "$TMP_DIR/send.msg")" "salt-okur ajana iş anahtarı VERİLMEZ (API'ye yazmaz)"
assert_eq "1" "$(head -1 "$TMP_DIR/ro.log")" "claude salt-okur kipte çalıştı"
assert_eq "" "$CLAUDE_READONLY" "tur bitince salt-okur bayrağı kapandı"
assert_contains "/todos/42/estimate |X-API-Key: $JOB_KEY" "$curls" "tahmini runner İŞ anahtarıyla gönderdi"
assert_contains '"minutes": 90' "$curls" "dakika JSON'dan alındı"
assert_contains '\u2022 Form alan\u0131\n\u2022 Taksit' "$curls" "liste plan maddelere çevrildi (JSON gövdesi ASCII kaçışlı)"
assert_contains "\"session_id\": \"$SID_NEW\"" "$curls" "oturum kimliği gönderildi (Evet'te --resume)"
assert_contains '"reason":"done"' "$curls" "tahmin turu done ile bırakıldı"
assert_not_contains "status=in_progress" "$curls" "tahmin turunda yetim taraması yok"

reset; CLAIM_BODY="$(estimate_body 42)"; SEND_RESULT='Tahmin veremiyorum, kod eksik.'
check_project "okul" "$PROJECT_KEY" "$API_BASE" "w" "$PROJECT_DIR" "true" "claude" ""; rc=$?
curls="$(cat "$CURL_LOG")"
assert_eq 1 "$rc" "JSON yok → 1"
assert_not_contains "/estimate" "$curls" "tahmin gönderilmedi"
assert_contains '"reason":"estimate_failed"' "$curls" "estimate_failed ile bırakıldı (sunucu yeniden sıraya alır)"

reset; CLAIM_BODY="$(estimate_body 42 "$SID_OLD" "Yalnız 3 taksit")"; SEND_RESULT='{"dakika": 30, "plan": "Kısa plan"}'
check_project "okul" "$PROJECT_KEY" "$API_BASE" "w" "$PROJECT_DIR" "true" "claude" ""
IFS='|' read -r dir resume newsid < "$SEND_LOG"
assert_eq "$SID_OLD" "$resume" "serbest cevaptan sonra önceki oturum sürdürüldü"
assert_contains "\"session_id\": \"$SID_OLD\"" "$(cat "$CURL_LOG")" "sürdürülen oturum kimliği gönderildi"

reset; CLAIM_BODY="$(estimate_body 42)"; SEND_RESULT='{"dakika": 30, "plan": "x"}'; SEND_TOUCH_LOST=1
check_project "okul" "$PROJECT_KEY" "$API_BASE" "w" "$PROJECT_DIR" "true" "claude" ""; rc=$?
assert_eq 1 "$rc" "kira kaybı → 1"
assert_not_contains "/estimate" "$(cat "$CURL_LOG")" "kira kaybında tahmin gönderilmez"

echo "   estimate_parse"
p() { estimate_parse "$1" | tr '\037' '|'; }
assert_eq "45|$(printf '%s' 'Plan' | base64)" "$(p '{"dakika": 45, "plan": "Plan"}')" "düz JSON"
assert_eq "45|$(printf '%s' 'Plan' | base64)" "$(p 'önce açıklama {"dakika": "45", "plan": "Plan"} sonra')" "metin içinde, dakika metin"
assert_eq "60|$(printf '%s' 'Son' | base64)" "$(p '{"dakika": 10, "plan": "İlk"} ... {"dakika": 60, "plan": "Son"}')" "son nesne geçerli"
assert_eq "" "$(p '{"dakika": true, "plan": "x"}')" "mantıksal değer reddedilir"
assert_eq "" "$(p '{"dakika": 0, "plan": "x"}')" "sıfır reddedilir"
assert_eq "" "$(p '{"dakika": 30, "plan": "  "}')" "boş plan reddedilir"
assert_eq "" "$(p 'dakika: 30')" "JSON yoksa boş"

# ─────────────────────────────────────────────────────────────────────────────
echo; echo "6) Kira kaybı"
# Gerçek kurban: komut satırında oturum kimliği olan süreç + onun alt süreci (claude ve açtığı kabuk gibi)
start_victim() { bash -c "sleep 30 & wait; : $1" & VICTIM=$!; sleep 0.3; VCHILD=$(pgrep -P "$VICTIM" | head -1); }
alive() { kill -0 "$1" 2>/dev/null && echo yes || echo no; }

reset; RENEW_CODE=409; start_victim "$SID_NEW"
lease_renew_loop "$API_BASE" "$JOB_KEY" "$SID_NEW" "$TMP_DIR/lost" 0.1 540
sleep 0.3
assert_eq "yes" "$([ -e "$TMP_DIR/lost" ] && echo yes || echo no)" "409 → kayıp işareti"
assert_eq "no|no" "$(alive "$VICTIM")|$(alive "${VCHILD:-0}")" "409 → claude ve alt süreci durduruldu (ağaç)"
rm -f "$TMP_DIR/lost"

reset; RENEW_CODE=503; start_victim "$SID_OLD"
SECONDS_START=$(date +%s)
lease_renew_loop "$API_BASE" "$JOB_KEY" "$SID_OLD" "$TMP_DIR/lost" 0.2 1
sleep 0.3
assert_eq "yes" "$([ -e "$TMP_DIR/lost" ] && echo yes || echo no)" "ağ/sunucu hatası yerel sınırı aşınca → kayıp sayılır (zombi yok)"
assert_eq "no|no" "$(alive "$VICTIM")|$(alive "${VCHILD:-0}")" "yerel sınır → claude ağacı durduruldu"
assert_contains "sunucuda düşmüş sayılır" "$(cat "$LOG_FILE")" "neden günlüğe yazıldı"
rm -f "$TMP_DIR/lost"

reset; RENEW_CODE=200
lease_renew_loop "$API_BASE" "$JOB_KEY" "$SID_OLD" "$TMP_DIR/lost" 0.2 1 &
okp=$!; sleep 1.6; kill "$okp" 2>/dev/null; wait "$okp" 2>/dev/null
assert_eq "no" "$([ -e "$TMP_DIR/lost" ] && echo yes || echo no)" "başarılı yenileme sürdükçe yerel sınır işlemez"

reset; CLAIM_BODY="$(claimed_body work 42)"; SEND_TOUCH_LOST=1
check_project "okul" "$PROJECT_KEY" "$API_BASE" "w" "$PROJECT_DIR" "true" "claude" ""; rc=$?
curls="$(cat "$CURL_LOG")"
assert_eq 1 "$rc" "kira kaybedilen tur → 1"
assert_not_contains "status=in_progress" "$curls" "kira gidince yetim kurtarma YAPILMAZ (iş artık başkasının)"
assert_not_contains "/attempts/release" "$curls" "kira gidince bırakma çağrılmaz"

echo; echo "7) Yenileme döngüsü durdurulunca ana betiğin EXIT tuzağı ÇALIŞMAZ (kilit silinmez)"
reset; : > "$TMP_DIR/kilit"
trap 'rm -f "$TMP_DIR/kilit"; rm -rf "$TMP_DIR"' EXIT
start_renew_loop "$API_BASE" "$JOB_KEY" "$SID_NEW" "$TMP_DIR/lost2" 30
rp="$RENEW_PID"
kill "$rp"   # ANINDA: alt kabuk tuzağı sıfırlamaya fırsat bulmadan; wait "$rp" 2>/dev/null
assert_eq "yes" "$([ -e "$TMP_DIR/kilit" ] && echo yes || echo no)" "kilit dosyası yerinde (alt kabuk EXIT tuzağını çalıştırmadı)"
if pgrep -f "sleep 30" >/dev/null 2>&1 && pgrep -P "$rp" >/dev/null 2>&1; then ko "askıda sleep kaldı"; else ok "askıda sleep alt süreci kalmadı"; fi

# ─────────────────────────────────────────────────────────────────────────────
echo
echo "Sonuç: $PASS yeşil, $FAIL kırmızı"
[ "$FAIL" -eq 0 ]
