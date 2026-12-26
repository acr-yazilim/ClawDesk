#!/bin/bash
# =============================================================================
# ACR-Claw — scripts/mac.sh PARALEL ÇALIŞMA (runner 1.4.0) testleri
#
# Kapsam: lock_key, dir_lock_acquire/release/busy, real_pid, with_state_lock, pick_engine (ENGINE_START),
#         engine_for_session, max_workers, pairs_line, worker_alive, worker_run (klasör kilidi), supervisor_run.
#
# Yöntem: mac.sh source edilir (ana akış koşmaz). Ağ, claude ve gerçek ~/scripts dosyaları kullanılmaz:
#         check_project, heartbeat_tick, spawn_worker kabuk fonksiyonu olarak gölgelenir.
#
# Kullanım:  bash scripts/tests/test-mac-sh-paralel.sh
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
assert_not_contains() { case "$2" in *"$1"*) ko "$3 — '$1' VAR" ;; *) ok "$3" ;; esac; }

echo "=== mac.sh — paralel çalışma testleri ==="
if syn=$(bash -n "$MAC_SH" 2>&1); then ok "bash -n temiz"; else ko "bash -n: $syn"; fi

export ACR_CLAW_CLAUDE_RESOLVER=""
TMP="$(mktemp -d "${TMPDIR:-/tmp}/acr-claw-paralel-test.XXXXXX")"
# Gerçek ~/scripts durum dosyalarına dokunulmaz: mac.sh'ı yeniden source eden alt betikler de bu yolları alır.
export ACR_CLAW_RUNNER_ID_FILE="$TMP/runner-id" ACR_CLAW_SESSION_DIR="$TMP/oturumlar" ACR_CLAW_RR_STATE="$TMP/rr-ana"
export ACR_CLAW_ENGINE_STATE="$TMP/engine-state" ACR_CLAW_LOCK_ROOT="$TMP/locks" ACR_CLAW_ENGINES_FILE="$TMP/engines-yok.json"
export ACR_CLAW_LOCK_FILE="$TMP/genel.lock"
# shellcheck source=/dev/null
source "$MAC_SH"
set +eu

HOLDERS=()
cleanup() {
    local p
    for p in ${HOLDERS[@]+"${HOLDERS[@]}"}; do kill "$p" 2>/dev/null; done
    rm -rf "$TMP"
}
trap cleanup EXIT
export TMPDIR="$TMP"
LOG_FILE="$TMP/acr-claw.log"; : > "$LOG_FILE"
LOCK_ROOT="$TMP/locks"
ENGINE_STATE_FILE="$TMP/engine-state"
CONFIG_FILE="$TMP/config.json"
# Gerçek ~/scripts durum dosyalarına dokunulmaz (Astra, 05.11.2026)
RR_STATE_FILE="$TMP/rr-ana"
SESSION_STATE_DIR="$TMP/oturumlar"
RUNNER_ID_FILE="$TMP/runner-id"

assert_eq "1.5.0" "$RUNNER_VERSION" "runner sürümü 1.5.0"
for fn in lock_key dir_lock_acquire dir_lock_release dir_lock_busy real_pid with_state_lock engine_for_session \
          max_workers pairs_line worker_alive worker_run spawn_worker supervisor_run log_tag_filter; do
    if declare -f "$fn" >/dev/null; then ok "$fn yüklendi"; else ko "$fn yok"; fi
done

# Kilit sahibi gibi görünen canlı süreç: komut satırında "mac.sh" geçer (lock_owner_alive bunu ister).
holder() {
    bash -c 'exec -a "bash mac.sh --isci 9" sleep 60' &
    HOLDER_PID=$!
    HOLDERS+=("$HOLDER_PID")
    sleep 0.2
}

# ── 1) Kilit anahtarı ────────────────────────────────────────────────────────
echo; echo "1) Kilit anahtarı"
mkdir -p "$TMP/a" "$TMP/b"
ln -s "$TMP/a" "$TMP/a-bag"
k_a=$(lock_key "$TMP/a" "A"); k_link=$(lock_key "$TMP/a-bag" "B"); k_b=$(lock_key "$TMP/b" "A")
assert_eq "$k_a" "$k_link" "aynı klasöre sembolik bağla gelen proje aynı kilidi alır"
[ "$k_a" != "$k_b" ] && ok "farklı klasör farklı kilit" || ko "farklı klasör aynı kilit"
k_n1=$(lock_key "" "Proje X"); k_n2=$(lock_key "/yok/boyle/bir/yer" "Proje X"); k_n3=$(lock_key "" "Proje Y")
assert_eq "$k_n1" "$k_n2" "klasörü olmayan proje adla kilitlenir"
[ "$k_n1" != "$k_n3" ] && ok "farklı ad farklı kilit" || ko "farklı ad aynı kilit"
case "$k_a" in *[!0-9-]*) ko "anahtar yalnız rakam ve tire değil: $k_a" ;; *) ok "anahtar yol içermez (rakam-tire)" ;; esac

# ── 2) Klasör kilidi ─────────────────────────────────────────────────────────
echo; echo "2) Klasör kilidi"
dir_lock_acquire "k1"; assert_eq 0 $? "boş kilit alınır"
real_pid; assert_eq "$REAL_PID" "$(cat "$LOCK_ROOT/k1.lock/pid")" "kilide gerçek PID yazılır"
assert_eq "$$" "$REAL_PID" "ana süreçte gerçek PID = \$\$"
( real_pid; [ "$REAL_PID" != "$$" ] && echo farkli > "$TMP/altpid" )
assert_eq "farkli" "$(cat "$TMP/altpid" 2>/dev/null)" "alt kabukta real_pid alt kabuğun PID'idir"
( dir_lock_release "k1" )
[ -d "$LOCK_ROOT/k1.lock" ] && ok "alt kabuk (miras tuzak) kilidi BIRAKAMAZ" || ko "alt kabuk kilidi bıraktı"
dir_lock_busy "k1" && ko "kendi kilidimiz mac.sh değil → busy sayılmamalı (test süreci)" || ok "sahibi mac.sh olmayan PID busy sayılmaz"
dir_lock_release "k1"
[ -d "$LOCK_ROOT/k1.lock" ] && ko "sahibi kilidi bırakamadı" || ok "sahibi kilidi bırakır"

