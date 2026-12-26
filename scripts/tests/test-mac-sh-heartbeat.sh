#!/bin/bash
# =============================================================================
# ACR-Claw — scripts/mac.sh NABIZ (heartbeat) testleri
#
# Kapsam: heartbeat_machine_name / heartbeat_pick_endpoint / send_heartbeat /
#         heartbeat_tick + ana akıştaki dikişin YERİ (proje döngüsünden ÖNCE).
#
# Yöntem: mac.sh source edilir (source-guard sayesinde ana akış koşmaz),
#         `curl` ve `hostname` KABUK FONKSİYONU olarak gölgelenir (bash
#         fonksiyonu PATH'ten önce çözülür) → ağa çıkılmaz, gerçek log/kilit
#         dosyalarına DOKUNULMAZ.
#
# Kullanım:  bash scripts/tests/test-mac-sh-heartbeat.sh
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

echo "=== mac.sh — nabız (heartbeat) testleri ==="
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

for fn in heartbeat_machine_name heartbeat_pick_endpoint send_heartbeat heartbeat_tick \
          heartbeat_busy_tick compute_pairs; do
    if declare -f "$fn" >/dev/null 2>&1; then
        ok "$fn fonksiyonu yüklendi"
    else
        ko "$fn fonksiyonu yüklenmedi"
    fi
done

# Kum havuzu — gerçek log ve gerçek kilit dosyasına DOKUNULMAZ
TMP_DIR="$(mktemp -d "${TMPDIR:-/tmp}/acr-claw-heartbeat-test.XXXXXX")"
trap 'rm -rf "$TMP_DIR"' EXIT

REAL_LOG="$HOME/scripts/acr-claw.log"
REAL_LOCK_PATH="$LOCK_FILE"
fingerprint() { # <yol> → "yok" ya da "<mtime> <boyut>"
    if [ -e "$1" ]; then
        if stat --version >/dev/null 2>&1; then stat -c '%Y %s' "$1"; else stat -f '%m %z' "$1"; fi 2>/dev/null
    else
        printf 'yok'
    fi
}
REAL_LOG_FP_BEFORE="$(fingerprint "$REAL_LOG")"
REAL_LOCK_FP_BEFORE="$(fingerprint "$REAL_LOCK_PATH")"

LOG_FILE="$TMP_DIR/acr-claw.log"   # logmsg hedefi (global) — kum havuzu
: > "$LOG_FILE"

SEP=$'\037'
CURL_LOG="$TMP_DIR/curl-cagrilari.txt"
CURL_STDIN="$TMP_DIR/curl-stdin.txt"
CURL_BODY="$TMP_DIR/curl-govde.txt"
CURL_HTTP_CODE="200"
CURL_EXIT_CODE=0
CURL_CODE_SEQ=""     # boşlukla ayrılmış kod dizisi (yedek deneme senaryoları)

