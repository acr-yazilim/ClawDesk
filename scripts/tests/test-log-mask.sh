#!/bin/bash
# =============================================================================
# ACR-Claw — GÜNLÜK SÜZGECİ testleri (runner 1.3.6, 21.10.2026)
#
# Kapsam: ACR-Claw anahtarları (dpa_ iş, dpk_ proje, dak_ yapay zeka, dpi_ istem işi — runner 1.5.0)
#         ~/scripts/acr-claw.log'a
#         AÇIK yazılmaz:
#   - stream-format.py --mask (süzgeç kipi): desenler, kesik anahtar, bozuk UTF-8
#   - stream-format.py (stream-json kipi): araç komutu, ajan metni, sonuç, JSON olmayan satır
#   - mac.sh logmsg + süzgeç yoksa fail-closed (satır yazılmaz)
#   - mac.sh send_to_claude: stream-json dalı (stdout + stderr) ve text dalı
#
# Anahtarlar test içinde üretilir (sahte değerler). Gerçek günlüğe dokunulmaz.
# Kullanım:  bash scripts/tests/test-log-mask.sh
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
assert_not_contains() { case "$2" in *"$1"*) ko "$3 — anahtar AÇIK kaldı" ;; *) ok "$3" ;; esac; }

echo "=== Günlük süzgeci testleri ==="

TMP_DIR="$(mktemp -d "${TMPDIR:-/tmp}/acr-claw-mask-test.XXXXXX")"
trap 'rm -rf "$TMP_DIR"' EXIT

HEX48="$(python3 -c 'print("0123456789abcdef" * 3)')"
DPA="dpa_$HEX48"
DPK="dpk_$(python3 -c 'print("a1b2c3d4e5" * 4)')"
DAK="dak_$(python3 -c 'print("AbCdEfGhIj" * 4 + "KlMnOpQr")')"
DPI="dpi_$(python3 -c 'print("fedcba9876543210" * 3)')"
mask() { printf '%s\n' "$1" | python3 "$FORMATTER" --mask; }

# ─────────────────────────────────────────────────────────────────────────────
echo
echo "1) stream-format.py --mask"
# ─────────────────────────────────────────────────────────────────────────────
assert_eq "🔧 Bash: K=dpa_****; curl -H \"X-API-Key: \$K\"" "$(mask "🔧 Bash: K=$DPA; curl -H \"X-API-Key: \$K\"")" "iş anahtarı (K=dpa_…) maskelendi"
assert_eq "X-API-Key: dpk_****" "$(mask "X-API-Key: $DPK")" "proje anahtarı maskelendi"
assert_eq "Bearer dak_****" "$(mask "Bearer $DAK")" "yapay zekâ anahtarı (büyük/küçük harf) maskelendi"
assert_eq "a=dpa_**** b='dpk_****' c=\"dak_****\"" "$(mask "a=$DPA b='$DPK' c=\"$DAK\"")" "bir satırda üç anahtar"
assert_eq "K=dpa_****…" "$(mask "K=dpa_3f2a…")" "kesik anahtar parçası da maskelendi"
assert_eq "X-API-Key: dpi_****" "$(mask "X-API-Key: $DPI")" "istem iş anahtarı (dpi_) maskelendi"
assert_eq "a=dpi_**** b=dpa_****" "$(mask "a=$DPI b=$DPA")" "dpi_ ve dpa_ aynı satırda"
assert_eq "sdpi_x" "$(mask "sdpi_x")" "kelime içindeki dpi_ dokunulmadan kaldı"
assert_eq "ACR_dpa_****" "$(mask "ACR_$DPA")" "alt çizgiden sonra gelen anahtar maskelendi"
assert_eq "sdpa_x dpa_ dpa_…" "$(mask "sdpa_x dpa_ dpa_…")" "kelime içi ve değersiz önek dokunulmadan kaldı"
assert_eq "normal satır, anahtar yok" "$(mask "normal satır, anahtar yok")" "anahtarsız satır aynen"
multi="$(printf 'bir %s\niki\nüç %s\n' "$DPA" "$DPK" | python3 "$FORMATTER" --mask)"
assert_eq "3" "$(printf '%s\n' "$multi" | grep -c '')" "satır sayısı korundu"
assert_not_contains "$HEX48" "$multi" "çok satırda anahtar kalmadı"
bad="$(printf 'bozuk \xff\xfe bayt %s\n' "$DPA" | python3 "$FORMATTER" --mask | od -An -tx1 | tr -d ' \n')"
assert_contains "fffe" "$bad" "bozuk UTF-8 baytları korundu (satır düşmedi)"
assert_contains "$(printf 'dpa_****' | od -An -tx1 | tr -d ' \n')" "$bad" "bozuk UTF-8 satırında da maskelendi"