holder
mkdir -p "$LOCK_ROOT/k2.lock"; printf '%s' "$HOLDER_PID" > "$LOCK_ROOT/k2.lock/pid"
dir_lock_busy "k2"; assert_eq 0 $? "canlı mac.sh sahibi → busy"
dir_lock_acquire "k2"; assert_eq 1 $? "canlı sahibin kilidi alınamaz"
dir_lock_release "k2"
[ -d "$LOCK_ROOT/k2.lock" ] && ok "başkasının kilidi bırakılmaz" || ko "başkasının kilidi silindi"
kill "$HOLDER_PID" 2>/dev/null; wait "$HOLDER_PID" 2>/dev/null
dir_lock_acquire "k2"; assert_eq 0 $? "sahibi ölmüş (bayat) kilit devralınır"
dir_lock_release "k2"
mkdir -p "$LOCK_ROOT/k3.lock"
dir_lock_acquire "k3"; assert_eq 1 $? "PID'i henüz yazılmamış YENİ kilit alınamaz"
touch -t 202601010000 "$LOCK_ROOT/k3.lock"
dir_lock_acquire "k3"; assert_eq 0 $? "PID'siz ve 5 sn'den eski kilit bayattır, devralınır"
dir_lock_release "k3"
# Büyük/küçük harf yalnız harfe duyarsız dosya sisteminde (macOS APFS) AYNI klasördür; Linux ext4'te iki ayrı yoldur.
# Bu yüzden iki yol aynı klasörse aynı kilit, değilse farklı kilit beklenir.
kucuk_a="$(printf '%s' "$TMP/a" | tr '[:upper:]' '[:lower:]')"
k_buyuk=$(lock_key "$TMP/a" "A"); k_kucuk=$(lock_key "$kucuk_a" "A")
if [ "$TMP/a" -ef "$kucuk_a" ]; then
    assert_eq "$k_buyuk" "$k_kucuk" "büyük/küçük harf farkı aynı kilidi verir (harfe duyarsız dosya sistemi)"
else
    [ "$k_buyuk" != "$k_kucuk" ] && ok "harfe duyarlı dosya sisteminde ayrı yollar ayrı kilit alır" || ko "ayrı yollar aynı kilidi aldı"
fi
mkdir -p "$TMP/Örnek"
k_o1=$(lock_key "$TMP/Örnek" "A"); k_o2=$(lock_key "$TMP/örnek" "A")
if [ "$TMP/Örnek" -ef "$TMP/örnek" ]; then
    assert_eq "$k_o1" "$k_o2" "Türkçe harfte de (Ö/ö) aynı klasör aynı kilit"
else
    [ "$k_o1" != "$k_o2" ] && ok "harfe duyarlı dosya sisteminde Ö/ö ayrı kilit" || ko "Ö/ö ayrı yollar aynı kilidi aldı"
fi

# Yarış: 10 süreç aynı anda aynı kilidi ister → en çok biri alır
# Yarışanlar gerçek işçi gibi "mac.sh" adıyla koşar (lock_owner_alive sahibin komutunda mac.sh arar).
cat > "$TMP/yaris.sh" <<YARIS
export ACR_CLAW_CLAUDE_RESOLVER=""
source "$MAC_SH"
set +eu
LOG_FILE="$LOG_FILE"; LOCK_ROOT="$LOCK_ROOT"
if dir_lock_acquire yaris; then echo "\$1" >> "$TMP/kazanan"; sleep 2; dir_lock_release yaris; fi
YARIS
for i in 1 2 3 4 5 6 7 8 9 10; do
    bash -c "exec -a 'bash mac.sh --isci $i' bash '$TMP/yaris.sh' $i" &
done
wait
assert_eq 1 "$(wc -l < "$TMP/kazanan" | tr -d ' ')" "aynı anda 10 istek: kilidi yalnız biri alır"

# Bayat kilit devri yarışı: sahibi ölmüş kilidi 10 süreç aynı anda devralmaya çalışır → yalnız biri girer
: > "$TMP/kazanan"
sh -c 'exit 0' & OLU=$!; wait "$OLU"
mkdir -p "$LOCK_ROOT/yaris.lock"; printf '%s' "$OLU" > "$LOCK_ROOT/yaris.lock/pid"
for i in 1 2 3 4 5 6 7 8 9 10; do
    bash -c "exec -a 'bash mac.sh --isci $i' bash '$TMP/yaris.sh' $i" &
done
wait
assert_eq 1 "$(wc -l < "$TMP/kazanan" | tr -d ' ')" "bayat kilidi aynı anda 10 süreç ister: yalnız biri girer"
[ -d "$LOCK_ROOT/yaris.lock.devral" ] && ko "devral kilidi kalmış" || ok "devral kilidi bırakılır"

# Ölen işçinin claude'u: kilidi devralan önce o oturumu durdurur
kill_session() { echo "$1" >> "$TMP/oldurulen"; }
: > "$TMP/oldurulen"
sh -c 'exit 0' & OLU=$!; wait "$OLU"
mkdir -p "$LOCK_ROOT/olu.lock"; printf '%s' "$OLU" > "$LOCK_ROOT/olu.lock/pid"; printf '%s' "$SID_OLU" > "$LOCK_ROOT/olu.lock/sid"
SID_OLU="22222222-3333-4444-5555-666666666666"; printf '%s' "$SID_OLU" > "$LOCK_ROOT/olu.lock/sid"
dir_lock_acquire "olu"; assert_eq 0 $? "ölü işçinin kilidi devralınır"
assert_eq "" "$(cat "$TMP/oldurulen")" "ölü işçinin oturumunda canlı süreç yoksa durdurma gerekmez"
dir_lock_release "olu"
unset -f kill_session; source "$MAC_SH" 2>/dev/null; set +eu
LOG_FILE="$TMP/acr-claw.log"; LOCK_ROOT="$TMP/locks"

