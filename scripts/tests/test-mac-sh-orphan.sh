#!/bin/bash
# =============================================================================
# ACR-Claw — scripts/mac.sh YETİM İŞ KURTARMA (orphan recovery) testleri
#
# Kapsam: orphan_recover / orphan_handoff / orphan_fetch_in_progress /
#         orphan_post_json / orphan_fmt_ids + check_project'teki dikişler
#         (yeni oturum dalı ve karar-resume dalı).
#
# Yöntem: mac.sh source edilir (source-guard sayesinde ana akış koşmaz),
#         `curl` ve `send_to_claude` KABUK FONKSİYONU olarak gölgelenir
#         (bash fonksiyonu PATH'ten önce çözülür) → ağa çıkılmaz, claude
#         çalıştırılmaz, gerçek log/kilit dosyalarına DOKUNULMAZ.
#
# Kullanım:  bash scripts/tests/test-mac-sh-orphan.sh
# Çıkış kodu: 0 = hepsi yeşil, 1 = en az bir test kırmızı
# =============================================================================

set -uo pipefail

# Bu dosya ESKİ akışı (ajanın kendi seçtiği iş, yetim taraması) sınar. Kira akışı
# (claim, iş anahtarı) ayrı dosyada: test-mac-sh-lease.sh. 1.3.0'da check_project önce
# claim dener; burada kapatılır ki eski akış birebir sınansın.
export ACR_CLAW_LEASE=0

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO_ROOT="$(cd "$SCRIPT_DIR/../.." && pwd)"
MAC_SH="$REPO_ROOT/scripts/mac.sh"

PASS=0
FAIL=0
SKIP=0

ok()   { PASS=$((PASS + 1)); printf '  \033[32m✓\033[0m %s\n' "$1"; }
ko()   { FAIL=$((FAIL + 1)); printf '  \033[31m✗\033[0m %s\n' "$1"; }
skip() { SKIP=$((SKIP + 1)); printf '  \033[33m~\033[0m %s (atlandı)\n' "$1"; }

assert_eq() { # <beklenen> <gelen> <mesaj>
    if [ "$1" = "$2" ]; then
        ok "$3"
    else
        ko "$3 — beklenen: '$1', gelen: '$2'"
    fi
}

assert_grep() { # <aranan> <dosya> <mesaj>
    if grep -qF -- "$1" "$2" 2>/dev/null; then
        ok "$3"
    else
        ko "$3 — '$1' bulunamadı ($2)"
    fi
}

assert_no_grep() { # <aranan> <dosya> <mesaj>
    if grep -qF -- "$1" "$2" 2>/dev/null; then
        ko "$3 — '$1' BULUNDU ama olmamalıydı ($2)"
    else
        ok "$3"
    fi
}

echo "=== mac.sh — yetim iş kurtarma (orphan recovery) testleri ==="
echo

# ─────────────────────────────────────────────────────────────────────────────
echo "1) Sözdizimi ve yükleme"
# ─────────────────────────────────────────────────────────────────────────────
if syn_out=$(bash -n "$MAC_SH" 2>&1); then
    ok "bash -n scripts/mac.sh temiz"
else
    ko "bash -n scripts/mac.sh hata verdi: $syn_out"
fi

# Gerçek Claude çözücüsü (~/.claude/scripts/claude-runner-yolu.sh) testte ÇAĞRILMAZ: gerçek
# ikiliyi seçip çalıştırırdı. İkili seçimi test-mac-sh-resolver.sh'nin konusudur.
export ACR_CLAW_CLAUDE_RESOLVER=""
# shellcheck source=/dev/null
source "$MAC_SH"
source_rc=$?
set +eu   # mac.sh `set -euo pipefail` bırakır; testler kendi hatalarını yönetir

assert_eq 0 "$source_rc" "source scripts/mac.sh → 0 ile döndü"

for fn in orphan_recover orphan_handoff orphan_fetch_in_progress orphan_post_json orphan_fmt_ids; do
    if declare -f "$fn" >/dev/null 2>&1; then
        ok "$fn fonksiyonu yüklendi"
    else
        ko "$fn fonksiyonu yüklenmedi"
    fi
done

assert_eq 2 "${ORPHAN_MAX_RESUME:-}" "ORPHAN_MAX_RESUME = 2 (oturum başına sürdürme hakkı)"

# Kum havuzu — gerçek log ve gerçek ~/scripts dosyalarına DOKUNULMAZ
TMP_DIR="$(mktemp -d "${TMPDIR:-/tmp}/acr-claw-orphan-test.XXXXXX")"
trap 'rm -rf "$TMP_DIR"' EXIT

# GERÇEK runner dosyalarının parmak izi (bölüm 14'te "dokunulmadı" diye kanıtlanır).
# Dosya YOKSA test onu OLUŞTURMAZ; yokluk da bir parmak izidir.
REAL_LOG="$HOME/scripts/acr-claw.log"
REAL_LOCK_PATH="$LOCK_FILE"            # mac.sh'ın gerçek kilit yolu (/tmp/acr-claw.lock)
fingerprint() { # <yol> → "yok" ya da "<mtime> <boyut>"
    if [ -e "$1" ]; then
        if stat --version >/dev/null 2>&1; then stat -c '%Y %s' "$1"; else stat -f '%m %z' "$1"; fi 2>/dev/null
    else
        printf 'yok'
    fi
}
REAL_LOG_FP_BEFORE="$(fingerprint "$REAL_LOG")"
REAL_LOCK_FP_BEFORE="$(fingerprint "$REAL_LOCK_PATH")"

LOG_FILE="$TMP_DIR/acr-claw.log"       # mac.sh'ın logmsg hedefi (global) — kum havuzu
: > "$LOG_FILE"
PROJECT_DIR="$TMP_DIR/proje"
mkdir -p "$PROJECT_DIR"

