#!/bin/bash
# =============================================================================
# ACR-Claw — scripts/mac.sh KESİNTİ DAYANIKLILIĞI testleri
#
# Kapsam:
#   (A) Tur BAŞI yetim taraması — orphan_scan_idle + check_project dikişi.
#       Proje eşzamanlılık kilidindeyken (status=open boş döner) claude
#       oturumu HİÇ açılmıyordu → kurtarma da hiç çağrılmıyordu → iş asılı
#       kalıyordu (28.08.2026 canlı olayı: 5,5 saat).
#   (B) Oturum kimliğinin DİSKE yazılması — session_slug/file/save/load/clear
#       + session_transcript_exists. Süreç iş ortasında ölse bile sonraki tur
#       AYNI oturuma --resume ile döner; kimlik bayatsa mevcut son çare yolu
#       (decision → open) aynen işler.
#
# Yöntem: mac.sh source edilir (source-guard sayesinde ana akış koşmaz),
#         `curl` ve `send_to_claude` KABUK FONKSİYONU olarak gölgelenir
#         → ağa çıkılmaz, claude çalıştırılmaz. LOG_FILE / SESSION_STATE_DIR /
#         CLAUDE_CFG_DIR kum havuzuna yönlendirilir: GERÇEK ~/scripts
#         dosyalarına DOKUNULMAZ (bölüm 9 bunu kanıtlar).
#
# Kullanım:  bash scripts/tests/test-mac-sh-session.sh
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
    if [ "$1" = "$2" ]; then ok "$3"; else ko "$3 — beklenen: '$1', gelen: '$2'"; fi
}
assert_ne() { # <olmaması-gereken> <gelen> <mesaj>
    if [ "$1" != "$2" ]; then ok "$3"; else ko "$3 — '$2' olmamalıydı"; fi
}
assert_grep() { # <aranan> <dosya> <mesaj>
    if grep -qF -- "$1" "$2" 2>/dev/null; then ok "$3"; else ko "$3 — '$1' bulunamadı ($2)"; fi
}
assert_no_grep() { # <aranan> <dosya> <mesaj>
    if grep -qF -- "$1" "$2" 2>/dev/null; then ko "$3 — '$1' BULUNDU ama olmamalıydı ($2)"; else ok "$3"; fi
}

echo "=== mac.sh — kesinti dayanıklılığı (tur-başı tarama + kalıcı oturum kimliği) ==="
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
CLAUDE_STATUS=ok   # Claude ikilisi seçilmiş say (send_to_claude gölgeli; seçim test-mac-sh-resolver.sh'de)
assert_eq 0 "$source_rc" "source scripts/mac.sh → 0 ile döndü"

for fn in session_slug session_file session_bind session_remember session_load \
          session_ids session_clear session_transcript_exists orphan_scan_idle \
          orphan_resolve_sid orphan_ids_intersect lock_owner_alive lock_age_seconds; do
    if declare -f "$fn" >/dev/null 2>&1; then
        ok "$fn fonksiyonu yüklendi"
    else
        ko "$fn fonksiyonu yüklenmedi"
    fi
done

assert_eq "none" "${ORPHAN_LAST_ACTION:-YOK}" "ORPHAN_LAST_ACTION başlangıçta 'none'"
assert_eq 86400 "${SESSION_TTL_SECONDS:-}" "SESSION_TTL_SECONDS varsayılanı 24 saat"

# GERÇEK runner yollarının parmak izi (bölüm 9'da 'dokunulmadı' diye kanıtlanır)
REAL_LOG="$HOME/scripts/acr-claw.log"
REAL_SESSION_DIR="$SESSION_STATE_DIR"
REAL_SESSION_LIST_BEFORE="$(ls -1 "$REAL_SESSION_DIR" 2>/dev/null | sort)"

# Kum havuzu
TMP_DIR="$(mktemp -d "${TMPDIR:-/tmp}/acr-claw-session-test.XXXXXX")"
trap 'rm -rf "$TMP_DIR"' EXIT

LOG_FILE="$TMP_DIR/acr-claw.log"          # logmsg hedefi (global)
: > "$LOG_FILE"
SESSION_STATE_DIR="$TMP_DIR/sessions"     # kimlik dosyaları
CLAUDE_CFG_DIR="$TMP_DIR/cfg"             # oturum dökümü kökü
PROJECT_DIR="$TMP_DIR/proje"
mkdir -p "$PROJECT_DIR"

SEP=$'\037'
API_BASE="https://ornek.invalid/api/dev"
API_KEY="gizli-anahtar-KAYDEDILMEZ"
SID="11111111-2222-3333-4444-555555555555"
SID2="aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee"

# Sahte oturum dökümü: <cfg>/projects/<slug>/<sid>.jsonl
make_transcript() { # <sid>
    mkdir -p "$CLAUDE_CFG_DIR/projects/-tmp-proje"
    printf '{"type":"user"}\n' > "$CLAUDE_CFG_DIR/projects/-tmp-proje/$1.jsonl"
}
drop_transcripts() { rm -rf "$CLAUDE_CFG_DIR/projects"; }

age_file() { # <dosya> <saniye-önce>
    python3 - "$1" "$2" <<'PYEOF'
import os, sys, time
p, secs = sys.argv[1], int(sys.argv[2])
t = time.time() - secs
os.utime(p, (t, t))
PYEOF
}

# ─────────────────────────────────────────────────────────────────────────────
echo
echo "2) session_slug — dosya adı güvenliği"
# ─────────────────────────────────────────────────────────────────────────────
session_slug "" >/dev/null 2>&1
assert_eq 1 $? "boş proje adı reddedildi"

slug_duz="$(session_slug 'demo-app')"
case "$slug_duz" in
    demo-app-[0-9]*.sid) ok "düz ad: 'demo-app-<sağlama>.sid'" ;;
    *) ko "düz ad beklenmedik: '$slug_duz'" ;;
esac