# Kilidi uzak ajan birimi tuttuysa (Linux): o birim sürdükçe runner bayat kilidi devralmaz
SAHTE_BIN="$TMP/sahte-bin"; mkdir -p "$SAHTE_BIN"
cat > "$SAHTE_BIN/systemctl" <<SAHTE
#!/bin/sh
# sahte: show -p ActiveState|ControlGroup --value <birim>; aktif-birimler: "<birim> <durum>" satırları
[ "\$1" = show ] || exit 1
for b; do u="\$b"; done
d=\$(grep -m1 "^\$u " "$TMP/aktif-birimler" 2>/dev/null | cut -d" " -f2)
[ "\$d" = hata ] && exit 1
case "\$3" in ActiveState) echo "\${d:-inactive}" ;; ControlGroup) [ -n "\$d" ] && echo /sahte || echo "" ;; esac
SAHTE
chmod +x "$SAHTE_BIN/systemctl"
sh -c 'exit 0' & OLU2=$!; wait "$OLU2"
mkdir -p "$LOCK_ROOT/ajanli.lock"; printf '%s' "$OLU2" > "$LOCK_ROOT/ajanli.lock/pid"; printf 'acr-claw-ajan@reklam.service' > "$LOCK_ROOT/ajanli.lock/birim"
echo "acr-claw-ajan@reklam.service active" > "$TMP/aktif-birimler"
PATH="$SAHTE_BIN:$PATH" dir_lock_acquire "ajanli"; assert_eq 1 $? "ajan birimi sürerken runner bayat kilidi devralmaz"
echo "acr-claw-ajan@reklam.service deactivating" > "$TMP/aktif-birimler"
PATH="$SAHTE_BIN:$PATH" dir_lock_acquire "ajanli"; assert_eq 1 $? "ajan birimi kapanırken (deactivating) devralmaz"
echo "acr-claw-ajan@reklam.service hata" > "$TMP/aktif-birimler"
PATH="$SAHTE_BIN:$PATH" dir_lock_acquire "ajanli"; assert_eq 1 $? "birim durumu ölçülemezken devralmaz"
[ -d "$LOCK_ROOT/ajanli.lock" ] && ok "ajanın kilidi yerinde kalır" || ko "ajanın kilidi silindi"
: > "$TMP/aktif-birimler"
PATH="$SAHTE_BIN:$PATH" dir_lock_acquire "ajanli"; assert_eq 0 $? "ajan birimi boşalınca runner kilidi devralır"
dir_lock_release "ajanli"

# Gerçek süreçle: ölü işçinin claude'u TERM'e direnirse KILL ile durdurulur, sonra kilit devralınır
SID_INAT="33333333-4444-5555-6666-777777777777"
# "; :" son komutu kabuk dışına iter: Linux'taki bash 5 tek kalan son komutu (sleep) exec eder ve süreç adı
# "sleep 60" olurdu, oturum kimliği komut satırından düşerdi (07.11.2026, geliştirme VM'inde ölçüldü).
bash -c "trap '' TERM; exec -a 'claude --resume $SID_INAT' bash -c 'trap \"\" TERM; sleep 60; :'" &
INAT=$!; HOLDERS+=("$INAT"); sleep 0.3
sh -c 'exit 0' & OLU=$!; wait "$OLU"
mkdir -p "$LOCK_ROOT/inat.lock"; printf '%s' "$OLU" > "$LOCK_ROOT/inat.lock/pid"; printf '%s' "$SID_INAT" > "$LOCK_ROOT/inat.lock/sid"
pgrep -f -- "$SID_INAT" >/dev/null && ok "inatçı sahte claude koşuyor" || ko "sahte claude başlamadı"
dir_lock_acquire "inat"; assert_eq 0 $? "TERM'e direnen oturum KILL ile durdurulur, kilit devralınır"
pgrep -f -- "$SID_INAT" >/dev/null && ko "eski oturum hâlâ canlı" || ok "devralmadan önce eski oturum tamamen kapandı"
dir_lock_release "inat"

# Yenileyici durdururken devral kilidini tutar: bu sırada kilit devredilmez; bitince devredilir
sh -c 'exit 0' & OLU=$!; wait "$OLU"
mkdir -p "$LOCK_ROOT/isaret.lock" "$LOCK_ROOT/isaret.lock.devral"; printf '%s' "$OLU" > "$LOCK_ROOT/isaret.lock/pid"
dir_lock_acquire "isaret"; assert_eq 1 $? "yenileyici durdururken (devral tutuluyor) kilit devredilmez"
rmdir "$LOCK_ROOT/isaret.lock.devral"
dir_lock_acquire "isaret"; assert_eq 0 $? "durdurma bitince kilit devralınır"
dir_lock_release "isaret"
assert_contains 'if ! mkdir "$t" 2>/dev/null; then' "$(awk '/^renew_stop_session\(\) \{/,/^}/' "$MAC_SH")" "yenileyici durdurmayı devral kilidi içinde yapar"
assert_not_contains 'kill_session' "$(awk '/^lease_renew_loop\(\) \{/,/^}/' "$MAC_SH")" "yenileyicinin hiçbir yolu çıplak kill_session kullanmaz"
WORKER_LOCK_KEY="isaret"; mkdir -p "$LOCK_ROOT/isaret.lock.devral"
session_stop_wait() { echo "durdur $1" >> "$TMP/rss"; }
# renew_stop_session TERM'i yok sayar (yalnız yenileyici alt kabuğunda koşar); test de alt kabukta çağırır.
: > "$TMP/rss"; ( renew_stop_session "55555555-6666-7777-8888-999999999999" )
assert_eq "" "$(cat "$TMP/rss")" "devral başkasındayken yenileyici çekilir"
rmdir "$LOCK_ROOT/isaret.lock.devral"; ( renew_stop_session "55555555-6666-7777-8888-999999999999" )
assert_contains "durdur 5555" "$(cat "$TMP/rss")" "devral boşken yenileyici ağacı durdurur"
[ -d "$LOCK_ROOT/isaret.lock.devral" ] && ko "devral kilidi bırakılmadı" || ok "yenileyici devral kilidini bırakır"
unset WORKER_LOCK_KEY; unset -f session_stop_wait; source "$MAC_SH" 2>/dev/null; set +eu
LOG_FILE="$TMP/acr-claw.log"; LOCK_ROOT="$TMP/locks"; ENGINE_STATE_FILE="$TMP/engine-state"; CONFIG_FILE="$TMP/config.json"