# 28.08.2026: check_project artık oturum kimliğini DİSKE yazıyor. Gerçek
# ~/scripts/.acr-claw-sessions dizinine DOKUNULMAZ — kum havuzuna yönlendir.
REAL_SESSION_DIR="$SESSION_STATE_DIR"
SESSION_STATE_DIR="$TMP_DIR/sessions"

SEP=$'\037'
API_BASE="https://ornek.invalid/api/dev"
API_KEY="gizli-anahtar-KAYDEDILMEZ"
SID="11111111-2222-3333-4444-555555555555"
SID2="aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee"

# ─────────────────────────────────────────────────────────────────────────────
echo
echo "2) GERÇEK send_to_claude: 3. parametre argv'de --resume oluyor mu"
# ─────────────────────────────────────────────────────────────────────────────
# Mock'lar aşağıda kurulacak; bu bölümde HENÜZ gerçek send_to_claude var.
# Sahte bir claude binary'si ile argv'yi birebir yakalıyoruz: senaryolarda
# send_to_claude mock'landığı için "--resume gerçekten geçiliyor mu" sorusu
# YALNIZ burada kanıtlanır.
mkdir -p "$TMP_DIR/bin" "$TMP_DIR/cfg"
cat > "$TMP_DIR/bin/claude" <<'STUB'
#!/bin/bash
: "${CLAUDE_ARGS_FILE:=/dev/null}"
printf '%s\n' "$@" > "$CLAUDE_ARGS_FILE"
exit 0
STUB
chmod +x "$TMP_DIR/bin/claude"

arg_after() { # <bayrak> <dosya> → bayraktan SONRAKİ satır
    awk -v flag="$1" 'prev == flag { print; exit } { prev = $0 }' "$2" 2>/dev/null
}

if [ ! -f "$GUARD_PY" ]; then
    skip "gerçek send_to_claude argv testi (claude-guard.py yok: $GUARD_PY)"
else
    RESUME_ARGS="$TMP_DIR/argv-resume.txt"
    (
        export PATH="$TMP_DIR/bin:$PATH"
        export CLAUDE_ARGS_FILE="$RESUME_ARGS"
        CLAUDE_CFG_DIR="$TMP_DIR/cfg"
        send_to_claude "mesaj" "$PROJECT_DIR" "$SID"
    )
    real_rc=$?
    assert_eq 0 "$real_rc" "gerçek send_to_claude (resume) 0 ile döndü"
    assert_eq "$SID" "$(arg_after '--resume' "$RESUME_ARGS")" \
        "resume dalı argv'ye '--resume <SID>' koydu"
    assert_no_grep "--session-id" "$RESUME_ARGS" "resume dalında --session-id YOK"

    NEW_ARGS="$TMP_DIR/argv-new.txt"
    (
        export PATH="$TMP_DIR/bin:$PATH"
        export CLAUDE_ARGS_FILE="$NEW_ARGS"
        CLAUDE_CFG_DIR="$TMP_DIR/cfg"
        send_to_claude "mesaj" "$PROJECT_DIR" "" "$SID2"
    )
    assert_eq "$SID2" "$(arg_after '--session-id' "$NEW_ARGS")" \
        "yeni oturum dalı argv'ye '--session-id <SID>' koydu"

    BAD_ARGS="$TMP_DIR/argv-bad.txt"
    : > "$BAD_ARGS"
    (
        export PATH="$TMP_DIR/bin:$PATH"
        export CLAUDE_ARGS_FILE="$BAD_ARGS"
        CLAUDE_CFG_DIR="$TMP_DIR/cfg"
        send_to_claude "mesaj" "$PROJECT_DIR" 'kotu; rm -rf /'
    )
    bad_rc=$?
    assert_eq 1 "$bad_rc" "geçersiz resume kimliği reddedildi (rc=1)"
    assert_eq 0 "$(grep -c '' "$BAD_ARGS" 2>/dev/null)" "geçersiz kimlikte claude HİÇ çalıştırılmadı"
fi

# ─────────────────────────────────────────────────────────────────────────────
echo
echo "3) Mock altyapısı (curl + send_to_claude gölgelenir)"
# ─────────────────────────────────────────────────────────────────────────────
CLAUDE_STATUS=ok   # Claude ikilisi seçilmiş say (send_to_claude gölgeli; seçim test-mac-sh-resolver.sh'de)
CURL_LOG="$TMP_DIR/curl.log"
SEND_LOG="$TMP_DIR/send.log"

GET_SEQ=()               # status=in_progress yanıtları (sırayla; son eleman tekrarlar)
GET_RC=0                 # 0 dışı → curl hatası (ağ yok)
DECISION_JSON='{"todos":[]}'
OPEN_JSON='{"todos":[]}'
POST_CODE_DECISION=200
POST_CODE_COMMENT=200
POST_CODE_STATUS=200
SEND_RC=0