# ─────────────────────────────────────────────────────────────────────────────
echo
echo "2) stream-format.py stream-json kipi"
# ─────────────────────────────────────────────────────────────────────────────
STREAM="$(python3 - "$DPA" "$DPK" "$DAK" <<'PYEOF'
import json, sys
dpa, dpk, dak = sys.argv[1:4]
ev = [
    {"type": "assistant", "message": {"content": [
        {"type": "tool_use", "name": "Bash", "input": {"command": f"K={dpa}; curl -s -H \"X-API-Key: $K\" https://ornek.invalid"}},
        {"type": "text", "text": f"Anahtarım {dpk} ile yazdım"}]}},
    {"type": "user", "message": {"content": [{"type": "tool_result", "is_error": True, "content": f"401 {dak}"}]}},
    {"type": "result", "is_error": False, "num_turns": 2, "duration_ms": 1000, "result": f"Bitti, anahtar {dpa}"},
]
for e in ev:
    print(json.dumps(e))
print(f"json olmayan satır {dpk}")
PYEOF
)"
OUT="$(printf '%s\n' "$STREAM" | ACR_CLAW_RESULT_FILE="$TMP_DIR/ozet.json" python3 "$FORMATTER")"
assert_not_contains "$HEX48" "$OUT" "araç komutundaki iş anahtarı açık değil"
assert_not_contains "${DPK#dpk_}" "$OUT" "ajan metnindeki proje anahtarı açık değil"
assert_not_contains "${DAK#dak_}" "$OUT" "araç hatasındaki anahtar açık değil"
assert_contains "🔧 Bash: K=dpa_****; curl" "$OUT" "araç satırı maskeli biçimde duruyor"
assert_contains "Bitti, anahtar dpa_****" "$OUT" "sonuç metni maskeli"
assert_contains "json olmayan satır dpk_****" "$OUT" "JSON olmayan satır maskeli"
assert_eq "1" "$(python3 -c 'import json,sys; print(json.load(open(sys.argv[1]))["tool_uses"])' "$TMP_DIR/ozet.json")" "oturum özeti bozulmadı"

# ─────────────────────────────────────────────────────────────────────────────
echo
echo "3) mac.sh logmsg"
# ─────────────────────────────────────────────────────────────────────────────
export ACR_CLAW_CLAUDE_RESOLVER=""   # gerçek çözücü çağrılmaz
# shellcheck source=/dev/null
source "$MAC_SH"
set +eu
LOG_FILE="$TMP_DIR/acr-claw.log"; : > "$LOG_FILE"

logmsg "  🔒 iş anahtarı $DPA ile"
logmsg "  sıradan satır"
logmsg "  🧾 istem iş anahtarı $DPI ile"
LOGC="$(cat "$LOG_FILE")"
assert_not_contains "$HEX48" "$LOGC" "logmsg anahtarı açık yazmadı"
assert_not_contains "${DPI#dpi_}" "$LOGC" "logmsg istem iş anahtarını (dpi_) açık yazmadı"
assert_contains "]   🔒 iş anahtarı dpa_**** ile" "$LOGC" "maskeli satır zaman damgasıyla yazıldı"
assert_contains "]   🧾 istem iş anahtarı dpi_**** ile" "$LOGC" "dpi_ satırı maskeli yazıldı"
assert_contains "]   sıradan satır" "$LOGC" "anahtarsız satır aynen yazıldı"
assert_eq "3" "$(grep -c '' "$LOG_FILE")" "üç satır yazıldı"

SAVED_MASK="$LOG_MASK_PY"
LOG_MASK_PY="$TMP_DIR/olmayan.py"; : > "$LOG_FILE"
logmsg "anahtar $DPA"
LOGC="$(cat "$LOG_FILE")"
assert_not_contains "$HEX48" "$LOGC" "süzgeç yoksa anahtarlı satır YAZILMADI (fail-closed)"
assert_contains "Günlük süzgeci yok" "$LOGC" "yerine uyarı satırı yazıldı"
LOG_MASK_PY="$SAVED_MASK"