# Oturum kimliğini taşımayan, TERM'e direnen alt süreç (derleme gibi) de kapanmadan kilit devredilmez
SID_AGAC="44444444-5555-6666-7777-888888888888"
cat > "$TMP/agac.sh" <<'AGAC'
bash -c 'trap "" TERM; exec -a torun-derleme sleep 60' &
echo $! > "$1"
wait
AGAC
bash -c "exec -a 'claude --resume $SID_AGAC' bash '$TMP/agac.sh' '$TMP/torun'" &
AGAC_PID=$!; HOLDERS+=("$AGAC_PID"); sleep 0.5
TORUN=$(cat "$TMP/torun"); HOLDERS+=("$TORUN")
kill -0 "$TORUN" 2>/dev/null && ok "kimliksiz alt süreç koşuyor" || ko "alt süreç başlamadı"
sh -c 'exit 0' & OLU=$!; wait "$OLU"
mkdir -p "$LOCK_ROOT/agac.lock"; printf '%s' "$OLU" > "$LOCK_ROOT/agac.lock/pid"; printf '%s' "$SID_AGAC" > "$LOCK_ROOT/agac.lock/sid"
dir_lock_acquire "agac"; assert_eq 0 $? "ağaç durdurulunca kilit devralınır"
kill -0 "$TORUN" 2>/dev/null && ko "kimliksiz alt süreç hâlâ canlı" || ok "kimliksiz ve TERM'e direnen alt süreç de kapandı"
dir_lock_release "agac"
LOG_FILE="$TMP/acr-claw.log"; LOCK_ROOT="$TMP/locks"; ENGINE_STATE_FILE="$TMP/engine-state"; CONFIG_FILE="$TMP/config.json"

# ── 3) Kimlik havuzu: kilitli bekleme kaydı ──────────────────────────────────
echo; echo "3) Kimlik havuzu"
: > "$ENGINE_STATE_FILE"
cat > "$TMP/bekleme.sh" <<BEK
export ACR_CLAW_CLAUDE_RESOLVER=""
source "$MAC_SH"
set +eu
LOG_FILE="$LOG_FILE"; LOCK_ROOT="$LOCK_ROOT"; ENGINE_STATE_FILE="$ENGINE_STATE_FILE"
with_state_lock engine_set_cool "claude-\$1" "\$((2000000000 + \$1))" limit ""
BEK
for i in $(seq 1 12); do
    bash -c "exec -a 'bash mac.sh --isci $i' bash '$TMP/bekleme.sh' $i" &
done
wait
assert_eq 12 "$(wc -l < "$ENGINE_STATE_FILE" | tr -d ' ')" "12 işçi aynı anda bekleme yazar: hiçbir kayıt kaybolmaz"
[ -d "$LOCK_ROOT/state.lock" ] && ko "durum kilidi açık kaldı" || ok "durum kilidi bırakıldı"
: > "$ENGINE_STATE_FILE"

POOL_IDS=(claude-1 claude-2 claude-3)
POOL_DIRS=("$TMP/c1" "$TMP/c2" "$TMP/c3")
mkdir -p "$TMP/c1" "$TMP/c2" "$TMP/c3"
engine_account() { printf ''; }
ENGINE_START=0; pick_engine; assert_eq "claude-1" "$ENGINE_ID" "başlangıç 0 → claude-1"
ENGINE_START=1; pick_engine; assert_eq "claude-2" "$ENGINE_ID" "başlangıç 1 → claude-2 (işçiler dağılır)"
ENGINE_START=5; pick_engine; assert_eq "claude-3" "$ENGINE_ID" "başlangıç 5 → 5 mod 3 = claude-3"
engine_set_cool claude-2 "$(( $(date +%s) + 600 ))" limit ""
ENGINE_START=1; pick_engine; assert_eq "claude-3" "$ENGINE_ID" "beklemedeki kimlik atlanır, sıradaki seçilir"
engine_set_cool claude-1 "$(( $(date +%s) + 600 ))" limit ""
engine_set_cool claude-3 "$(( $(date +%s) + 600 ))" limit ""
ENGINE_START=2; pick_engine; assert_eq 1 $? "hepsi beklemede → 1"
assert_eq 1 "$POOL_EXHAUSTED" "POOL_EXHAUSTED işaretlenir"
: > "$ENGINE_STATE_FILE"