# GERÇEK curl DEĞİL: ağa çıkılmaz. Yalnız method/url/gövde kaydedilir —
# X-API-Key başlığı BİLEREK kaydedilmez (sır log'a yazılmaz kuralı).
curl() {
    local method="GET" url="" data="" prev="" a=""
    for a in "$@"; do
        case "$prev" in
            -X) method="$a" ;;
            --data-binary|-d|--data) data="$a" ;;
        esac
        case "$a" in
            http://*|https://*) url="$a" ;;
        esac
        prev="$a"
    done
    printf '%s%s%s%s%s\n' "$method" "$SEP" "$url" "$SEP" "$data" >> "$CURL_LOG"

    if [ "$method" = "POST" ]; then
        case "$url" in
            */decision) printf '%s' "$POST_CODE_DECISION" ;;
            */comment)  printf '%s' "$POST_CODE_COMMENT" ;;
            */status)   printf '%s' "$POST_CODE_STATUS" ;;
            *)          printf '200' ;;
        esac
        return 0
    fi

    case "$url" in
        *status=in_progress*)
            if [ "$GET_RC" -ne 0 ]; then
                return "$GET_RC"
            fi
            local n idx len
            # Kaç kez sorulduğu DOSYADAN okunur: orphan_fetch_in_progress
            # komut ikamesi (subshell) içinde koşar, değişken sayacı yaşamaz.
            n=$(grep -cF -- "status=in_progress" "$CURL_LOG" 2>/dev/null)
            len=${#GET_SEQ[@]}
            if [ "$len" -eq 0 ]; then
                printf '{"todos":[]}'
                return 0
            fi
            idx=$((n - 1))
            [ "$idx" -ge "$len" ] && idx=$((len - 1))
            printf '%s' "${GET_SEQ[$idx]}"
            return 0
            ;;
        *decision_ready=1*)   printf '%s' "$DECISION_JSON" ; return 0 ;;
        *status=open*)        printf '%s' "$OPEN_JSON" ; return 0 ;;
        *pending_approval=1*) printf '{"todos":[]}' ; return 0 ;;
    esac
    printf '{"todos":[]}'
    return 0
}

send_to_claude() {
    local n
    n=$(grep -c '' "$SEND_LOG" 2>/dev/null)
    n=$((n + 1))
    printf '%s' "${1:-}" > "$TMP_DIR/send-msg-$n.txt"
    printf '%s%s%s%s%s\n' "${2:-}" "$SEP" "${3:-}" "$SEP" "${4:-}" >> "$SEND_LOG"
    return "${SEND_RC:-0}"
}

reset_mocks() {
    : > "$CURL_LOG"
    : > "$SEND_LOG"
    : > "$LOG_FILE"
    rm -f "$TMP_DIR"/send-msg-*.txt
    GET_SEQ=()
    GET_RC=0
    DECISION_JSON='{"todos":[]}'
    OPEN_JSON='{"todos":[]}'
    POST_CODE_DECISION=200
    POST_CODE_COMMENT=200
    POST_CODE_STATUS=200
    SEND_RC=0
}

n_lines()  { local n; n="$(grep -c '' "$1" 2>/dev/null)"; printf '%s' "${n:-0}"; }
n_match()  { local n; n="$(grep -cF -- "$2" "$1" 2>/dev/null)"; printf '%s' "${n:-0}"; }
send_fld() { # <satır-no> <alan-no: 1=dizin 2=resume_sid 3=new_sid>
    awk -F"$SEP" -v ln="$1" -v f="$2" 'NR == ln { print $f }' "$SEND_LOG"
}
post_body() { # <url-parçası>
    grep -F -- "$1" "$CURL_LOG" 2>/dev/null | head -1 | awk -F"$SEP" '{ print $3 }'
}
json_field() { # <json> <anahtar>
    python3 -c '
import json, sys
d = json.loads(sys.argv[1])
v = d.get(sys.argv[2])
print("|".join(v) if isinstance(v, list) else ("" if v is None else v))' "$1" "$2" 2>/dev/null
}

reset_mocks
if [ "$(curl -s "$API_BASE/todos?status=in_progress")" = '{"todos":[]}' ]; then
    ok "curl mock devrede (gerçek ağ çağrısı yapılmıyor)"
else
    ko "curl mock devrede DEĞİL"
fi

# ─────────────────────────────────────────────────────────────────────────────
echo
echo "4) (a) in_progress yok → hiçbir kurtarma çağrısı yapılmaz"
# ─────────────────────────────────────────────────────────────────────────────
reset_mocks
GET_SEQ=('{"todos":[]}')
orphan_recover "$API_BASE" "$API_KEY" "$PROJECT_DIR" "$SID" 0 "proje-a"
rc=$?
assert_eq 0 "$rc" "a: orphan_recover 0 döndü"
assert_eq 1 "$(n_match "$CURL_LOG" 'status=in_progress')" "a: tek bir in_progress sorgusu"
assert_eq 0 "$(n_lines "$SEND_LOG")" "a: send_to_claude ÇAĞRILMADI"
assert_eq 0 "$(n_match "$CURL_LOG" '/decision')" "a: decision POST yok"
assert_eq 0 "$(n_match "$CURL_LOG" '/status')" "a: statü POST yok"
assert_eq 0 "$(n_lines "$LOG_FILE")" "a: log kirletilmedi (yetim yoksa satır yazılmaz)"

# Kilit sözleşmesi: uç boş liste + locked dönebilir → yine yetim yok sayılır
reset_mocks
GET_SEQ=('{"todos":[],"locked":true,"reason":"Devam eden görev var"}')
orphan_recover "$API_BASE" "$API_KEY" "$PROJECT_DIR" "$SID" 0 "proje-a2"
assert_eq 0 "$(n_lines "$SEND_LOG")" "a2: boş+locked yanıtında da işlem yok"