slug_yol="$(session_slug '../../etc/passwd')"
case "$slug_yol" in
    */*) ko "slug yol ayracı içeriyor: '$slug_yol'" ;;
    *) ok "yol ayracı temizlendi ('../../etc/passwd' → '$slug_yol')" ;;
esac
case "$slug_yol" in
    *..*) ko "slug '..' içeriyor: '$slug_yol'" ;;
    *) ok "'..' etkisizleştirildi" ;;
esac

slug_gizli="$(session_slug '.gizli')"
case "$slug_gizli" in
    .*) ko "slug nokta ile başlıyor (gizli dosya): '$slug_gizli'" ;;
    *) ok "baştaki nokta kaçırıldı ('$slug_gizli')" ;;
esac

assert_ne "$(session_slug 'a/b')" "$(session_slug 'a_b')" \
    "farklı proje adları farklı dosyaya düşüyor (a/b ≠ a_b)"
assert_eq "$(session_slug 'ayni')" "$(session_slug 'ayni')" "slug deterministik"

uzun="$(session_slug 'x0123456789012345678901234567890123456789012345678901234567890123456789')"
if [ ${#uzun} -le 60 ]; then
    ok "çok uzun proje adı kırpıldı (${#uzun} karakter)"
else
    ko "slug çok uzun: ${#uzun}"
fi

case "$(session_file 'demo-app')" in
    "$SESSION_STATE_DIR"/*.sid) ok "session_file yolu SESSION_STATE_DIR altında" ;;
    *) ko "session_file beklenmedik yol: '$(session_file 'demo-app')'" ;;
esac

# ─────────────────────────────────────────────────────────────────────────────
echo
echo "3) session_bind / session_remember / session_load / session_ids / session_clear"
# ---------------------------------------------------------------------------
rm -rf "$SESSION_STATE_DIR"
make_transcript "$SID"

session_bind "proje1" "$SID" "230 231"
assert_eq 0 $? "session_bind gecerli kimligi yazdi"
SID_FILE="$(session_file 'proje1')"
if [ -f "$SID_FILE" ]; then ok "kimlik dosyasi olustu"; else ko "kimlik dosyasi yok ($SID_FILE)"; fi
assert_eq "$SID" "$(session_load 'proje1')" "session_load kimligi geri verdi"
assert_eq "230 231" "$(session_ids 'proje1')" "session_ids bagli todo listesini geri verdi"
assert_eq 2 "$(grep -c '' "$SID_FILE")" "kayit iki satir (kimlik + bagli id'ler)"

# Kirli id dosyaya GIRMEZ (sonradan URL'ye/loga girecek veri)
session_bind "proje2" "$SID" "5 7 abc ../x 9"
assert_eq "5 7 9" "$(session_ids 'proje2')" "session_bind yalniz sayisal id sakliyor"
session_bind "proje3" "$SID" "5; rm -rf /"
assert_eq "" "$(session_ids 'proje3')" "session_bind enjeksiyon denemesini tamamen suzdu"
session_clear "proje2"
session_clear "proje3"

# Gecersiz kimlik -> kayit SILINIR (elde kullanilabilir oturum yok demektir)
session_bind "proje1" "kotu; rm -rf /" 2>/dev/null
assert_eq 1 $? "session_bind gecersiz kimligi reddetti"
if [ -f "$SID_FILE" ]; then ko "gecersiz kimlikte kayit DURUYOR"; else ok "gecersiz kimlik kaydi temizledi"; fi

# session_remember: YOKSA yazar, VARSA ustune YAZMAZ (sahiplik korunur)
session_remember "proje1" "$SID"
assert_eq 0 $? "session_remember kayit yokken yazdi"
assert_eq "$SID" "$(session_load 'proje1')" "session_remember kimligi yazdi"
assert_eq "" "$(session_ids 'proje1')" "session_remember bagsiz kayit birakiyor"

make_transcript "$SID2"
session_remember "proje1" "$SID2"
assert_eq "$SID" "$(session_load 'proje1')" \
    "session_remember GECERLI kaydin ustune YAZMIYOR (S1: sahiplik ezilmez)"

session_bind "proje1" "$SID2" "300"
assert_eq "$SID2" "$(session_load 'proje1')" "session_bind kosulsuz yaziyor"
assert_eq "300" "$(session_ids 'proje1')" "session_bind yeni baglamayi yazdi"

session_remember "" "$SID" 2>/dev/null
assert_eq 1 $? "session_remember bos proje adini reddetti"
session_remember "proje9" "kotu" 2>/dev/null
assert_eq 1 $? "session_remember gecersiz kimligi reddetti"

# Dosya bozuksa kullanilmaz
printf 'komut enjeksiyonu; whoami\n' > "$SID_FILE"
session_load "proje1" >/dev/null 2>&1
assert_eq 1 $? "bozuk icerikli kimlik dosyasi reddedildi"

session_load "hic-olmayan-proje" >/dev/null 2>&1
assert_eq 1 $? "kaydi olmayan projede session_load 1 dondu"
session_ids "hic-olmayan-proje" >/dev/null 2>&1
assert_eq 1 $? "kaydi olmayan projede session_ids 1 dondu"

session_bind "proje1" "$SID" ""
session_clear "proje1"
assert_eq 0 $? "session_clear 0 dondu"
if [ -f "$SID_FILE" ]; then ko "session_clear dosyayi silmedi"; else ok "session_clear kimlik dosyasini sildi"; fi
session_clear "hic-olmayan-proje"
assert_eq 0 $? "olmayan kaydi silmek de 0 dondurur (fail-soft)"

# ---------------------------------------------------------------------------
echo
echo "4) Bayat kayıt koruması (TTL + oturum dökümü kontrolü)"
# ─────────────────────────────────────────────────────────────────────────────
make_transcript "$SID"
session_bind "ttl-proje" "$SID" ""
TTL_FILE="$(session_file 'ttl-proje')"

age_file "$TTL_FILE" 3600
assert_eq "$SID" "$(session_load 'ttl-proje')" "1 saatlik kayıt hâlâ geçerli"

age_file "$TTL_FILE" 86399
assert_eq "$SID" "$(session_load 'ttl-proje')" "TTL sınırının hemen altındaki kayıt geçerli"

age_file "$TTL_FILE" 90000                     # 25 saat
session_load "ttl-proje" >/dev/null 2>&1
assert_eq 1 $? "24 saatten eski kayıt KULLANILMIYOR (TTL)"

SESSION_TTL_SECONDS=60
age_file "$TTL_FILE" 120
session_load "ttl-proje" >/dev/null 2>&1
assert_eq 1 $? "TTL ayarlanabilir (60 sn ile 2 dakikalık kayıt elendi)"
SESSION_TTL_SECONDS=86400
age_file "$TTL_FILE" 5
assert_eq "$SID" "$(session_load 'ttl-proje')" "taze kayıt yine geçerli"

# Oturum dökümü yoksa (claude oturumu hiç oluşmamış / silinmiş) resume denenmez
rm -f "$CLAUDE_CFG_DIR/projects/-tmp-proje/$SID.jsonl"
session_load "ttl-proje" >/dev/null 2>&1
assert_eq 1 $? "oturum dökümü yoksa kimlik kullanılmıyor"

# projects dizini HİÇ yoksa kontrol KENDİNİ kapatır (CLI yerleşimi değişirse
# resume yolu sessizce ölmesin)
drop_transcripts
assert_eq "$SID" "$(session_load 'ttl-proje')" \
    "projects dizini yoksa döküm kontrolü kendini kapatıyor (kimlik yine kullanılır)"
session_transcript_exists "$SID"
assert_eq 0 $? "session_transcript_exists: şema bilinmiyorsa 0 (kendini kapatır)"
make_transcript "$SID"
session_transcript_exists "$SID"
assert_eq 0 $? "session_transcript_exists: döküm varsa 0"
session_transcript_exists "$SID2"
assert_eq 1 $? "session_transcript_exists: döküm yoksa 1"
session_transcript_exists ""
assert_eq 1 $? "session_transcript_exists: boş kimlik 1"
session_clear "ttl-proje"

# ─────────────────────────────────────────────────────────────────────────────
echo
echo "5) Mock altyapısı (curl + send_to_claude gölgelenir)"
# ─────────────────────────────────────────────────────────────────────────────
CURL_LOG="$TMP_DIR/curl.log"
SEND_LOG="$TMP_DIR/send.log"

GET_SEQ=()
GET_RC=0
DECISION_JSON='{"todos":[]}'
OPEN_JSON='{"todos":[]}'
PENDING_JSON='{"todos":[]}'
POST_CODE_DECISION=200
POST_CODE_COMMENT=200
POST_CODE_STATUS=200
SEND_RC=0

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
            if [ "$GET_RC" -ne 0 ]; then return "$GET_RC"; fi
            local n idx len
            n=$(grep -cF -- "status=in_progress" "$CURL_LOG" 2>/dev/null)
            len=${#GET_SEQ[@]}
            if [ "$len" -eq 0 ]; then printf '{"todos":[]}'; return 0; fi
            idx=$((n - 1))
            [ "$idx" -ge "$len" ] && idx=$((len - 1))
            printf '%s' "${GET_SEQ[$idx]}"
            return 0
            ;;
        *decision_ready=1*)   printf '%s' "$DECISION_JSON" ; return 0 ;;
        *status=open*)        printf '%s' "$OPEN_JSON" ; return 0 ;;
        *pending_approval=1*) printf '%s' "$PENDING_JSON" ; return 0 ;;
    esac
    printf '{"todos":[]}'
    return 0
}

# send_to_claude mock'u, ÇAĞRILDIĞI ANDA diskteki kimlik dosyalarını da
# kaydeder: "kimlik KULLANILMADAN ÖNCE yazıldı mı?" sorusu böyle kanıtlanır.
send_to_claude() {
    local n
    n=$(grep -c '' "$SEND_LOG" 2>/dev/null)
    n=$((n + 1))
    printf '%s' "${1:-}" > "$TMP_DIR/send-msg-$n.txt"
    cat "$SESSION_STATE_DIR"/*.sid 2>/dev/null | tr -d '\n' > "$TMP_DIR/disk-at-send-$n.txt"
    printf '%s%s%s%s%s\n' "${2:-}" "$SEP" "${3:-}" "$SEP" "${4:-}" >> "$SEND_LOG"
    return "${SEND_RC:-0}"
}

reset_mocks() {
    : > "$CURL_LOG"
    : > "$SEND_LOG"
    : > "$LOG_FILE"
    rm -f "$TMP_DIR"/send-msg-*.txt "$TMP_DIR"/disk-at-send-*.txt
    rm -rf "$SESSION_STATE_DIR"
    GET_SEQ=()
    GET_RC=0
    DECISION_JSON='{"todos":[]}'
    OPEN_JSON='{"todos":[]}'
    PENDING_JSON='{"todos":[]}'
    POST_CODE_DECISION=200
    POST_CODE_COMMENT=200
    POST_CODE_STATUS=200
    SEND_RC=0
    ORPHAN_LAST_ACTION="none"
}

n_lines()  { local n; n="$(grep -c '' "$1" 2>/dev/null)"; printf '%s' "${n:-0}"; }
sid_on_disk() { awk 'NR == 1 { print; exit }' "$(session_file "$1")" 2>/dev/null; }
n_match()  { local n; n="$(grep -cF -- "$2" "$1" 2>/dev/null)"; printf '%s' "${n:-0}"; }
send_fld() { awk -F"$SEP" -v ln="$1" -v f="$2" 'NR == ln { print $f }' "$SEND_LOG"; }
post_body() { grep -F -- "$1" "$CURL_LOG" 2>/dev/null | head -1 | awk -F"$SEP" '{ print $3 }'; }
json_field() {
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
echo "6) (A1) Kilitli proje + diskte kimlik → AYNI oturum sürdürülüyor"
# ─────────────────────────────────────────────────────────────────────────────
reset_mocks
make_transcript "$SID"
session_remember "kilitli" "$SID"
GET_SEQ=('{"todos":[{"id":230,"status":"in_progress"}]}' '{"todos":[]}')
orphan_scan_idle "$API_BASE" "$API_KEY" "$PROJECT_DIR" "kilitli"
rc=$?
assert_eq 0 "$rc" "A1: orphan_scan_idle 0 döndü (tur harcandı)"
assert_eq "resumed" "$ORPHAN_LAST_ACTION" "A1: eylem 'resumed'"
assert_eq 1 "$(n_lines "$SEND_LOG")" "A1: TEK resume yapıldı"
assert_eq "$SID" "$(send_fld 1 2)" "A1: DİSKTEKİ kimlikle --resume edildi"
assert_eq "$PROJECT_DIR" "$(send_fld 1 1)" "A1: doğru proje dizininde"
assert_eq 0 "$(n_match "$CURL_LOG" '/decision')" "A1: decision POST yok (iş sürdürüldü)"
assert_eq 0 "$(n_match "$CURL_LOG" '/status')" "A1: statüye dokunulmadı"
assert_grep "🧟 [kilitli] Yetim iş #230" "$LOG_FILE" "A1: yetim log satırı"
assert_no_grep "$API_KEY" "$LOG_FILE" "A1: API anahtarı log'a sızmıyor"
if [ -f "$(session_file 'kilitli')" ]; then
    ko "A1: iş bitince kimlik kaydı silinmeliydi"
else
    ok "A1: iş in_progress'ten çıkınca kimlik kaydı silindi"
fi

# ─────────────────────────────────────────────────────────────────────────────
echo
echo "7) (A2) Kilitli proje + kimlik YOK/BAYAT → son çare yolu (decision → open)"
# ─────────────────────────────────────────────────────────────────────────────
# A2a: hiç kayıt yok
reset_mocks
GET_SEQ=('{"todos":[{"id":231}]}')
orphan_scan_idle "$API_BASE" "$API_KEY" "$PROJECT_DIR" "kayitsiz"
rc=$?
assert_eq 1 "$rc" "A2a: kimlik yokken 1 döndü (claude oturumu koşmadı)"
assert_eq "handoff" "$ORPHAN_LAST_ACTION" "A2a: eylem 'handoff'"
assert_eq 0 "$(n_lines "$SEND_LOG")" "A2a: resume DENENMEDİ"
assert_eq 0 "$(n_match "$CURL_LOG" '/decision')" "A2a: decision POST yok (uç session_id şart koşar)"
assert_eq 1 "$(n_match "$CURL_LOG" '/todos/231/comment')" "A2a: iz yorumu eklendi"
assert_eq "open" "$(json_field "$(post_body '/todos/231/status')" status)" \
    "A2a: kilit açıldı (statü open)"
assert_grep "oturum kimliği yok/geçersiz" "$LOG_FILE" "A2a: gerekçe log'da"

# A2b: kayıt var ama BAYAT (TTL aşıldı)
reset_mocks
make_transcript "$SID"
session_remember "bayat" "$SID"
age_file "$(session_file 'bayat')" 90000
GET_SEQ=('{"todos":[{"id":232}]}')
orphan_scan_idle "$API_BASE" "$API_KEY" "$PROJECT_DIR" "bayat"
rc=$?
assert_eq 1 "$rc" "A2b: bayat kimlikle resume yok, 1 döndü"
assert_eq 0 "$(n_lines "$SEND_LOG")" "A2b: bayat kimlikle --resume DENENMEDİ"
assert_eq "open" "$(json_field "$(post_body '/todos/232/status')" status)" \
    "A2b: bayat kimlikte de kilit açıldı"

# A2c: kayıt taze ama oturum dökümü ortada yok (claude oturumu hiç oluşmamış)
reset_mocks
drop_transcripts
make_transcript "$SID2"          # BAŞKA bir oturumun dökümü var, bizimki yok
session_remember "dokumsuz" "$SID"
GET_SEQ=('{"todos":[{"id":233}]}')
orphan_scan_idle "$API_BASE" "$API_KEY" "$PROJECT_DIR" "dokumsuz"
assert_eq 0 "$(n_lines "$SEND_LOG")" "A2c: dökümü olmayan kimlikle resume denenmedi"
assert_eq 1 "$(n_match "$CURL_LOG" '/todos/233/status')" "A2c: son çare yine işledi"

# ─────────────────────────────────────────────────────────────────────────────
echo
echo "8) (A3) Yetim yok → hiçbir şey yapılmaz, log kirletilmez"
# ─────────────────────────────────────────────────────────────────────────────
reset_mocks
GET_SEQ=('{"todos":[]}')
orphan_scan_idle "$API_BASE" "$API_KEY" "$PROJECT_DIR" "bos-proje"
rc=$?
assert_eq 1 "$rc" "A3: yetim yokken 1 döndü (tur akışı değişmez)"
assert_eq "none" "$ORPHAN_LAST_ACTION" "A3: eylem 'none'"
assert_eq 0 "$(n_lines "$LOG_FILE")" "A3: log'a HİÇBİR satır yazılmadı"
assert_eq 0 "$(n_lines "$SEND_LOG")" "A3: claude çağrılmadı"
assert_eq 1 "$(n_match "$CURL_LOG" 'status=in_progress')" "A3: tek bir kontrol sorgusu"

# API kilitli-boş sözleşmesi (locked alanı gelse de gelmese de aynı sonuç)
reset_mocks
GET_SEQ=('{"todos":[],"locked":true,"reason":"Devam eden görev var"}')
orphan_scan_idle "$API_BASE" "$API_KEY" "$PROJECT_DIR" "bos-locked"
assert_eq 0 "$(n_lines "$LOG_FILE")" "A3b: boş+locked yanıtında da sessiz"

# ─────────────────────────────────────────────────────────────────────────────
echo
echo "9) (A4) Tarama API'si hata veriyor → fail-soft"
# ─────────────────────────────────────────────────────────────────────────────
reset_mocks
GET_RC=7
orphan_scan_idle "$API_BASE" "$API_KEY" "$PROJECT_DIR" "agsiz"
rc=$?
GET_RC=0
assert_eq 1 "$rc" "A4: ağ yokken 1 döndü (akış bozulmaz)"
assert_eq "error" "$ORPHAN_LAST_ACTION" "A4: eylem 'error'"
assert_eq 0 "$(n_lines "$SEND_LOG")" "A4: claude çağrılmadı"
assert_eq 0 "$(n_match "$CURL_LOG" '/todos/')" "A4: hiçbir todo ucuna POST yok"
assert_grep "⚠️ [agsiz] Yetim kontrolü yapılamadı" "$LOG_FILE" "A4: fail-soft log satırı"

reset_mocks
GET_SEQ=('bu json degil <html>502</html>')
orphan_scan_idle "$API_BASE" "$API_KEY" "$PROJECT_DIR" "bozuk"
rc=$?
assert_eq 1 "$rc" "A4b: bozuk gövdede 1 döndü"
assert_eq "error" "$ORPHAN_LAST_ACTION" "A4b: eylem 'error'"

# Bayat/hatalı durumda kayıt SİLİNMEZ (sonraki tur yeniden deneyebilsin)
reset_mocks
make_transcript "$SID"
session_remember "kalici" "$SID"
GET_RC=7
orphan_scan_idle "$API_BASE" "$API_KEY" "$PROJECT_DIR" "kalici"
GET_RC=0
if [ -f "$(session_file 'kalici')" ]; then
    ok "A4c: API hatasında kimlik kaydı KORUNDU (sonraki tur deneyebilir)"
else
    ko "A4c: API hatasında kimlik kaydı silindi"
fi

# ─────────────────────────────────────────────────────────────────────────────
echo
echo "10) (A5) ORPHAN_MAX_RESUME sınırı tur-başı yolda da geçerli"
# ─────────────────────────────────────────────────────────────────────────────
reset_mocks
make_transcript "$SID"
session_remember "inatci" "$SID"
GET_SEQ=('{"todos":[{"id":240}]}')        # HEP yetim döner
orphan_scan_idle "$API_BASE" "$API_KEY" "$PROJECT_DIR" "inatci"
rc=$?
assert_eq 0 "$rc" "A5: en az bir oturum koştuğu için 0 döndü"
assert_eq 2 "$(n_lines "$SEND_LOG")" "A5: EN FAZLA 2 resume (sonsuz döngü yok)"
assert_eq 3 "$(n_match "$CURL_LOG" 'status=in_progress')" "A5: 3 kontrol (ilk + her resume sonrası)"
assert_eq 1 "$(n_match "$CURL_LOG" '/todos/240/decision')" "A5: hak bitince insana devredildi"
assert_grep "(deneme 2/2)" "$LOG_FILE" "A5: ikinci deneme log'da"
assert_no_grep "(deneme 3/2)" "$LOG_FILE" "A5: üçüncü deneme YOK"
assert_eq "$SID" "$(json_field "$(post_body '/todos/240/decision')" session_id)" \
    "A5: decision gövdesi diskteki oturum kimliğini taşıyor"

# ─────────────────────────────────────────────────────────────────────────────
echo
echo "11) (A6) check_project dikişi — kilitli projede tur başı tarama"
# ─────────────────────────────────────────────────────────────────────────────
PROMPT="ROL {project_name} {api_base} {session_id}"

# A6a: proje kilitli (open boş+locked, onay kuyruğu boş) + yetim + diskte kimlik
reset_mocks
make_transcript "$SID"
session_remember "kilitli-proje" "$SID"
OPEN_JSON='{"todos":[],"locked":true,"reason":"Devam eden görev var"}'
GET_SEQ=('{"todos":[{"id":230}]}' '{"todos":[]}')
check_project "kilitli-proje" "$API_KEY" "$API_BASE" "pencere" "$PROJECT_DIR" "True" "claude" ""
rc=$?
assert_eq 0 "$rc" "A6a: check_project 0 döndü (iş yapıldı → round-robin ilerler)"
assert_eq 1 "$(n_lines "$SEND_LOG")" "A6a: yetim işi sürdüren TEK oturum koştu"
assert_eq "$SID" "$(send_fld 1 2)" "A6a: diskteki kimlikle sürdürüldü"
assert_grep "🧟 [kilitli-proje] Yetim iş #230" "$LOG_FILE" "A6a: yetim log satırı"
assert_no_grep "Açık todo yok" "$LOG_FILE" "A6a: yanıltıcı 'Açık todo yok' satırı yazılmadı"

# A6b: gerçekten iş yok → eski davranış birebir korunur
reset_mocks
OPEN_JSON='{"todos":[]}'
GET_SEQ=('{"todos":[]}')
check_project "bos-proje" "$API_KEY" "$API_BASE" "pencere" "$PROJECT_DIR" "True" "claude" ""
rc=$?
assert_eq 1 "$rc" "A6b: iş yokken check_project 1 döndü (round-robin sırası değişmez)"
assert_grep "✅ [bos-proje] Açık todo yok" "$LOG_FILE" "A6b: eski log satırı aynen duruyor"
assert_no_grep "🧟" "$LOG_FILE" "A6b: yetim satırı yok"
assert_eq 0 "$(n_lines "$SEND_LOG")" "A6b: claude çağrılmadı"

# A6c: tarama hata verse bile tur akışı değişmez
reset_mocks
OPEN_JSON='{"todos":[]}'
GET_RC=7
check_project "agsiz-proje" "$API_KEY" "$API_BASE" "pencere" "$PROJECT_DIR" "True" "claude" ""
rc=$?
GET_RC=0
assert_eq 1 "$rc" "A6c: tarama hatasında check_project yine 1 döndü"
assert_grep "✅ [agsiz-proje] Açık todo yok" "$LOG_FILE" "A6c: normal akış log'u korundu"

# A6d: son çare uygulandıysa (oturum koşmadı) 1 döner ama yanıltıcı satır yazılmaz
reset_mocks
OPEN_JSON='{"todos":[],"locked":true}'
GET_SEQ=('{"todos":[{"id":241}]}')
check_project "devredilen" "$API_KEY" "$API_BASE" "pencere" "$PROJECT_DIR" "True" "claude" ""
rc=$?
assert_eq 1 "$rc" "A6d: yalnız API düzeltmesi yapıldıysa 1 döndü"
assert_eq 1 "$(n_match "$CURL_LOG" '/todos/241/status')" "A6d: kilit açıldı"
assert_no_grep "Açık todo yok" "$LOG_FILE" "A6d: yanıltıcı satır yazılmadı"

# A6e: Antigravity motorunda tur-başı tarama YOK (oturum kimliği kavramı yok)
reset_mocks
OPEN_JSON='{"todos":[]}'
GET_SEQ=('{"todos":[{"id":242}]}')
check_project "ag-proje" "$API_KEY" "$API_BASE" "pencere" "$PROJECT_DIR" "True" "antigravity" "" >/dev/null 2>&1
assert_eq 0 "$(n_match "$CURL_LOG" 'status=in_progress')" "A6e: antigravity dalında yetim sorgusu yok"

# A6f: onay bekleyen talep varsa tur-başı tarama devreye GİRMEZ (oturum zaten açılır)
reset_mocks
OPEN_JSON='{"todos":[]}'
PENDING_JSON='{"todos":[{"id":250,"pending_approval":1}]}'
GET_SEQ=('{"todos":[]}')
check_project "onay-proje" "$API_KEY" "$API_BASE" "pencere" "$PROJECT_DIR" "True" "claude" ""
assert_eq 1 "$(n_lines "$SEND_LOG")" "A6f: onay akışı için normal oturum açıldı"
assert_grep "Onay bekleyen talep var" "$LOG_FILE" "A6f: onay akışı log'u"

# ─────────────────────────────────────────────────────────────────────────────
echo
echo "12) (B1) Kimlik KULLANILMADAN ÖNCE diske yazılıyor"
# ─────────────────────────────────────────────────────────────────────────────
# B1a: yeni oturum dalı
reset_mocks
PROMPT="ROL {project_name} {session_id}"
OPEN_JSON='{"todos":[{"id":300,"title":"iş","status":"open"}]}'
GET_SEQ=('{"todos":[]}')
check_project "yeni-tur" "$API_KEY" "$API_BASE" "pencere" "$PROJECT_DIR" "True" "claude" ""
rc=$?
assert_eq 0 "$rc" "B1a: check_project 0 döndü"
new_sid="$(send_fld 1 3)"
if [ -n "$new_sid" ]; then ok "B1a: yeni oturum kimliği üretildi"; else ko "B1a: kimlik üretilmedi"; fi
assert_eq "$new_sid" "$(cat "$TMP_DIR/disk-at-send-1.txt" 2>/dev/null)" \
    "B1a: kimlik claude ÇAĞRILMADAN ÖNCE diskteydi (kesintiye dayanıklı)"
assert_grep "$new_sid" "$TMP_DIR/send-msg-1.txt" "B1a: kimlik prompt'a da gömüldü"

# B1b: aynı turda iş bitince kayıt silinir
if [ -z "$(ls -1 "$SESSION_STATE_DIR" 2>/dev/null)" ]; then
    ok "B1b: tur normal bitince (iş in_progress değil) kayıt silindi"
else
    ko "B1b: kayıt silinmedi: $(ls -1 "$SESSION_STATE_DIR" 2>/dev/null)"
fi

# B1c-1: tur yarım kaldı VE devir de düştü (todo hâlâ in_progress) → kayıt DURUR
reset_mocks
OPEN_JSON='{"todos":[{"id":301}]}'
GET_SEQ=('{"todos":[{"id":301}]}')     # hep yetim → kurtarma da çözemez
POST_CODE_DECISION=500
POST_CODE_COMMENT=500
POST_CODE_STATUS=500
check_project "yarim-tur" "$API_KEY" "$API_BASE" "pencere" "$PROJECT_DIR" "True" "claude" ""
if [ -f "$(session_file 'yarim-tur')" ]; then
    ok "B1c-1: iş in_progress kaldıysa kimlik kaydı DURUYOR (sonraki tur döner)"
else
    ko "B1c-1: kimlik kaydı silindi — sonraki tur resume edemez"
fi
assert_eq "$(send_fld 1 3)" "$(sid_on_disk 'yarim-tur')" "B1c-1: saklanan kimlik bu turun oturumu"
assert_eq "301" "$(session_ids 'yarim-tur')" "B1c-1: kayıt asılı todo'ya BAĞLANDI (S1)"

# B1c-2: devir TUTTU (iş decision'a gitti) → iş artık bu oturumun değil, kayıt silinir
reset_mocks
OPEN_JSON='{"todos":[{"id":302}]}'
GET_SEQ=('{"todos":[{"id":302}]}')
check_project "devri-tutan" "$API_KEY" "$API_BASE" "pencere" "$PROJECT_DIR" "True" "claude" ""
assert_eq 1 "$(n_match "$CURL_LOG" '/todos/302/decision')" "B1c-2: iş insana devredildi"
if [ -f "$(session_file 'devri-tutan')" ]; then
    ko "B1c-2: devir tuttuğu hâlde kayıt duruyor (bayat kimlik birikir)"
else
    ok "B1c-2: devir tutunca kayıt silindi"
fi

# B1d: karar (decision) dalı da kimliği saklıyor
reset_mocks
DECISION_JSON="{\"todos\":[{\"id\":201,\"title\":\"Karar\",\"decision_session_id\":\"$SID\",\"decision_answer\":\"Evet\"}]}"
GET_SEQ=('{"todos":[{"id":201}]}')
check_project "karar-tur" "$API_KEY" "$API_BASE" "pencere" "$PROJECT_DIR" "True" "claude" ""
assert_eq "$SID" "$(cat "$TMP_DIR/disk-at-send-1.txt" 2>/dev/null)" \
    "B1d: karar dalında sürdürülen oturum claude'dan ÖNCE diske yazıldı"

# B1e: karar dalında resume düşerse üretilen YENİ kimlik de saklanır
reset_mocks
DECISION_JSON="{\"todos\":[{\"id\":202,\"title\":\"T\",\"decision_session_id\":\"$SID\",\"decision_answer\":\"Evet\"}]}"
GET_SEQ=('{"todos":[{"id":202}]}')
send_to_claude() {
    local n
    n=$(grep -c '' "$SEND_LOG" 2>/dev/null)
    n=$((n + 1))
    printf '%s' "${1:-}" > "$TMP_DIR/send-msg-$n.txt"
    cat "$SESSION_STATE_DIR"/*.sid 2>/dev/null | tr -d '\n' > "$TMP_DIR/disk-at-send-$n.txt"
    printf '%s%s%s%s%s\n' "${2:-}" "$SEP" "${3:-}" "$SEP" "${4:-}" >> "$SEND_LOG"
    if [ "$n" -eq 1 ]; then return 1; fi
    return 0
}
check_project "karar-fallback" "$API_KEY" "$API_BASE" "pencere" "$PROJECT_DIR" "True" "claude" ""
retry_sid="$(send_fld 2 3)"
if [ -n "$retry_sid" ]; then ok "B1e: yeni oturum kimliği üretildi"; else ko "B1e: kimlik yok"; fi
assert_eq "$SID" "$(cat "$TMP_DIR/disk-at-send-2.txt" 2>/dev/null)" \
    "B1e: yeni oturum GEÇERLİ kaydın üstüne YAZMADI (S1 sahiplik koruması)"
send_to_claude() {
    local n
    n=$(grep -c '' "$SEND_LOG" 2>/dev/null)
    n=$((n + 1))
    printf '%s' "${1:-}" > "$TMP_DIR/send-msg-$n.txt"
    cat "$SESSION_STATE_DIR"/*.sid 2>/dev/null | tr -d '\n' > "$TMP_DIR/disk-at-send-$n.txt"
    printf '%s%s%s%s%s\n' "${2:-}" "$SEP" "${3:-}" "$SEP" "${4:-}" >> "$SEND_LOG"
    return "${SEND_RC:-0}"
}

# B1f: antigravity motorunda kimlik yazılmaz
reset_mocks
PROMPT="ROL"
OPEN_JSON='{"todos":[{"id":400}]}'
check_project "ag-tur" "$API_KEY" "$API_BASE" "pencere" "$PROJECT_DIR" "True" "antigravity" "" >/dev/null 2>&1
if [ -f "$(session_file 'ag-tur')" ]; then
    ko "B1f: antigravity projesinde oturum kimliği yazıldı"
else
    ok "B1f: antigravity projesinde kimlik yazılmadı"
fi

# ─────────────────────────────────────────────────────────────────────────────
echo
echo "13) (B2/S2) GERÇEK OLAY: kesintide tarama düşer → SONRAKİ tur devralır"
# ---------------------------------------------------------------------------
# 28.08.2026 12:06'da yaşananın birebir kopyası: claude exit 1 ile öldü VE
# in_progress sorgusu da internetsizlikten düştü ("Yetim kontrolü yapılamadı").
# Eski kodda bu noktadan sonra kurtarma BİR DAHA hiç çağrılmadı (5,5 saat).
reset_mocks
PROMPT="ROL {session_id}"
OPEN_JSON='{"todos":[{"id":230,"title":"asili is"}]}'
SEND_RC=1                                  # claude: ENOTFOUND → exit 1
GET_RC=7                                   # in_progress sorgusu da düşüyor
check_project "kesinti" "$API_KEY" "$API_BASE" "pencere" "$PROJECT_DIR" "True" "claude" ""
tur1_rc=$?
tur1_sid="$(send_fld 1 3)"
SEND_RC=0
GET_RC=0
assert_eq 1 "$tur1_rc" "S2: 1. tur hatayla bitti (check_project 1)"
assert_grep "⚠️ [kesinti] Yetim kontrolü yapılamadı" "$LOG_FILE" "S2: kesintide fail-soft log satırı"
if [ -n "$tur1_sid" ]; then ok "S2: 1. tur bir oturum kimliğiyle başladı"; else ko "S2: kimlik yok"; fi
assert_eq "$tur1_sid" "$(sid_on_disk 'kesinti')" "S2: kesintiden sonra kimlik DİSKTE kaldı"
# Döküm henüz yokken kimlik KULLANILMAZ: claude oturumu hiç oluşmadan öldüyse
# --resume zaten "No conversation found" verirdi → son çare yolu doğru davranış.
session_load "kesinti" >/dev/null 2>&1
assert_eq 1 $? "S2: oturum dökümü oluşmadan kimlik kullanılabilir sayılmıyor"

# 2. tur (yeni süreç, internet geri geldi): proje kilitli, açık iş YOK.
# Eski kod burada "Açık todo yok" deyip geçerdi — kilitlenmenin ta kendisi.
make_transcript "$tur1_sid"
: > "$CURL_LOG"; : > "$SEND_LOG"; : > "$LOG_FILE"
OPEN_JSON='{"todos":[],"locked":true,"reason":"Devam eden görev var"}'
GET_SEQ=('{"todos":[{"id":230}]}' '{"todos":[]}')
check_project "kesinti" "$API_KEY" "$API_BASE" "pencere" "$PROJECT_DIR" "True" "claude" ""
rc=$?
assert_eq 0 "$rc" "S2: 2. tur işi DEVRALDI (check_project 0)"
assert_eq "$tur1_sid" "$(send_fld 1 2)" "S2: 2. tur 1. TURUN oturumunu --resume etti (context korundu)"
assert_grep "🧟 [kesinti] Yetim iş #230" "$LOG_FILE" "S2: kurtarma log satırı"
assert_eq 0 "$(n_match "$CURL_LOG" '/todos/230/status')" "S2: iş sıfırdan başlatılmadı (open'a çekilmedi)"
assert_no_grep "Açık todo yok" "$LOG_FILE" "S2: yanıltıcı 'Açık todo yok' satırı yok"

# 3. tur: iş bitti → kayıt temizlendi, akış normale döndü
: > "$CURL_LOG"; : > "$SEND_LOG"; : > "$LOG_FILE"
GET_SEQ=('{"todos":[]}')
OPEN_JSON='{"todos":[]}'
check_project "kesinti" "$API_KEY" "$API_BASE" "pencere" "$PROJECT_DIR" "True" "claude" ""
assert_eq 1 $? "S2: 3. turda iş yok → 1 döndü"
if [ -f "$(session_file 'kesinti')" ]; then
    ko "S2: iş bitince kayıt silinmedi"
else
    ok "S2: iş bitince kayıt silindi"
fi

# S2b: tarama HER TUR yeniden denenir (tek seferlik değil) — kilitlenmenin kırıldığı yer
reset_mocks
OPEN_JSON='{"todos":[],"locked":true}'
GET_RC=7
check_project "inatci-kesinti" "$API_KEY" "$API_BASE" "pencere" "$PROJECT_DIR" "True" "claude" ""
GET_RC=0
tur_a=$(n_match "$CURL_LOG" 'status=in_progress')
check_project "inatci-kesinti" "$API_KEY" "$API_BASE" "pencere" "$PROJECT_DIR" "True" "claude" ""
tur_b=$(n_match "$CURL_LOG" 'status=in_progress')
assert_eq 1 "$tur_a" "S2b: 1. turda tarama denendi (ve düştü)"
if [ "$tur_b" -gt "$tur_a" ]; then
    ok "S2b: 2. tur taramayı YENİDEN denedi (fail-soft tek seferlik değil)"
else
    ko "S2b: 2. turda tarama denenmedi — kilitlenme sürer"
fi

# ---------------------------------------------------------------------------
echo
echo "14) (S1) SAHİPLİK — yanlış oturuma resume ENGELLENİYOR"
# ---------------------------------------------------------------------------
# Kayıt proje bazlı, iş todo bazlı. Proje kilitliyken (asılı #230 varken) onay
# kuyruğu/karar dalı YENİ bir oturum açabilir. Kayıt koşulsuz ezilseydi tur-başı
# tarama #230'u BAŞKA bir işin oturumuyla sürdürürdü (yanlış context).
assert_eq 0 "$(orphan_ids_intersect "230 231" "231"; echo $?)" "orphan_ids_intersect: ortak eleman var"
assert_eq 1 "$(orphan_ids_intersect "230" "231"; echo $?)" "orphan_ids_intersect: ortak eleman yok"
assert_eq 1 "$(orphan_ids_intersect "" "231"; echo $?)" "orphan_ids_intersect: boş sol küme"
assert_eq 1 "$(orphan_ids_intersect "230" ""; echo $?)" "orphan_ids_intersect: boş sağ küme"

reset_mocks
make_transcript "$SID"
make_transcript "$SID2"

# S1a: kayıt #230'a BAĞLI, çağıran BAŞKA bir oturum (onay akışı) → SAHİP kazanır
session_bind "sahiplik" "$SID" "230"
assert_eq "$SID" "$(orphan_resolve_sid 'sahiplik' "$SID2" '230')" \
    "S1a: bağlı kayıt, bu turun oturumunu YENER (yanlış context'e resume yok)"

# S1b: kayıt BAŞKA todo'ya bağlı → kayıt kullanılmaz
assert_eq "$SID2" "$(orphan_resolve_sid 'sahiplik' "$SID2" '999')" \
    "S1b: başka işe bağlı kayıt atlanır, çağıranın kimliği kullanılır"
assert_eq "" "$(orphan_resolve_sid 'sahiplik' '' '999')" \
    "S1b2: başka işe bağlı kayıt + çağıran yok → kimlik YOK (son çare yolu)"

# S1c: BAĞSIZ kayıt → çağıran varsa çağıran, yoksa kayıt (tur başı tarama)
session_clear "sahiplik"
session_remember "sahiplik" "$SID"
assert_eq "$SID2" "$(orphan_resolve_sid 'sahiplik' "$SID2" '230')" \
    "S1c: bağsız kayıt varken çağıranın kimliği önceliklidir"
assert_eq "$SID" "$(orphan_resolve_sid 'sahiplik' '' '230')" \
    "S1c2: çağıran yokken bağsız kayıt kullanılır (tur başı tarama)"
session_clear "sahiplik"
assert_eq "$SID2" "$(orphan_resolve_sid 'sahiplik' "$SID2" '230')" "S1c3: kayıt yoksa çağıran"
assert_eq "" "$(orphan_resolve_sid 'sahiplik' '' '230')" "S1c4: ne kayıt ne çağıran → boş"

# S1d) UÇTAN UCA: proje kilitli (#230 asılı, sahibi sid-A), onay kuyruğunda talep
#      var → YENİ oturum (sid-B) açılır. Kayıt EZİLMEMELİ ve tur sonu kurtarma
#      #230'u sid-A ile sürdürmeli.
reset_mocks
make_transcript "$SID"
session_bind "onay-kilitli" "$SID" "230"       # sid-A, #230'un sahibi
PROMPT="ROL {session_id}"
OPEN_JSON='{"todos":[]}'
PENDING_JSON='{"todos":[{"id":900,"pending_approval":1}]}'
GET_SEQ=('{"todos":[{"id":230}]}' '{"todos":[]}')
check_project "onay-kilitli" "$API_KEY" "$API_BASE" "pencere" "$PROJECT_DIR" "True" "claude" ""
onay_sid="$(send_fld 1 3)"
if [ -n "$onay_sid" ] && [ "$onay_sid" != "$SID" ]; then
    ok "S1d: onay akışı YENİ bir oturum açtı (sid-B)"
else
    ko "S1d: yeni oturum açılmadı ('$onay_sid')"
fi
assert_eq "$SID" "$(send_fld 2 2)" \
    "S1d: yetim #230 SAHİBİYLE (sid-A) sürdürüldü — bu turun oturumuyla DEĞİL"
assert_no_grep "$onay_sid" "$TMP_DIR/send-msg-2.txt" "S1d: kurtarma mesajı yeni oturuma gitmedi"

# S1e) Kayıt BAŞKA bir todo'ya bağlıyken yetim çıkarsa: resume YOK, kilit açılır
reset_mocks
make_transcript "$SID"
session_bind "yanlis-sahip" "$SID" "231"       # kayıt #231'in
OPEN_JSON='{"todos":[],"locked":true}'
GET_SEQ=('{"todos":[{"id":230}]}')             # ama asılı olan #230
check_project "yanlis-sahip" "$API_KEY" "$API_BASE" "pencere" "$PROJECT_DIR" "True" "claude" ""
assert_eq 0 "$(n_lines "$SEND_LOG")" "S1e: eşleşmeyen kayıtla resume DENENMEDİ"
assert_eq 1 "$(n_match "$CURL_LOG" '/todos/230/status')" "S1e: kilit açıldı (statü open)"
assert_grep "oturum kimliği yok/geçersiz" "$LOG_FILE" "S1e: gerekçe log'da"

# ---------------------------------------------------------------------------
echo
echo "15) (S3) KİLİT — PID geri dönüşümü sonsuz sessiz ölüme yol açmıyor"
# ---------------------------------------------------------------------------
assert_eq 1 "$(lock_owner_alive ""; echo $?)" "S3: boş PID → bayat"
assert_eq 1 "$(lock_owner_alive "abc"; echo $?)" "S3: sayısal olmayan PID → bayat"
assert_eq 1 "$(lock_owner_alive "0"; echo $?)" "S3: PID 0 → bayat"
assert_eq 1 "$(lock_owner_alive "-9"; echo $?)" "S3: negatif PID → bayat"
assert_eq 1 "$(lock_owner_alive "99999999"; echo $?)" "S3: var olmayan PID → bayat"

# PID GERİ DÖNÜŞÜMÜ: canlı ama ALAKASIZ süreç → kilit bayat sayılır
sleep 30 &
YABANCI_PID=$!
assert_eq 1 "$(lock_owner_alive "$YABANCI_PID"; echo $?)" \
    "S3: canlı ama alakasız süreç (geri dönüştürülmüş PID) → bayat, kilit devralınır"
kill "$YABANCI_PID" 2>/dev/null
wait "$YABANCI_PID" 2>/dev/null

# GERÇEK runner turu → kilit CANLI sayılır (çift koşum olmaz)
mkdir -p "$TMP_DIR/sahte"
printf '#!/bin/bash\nsleep 30\n' > "$TMP_DIR/sahte/mac.sh"
chmod +x "$TMP_DIR/sahte/mac.sh"
"$TMP_DIR/sahte/mac.sh" &
RUNNER_PID=$!
sleep 0.3
assert_eq 0 "$(lock_owner_alive "$RUNNER_PID"; echo $?)" \
    "S3: gerçekten mac.sh olan süreç → kilit CANLI (eşzamanlı koşum engellenir)"
kill "$RUNNER_PID" 2>/dev/null
wait "$RUNNER_PID" 2>/dev/null

# Kilit yaşı
LOCK_PROBE="$TMP_DIR/lock-probe"
: > "$LOCK_PROBE"
age_now="$(lock_age_seconds "$LOCK_PROBE")"
if [ -n "$age_now" ] && [ "$age_now" -lt 5 ]; then
    ok "S3: taze kilit yaşı ölçüldü (${age_now}sn)"
else
    ko "S3: taze kilit yaşı beklenmedik: '$age_now'"
fi
age_file "$LOCK_PROBE" 30000
age_old="$(lock_age_seconds "$LOCK_PROBE")"
if [ -n "$age_old" ] && [ "$age_old" -gt "$LOCK_STALE_WARN_SECONDS" ]; then
    ok "S3: eski kilit uyarı eşiğini aşıyor (${age_old}sn > ${LOCK_STALE_WARN_SECONDS}sn)"
else
    ko "S3: eski kilit yaşı beklenmedik: '$age_old'"
fi
lock_age_seconds "$TMP_DIR/hic-yok" >/dev/null 2>&1
assert_eq 1 $? "S3: olmayan kilit dosyasında 1 döner"

if grep -q 'if lock_owner_alive "$LOCK_PID"; then' "$MAC_SH"; then
    ok "S3: ana akış kilit kontrolünde lock_owner_alive kullanıyor"
else
    ko "S3: ana akış hâlâ ham kill -0 kullanıyor"
fi
if grep -q 'kill -0 "$LOCK_PID"' "$MAC_SH"; then
    ko "S3: ham kill -0 kontrolü ana akışta duruyor"
else
    ok "S3: ham kill -0 kontrolü ana akıştan kaldırıldı"
fi

# ---------------------------------------------------------------------------
echo
echo "16) (S4) Oturum dökümü DOĞRU kimlik dizininde aranıyor"
# ---------------------------------------------------------------------------
# Runner ~/.claude-runner ile koşar, ana oturum ~/.claude ile. Döküm kontrolü
# YANLIŞ dizine bakarsa her geçerli oturumu "bayat" sayıp resume'u sessizce
# iptal ederdi.
# 1.4.0: arama CLAUDE_CFG_DIR'den başlar, sonra kimlik havuzunun dizinlerine bakar (~/.claude'a hiç bakmaz).
if grep -q 'local dirs=("$CLAUDE_CFG_DIR")' "$MAC_SH" && ! grep -q '"$HOME/.claude/projects"' "$MAC_SH"; then
    ok "S4: döküm kontrolü CLAUDE_CFG_DIR altında arıyor"
else
    ko "S4: döküm kontrolü CLAUDE_CFG_DIR kullanmıyor"
fi
if grep -q 'CLAUDE_CONFIG_DIR="$CLAUDE_CFG_DIR"' "$MAC_SH"; then
    ok "S4: claude AYNI dizinle çalıştırılıyor (tek kaynak)"
else
    ko "S4: claude farklı bir kimlik dizini kullanıyor"
fi
# 1.5.0: üçüncü çağrı araçsız istem turu (prompt_run_claude, env -i ile); o da seçilen runner kimliğiyle koşar
assert_eq 3 "$(grep -c 'CLAUDE_CONFIG_DIR="\$CLAUDE_CFG_DIR"' "$MAC_SH")" \
    "S4: bütün claude çağrıları (send_to_claude'un iki dalı + istem turu) runner kimliğiyle koşuyor"
if grep -q 'CLAUDE_CFG_DIR="${ACR_CLAW_CLAUDE_CONFIG_DIR:-$HOME/.claude-runner}"' "$MAC_SH"; then
    ok "S4: varsayılan kimlik dizini ~/.claude-runner (~/.claude DEĞİL)"
else
    ko "S4: varsayılan kimlik dizini beklenmedik"
fi

# Canlı duman testi: gerçek runner dizininde bir oturum dökümü bulunabiliyor mu?
GERCEK_CFG="$HOME/.claude-runner"
GERCEK_SID="$(ls -1 "$GERCEK_CFG"/projects/*/*.jsonl 2>/dev/null | head -1 | xargs -I{} basename {} .jsonl 2>/dev/null)"
if [ -n "$GERCEK_SID" ]; then
    ESKI_CFG="$CLAUDE_CFG_DIR"
    CLAUDE_CFG_DIR="$GERCEK_CFG"
    session_transcript_exists "$GERCEK_SID"
    assert_eq 0 $? "S4: gerçek runner dizinindeki oturum dökümü bulundu (${GERCEK_SID:0:8}…)"
    session_transcript_exists "00000000-0000-0000-0000-000000000000"
    assert_eq 1 $? "S4: gerçek dizinde olmayan oturum bulunmuyor"
    CLAUDE_CFG_DIR="$ESKI_CFG"