# Oturumun kimliği
SID="11111111-2222-3333-4444-555555555555"
mkdir -p "$TMP/c3/projects/-Users-x-proje"; : > "$TMP/c3/projects/-Users-x-proje/$SID.jsonl"
ENGINE_START=0; pick_engine
engine_for_session "$SID"; assert_eq 0 $? "oturum dökümü claude-3'te → bulunur"
assert_eq "claude-3" "$ENGINE_ID" "karar sürdürmesi oturumun kimliğiyle yapılır"
assert_eq "$TMP/c3" "$CLAUDE_CFG_DIR" "CLAUDE_CFG_DIR da o kimliğe geçer"
ENGINE_START=0; pick_engine
engine_set_cool claude-3 "$(( $(date +%s) + 600 ))" limit ""
engine_for_session "$SID"; assert_eq 1 $? "oturumun kimliği beklemede: seçim değişmez (1.3.x davranışı)"
assert_eq "claude-1" "$ENGINE_ID" "seçili kimlik aynen kalır"
[ -e "$TMP/c1/projects/-Users-x-proje/$SID.jsonl" ] && ko "döküm kopyalanmış" || ok "döküm kopyalanmaz"
: > "$ENGINE_STATE_FILE"
# Döküm iki kimlikte varsa en yenisi seçilir
mkdir -p "$TMP/c2/projects/-Users-x-proje"
cp "$TMP/c3/projects/-Users-x-proje/$SID.jsonl" "$TMP/c2/projects/-Users-x-proje/$SID.jsonl"
touch -t 202601010000 "$TMP/c3/projects/-Users-x-proje/$SID.jsonl"
ENGINE_START=0; pick_engine
engine_for_session "$SID"; assert_eq "claude-2" "$ENGINE_ID" "döküm iki kimlikte: en yenisi (claude-2) seçilir"
rm -f "$TMP/c2/projects/-Users-x-proje/$SID.jsonl"; touch "$TMP/c3/projects/-Users-x-proje/$SID.jsonl"
ln -s "$TMP/c3/projects/-Users-x-proje/$SID.jsonl" "$TMP/c2/projects/-Users-x-proje/$SID.jsonl"
ENGINE_START=0; pick_engine
engine_for_session "$SID"; assert_eq "claude-3" "$ENGINE_ID" "sembolik bağ döküm sayılmaz"
rm -f "$TMP/c2/projects/-Users-x-proje/$SID.jsonl"
CLAUDE_CFG_DIR="$TMP/c1"
session_transcript_exists "$SID"; assert_eq 0 $? "döküm denetimi bütün kimliklerde arar (yetim kurtarma)"
session_transcript_exists "99999999-2222-3333-4444-555555555555"; assert_eq 1 $? "hiçbir kimlikte olmayan döküm yok sayılır"
: > "$ENGINE_STATE_FILE"; engine_set_cool claude-3 "$(( $(date +%s) + 600 ))" limit ""
engine_for_session "bozuk;kimlik"; assert_eq 1 $? "geçersiz oturum kimliği reddedilir"
engine_for_session "99999999-2222-3333-4444-555555555555"; assert_eq 1 $? "dökümü olmayan oturum: seçim değişmez"
: > "$ENGINE_STATE_FILE"

# Karar sürdürme: oturumun kimliği açıksa o kimlikle; beklemedeyse 1.3.x davranışı (seçili kimlikle denenir)
lease_claim() {
    CLAIM_KIND=decision; CLAIM_TODO_ID=760; CLAIM_TITLE="Kapı"; CLAIM_KEY="dpa_$(printf 'c%.0s' $(seq 1 48))"
    CLAIM_RENEW=60; CLAIM_LEASE=600; CLAIM_SESSION_ID="$SID"; CLAIM_ANSWER="Tümünü onayla"; CLAIM_ESTIMATE_B64=""
    return 0
}
lease_release() { echo "$3" >> "$TMP/birak"; }
send_to_claude() { echo "gonder $3 $ENGINE_ID" >> "$TMP/gonder"; return 0; }
start_renew_loop() { RENEW_PID=""; }
orphan_recover() { :; }
session_remember() { :; }
compose_prompt_template() { echo t; }
: > "$TMP/birak"; : > "$TMP/gonder"; : > "$ENGINE_STATE_FILE"
engine_set_cool claude-3 "$(( $(date +%s) + 3600 ))" limit ""
ENGINE_START=0; pick_engine
lease_run_project "Kapı" "dpk_x" "https://ornek.invalid" "$TMP/a" ""; rc=$?
assert_eq 0 "$rc" "kimlik beklemede: karar beklemeden sürer"
assert_eq "done" "$(cat "$TMP/birak")" "kira 'done' ile bırakılır (işi sahibine geri göndermez)"
assert_contains "gonder $SID claude-1" "$(cat "$TMP/gonder")" "seçili kimlikle denenir"
: > "$TMP/gonder"; : > "$TMP/birak"; : > "$ENGINE_STATE_FILE"
lease_run_project "Kapı" "dpk_x" "https://ornek.invalid" "$TMP/a" ""
assert_contains "gonder $SID claude-3" "$(cat "$TMP/gonder")" "kimlik açıksa karar oturumun kendi kimliğiyle sürer"
unset -f lease_claim lease_release send_to_claude start_renew_loop orphan_recover session_remember compose_prompt_template
source "$MAC_SH" 2>/dev/null; set +eu
LOG_FILE="$TMP/acr-claw.log"; LOCK_ROOT="$TMP/locks"; ENGINE_STATE_FILE="$TMP/engine-state"; CONFIG_FILE="$TMP/config.json"
RR_STATE_FILE="$TMP/rr-ana"; SESSION_STATE_DIR="$TMP/oturumlar"; RUNNER_ID_FILE="$TMP/runner-id"
engine_account() { printf ''; }
: > "$ENGINE_STATE_FILE"

# ── 4) Tavan ve yardımcılar ──────────────────────────────────────────────────
echo; echo "4) Tavan ve yardımcılar"
printf '{"prompt":"p","apis":[]}' > "$CONFIG_FILE"
unset ACR_CLAW_MAX_WORKERS
assert_eq 0 "$(max_workers)" "ayarda yoksa tavansız (0)"
printf '{"prompt":"p","max_workers":3,"apis":[]}' > "$CONFIG_FILE"; assert_eq 3 "$(max_workers)" "ayardaki tavan okunur"
printf '{"prompt":"p","max_workers":"3; rm -rf /","apis":[]}' > "$CONFIG_FILE"; assert_eq 0 "$(max_workers)" "sayı olmayan tavan → 0"
printf '{"prompt":"p","max_workers":true,"apis":[]}' > "$CONFIG_FILE"; assert_eq 0 "$(max_workers)" "true tavan sayılmaz"
ACR_CLAW_MAX_WORKERS=2 ; assert_eq 2 "$(max_workers)" "ortam değişkeni ayarın önüne geçer"
ACR_CLAW_MAX_WORKERS="x1"; assert_eq 0 "$(max_workers)" "bozuk ortam değişkeni → 0"
unset ACR_CLAW_MAX_WORKERS