# ─────────────────────────────────────────────────────────────────────────────
echo
echo "5) (b) 1 yetim → 1 resume sonrası temiz (decision ÇAĞRILMAZ)"
# ─────────────────────────────────────────────────────────────────────────────
reset_mocks
GET_SEQ=('{"todos":[{"id":167,"status":"in_progress"}]}' '{"todos":[]}')
orphan_recover "$API_BASE" "$API_KEY" "$PROJECT_DIR" "$SID" 0 "demo-app"
rc=$?
assert_eq 0 "$rc" "b: orphan_recover 0 döndü"
assert_eq 2 "$(n_match "$CURL_LOG" 'status=in_progress')" "b: iki kez in_progress sorgulandı (resume öncesi/sonrası)"
assert_eq 1 "$(n_lines "$SEND_LOG")" "b: TEK resume yapıldı"
assert_eq "$PROJECT_DIR" "$(send_fld 1 1)" "b: resume doğru proje dizininde"
assert_eq "$SID" "$(send_fld 1 2)" "b: resume AYNI oturum kimliğiyle (3. parametre = --resume)"
assert_eq "" "$(send_fld 1 3)" "b: yeni oturum kimliği verilmedi (resume dalı)"
assert_eq 0 "$(n_match "$CURL_LOG" '/decision')" "b: decision POST YOK (iş temizlendi)"
assert_eq 0 "$(n_match "$CURL_LOG" '/comment')" "b: yorum POST yok"
assert_eq 0 "$(n_match "$CURL_LOG" '/status')" "b: statü DEĞİŞTİRİLMEDİ (işi ajan bitirdi)"
assert_grep "🧟 [demo-app] Yetim iş #167" "$LOG_FILE" "b: yetim log satırı proje adı + id ile"
assert_grep "(deneme 1/2)" "$LOG_FILE" "b: deneme sayacı log'da"

MSG1="$TMP_DIR/send-msg-1.txt"
assert_grep "GÜVENLİK NOTU" "$MSG1" "b: devam mesajı güvenlik notuyla başlıyor"
assert_grep "#167" "$MSG1" "b: devam mesajında todo kimliği var"
assert_grep "in_progress'te kaldı" "$MSG1" "b: devam mesajı durumu açıklıyor"
assert_grep "ListAgents" "$MSG1" "b: devam mesajı kodlayıcıyı yoklamayı söylüyor"
assert_grep "docs/DEVIR.md" "$MSG1" "b: devam mesajı devir notunu işaret ediyor"
assert_grep "run_in_background=false" "$MSG1" "b: devam mesajı turu erken bitirmeyi yasaklıyor"
assert_no_grep "$API_KEY" "$MSG1" "b: API anahtarı mesaja sızmıyor"
assert_no_grep "$API_KEY" "$LOG_FILE" "b: API anahtarı log'a sızmıyor"

# b2/b3) Sürdürülen oturum işi BAŞKA bir aşamaya çekerse (gerçek karar sorusu →
# decision, ya da review/done) in_progress sorgusu boşalır: ikinci denemeye
# GİRİLMEZ, hak yanmaz, todo'ya dokunulmaz.
for son in 'decision' 'review'; do
    reset_mocks
    # 2. yanıt: todo artık in_progress DEĞİL (ajan '$son' aşamasına çekti)
    GET_SEQ=('{"todos":[{"id":175,"status":"in_progress"}]}' '{"todos":[]}')
    orphan_recover "$API_BASE" "$API_KEY" "$PROJECT_DIR" "$SID" 0 "$son-oldu"
    assert_eq 1 "$(n_lines "$SEND_LOG")" "b2($son): ajan işi $son'a çekti → İKİNCİ deneme yok"
    assert_eq 2 "$(n_match "$CURL_LOG" 'status=in_progress')" "b2($son): kontrol 2 kez koştu ve durdu"
    assert_eq 0 "$(n_match "$CURL_LOG" '/decision')" "b2($son): sistem kararı istenmedi"
    assert_eq 0 "$(n_match "$CURL_LOG" '/status')" "b2($son): statüye dokunulmadı"
    assert_grep "(deneme 1/2)" "$LOG_FILE" "b2($son): yalnız 1. deneme log'da"
    assert_no_grep "(deneme 2/2)" "$LOG_FILE" "b2($son): 2. deneme log'da YOK"
done

# ─────────────────────────────────────────────────────────────────────────────
echo
echo "6) (c) 2 resume sonrası hâlâ yetim → decision, 3. resume YOK"
# ─────────────────────────────────────────────────────────────────────────────
reset_mocks
GET_SEQ=('{"todos":[{"id":168}]}')     # hep yetim döner
orphan_recover "$API_BASE" "$API_KEY" "$PROJECT_DIR" "$SID" 0 "demo-app"
rc=$?
assert_eq 0 "$rc" "c: orphan_recover 0 döndü"
assert_eq 2 "$(n_lines "$SEND_LOG")" "c: EN FAZLA 2 resume (3. deneme yok)"
assert_eq 3 "$(n_match "$CURL_LOG" 'status=in_progress')" "c: 3 kontrol (ilk + her resume sonrası)"
assert_eq 1 "$(n_match "$CURL_LOG" '/todos/168/decision')" "c: doğru id için TEK decision POST"
assert_eq 0 "$(n_match "$CURL_LOG" '/comment')" "c: decision başarılıysa son çare çalışmaz"
assert_eq 0 "$(n_match "$CURL_LOG" '/status')" "c: decision başarılıysa statü değiştirilmez"
assert_grep "🤔 [demo-app] Yetim iş #168 insana devredildi (decision)" "$LOG_FILE" \
    "c: devir log satırı"
assert_grep "(deneme 2/2)" "$LOG_FILE" "c: ikinci deneme log'da"

DEC_BODY="$(post_body '/todos/168/decision')"
assert_eq "$SID" "$(json_field "$DEC_BODY" session_id)" "c: decision gövdesi AYNI session_id'yi taşıyor"
q="$(json_field "$DEC_BODY" question)"
case "$q" in
    "(Sistem) Runner oturumu bu işi bitiremeden kapandı"*) ok "c: soru '(Sistem)' önekiyle başlıyor" ;;
    *) ko "c: soru metni beklenen kalıpta değil: '$q'" ;;
esac
case "$q" in
    *"son exit kodu 0"*) ok "c: soruda son exit kodu var" ;;
    *) ko "c: soruda exit kodu yok: '$q'" ;;
esac
case "$q" in
    *"2 otomatik sürdürme denemesi tükendi"*) ok "c: soruda deneme sayısı var" ;;
    *) ko "c: soruda deneme sayısı yok: '$q'" ;;