# curl gölgesi: argümanları kaydeder, gövdeyi ayıklar, istenen HTTP kodunu basar.
# CURL_CODE_SEQ doluysa her çağrıda sıradaki kodu döndürür (1., 2. deneme…).
#
# DİKKAT: send_heartbeat curl'ü `code=$(curl …)` ile çağırır → mock ALT KABUKTA
# koşar; kabuk değişkeni sayaç ana kabuğa dönmez. Bu yüzden çağrı sırası
# DOSYADAN (CURL_LOG satır sayısı) okunur.
curl() {
    local args=("$@")
    printf '%s\n' "${args[*]}" >> "$CURL_LOG"
    # 1.5.0: anahtar başlığı argv'de değil, standart girişten yapılandırmada gelir (claw_curl, `-K -`)
    if [ "${args[0]:-}" = "-K" ] && [ "${args[1]:-}" = "-" ]; then
        cat >> "$CURL_STDIN"
    fi

    local i
    for ((i = 0; i < ${#args[@]}; i++)); do
        if [ "${args[$i]}" = "--data-binary" ]; then
            printf '%s' "${args[$((i + 1))]}" > "$CURL_BODY"
        fi
    done

    if [ "$CURL_EXIT_CODE" -ne 0 ]; then
        return "$CURL_EXIT_CODE"
    fi

    if [ -n "$CURL_CODE_SEQ" ]; then
        local seq=($CURL_CODE_SEQ)
        local idx=$(( $(grep -c . "$CURL_LOG" 2>/dev/null || echo 1) - 1 ))
        [ "$idx" -lt 0 ] && idx=0
        if [ "$idx" -lt "${#seq[@]}" ]; then
            printf '%s' "${seq[$idx]}"
        else
            printf '%s' "${seq[$((${#seq[@]} - 1))]}"
        fi
        return 0
    fi

    printf '%s' "$CURL_HTTP_CODE"
    return 0
}

# Kum havuzunu her senaryo öncesi sıfırlar
curl_reset() {
    : > "$CURL_LOG"; : > "$CURL_BODY"; : > "$CURL_STDIN"
    CURL_CODE_SEQ=""
    CURL_HTTP_CODE="200"
    CURL_EXIT_CODE=0
}

curl_cagri_sayisi() { grep -c . "$CURL_LOG" 2>/dev/null || printf '0'; }

hostname() { printf '%s' "${FAKE_HOSTNAME:-test-mac.local}"; }

API_BASE="https://ornek.invalid/api/dev"
API_KEY="gizli-anahtar-KAYDEDILMEZ"

# ─────────────────────────────────────────────────────────────────────────────
echo
echo "2) Makine adı"
# ─────────────────────────────────────────────────────────────────────────────
# Makine adı = yapılandırmadaki takma ad ("machine"); bilgisayarın gerçek adı
# (hostname) HİÇBİR durumda gönderilmez (kişisel veri — 23.09.2026).
CONFIG_FILE="$TMP_DIR/ad-testi.json"
FAKE_HOSTNAME="gizli-bilgisayar-adi.local"

printf '{"machine": "ofis-mac", "apis": []}' > "$CONFIG_FILE"
assert_eq "ofis-mac" "$(heartbeat_machine_name)" "yapılandırmadaki takma ad makine adı olur"

printf '{"apis": []}' > "$CONFIG_FILE"
assert_eq "runner" "$(heartbeat_machine_name)" "takma ad yoksa 'runner' (hostname DEĞİL)"

printf '{"machine": "", "apis": []}' > "$CONFIG_FILE"
assert_eq "runner" "$(heartbeat_machine_name)" "boş takma ad → 'runner'"

printf 'bozuk json' > "$CONFIG_FILE"
assert_eq "runner" "$(heartbeat_machine_name)" "okunamayan yapılandırma → 'runner'"

rm -f "$CONFIG_FILE"
assert_eq "runner" "$(heartbeat_machine_name)" "yapılandırma yok → 'runner'"

printf '{"machine": "%s"}' "$(printf 'u%.0s' {1..150})" > "$CONFIG_FILE"
uzun_ad="$(heartbeat_machine_name)"
assert_eq 100 "${#uzun_ad}" "150 karakterlik takma ad 100'e kırpılır (API sınırı)"

printf '{"machine": "ofis-mac"}' > "$CONFIG_FILE"
case "$(heartbeat_machine_name)" in
    *gizli-bilgisayar-adi*) ko "hostname makine adına sızdı" ;;
    *) ok "hostname makine adına sızmıyor" ;;
esac

# ─────────────────────────────────────────────────────────────────────────────
echo
echo "3) Uç seçimi (heartbeat_pick_endpoint)"
# ─────────────────────────────────────────────────────────────────────────────
pairs_satiri() { # <idx> <base> <name> <key> <enabled>
    printf '%s\x1f%s\x1f%s\x1f%s\x1f%s\x1f%s\x1f%s\x1f%s\x1f%s' \
        "$1" "$2" "$3" "$4" "pencere" "/tmp/proje" "$5" "claude" ""
}

PAIRS_OK="$(pairs_satiri 0 "$API_BASE" "ProjeA" "$API_KEY" True)"
secim="$(printf '%s\n' "$PAIRS_OK" | heartbeat_pick_endpoint)"
assert_eq "${API_BASE}${SEP}${API_KEY}" "$secim" "tek aktif proje seçilir (base + key)"

PAIRS_DISABLED="$(pairs_satiri 0 "$API_BASE" "Kapali" "kapali-anahtar" False)
$(pairs_satiri 1 "https://ikinci.invalid/api/dev" "ProjeB" "ikinci-anahtar" True)"
secim="$(printf '%s\n' "$PAIRS_DISABLED" | heartbeat_pick_endpoint)"
assert_eq "https://ikinci.invalid/api/dev${SEP}ikinci-anahtar" "$secim" "devre dışı proje atlanır, sonraki aktif seçilir"

PAIRS_EKSIK="$(pairs_satiri 0 "$API_BASE" "AnahtarsizProje" "" True)
$(pairs_satiri 1 "" "Basesiz" "anahtar" True)
$(pairs_satiri 2 "https://ucuncu.invalid/api/dev" "ProjeC" "ucuncu-anahtar" True)"
secim="$(printf '%s\n' "$PAIRS_EKSIK" | heartbeat_pick_endpoint)"
assert_eq "https://ucuncu.invalid/api/dev${SEP}ucuncu-anahtar" "$secim" "api_key/api_base eksik satırlar atlanır"

printf '%s\n' "$(pairs_satiri 0 "$API_BASE" "Kapali" "anahtar" False)" | heartbeat_pick_endpoint >/dev/null 2>&1
assert_eq 1 "$?" "hiç uygun proje yoksa 1 döner"

printf '' | heartbeat_pick_endpoint >/dev/null 2>&1
assert_eq 1 "$?" "boş liste → 1 döner"

# skip argümanı — yedek deneme sıradaki AKTİF projeyi ister
PAIRS_IKI="$(pairs_satiri 0 "$API_BASE" "ProjeA" "$API_KEY" True)
$(pairs_satiri 1 "https://yedek.invalid/api/dev" "ProjeB" "yedek-anahtar" True)"
secim="$(printf '%s\n' "$PAIRS_IKI" | heartbeat_pick_endpoint 1)"
assert_eq "https://yedek.invalid/api/dev${SEP}yedek-anahtar" "$secim" "skip=1 → ikinci aktif proje seçilir"

secim="$(printf '%s\n' "$PAIRS_IKI" | heartbeat_pick_endpoint 0)"
assert_eq "${API_BASE}${SEP}${API_KEY}" "$secim" "skip=0 → ilk aktif proje (varsayılan davranış korunur)"

printf '%s\n' "$PAIRS_IKI" | heartbeat_pick_endpoint 2 >/dev/null 2>&1
assert_eq 1 "$?" "skip aday sayısını aşarsa 1 döner"

# Devre dışı proje ADAY SAYILMAZ: skip=1 onu atlamaz, sonraki AKTİF projeyi verir
PAIRS_KAPALI_ARADA="$(pairs_satiri 0 "$API_BASE" "ProjeA" "$API_KEY" True)
$(pairs_satiri 1 "https://kapali.invalid/api/dev" "Kapali" "kapali-anahtar" False)
$(pairs_satiri 2 "https://ucuncu.invalid/api/dev" "ProjeC" "ucuncu-anahtar" True)"
secim="$(printf '%s\n' "$PAIRS_KAPALI_ARADA" | heartbeat_pick_endpoint 1)"
assert_eq "https://ucuncu.invalid/api/dev${SEP}ucuncu-anahtar" "$secim" "skip sayarken devre dışı proje aday sayılmaz"

# ─────────────────────────────────────────────────────────────────────────────
echo
echo "4) İstek biçimi (send_heartbeat)"
# ─────────────────────────────────────────────────────────────────────────────
curl_reset
send_heartbeat "$API_BASE" "$API_KEY"
assert_eq 0 "$?" "HTTP 200 → 0 döner"

assert_grep "$API_BASE/heartbeat" "$CURL_LOG" "istek /heartbeat ucuna gider"
assert_grep "header = \"X-API-Key: $API_KEY\"" "$CURL_STDIN" "X-API-Key başlığı gönderilir (standart girişten, -K -)"
assert_no_grep "$API_KEY" "$CURL_LOG" "anahtar curl argümanlarında YOK (süreç listesinde görünmez)"
assert_grep "Content-Type: application/json" "$CURL_LOG" "JSON içerik tipi gönderilir"
assert_grep "-m 5" "$CURL_LOG" "zaman aşımı 5 sn (turu kilitlemez)"
assert_grep "-X POST" "$CURL_LOG" "POST kullanılır"

# Gövde: takma ad + işletim sistemi; bilgisayarın gerçek adı YOK
if python3 -c "
import json
d = json.load(open('$CURL_BODY'))
raise SystemExit(0 if d.get('machine') == 'ofis-mac' and d.get('os_type') == 'mac' else 1)
" 2>/dev/null; then
    ok "gövde {machine: <takma ad>, os_type: mac}"
else
    ko "gövde beklenen alanları taşımıyor: $(cat "$CURL_BODY")"
fi
if grep -q "gizli-bilgisayar-adi" "$CURL_BODY"; then
    ko "hostname nabız gövdesine sızdı"
else
    ok "hostname nabız gövdesinde yok"
fi

assert_eq "mac" "${HEARTBEAT_OS_TYPE:-}" "HEARTBEAT_OS_TYPE = mac (bu betik Mac içindir)"

# Tırnak/ters bölü içeren takma ad JSON'u BOZMAMALI (python ile kodlanıyor)
: > "$CURL_BODY"
python3 -c 'import json,sys; json.dump({"machine": sys.argv[1]}, open(sys.argv[2], "w"))' 'ay"dın\mac' "$CONFIG_FILE"
send_heartbeat "$API_BASE" "$API_KEY" >/dev/null 2>&1
if python3 -c "
import json,sys
d = json.load(open('$CURL_BODY'))
raise SystemExit(0 if d.get('machine') == 'ay\"dın\\\\mac' and d.get('os_type') == 'mac' else 1)
" 2>/dev/null; then
    ok "tırnak/ters bölü içeren makine adı geçerli JSON üretir"
else
    ko "özel karakterli makine adı JSON gövdesini bozdu"
fi
printf '{"machine": "ofis-mac"}' > "$CONFIG_FILE"

CURL_HTTP_CODE="500"; CURL_EXIT_CODE=0
send_heartbeat "$API_BASE" "$API_KEY" >/dev/null 2>&1
assert_eq 1 "$?" "HTTP 500 → 1 döner"

CURL_HTTP_CODE="401"; CURL_EXIT_CODE=0
send_heartbeat "$API_BASE" "$API_KEY" >/dev/null 2>&1
assert_eq 1 "$?" "HTTP 401 (yanlış anahtar) → 1 döner"

CURL_HTTP_CODE="000"; CURL_EXIT_CODE=7
send_heartbeat "$API_BASE" "$API_KEY" >/dev/null 2>&1
assert_eq 1 "$?" "curl hatası (ağ yok) → 1 döner"

# ─────────────────────────────────────────────────────────────────────────────
echo
echo "5) Tur adımı (heartbeat_tick) — turu ASLA durdurmaz"
# ─────────────────────────────────────────────────────────────────────────────
: > "$LOG_FILE"; : > "$CURL_LOG"
CURL_HTTP_CODE="200"; CURL_EXIT_CODE=0
heartbeat_tick "$PAIRS_OK"
assert_eq 0 "$?" "başarılı nabız → 0"
assert_grep "💓" "$LOG_FILE" "başarı log satırı (💓) yazılır"

: > "$LOG_FILE"
CURL_HTTP_CODE="500"; CURL_EXIT_CODE=0
heartbeat_tick "$PAIRS_OK"
assert_eq 0 "$?" "sunucu hatası → yine 0 (tur devam eder)"
assert_grep "⚠️ nabız gitmedi" "$LOG_FILE" "başarısızlık log satırı yazılır"

: > "$LOG_FILE"
CURL_HTTP_CODE="000"; CURL_EXIT_CODE=7
heartbeat_tick "$PAIRS_OK"
assert_eq 0 "$?" "ağ hatası → yine 0"

: > "$LOG_FILE"; : > "$CURL_LOG"
heartbeat_tick ""
assert_eq 0 "$?" "boş PAIRS → 0"
assert_grep "uygun proje yok" "$LOG_FILE" "boş listede açıklayıcı log"
if [ -s "$CURL_LOG" ]; then
    ko "uygun proje yokken yine de istek atıldı"
else
    ok "uygun proje yokken hiç istek atılmaz"
fi

: > "$LOG_FILE"; : > "$CURL_LOG"
CURL_HTTP_CODE="200"; CURL_EXIT_CODE=0
heartbeat_tick "$(pairs_satiri 0 "$API_BASE" "Kapali" "anahtar" False)"
assert_eq 0 "$?" "yalnız devre dışı proje varsa → 0"
if [ -s "$CURL_LOG" ]; then
    ko "devre dışı projeyle nabız atıldı"
else
    ok "devre dışı projeyle nabız ATILMAZ"
fi

# Gizlilik: API anahtarı log'a düşmemeli
: > "$LOG_FILE"
curl_reset
heartbeat_tick "$PAIRS_OK"
assert_no_grep "$API_KEY" "$LOG_FILE" "API anahtarı log'a YAZILMAZ"

# ─────────────────────────────────────────────────────────────────────────────
echo
echo "5b) Yedek deneme — ilk uç düşerse sıradaki aktif proje"
# ─────────────────────────────────────────────────────────────────────────────
assert_eq 2 "${HEARTBEAT_MAX_ATTEMPTS:-}" "HEARTBEAT_MAX_ATTEMPTS = 2 (en fazla iki deneme)"

: > "$LOG_FILE"; curl_reset
CURL_CODE_SEQ="500 200"
heartbeat_tick "$PAIRS_IKI"
assert_eq 0 "$?" "ilk uç düşse de 0 döner"
assert_grep "💓" "$LOG_FILE" "yedek proje ile nabız BAŞARILI"
assert_eq 2 "$(curl_cagri_sayisi)" "tam iki istek atıldı (ilk düştü, yedek tuttu)"
assert_grep "https://yedek.invalid/api/dev/heartbeat" "$CURL_LOG" "ikinci istek YEDEK projeye gitti"

: > "$LOG_FILE"; curl_reset
CURL_CODE_SEQ="500 500"
heartbeat_tick "$PAIRS_IKI"
assert_eq 0 "$?" "iki uç da düşse turu durdurmaz"
assert_grep "2 deneme" "$LOG_FILE" "log kaç deneme yapıldığını söyler"
assert_eq 2 "$(curl_cagri_sayisi)" "üst sınır aşılmaz (3. deneme YOK)"

: > "$LOG_FILE"; curl_reset
CURL_HTTP_CODE="500"
heartbeat_tick "$PAIRS_OK"
assert_eq 1 "$(curl_cagri_sayisi)" "yedek aday yoksa tek istekle durulur"

# İlk uç başarılıysa yedeğe HİÇ gidilmez
: > "$LOG_FILE"; curl_reset
CURL_CODE_SEQ="200 500"
heartbeat_tick "$PAIRS_IKI"
assert_eq 1 "$(curl_cagri_sayisi)" "ilk uç tutunca ikinci istek atılmaz"
assert_grep "💓" "$LOG_FILE" "başarı log satırı"

# Ağ tamamen yoksa (curl hata kodu) iki deneme yapılır ama tur yine sürer
: > "$LOG_FILE"; curl_reset
CURL_EXIT_CODE=7
heartbeat_tick "$PAIRS_IKI"
assert_eq 0 "$?" "ağ yokken de 0"
assert_eq 2 "$(curl_cagri_sayisi)" "ağ hatasında da en fazla iki deneme"
curl_reset

# ─────────────────────────────────────────────────────────────────────────────
echo
echo "5c) Meşgul yolda nabız (compute_pairs + heartbeat_busy_tick)"
# ─────────────────────────────────────────────────────────────────────────────
# GERÇEK config dosyasına DOKUNULMAZ — kum havuzuna yönlendirilir.
REAL_CONFIG="$CONFIG_FILE"
REAL_CONFIG_FP_BEFORE="$(fingerprint "$REAL_CONFIG")"
CONFIG_FILE="$TMP_DIR/acr-claw-projects.json"

config_yaz() { printf '%s' "$1" > "$CONFIG_FILE"; }

config_yaz '{"prompt":"p","apis":[{"api_base":"https://ornek.invalid/api/dev","projects":[{"name":"ProjeA","api_key":"anahtarA","enabled":true}]}]}'
satir="$(compute_pairs)"
compute_rc=$?
assert_eq 0 "$compute_rc" "geçerli config → 0 döner"
# awk -F'\x1f' BSD awk'ta çözülmez → ayraç gerçek karakter olarak verilir
assert_eq 10 "$(printf '%s' "$satir" | awk -F"$SEP" '{print NF}')" "PAIRS satırı 10 alanlı (1.5.0: kip alanı en sonda)"
assert_eq "code" "$(printf '%s' "$satir" | cut -d$'\x1f' -f10)" "kip alanı yoksa proje kod projesidir (code)"
assert_eq "https://ornek.invalid/api/dev" "$(printf '%s' "$satir" | cut -d$'\x1f' -f2)" "api_base alanı doğru"
assert_eq "anahtarA" "$(printf '%s' "$satir" | cut -d$'\x1f' -f4)" "api_key alanı doğru"

# compute_pairs çıktısı heartbeat_pick_endpoint'in beklediği biçimde olmalı
secim="$(printf '%s\n' "$satir" | heartbeat_pick_endpoint)"
assert_eq "https://ornek.invalid/api/dev${SEP}anahtarA" "$secim" "compute_pairs çıktısı uç seçimiyle uyumlu"

config_yaz '{bozuk json'
compute_pairs >/dev/null 2>&1
assert_eq 1 "$?" "bozuk config → 1 döner"

config_yaz '{"prompt":"p","apis":[]}'
bos="$(compute_pairs 2>/dev/null)"
assert_eq 0 "$?" "projesiz config → 0 döner (parse hatası değil)"
assert_eq "" "$bos" "projesiz config → boş liste"

# ── heartbeat_busy_tick: kilitli daldan çağrılır, HİÇBİR koşulda hata vermez ──
config_yaz '{"prompt":"p","apis":[{"api_base":"https://ornek.invalid/api/dev","projects":[{"name":"ProjeA","api_key":"anahtarA","enabled":true}]}]}'
: > "$LOG_FILE"; curl_reset
heartbeat_busy_tick
assert_eq 0 "$?" "meşgul yolda nabız → 0"
assert_grep "💓" "$LOG_FILE" "tur sürerken de nabız atılır (yanlış 'sessiz' alarmı önlenir)"
assert_eq 1 "$(curl_cagri_sayisi)" "tek istek atılır"

: > "$LOG_FILE"; curl_reset
CURL_HTTP_CODE="500"
heartbeat_busy_tick
assert_eq 0 "$?" "sunucu hatasında da 0 (kilitli yol exit 0 sözleşmesi)"

: > "$LOG_FILE"; curl_reset
CURL_EXIT_CODE=7
heartbeat_busy_tick
assert_eq 0 "$?" "ağ yokken de 0"
curl_reset

config_yaz '{bozuk json'
: > "$LOG_FILE"; curl_reset
heartbeat_busy_tick
assert_eq 0 "$?" "bozuk config → yine 0 (kilitli yol hata ÜRETMEZ)"
if [ -s "$CURL_LOG" ]; then
    ko "bozuk config'te yine de istek atıldı"
else
    ok "bozuk config → hiç istek atılmaz"
fi
if [ -s "$LOG_FILE" ]; then
    ko "bozuk config'te SESSİZ çıkılmalıydı, log yazıldı: $(cat "$LOG_FILE")"
else
    ok "bozuk config → sessiz çıkış (log kirletilmez)"
fi

rm -f "$CONFIG_FILE"
: > "$LOG_FILE"; curl_reset
heartbeat_busy_tick
assert_eq 0 "$?" "config dosyası yoksa → 0"
if [ -s "$LOG_FILE" ]; then
    ko "config yokken log yazıldı"
else
    ok "config yoksa → sessiz çıkış"
fi

config_yaz '{"prompt":"p","apis":[]}'
: > "$LOG_FILE"; curl_reset
heartbeat_busy_tick
assert_eq 0 "$?" "projesiz config → 0"
if [ -s "$CURL_LOG" ]; then
    ko "projesiz config'te istek atıldı"
else
    ok "projesiz config → istek atılmaz"
fi

CONFIG_FILE="$REAL_CONFIG"
assert_eq "$REAL_CONFIG_FP_BEFORE" "$(fingerprint "$REAL_CONFIG")" "gerçek config dosyası değişmedi"

# ─────────────────────────────────────────────────────────────────────────────
echo
echo "6) Ana akış dikişi (statik)"
# ─────────────────────────────────────────────────────────────────────────────
tick_line=$(grep -n '^heartbeat_tick "\$PAIRS"' "$MAC_SH" | head -1 | cut -d: -f1)
loop_line=$(grep -n '^while IFS=\$.\\x1f. read -r -u 3 FLAT_IDX' "$MAC_SH" | head -1 | cut -d: -f1)
guard_line=$(grep -n 'BASH_SOURCE\[0\]}" == "\$0" \]\] || return 0' "$MAC_SH" | head -1 | cut -d: -f1)

if [ -n "$tick_line" ]; then
    ok "ana akışta heartbeat_tick çağrısı var"
else
    ko "ana akışta heartbeat_tick çağrısı YOK"
fi

if [ -n "$tick_line" ] && [ -n "$loop_line" ] && [ "$tick_line" -lt "$loop_line" ]; then
    ok "nabız proje döngüsünden ÖNCE atılır (satır $tick_line < $loop_line)"
else
    ko "nabız çağrısı proje döngüsünden önce değil (tick: ${tick_line:-yok}, döngü: ${loop_line:-yok})"
fi

if [ -n "$tick_line" ] && [ -n "$guard_line" ] && [ "$tick_line" -gt "$guard_line" ]; then
    ok "çağrı source-guard'ın ALTINDA (source edilince nabız atılmaz)"
else
    ko "çağrı source-guard'ın üstünde — test/source sırasında ağa çıkar"
fi

# Fonksiyon TANIMLARI guard'ın üstünde olmalı (test source edip çağırabilsin)
for fn_def in 'heartbeat_tick' 'heartbeat_busy_tick' 'compute_pairs'; do
    def_line=$(grep -n "^${fn_def}() {" "$MAC_SH" | head -1 | cut -d: -f1)
    if [ -n "$def_line" ] && [ -n "$guard_line" ] && [ "$def_line" -lt "$guard_line" ]; then
        ok "$fn_def tanımı source-guard'ın ÜSTÜNDE"
    else
        ko "$fn_def tanımı guard'ın altında — testten çağrılamaz"
    fi
done

# ── Kilitli-çıkış dalı: "meşgulüm ama yaşıyorum" dikişi ──────────────────────
lock_if_line=$(grep -n '^if \[ -f "\$LOCK_FILE" \]; then' "$MAC_SH" | head -1 | cut -d: -f1)
busy_line=$(grep -n '^        heartbeat_busy_tick || true' "$MAC_SH" | head -1 | cut -d: -f1)
busy_exit_line=$(awk -v s="${busy_line:-0}" 'NR > s && /^        exit 0$/ {print NR; exit}' "$MAC_SH")

if [ -n "$busy_line" ]; then
    ok "kilitli-çıkış dalında heartbeat_busy_tick çağrısı var"
else
    ko "kilitli-çıkış dalında nabız YOK — uzun turlarda yanlış 'Runner sessiz' alarmı üretir"
fi

if [ -n "$busy_line" ] && [ -n "$lock_if_line" ] && [ "$busy_line" -gt "$lock_if_line" ]; then
    ok "çağrı kilit bloğunun İÇİNDE"
else
    ko "çağrı kilit bloğunun içinde değil (kilit: ${lock_if_line:-yok}, çağrı: ${busy_line:-yok})"
fi

if [ -n "$busy_line" ] && [ -n "$busy_exit_line" ] && [ "$busy_line" -lt "$busy_exit_line" ]; then
    ok "nabız 'exit 0'dan ÖNCE atılır (satır $busy_line < $busy_exit_line)"
else
    ko "nabız çağrısı exit 0'dan sonra — hiç çalışmaz"
fi

# Kilit semantiği korunmalı: kilitli dal hâlâ 'exit 0' ile biter
if [ -n "$busy_exit_line" ]; then
    ok "kilitli dal hâlâ exit 0 ile biter (kilit semantiği DEĞİŞMEDİ)"
else
    ko "kilitli dalın 'exit 0' çıkışı bulunamadı"
fi

# Ana akış PAIRS'i artık ORTAK fonksiyondan alır (kod iki yerde kopyalanmasın)
if grep -q '^PAIRS=\$(compute_pairs "\$LAST_IDX")' "$MAC_SH"; then
    ok "ana akış PAIRS'i compute_pairs'ten alır"
else
    ko "ana akış hâlâ satır içi python bloğu kullanıyor (kopya mantık)"
fi

if grep -q '⛔ Config parse edilemedi' "$MAC_SH"; then
    ok "config parse hatasında ana akışın log+exit davranışı korundu"
else
    ko "config parse hatası mesajı kayboldu"
fi

# ─────────────────────────────────────────────────────────────────────────────
echo
echo "7) Yan etki yok (gerçek runner dosyaları)"
# ─────────────────────────────────────────────────────────────────────────────
assert_eq "$REAL_LOG_FP_BEFORE" "$(fingerprint "$REAL_LOG")" "gerçek acr-claw.log değişmedi"
assert_eq "$REAL_LOCK_FP_BEFORE" "$(fingerprint "$REAL_LOCK_PATH")" "gerçek kilit dosyası değişmedi"

# ─────────────────────────────────────────────────────────────────────────────
echo
echo "──────────────────────────────────────────"
printf 'Sonuç: \033[32m%d geçti\033[0m, \033[31m%d kaldı\033[0m\n' "$PASS" "$FAIL"
[ "$FAIL" -eq 0 ] || exit 1
exit 0