PAIRS_T=$'0\x1fbase\x1fA\nx\x1fbase\x1fB'
PAIRS_T=$(printf '0\x1fb\x1fA\x1fk\n1\x1fb\x1fB\x1fk\n12\x1fb\x1fC\x1fk')
assert_contains $'\x1fC\x1f' "$(printf '%s\n' "$PAIRS_T" | pairs_line 12)" "pairs_line sırayla satır bulur (12)"
assert_contains $'\x1fA\x1f' "$(printf '%s\n' "$PAIRS_T" | pairs_line 0)" "pairs_line 0"
printf '%s\n' "$PAIRS_T" | pairs_line 2 >/dev/null; assert_eq 1 $? "olmayan sıra → 1 (1 ile 12 karışmaz)"

sh -c 'exit 0' & ZP=$!
sleep 0.3
worker_alive "$ZP"; assert_eq 1 $? "bitmiş işçi (zombi) ölü sayılır"
sleep 5 & LP=$!; HOLDERS+=("$LP")
worker_alive "$LP"; assert_eq 0 $? "çalışan işçi canlı"
worker_alive "abc"; assert_eq 1 $? "geçersiz PID ölü"

LOG_TAG="Kapı"
assert_eq "[Kapı] satır" "$(printf 'satır\n' | log_tag_filter)" "claude çıktısı proje adıyla etiketlenir"
logmsg "  🤖 Claude CLI çalıştırılıyor"
assert_contains "[Kapı]   🤖 Claude" "$(tail -1 "$LOG_FILE")" "logmsg işçi etiketini ekler"
logmsg "  🔒 [Kapı] İş alındı"
assert_not_contains "[Kapı] [Kapı]" "$(tail -1 "$LOG_FILE")" "ad zaten satırdaysa ikinci kez eklenmez"
LOG_TAG=""
assert_eq "satır" "$(printf 'satır\n' | log_tag_filter)" "etiketsizde çıktı aynen"
LOG_TAG="ad dpa_$(printf 'b%.0s' $(seq 1 48))"
logmsg "deneme"
assert_not_contains "dpa_bbbb" "$(tail -1 "$LOG_FILE")" "proje adındaki anahtar da maskelenir (etiket maskeden önce)"
assert_not_contains "dpa_bbbb" "$(grep -A3 'python3 -u "$formatter" 2>&1' "$MAC_SH" | head -1 | grep -o 'log_tag_filter | mask_filter')dpa_" "akış: önce etiket, sonra maske"
assert_contains 'log_tag_filter | mask_filter' "$(cat "$MAC_SH")" "claude çıktısında etiket maskeden önce"
LOG_TAG=""

# ── 5) İşçi: klasör kilidi ve tek proje ──────────────────────────────────────
echo; echo "5) İşçi"
mkdir -p "$TMP/ortak" "$TMP/tek"
python3 - "$CONFIG_FILE" "$TMP" <<'PYEOF'
import json, sys
cfg, tmp = sys.argv[1], sys.argv[2]
json.dump({"prompt": "p", "apis": [{"api_base": "https://ornek.invalid/api/dev", "projects": [
    {"name": "Bir", "api_key": "dpk_1", "project_dir": tmp + "/ortak", "engine": "claude"},
    {"name": "Iki", "api_key": "dpk_2", "project_dir": tmp + "/ortak", "engine": "claude"},
    {"name": "Uc", "api_key": "dpk_3", "project_dir": tmp + "/tek", "engine": "claude"},
    {"name": "Kapali", "api_key": "dpk_4", "project_dir": tmp + "/tek", "engine": "claude", "enabled": False},
    {"name": "AG", "api_key": "dpk_5", "project_dir": tmp + "/b", "engine": "antigravity"}]}]}, open(cfg, "w"))