esac
assert_eq "Kaldığın yerden devam et|İşi open'a çek, sıfırdan al|Kapat" \
    "$(json_field "$DEC_BODY" options)" "c: üç seçenek doğru sırada"

# İki yetim aynı anda → her ikisi de devredilir
reset_mocks
GET_SEQ=('{"todos":[{"id":11},{"id":12}]}')
orphan_recover "$API_BASE" "$API_KEY" "$PROJECT_DIR" "$SID" 0 "coklu"
assert_eq 1 "$(n_match "$CURL_LOG" '/todos/11/decision')" "c2: 1. yetim devredildi"
assert_eq 1 "$(n_match "$CURL_LOG" '/todos/12/decision')" "c2: 2. yetim devredildi"
assert_grep "Yetim iş #11, #12" "$LOG_FILE" "c2: log iki id'yi birlikte gösteriyor"

# ─────────────────────────────────────────────────────────────────────────────
echo
echo "7) (d) decision POST hata → yorum + statü open (son çare)"
# ─────────────────────────────────────────────────────────────────────────────
for code in 422 500; do
    reset_mocks
    GET_SEQ=('{"todos":[{"id":169}]}')
    POST_CODE_DECISION="$code"
    orphan_recover "$API_BASE" "$API_KEY" "$PROJECT_DIR" "$SID" 3 "duseni"
    rc=$?
    assert_eq 0 "$rc" "d($code): orphan_recover yine 0 döndü"
    assert_eq 1 "$(n_match "$CURL_LOG" '/todos/169/decision')" "d($code): decision denendi"
    assert_eq 1 "$(n_match "$CURL_LOG" '/todos/169/comment')" "d($code): iz yorumu eklendi"
    assert_eq 1 "$(n_match "$CURL_LOG" '/todos/169/status')" "d($code): statü ucu çağrıldı"
    assert_eq "open" "$(json_field "$(post_body '/todos/169/status')" status)" \
        "d($code): statü open'a çekildi"
    cbody="$(post_body '/todos/169/comment')"
    case "$(json_field "$cbody" body)" in
        *"Yetim iş"*"statü open'a çekiliyor"*) ok "d($code): yorum metni durumu anlatıyor" ;;
        *) ko "d($code): yorum metni beklenmedik: '$(json_field "$cbody" body)'" ;;
    esac
    assert_grep "⚠️ [duseni] Yetim iş #169 statüsü open'a çekildi" "$LOG_FILE" \
        "d($code): son çare log satırı"
done

# Statü ucu da düşerse: hiçbir şey yutulmaz, log'a ⛔ düşer
reset_mocks
GET_SEQ=('{"todos":[{"id":169}]}')
POST_CODE_DECISION=500
POST_CODE_COMMENT=500
POST_CODE_STATUS=500
orphan_recover "$API_BASE" "$API_KEY" "$PROJECT_DIR" "$SID" 1 "hepsi-dusuk"
rc=$?
assert_eq 0 "$rc" "d3: her uç düşse bile orphan_recover 0 döndü (fail-soft)"
assert_grep "⛔ [hepsi-dusuk] Yetim iş #169 kurtarılamadı" "$LOG_FILE" "d3: kurtarılamadı log'u"

# ─────────────────────────────────────────────────────────────────────────────
echo
echo "8) (e) Geçersiz/boş oturum kimliği → resume ve decision YOK"
# ─────────────────────────────────────────────────────────────────────────────
for bad_sid in '' 'kotu; rm -rf /' '$(whoami)' 'ab'; do
    reset_mocks
    GET_SEQ=('{"todos":[{"id":170}]}')
    orphan_recover "$API_BASE" "$API_KEY" "$PROJECT_DIR" "$bad_sid" 0 "kotu-sid"
    rc=$?
    assert_eq 0 "$rc" "e('${bad_sid}'): orphan_recover 0 döndü"
    assert_eq 0 "$(n_lines "$SEND_LOG")" "e('${bad_sid}'): resume DENENMEDİ"
    assert_eq 0 "$(n_match "$CURL_LOG" '/decision')" "e('${bad_sid}'): decision POST YOK (uç session_id şart koşar)"
    assert_eq 1 "$(n_match "$CURL_LOG" '/todos/170/status')" "e('${bad_sid}'): kilit yine de açıldı (statü open)"
    assert_grep "oturum kimliği yok/geçersiz" "$LOG_FILE" "e('${bad_sid}'): gerekçe log'da"
done

# Sayısal olmayan id enjeksiyonu: uç sayısal id döndürmüyorsa iş YAPILMAZ
reset_mocks
GET_SEQ=('{"todos":[{"id":"5; rm -rf /"},{"id":null}]}')
orphan_recover "$API_BASE" "$API_KEY" "$PROJECT_DIR" "$SID" 0 "enjeksiyon"
assert_eq 0 "$(n_lines "$SEND_LOG")" "e2: sayısal olmayan id süzüldü → resume yok"
assert_eq 0 "$(n_match "$CURL_LOG" 'rm -rf')" "e2: kirli id hiçbir URL'ye girmedi"

# ─────────────────────────────────────────────────────────────────────────────
echo
echo "9) (f) Önceki tur hatayla bitti (exit≠0) → yine de kurtarma çalışır"
# ─────────────────────────────────────────────────────────────────────────────
reset_mocks
GET_SEQ=('{"todos":[{"id":171}]}' '{"todos":[]}')
orphan_recover "$API_BASE" "$API_KEY" "$PROJECT_DIR" "$SID" 1 "hatali-tur"
assert_eq 1 "$(n_lines "$SEND_LOG")" "f: exit=1 sonrası da resume denendi"
assert_eq "$SID" "$(send_fld 1 2)" "f: aynı oturum sürdürüldü"