else
    skip "S4 canlı duman testi (gerçek runner dizininde oturum dökümü yok)"
fi

# ---------------------------------------------------------------------------
echo
echo "17) Statik regresyon + izolasyon"
# ─────────────────────────────────────────────────────────────────────────────
cnt() { local n; n="$(grep -cF -- "$1" "$MAC_SH" 2>/dev/null)"; printf '%s' "${n:-0}"; }
assert_eq 1 "$(cnt 'orphan_scan_idle "$api_base" "$api_key" "$project_dir" "$name"')" \
    "check_project'te tur-başı tarama dikişi TEK"
assert_eq 1 "$(cnt 'SESSION_TTL_SECONDS="${ACR_CLAW_SESSION_TTL:-86400}"')" \
    "TTL tek yerde tanımlı"
assert_eq 0 "$(cnt 'session_save ')" "eski session_save API'si tamamen kaldirildi"
if grep -q 'session_remember "\$name" "\$session_id"' "$MAC_SH"; then
    ok "yeni oturum kimliği check_project'te saklanıyor"
else
    ko "yeni oturum kimliği saklanmıyor"
fi

if [ "$SESSION_STATE_DIR" = "$REAL_SESSION_DIR" ]; then
    ko "SESSION_STATE_DIR hâlâ gerçek dizini gösteriyor ($REAL_SESSION_DIR)"
else
    ok "SESSION_STATE_DIR kum havuzuna yönlendirildi (gerçek: $REAL_SESSION_DIR)"
fi
assert_eq "$REAL_SESSION_LIST_BEFORE" "$(ls -1 "$REAL_SESSION_DIR" 2>/dev/null | sort)" \
    "gerçek oturum dizininin içeriği DEĞİŞMEDİ"

: > "$LOG_FILE"
logmsg "izolasyon-kanit-$$"
assert_grep "izolasyon-kanit-$$" "$LOG_FILE" "logmsg kum havuzu log'una yazdı"
if [ -e "$REAL_LOG" ] && grep -qF -- "izolasyon-kanit-$$" "$REAL_LOG" 2>/dev/null; then
    ko "logmsg GERÇEK log'a yazdı!"
else
    ok "logmsg gerçek log'a yazmadı"
fi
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