PYEOF
load_pool() { POOL_IDS=(claude-1); POOL_DIRS=("$TMP/c1"); }
check_project() { echo "$1|$7|$ENGINE_ID" >> "$TMP/checked"; sleep "${CHECK_SLEEP:-0}"; return 0; }
: > "$TMP/checked"
( worker_run 2 ); assert_eq 0 $? "işçi projeyi işler"
assert_eq "Uc|claude|claude-1" "$(cat "$TMP/checked")" "işçi doğru projeyi doğru kimlikle işler"
ls "$LOCK_ROOT"/*.lock >/dev/null 2>&1 && [ -n "$(find "$LOCK_ROOT" -name '*.lock' -newer "$TMP/checked" 2>/dev/null | grep -v state)" ] \
    && ko "işçi bitince kilit kalmış" || ok "işçi çıkınca klasör kilidi bırakılır"
( worker_run 99 ); assert_eq 1 $? "olmayan sıra → işçi çıkar"

# Aynı klasörde iki işçi: ikincisi bekletilmez, atlar. İşçiler gerçek "mac.sh" süreci gibi görünmeli
# (lock_owner_alive): exec -a ile ayrı bash süreçleri olarak koşulur.
: > "$TMP/checked"
cat > "$TMP/isci.sh" <<EOF
export ACR_CLAW_CLAUDE_RESOLVER=""
source "$MAC_SH"
set +eu
LOG_FILE="$LOG_FILE"; LOCK_ROOT="$LOCK_ROOT"; CONFIG_FILE="$CONFIG_FILE"; ENGINE_STATE_FILE="$ENGINE_STATE_FILE"
load_pool() { POOL_IDS=(claude-1); POOL_DIRS=("$TMP/c1"); }
check_project() { echo "\$1" >> "$TMP/checked"; sleep \${CHECK_SLEEP:-0}; return 0; }
worker_run "\$1"
EOF
CHECK_SLEEP=3 bash -c "exec -a 'bash mac.sh --isci 0' bash '$TMP/isci.sh' 0" &
W1=$!
sleep 1
CHECK_SLEEP=0 bash -c "exec -a 'bash mac.sh --isci 1' bash '$TMP/isci.sh' 1"; R2=$?
wait "$W1"
assert_eq 1 "$R2" "aynı klasörde ikinci işçi atlar"
assert_eq "Bir" "$(cat "$TMP/checked")" "yalnız ilk işçi çalıştı"
assert_contains "Klasörde başka bir işçi çalışıyor" "$(cat "$LOG_FILE")" "atlama günlüğe yazılır"
CHECK_SLEEP=0 bash -c "exec -a 'bash mac.sh --isci 1' bash '$TMP/isci.sh' 1"; assert_eq 0 $? "ilk işçi bitince ikinci çalışabilir"

# Yenileyici: kirayı tutan süreç ölünce claude durdurulur, kira uzatılmaz
cat > "$TMP/yenile.sh" <<YEN
export ACR_CLAW_CLAUDE_RESOLVER=""
source "$MAC_SH"
set +eu
LOG_FILE="$LOG_FILE"
curl() { echo "renew" >> "$TMP/renew"; printf 200; }
session_stop_wait() { echo "durduruldu \$1" >> "$TMP/durdur"; }
start_renew_loop "https://ornek.invalid" "dpa_x" "sid-1234-5678" "$TMP/lost" 1 600
sleep 1.5
kill -9 \$\$
YEN
: > "$TMP/renew"; : > "$TMP/durdur"
bash "$TMP/yenile.sh"; sleep 3
assert_contains "durduruldu sid-1234-5678" "$(cat "$TMP/durdur")" "sahibi ölünce yenileyici claude'u durdurur"
r1=$(wc -l < "$TMP/renew"); sleep 2; r2=$(wc -l < "$TMP/renew")
assert_eq "$r1" "$r2" "sahibi ölünce kira artık uzatılmaz"

# İşçi çıkışı: alt süreçler durdurulur, kilit bırakılır
cat > "$TMP/temizle.sh" <<TEM
export ACR_CLAW_CLAUDE_RESOLVER=""
source "$MAC_SH"
set +eu
LOG_FILE="$LOG_FILE"; LOCK_ROOT="$LOCK_ROOT"
dir_lock_acquire temizlik
WORKER_LOCK_KEY=temizlik
trap 'worker_cleanup' EXIT
sleep 30 &
echo \$! > "$TMP/cocuk"
exit 0
TEM
bash -c "exec -a 'bash mac.sh --isci 7' bash '$TMP/temizle.sh'"
sleep 0.3
kill -0 "$(cat "$TMP/cocuk")" 2>/dev/null && ko "işçi çıkınca alt süreç yaşıyor" || ok "işçi çıkınca alt süreçleri durdurulur"
[ -d "$LOCK_ROOT/temizlik.lock" ] && ko "işçi çıkınca kilit kalmış" || ok "işçi çıkınca kilidi bırakılır"

# Kira kaybında yenileyici durdururken işçi ona TERM gönderse de durdurma (KILL aşaması dahil) tamamlanır
SID_KAYIP="66666666-7777-8888-9999-aaaaaaaaaaaa"
cat > "$TMP/kayip.sh" <<KAY
export ACR_CLAW_CLAUDE_RESOLVER=""
source "$MAC_SH"
set +eu
LOG_FILE="$LOG_FILE"; LOCK_ROOT="$LOCK_ROOT"
bash -c "exec -a 'claude --session-id $SID_KAYIP' bash '$TMP/agac.sh' '$TMP/torun2'" &
CL=\$!
sleep 0.5
curl() { printf 409; }
start_renew_loop "https://ornek.invalid" "dpa_x" "$SID_KAYIP" "$TMP/lost2" 1 600
sleep 2.5
kill "\$RENEW_PID" 2>/dev/null
wait "\$RENEW_PID" 2>/dev/null
KAY
bash "$TMP/kayip.sh"
T2=$(cat "$TMP/torun2" 2>/dev/null); [ -n "$T2" ] && HOLDERS+=("$T2")
[ -n "$T2" ] && ! kill -0 "$T2" 2>/dev/null && ok "kira kaybında TERM'e direnen alt süreç de kapanır (yenileyiciye gelen TERM durdurmayı kesmez)" \
    || ko "kira kaybından sonra alt süreç yaşıyor ($T2)"

# İşçi çıkarken yenileyici durduruyorsa (devral kilidi tutuluyor) bitmesini bekler; son oturumu kapanmadan kilidi bırakmaz
cat > "$TMP/cikis.sh" <<CIK
export ACR_CLAW_CLAUDE_RESOLVER=""
source "$MAC_SH"
set +eu
LOG_FILE="$LOG_FILE"; LOCK_ROOT="$LOCK_ROOT"
dir_lock_acquire cikis
WORKER_LOCK_KEY=cikis
printf '%s' "77777777-8888-9999-aaaa-bbbbbbbbbbbb" > "$LOCK_ROOT/cikis.lock/sid"
mkdir "$LOCK_ROOT/cikis.lock.devral"
( trap '' TERM; sleep 2; rmdir "$LOCK_ROOT/cikis.lock.devral" ) &
trap 'worker_cleanup' EXIT
exit 0
CIK
bas=$(date +%s)
bash -c "exec -a 'bash mac.sh --isci 8' bash '$TMP/cikis.sh'"
sure=$(( $(date +%s) - bas ))
[ "$sure" -ge 2 ] && ok "işçi, yenileyicinin durdurması bitene kadar bekler (${sure} sn)" || ko "işçi beklemeden çıktı (${sure} sn)"
[ -d "$LOCK_ROOT/cikis.lock" ] && ko "kilit bırakılmadı" || ok "durdurma bitince kilit bırakılır"
sed -e 's#( trap .* ) &#:#' -e 's/cikis/cikis2/g' "$TMP/cikis.sh" > "$TMP/cikis2.sh"
bash -c "exec -a 'bash mac.sh --isci 9' bash '$TMP/cikis2.sh'"
[ -d "$LOCK_ROOT/cikis2.lock" ] && ok "durdurma bitmezse (devral takılı) klasör kilidi korunur" || ko "takılı devralda kilit bırakıldı"
rm -rf "$LOCK_ROOT/cikis2.lock" "$LOCK_ROOT/cikis2.lock.devral"

# ── 6) Gözetmen ──────────────────────────────────────────────────────────────
echo; echo "6) Gözetmen"
heartbeat_tick() { echo beat >> "$TMP/beats"; return 0; }
resolve_claude_bin() { CLAUDE_STATUS=ok; return 0; }
SPAWN_LOG="$TMP/spawn"
spawn_worker() {
    echo "$1" >> "$SPAWN_LOG"
    sleep "${WORKER_SLEEP:-1}" &
    SPAWNED_PID=$!
}
: > "$SPAWN_LOG"; : > "$TMP/beats"
POLL_SECONDS=300; SUPERVISOR_TICK=1; WORKER_SLEEP=2
supervisor_run; assert_eq 0 $? "gözetmen işçiler bitince döner"
assert_eq "0 1 2 4" "$(sort -n "$SPAWN_LOG" | tr '\n' ' ' | sed 's/ $//')" "her etkin projeye bir işçi (kapalı proje hariç)"
assert_eq 1 "$(wc -l < "$TMP/beats" | tr -d ' ')" "nabız bir kez (yoklama aralığı dolmadan tekrar yok)"
assert_contains "Çalışan işçi yok" "$(cat "$LOG_FILE")" "kapanış günlüğe yazılır"

# Tavan: aynı anda en çok 2 işçi
: > "$SPAWN_LOG"; : > "$TMP/eszaman"; : > "$TMP/pidler"
spawn_worker() {
    echo "$1" >> "$SPAWN_LOG"
    sleep 2 &
    SPAWNED_PID=$!
    echo "$SPAWNED_PID" >> "$TMP/pidler"
    local n=0 p
    for p in $(cat "$TMP/pidler"); do worker_alive "$p" && n=$((n + 1)); done
    echo "$n" >> "$TMP/eszaman"
}
ACR_CLAW_MAX_WORKERS=2; POLL_SECONDS=300
supervisor_run
assert_eq 2 "$(sort -n "$TMP/eszaman" | tail -1)" "tavan 2: aynı anda en çok 2 işçi"
assert_eq 2 "$(wc -l < "$SPAWN_LOG" | tr -d ' ')" "ilk işçiler bitince gözetmen kapanır; kalanları sonraki başlatma yoklar"
unset ACR_CLAW_MAX_WORKERS

# Yoklama aralığı: uzun işçi sürerken boşta projeler aralık dolunca yeniden yoklanır
: > "$SPAWN_LOG"
spawn_worker() {
    echo "$1" >> "$SPAWN_LOG"
    if [ "$1" = "0" ]; then sleep 4 & else sleep 0.1 & fi
    SPAWNED_PID=$!
}
POLL_SECONDS=2
supervisor_run
n0=$(grep -cx 0 "$SPAWN_LOG"); n2=$(grep -cx 2 "$SPAWN_LOG")
assert_eq 1 "$n0" "çalışan işçinin projesine ikinci işçi açılmaz"
[ "$n2" -ge 2 ] && ok "uzun iş sürerken öteki proje yeniden yoklanır ($n2 kez)" || ko "öteki proje yeniden yoklanmadı ($n2)"

# Meşgul klasör (eski kipte koşan runner ya da elle başlatılmış işçi) atlanır
: > "$SPAWN_LOG"
holder
key_tek=$(lock_key "$TMP/tek" "Uc")
mkdir -p "$LOCK_ROOT/$key_tek.lock"; printf '%s' "$HOLDER_PID" > "$LOCK_ROOT/$key_tek.lock/pid"
spawn_worker() { echo "$1" >> "$SPAWN_LOG"; sleep 0.1 & SPAWNED_PID=$!; }
POLL_SECONDS=300
supervisor_run
assert_not_contains "2" "$(cat "$SPAWN_LOG")" "kilidi canlı süreçte olan klasöre işçi açılmaz"
kill "$HOLDER_PID" 2>/dev/null

# Sıra her başlatmada döner (RR durumu): son açılan işçinin sırasından sonra başlar
RR_STATE_FILE="$TMP/rr"; echo 1 > "$RR_STATE_FILE"
python3 - "$CONFIG_FILE" "$TMP" <<'PYEOF'
import json, sys
cfg, tmp = sys.argv[1], sys.argv[2]
json.dump({"prompt": "p", "apis": [{"api_base": "https://ornek.invalid/api/dev", "projects": [
    {"name": "R0", "api_key": "k", "project_dir": tmp + "/r0", "engine": "claude"},
    {"name": "R1", "api_key": "k", "project_dir": tmp + "/r1", "engine": "claude"},
    {"name": "R2", "api_key": "k", "project_dir": tmp + "/r2", "engine": "claude"}]}]}, open(cfg, "w"))
PYEOF
: > "$SPAWN_LOG"
ACR_CLAW_MAX_WORKERS=1
supervisor_run
unset ACR_CLAW_MAX_WORKERS
assert_eq "2" "$(head -1 "$SPAWN_LOG")" "tavanlı kipte sıra döner: önceki son 1 → bu kez 2'den başlar"
assert_eq "2" "$(cat "$RR_STATE_FILE")" "son açılan işçinin sırası kaydedilir"

# Hiç proje yoksa gözetmen hemen kapanır
printf '{"prompt":"p","apis":[]}' > "$CONFIG_FILE"
: > "$SPAWN_LOG"
supervisor_run; assert_eq 0 $? "proje yoksa gözetmen döner"
assert_eq 0 "$(wc -l < "$SPAWN_LOG" | tr -d ' ')" "proje yoksa işçi açılmaz"

# ── 7) Gerçek giriş noktası (ağsız) ──────────────────────────────────────────
echo; echo "7) Giriş noktası"
out=$(HOME="$TMP" bash "$MAC_SH" --isci "1;rm" 2>&1); rc=$?
assert_eq 1 "$rc" "geçersiz işçi sırası reddedilir"
assert_contains "spawn_worker" "$(declare -f supervisor_run)" "gözetmen işçiyi spawn_worker ile açar"
assert_contains '--isci "$1"' "$(declare -f spawn_worker 2>/dev/null; grep -A2 '^spawn_worker() {' "$MAC_SH")" "gerçek spawn_worker --isci ile başlatır"
assert_contains 'ACR_CLAW_PARALEL:-1' "$(cat "$MAC_SH")" "paralel kip varsayılan açık, ACR_CLAW_PARALEL=0 ile kapanır"

echo
echo "Sonuç: $PASS yeşil, $FAIL kırmızı"
[ "$FAIL" -eq 0 ]