# resume çağrıları da hata dönerse akış bozulmaz, devir yine yapılır
reset_mocks
GET_SEQ=('{"todos":[{"id":172}]}')
SEND_RC=1
orphan_recover "$API_BASE" "$API_KEY" "$PROJECT_DIR" "$SID" 2 "resume-hatali"
rc=$?
SEND_RC=0
assert_eq 0 "$rc" "f2: resume başarısız olsa da orphan_recover 0 döndü"
assert_eq 2 "$(n_lines "$SEND_LOG")" "f2: iki deneme yapıldı"
assert_eq 1 "$(n_match "$CURL_LOG" '/todos/172/decision')" "f2: sonrasında devir yapıldı"
case "$(json_field "$(post_body '/todos/172/decision')" question)" in
    *"son exit kodu 2"*) ok "f2: soru çağıranın exit kodunu taşıyor" ;;
    *) ko "f2: soru exit kodunu taşımıyor" ;;
esac

# ─────────────────────────────────────────────────────────────────────────────
echo
echo "10) (g) API ulaşılamaz / bozuk yanıt → fail-soft"
# ─────────────────────────────────────────────────────────────────────────────
reset_mocks
GET_RC=7                      # curl: couldn't connect
orphan_recover "$API_BASE" "$API_KEY" "$PROJECT_DIR" "$SID" 0 "agsiz"
rc=$?
GET_RC=0
assert_eq 0 "$rc" "g: API ulaşılamazken orphan_recover 0 döndü (akış bozulmaz)"
assert_eq 0 "$(n_lines "$SEND_LOG")" "g: resume yok"
assert_eq 0 "$(n_match "$CURL_LOG" '/decision')" "g: decision yok"
assert_grep "⚠️ [agsiz] Yetim kontrolü yapılamadı" "$LOG_FILE" "g: fail-soft log satırı"

reset_mocks
GET_SEQ=('bu json degil <html>502</html>')
orphan_recover "$API_BASE" "$API_KEY" "$PROJECT_DIR" "$SID" 0 "bozuk"
rc=$?
assert_eq 0 "$rc" "g2: bozuk JSON'da 0 döndü"
assert_eq 0 "$(n_lines "$SEND_LOG")" "g2: bozuk yanıtta işlem yok"
assert_grep "Yetim kontrolü yapılamadı" "$LOG_FILE" "g2: fail-soft log satırı"

reset_mocks
GET_SEQ=('{"error":"Unauthorized"}')
orphan_recover "$API_BASE" "$API_KEY" "$PROJECT_DIR" "$SID" 0 "yetkisiz"
assert_eq 0 "$(n_lines "$SEND_LOG")" "g3: 'todos' alanı olmayan yanıtta işlem yok"
assert_grep "Yetim kontrolü yapılamadı" "$LOG_FILE" "g3: fail-soft log satırı"

# g4) HTTP 200 ama gövde beklenmedik: boş gövde, boş nesne, todos:null, dizi kökü,
#     HTML hata sayfası. Hepsinde "bilmiyorum" → resume/handoff HİÇ çalışmaz.
g4_i=0
for body in '' '{}' '{"todos":null}' '[]' '<!DOCTYPE html><h1>502 Bad Gateway</h1>'; do
    g4_i=$((g4_i + 1))
    reset_mocks
    GET_SEQ=("$body")
    orphan_recover "$API_BASE" "$API_KEY" "$PROJECT_DIR" "$SID" 0 "govde-$g4_i"
    rc=$?
    assert_eq 0 "$rc" "g4.$g4_i: beklenmedik gövdede orphan_recover 0 döndü"
    assert_eq 0 "$(n_lines "$SEND_LOG")" "g4.$g4_i: resume YOK"
    assert_eq 0 "$(n_match "$CURL_LOG" '/todos/')" "g4.$g4_i: hiçbir todo ucuna POST yok"
    assert_grep "⚠️ [govde-$g4_i] Yetim kontrolü yapılamadı" "$LOG_FILE" "g4.$g4_i: fail-soft log satırı"
done

# ─────────────────────────────────────────────────────────────────────────────
echo
echo "11) Yardımcı fonksiyonlar (birim)"
# ─────────────────────────────────────────────────────────────────────────────
assert_eq "#7" "$(orphan_fmt_ids '7')" "orphan_fmt_ids: tek id"
assert_eq "#7, #9" "$(orphan_fmt_ids '7 9')" "orphan_fmt_ids: iki id"
assert_eq "" "$(orphan_fmt_ids '')" "orphan_fmt_ids: boş"

reset_mocks
POST_CODE_STATUS=201
orphan_post_json "$API_BASE/todos/1/status" "$API_KEY" '{"status":"open"}'
assert_eq 0 $? "orphan_post_json: 201 → 0"
POST_CODE_STATUS=204
orphan_post_json "$API_BASE/todos/1/status" "$API_KEY" '{"status":"open"}'
assert_eq 0 $? "orphan_post_json: 204 → 0"
POST_CODE_STATUS=404
orphan_post_json "$API_BASE/todos/1/status" "$API_KEY" '{"status":"open"}'
assert_eq 1 $? "orphan_post_json: 404 → 1"
POST_CODE_STATUS=000
orphan_post_json "$API_BASE/todos/1/status" "$API_KEY" '{"status":"open"}'
assert_eq 1 $? "orphan_post_json: bağlantı yok (000) → 1"
POST_CODE_STATUS=200

reset_mocks
GET_SEQ=('{"todos":[{"id":3},{"id":"x"},{"id":8}]}')
assert_eq "3 8" "$(orphan_fetch_in_progress "$API_BASE" "$API_KEY")" \
    "orphan_fetch_in_progress: yalnız sayısal id'ler"