# ─────────────────────────────────────────────────────────────────────────────
echo
echo "4) mac.sh send_to_claude: claude çıktısı ve stderr süzgeçten geçer"
# ─────────────────────────────────────────────────────────────────────────────
mkdir -p "$TMP_DIR/bin" "$TMP_DIR/cfg" "$TMP_DIR/proje"
printf '%s\n' "$STREAM" > "$TMP_DIR/stream.jsonl"
cat > "$TMP_DIR/bin/claude" <<STUB
#!/bin/bash
if [ "\${1:-}" = "--version" ]; then echo "9.9.9 (Claude Code)"; exit 0; fi
case " \$* " in
    *" stream-json "*) cat "$TMP_DIR/stream.jsonl" ;;
    *) echo "metin çıktısı $DPK" ;;
esac
echo "stderr satırı $DAK" >&2
exit 0
STUB
chmod +x "$TMP_DIR/bin/claude"
cat > "$TMP_DIR/cozucu.sh" <<STUB
#!/bin/bash
printf '%s\n' "$TMP_DIR/bin/claude"
STUB
chmod +x "$TMP_DIR/cozucu.sh"
CLAUDE_RESOLVER="$TMP_DIR/cozucu.sh"
CLAUDE_CFG_DIR="$TMP_DIR/cfg"
SESSION_STATE_DIR="$TMP_DIR/sessions"

# stderr süreç yerine koyma (>(…)) ile yazılır: send_to_claude dönünce birkaç ms gecikebilir.
wait_for() { local i=0; while [ "$i" -lt 50 ]; do grep -q -- "$1" "$LOG_FILE" && return 0; sleep 0.1; i=$((i + 1)); done; return 1; }

: > "$LOG_FILE"; CLAUDE_STATUS=""
( send_to_claude "mesaj" "$TMP_DIR/proje" "" "11111111-2222-3333-4444-555555555555" ); rc=$?
assert_eq 0 "$rc" "stream-json dalı: send_to_claude → 0"
wait_for "stderr satırı" || true
LOGC="$(cat "$LOG_FILE")"
assert_contains "🔧 Bash: K=dpa_****" "$LOGC" "stream-json dalı: araç komutu maskeli"
assert_contains "stderr satırı dak_****" "$LOGC" "stream-json dalı: stderr maskeli"
assert_not_contains "$HEX48" "$LOGC" "stream-json dalı: iş anahtarı açık değil"
assert_not_contains "${DAK#dak_}" "$LOGC" "stream-json dalı: stderr'deki anahtar açık değil"

# text dalı: biçimleyici yokken (SELF_DIR'de stream-format.py yok) — süzgeç LOG_MASK_PY ile
: > "$LOG_FILE"; CLAUDE_STATUS=""
SAVED_SELF="$SELF_DIR"; SAVED_GUARD="$GUARD_PY"
mkdir -p "$TMP_DIR/self"
SELF_DIR="$TMP_DIR/self"
( send_to_claude "mesaj" "$TMP_DIR/proje" "" "11111111-2222-3333-4444-555555555555" ); rc=$?
SELF_DIR="$SAVED_SELF"
assert_eq 0 "$rc" "text dalı: send_to_claude → 0"
LOGC="$(cat "$LOG_FILE")"
assert_contains "metin çıktısı dpk_****" "$LOGC" "text dalı: çıktı maskeli"
assert_contains "stderr satırı dak_****" "$LOGC" "text dalı: stderr maskeli"
assert_not_contains "${DPK#dpk_}" "$LOGC" "text dalı: proje anahtarı açık değil"

# Süzgeç borusu claude'un çıkış kodunu YUTMAMALI (PIPESTATUS[0]) — iki dalda da
sed -i '' 's/^exit 0$/exit 7/' "$TMP_DIR/bin/claude"
: > "$LOG_FILE"; CLAUDE_STATUS=""
( send_to_claude "mesaj" "$TMP_DIR/proje" "" "11111111-2222-3333-4444-555555555555" ); rc=$?
assert_eq 1 "$rc" "stream-json dalı: claude hatası send_to_claude'a geçti"
assert_contains "Claude CLI hatayla bitti (exit: 7)" "$(cat "$LOG_FILE")" "stream-json dalı: çıkış kodu 7 günlükte"
: > "$LOG_FILE"; CLAUDE_STATUS=""
SELF_DIR="$TMP_DIR/self"
( send_to_claude "mesaj" "$TMP_DIR/proje" "" "11111111-2222-3333-4444-555555555555" ); rc=$?
SELF_DIR="$SAVED_SELF"
assert_eq 1 "$rc" "text dalı: claude hatası send_to_claude'a geçti"
assert_contains "Claude CLI hatayla bitti (exit: 7)" "$(cat "$LOG_FILE")" "text dalı: çıkış kodu 7 günlükte"

echo
printf 'Sonuç: %d yeşil, %d kırmızı\n' "$PASS" "$FAIL"
[ "$FAIL" -eq 0 ]