# ─────────────────────────────────────────────────────────────────────────────
echo
echo "12) (h) check_project dikişleri — her iki claude dalı da kontrol ediyor"
# ─────────────────────────────────────────────────────────────────────────────
# h1) Yeni oturum dalı: send_to_claude'a verilen session_id ile AYNI oturum
#     sürdürülüyor mu?
reset_mocks
PROMPT="ROL {project_name} {api_base} {session_id}"
OPEN_JSON='{"todos":[{"id":300,"title":"iş","status":"open"}]}'
GET_SEQ=('{"todos":[{"id":300}]}' '{"todos":[]}')
check_project "yeni-dal" "$API_KEY" "$API_BASE" "pencere" "$PROJECT_DIR" "True" "claude" ""
rc=$?
assert_eq 0 "$rc" "h1: check_project 0 döndü (claude başarılı)"
assert_eq 2 "$(n_lines "$SEND_LOG")" "h1: 1 normal tur + 1 yetim resume"
new_sid="$(send_fld 1 3)"
if [ -n "$new_sid" ]; then
    ok "h1: ilk tur --session-id ile açıldı"
else
    ko "h1: ilk turda oturum kimliği verilmedi"
fi
assert_eq "" "$(send_fld 1 2)" "h1: ilk tur resume DEĞİL"
assert_eq "$new_sid" "$(send_fld 2 2)" "h1: yetim kurtarma AYNI oturumu sürdürdü"
assert_eq "$PROJECT_DIR" "$(send_fld 2 1)" "h1: kurtarma doğru proje dizininde"
assert_grep "🧟 [yeni-dal] Yetim iş #300" "$LOG_FILE" "h1: yetim log'u proje adıyla"

# h1b) claude hata dönse bile kontrol koşar ve check_project 1 döndürür
reset_mocks
PROMPT="ROL {session_id}"
OPEN_JSON='{"todos":[{"id":301}]}'
GET_SEQ=('{"todos":[{"id":301}]}' '{"todos":[]}')
SEND_RC=1
check_project "hatali-dal" "$API_KEY" "$API_BASE" "pencere" "$PROJECT_DIR" "True" "claude" ""
rc=$?
SEND_RC=0
assert_eq 1 "$rc" "h1b: claude hatalıysa check_project 1 döndürüyor (round-robin korunur)"
assert_eq 2 "$(n_lines "$SEND_LOG")" "h1b: hataya rağmen yetim kurtarma denendi"

# h2) Karar-resume dalı: kullanıcı cevabı işlendikten sonra da kontrol var
reset_mocks
DECISION_JSON="{\"todos\":[{\"id\":201,\"title\":\"Karar testi\",\"decision_session_id\":\"$SID\",\"decision_answer\":\"Evet, ilerle\"}]}"
GET_SEQ=('{"todos":[{"id":201}]}' '{"todos":[]}')
check_project "karar-dal" "$API_KEY" "$API_BASE" "pencere" "$PROJECT_DIR" "True" "claude" ""
rc=$?
assert_eq 0 "$rc" "h2: karar dalı 0 döndü"
assert_eq 2 "$(n_lines "$SEND_LOG")" "h2: karar turu + yetim resume"
assert_eq "$SID" "$(send_fld 1 2)" "h2: karar turu decision_session_id ile resume etti"
assert_eq "$SID" "$(send_fld 2 2)" "h2: yetim kurtarma AYNI oturumu sürdürdü"
assert_grep "🧟 [karar-dal] Yetim iş #201" "$LOG_FILE" "h2: karar dalında yetim log'u"
assert_eq 0 "$(n_match "$CURL_LOG" 'status=open')" "h2: karar dalı iş çekme sorgusuna geçmedi"

# h3) Karar dalında resume başarısız → yeni oturum kimliği DIŞARIDA üretilir,
#     böylece yetim kalırsa aynı oturuma dönülebilir.
reset_mocks
DECISION_JSON="{\"todos\":[{\"id\":202,\"title\":\"T\",\"decision_session_id\":\"$SID\",\"decision_answer\":\"Evet\"}]}"
GET_SEQ=('{"todos":[{"id":202}]}' '{"todos":[]}')
send_to_claude() {   # ilk çağrı (resume) düşer, ikinci (yeni oturum) tutar
    local n
    n=$(grep -c '' "$SEND_LOG" 2>/dev/null)
    n=$((n + 1))
    printf '%s' "${1:-}" > "$TMP_DIR/send-msg-$n.txt"
    printf '%s%s%s%s%s\n' "${2:-}" "$SEP" "${3:-}" "$SEP" "${4:-}" >> "$SEND_LOG"
    if [ "$n" -eq 1 ]; then return 1; fi
    return 0
}
check_project "karar-fallback" "$API_KEY" "$API_BASE" "pencere" "$PROJECT_DIR" "True" "claude" ""
rc=$?
assert_eq 0 "$rc" "h3: yeni oturumla karar uygulandı → 0"
assert_eq 3 "$(n_lines "$SEND_LOG")" "h3: resume(düştü) + yeni oturum + yetim resume"
retry_sid="$(send_fld 2 3)"
if [ -n "$retry_sid" ]; then
    ok "h3: yeni oturum kimliği DIŞARIDAN verildi (kurtarma için biliniyor)"
else
    ko "h3: yeni oturum kimliği verilmedi → yetim kurtarma resume edemez"
fi
assert_eq "$retry_sid" "$(send_fld 3 2)" "h3: kurtarma bu yeni oturumu sürdürdü"

# mock'u eski hâline al
send_to_claude() {
    local n
    n=$(grep -c '' "$SEND_LOG" 2>/dev/null)
    n=$((n + 1))
    printf '%s' "${1:-}" > "$TMP_DIR/send-msg-$n.txt"
    printf '%s%s%s%s%s\n' "${2:-}" "$SEP" "${3:-}" "$SEP" "${4:-}" >> "$SEND_LOG"
    return "${SEND_RC:-0}"
}

# h4) Antigravity motorunda yetim kontrolü ÇALIŞMAZ (oturum kimliği kavramı yok)
reset_mocks
PROMPT="ROL"
OPEN_JSON='{"todos":[{"id":400}]}'
GET_SEQ=('{"todos":[{"id":400}]}')
check_project "ag-proje" "$API_KEY" "$API_BASE" "pencere" "$PROJECT_DIR" "True" "antigravity" "" >/dev/null 2>&1
assert_eq 0 "$(n_match "$CURL_LOG" 'status=in_progress')" "h4: antigravity dalında yetim sorgusu yok"

# ─────────────────────────────────────────────────────────────────────────────
echo
echo "13) Statik regresyon (dikişler yerinde mi)"
# ─────────────────────────────────────────────────────────────────────────────
cnt() { local n; n="$(grep -cF -- "$1" "$MAC_SH" 2>/dev/null)"; printf '%s' "${n:-0}"; }
# 4 dikiş check_project içinde (yeni oturum + karar dalının 3 çıkışı)
# + 1 dikiş orphan_scan_idle içinde (tur BAŞI tarama, 28.08.2026) = 5
assert_eq 5 "$(cnt 'orphan_recover "$api_base" "$api_key" "$project_dir"')" \
    "5 kurtarma dikişi (check_project'te 4 + tur-başı tarayıcıda 1)"
assert_eq 1 "$(cnt 'ORPHAN_MAX_RESUME=2')" "sürdürme sınırı tek yerde tanımlı"
assert_eq 1 "$(cnt '"$api_base/todos?status=in_progress"')" "yetim sorgusu tek yerde (orphan_fetch_in_progress)"
assert_eq 0 "$(cnt 'X-API-Key: $api_key" >> ')" "API anahtarı log'a yazılmıyor"

# ─────────────────────────────────────────────────────────────────────────────
echo
echo "14) İzolasyon: gerçek runner dosyalarına DOKUNULMADI"
# ─────────────────────────────────────────────────────────────────────────────
# mtime'a bakmak yetmez — logmsg'in nereye yazdığı DOĞRUDAN kanıtlanır.
if [ "$LOG_FILE" = "$REAL_LOG" ]; then
    ko "LOG_FILE hâlâ gerçek log'u gösteriyor ($REAL_LOG)"
else
    ok "LOG_FILE kum havuzuna yönlendirildi (gerçek: $REAL_LOG)"
fi

if [ "$SESSION_STATE_DIR" = "$REAL_SESSION_DIR" ]; then
    ko "SESSION_STATE_DIR hâlâ gerçek dizini gösteriyor ($REAL_SESSION_DIR)"
else
    ok "SESSION_STATE_DIR kum havuzuna yönlendirildi (gerçek: $REAL_SESSION_DIR)"
fi
if find "$REAL_SESSION_DIR" -type f -newer "$MAC_SH" -print -quit 2>/dev/null | grep -q .; then
    skip "gerçek oturum dizininde yeni dosya var ($REAL_SESSION_DIR) — runner koşuyor olabilir"
else
    ok "gerçek oturum dizinine test yazmadı ($REAL_SESSION_DIR)"
fi

: > "$LOG_FILE"
logmsg "izolasyon-kanit-$$"
assert_grep "izolasyon-kanit-$$" "$LOG_FILE" "logmsg kum havuzu log'una yazdı"
if [ -e "$REAL_LOG" ] && grep -qF -- "izolasyon-kanit-$$" "$REAL_LOG" 2>/dev/null; then
    ko "logmsg GERÇEK log'a yazdı!"
else
    ok "logmsg gerçek log'a yazmadı"
fi

# Parmak izi karşılaştırması BİLGİ amaçlıdır: runner canlıda koşuyorsa test
# sürerken kendi log'una/kilidine yazabilir → sert assert flake üretirdi.
# Sert kanıt yukarıdaki "gerçek log'a yazmadı" ve aşağıdaki "ana akış koşmadı".
for pair in "log|$REAL_LOG|$REAL_LOG_FP_BEFORE" "kilit|$REAL_LOCK_PATH|$REAL_LOCK_FP_BEFORE"; do
    fp_ad="${pair%%|*}"; rest="${pair#*|}"; fp_yol="${rest%%|*}"; fp_onceki="${rest#*|}"
    if [ "$fp_onceki" = "$(fingerprint "$fp_yol")" ]; then
        ok "gerçek $fp_ad dosyası değişmedi ($fp_yol)"
    else
        skip "gerçek $fp_ad dosyası test sırasında değişti ($fp_yol) — runner koşuyor olabilir; sızıntı ayrıca denetlendi"
    fi
done

# Test yapıtları gerçek log'a sızmış olamaz (runner yazsa bile bu satırlar OLMAZ)
for iz in "izolasyon-kanit-$$" "[govde-1]" "[karar-dal]" "[yeni-dal]"; do
    if [ -e "$REAL_LOG" ] && grep -qF -- "$iz" "$REAL_LOG" 2>/dev/null; then
        ko "test yapıtı gerçek log'a sızdı: '$iz'"
    else
        ok "gerçek log'da test yapıtı yok: '$iz'"
    fi
done

# Kilit bloğu source-guard'ın ALTINDA: sourced modda hiç çalışmadı.
if [ -z "${WORK_DONE+x}" ] && [ -z "${LAST_IDX+x}" ]; then
    ok "ana akış (kilit/config/döngü) source modunda KOŞMADI"
else
    ko "ana akış source modunda koştu — kilit dosyasına yazılmış olabilir!"
fi

# ─────────────────────────────────────────────────────────────────────────────
echo
printf '=== Sonuç: %d geçti, %d kaldı, %d atlandı ===\n' "$PASS" "$FAIL" "$SKIP"
[ "$FAIL" -eq 0 ] || exit 1
exit 0
