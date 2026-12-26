#!/bin/bash
# =============================================================================
# ACR-Claw — scripts/mac.sh Claude çağrı komutu testleri
#
# Kapsam: build_claude_cmd (yeni native binary / eski cli.js paketlemesi) +
#         send_to_claude içindeki çağrı biçiminin regresyon kontrolü.
#
# Kullanım:  bash scripts/tests/test-mac-sh-claude-cmd.sh
# Çıkış kodu: 0 = hepsi yeşil, 1 = en az bir test kırmızı
# =============================================================================

set -uo pipefail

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

echo "=== mac.sh — Claude çağrı komutu testleri ==="
echo

# ─────────────────────────────────────────────────────────────────────────────
echo "1) Sözdizimi"
# ─────────────────────────────────────────────────────────────────────────────
if syn_out=$(bash -n "$MAC_SH" 2>&1); then
    ok "bash -n scripts/mac.sh temiz"
else
    ko "bash -n scripts/mac.sh hata verdi: $syn_out"
fi

# ─────────────────────────────────────────────────────────────────────────────
echo
echo "2) Source güvenliği (yan etkisiz yükleme)"
# ─────────────────────────────────────────────────────────────────────────────
# mac.sh source edildiğinde YALNIZ saf yardımcılar yüklenmeli; kilit dosyası
# yazılmamalı, config okunmamalı, ana döngü koşmamalı.
# shellcheck source=/dev/null
source "$MAC_SH"
source_rc=$?
set +eu   # mac.sh `set -euo pipefail` bırakıyor; testler kendi hatalarını yönetir

assert_eq 0 "$source_rc" "source scripts/mac.sh → 0 ile döndü"

if declare -f build_claude_cmd >/dev/null 2>&1; then
    ok "build_claude_cmd fonksiyonu yüklendi"
else
    ko "build_claude_cmd fonksiyonu yüklenmedi"
fi

if [ -z "${PROMPT+x}" ] && [ -z "${WORK_DONE+x}" ]; then
    ok "ana akış koşmadı (PROMPT/WORK_DONE tanımsız — config okunmadı)"
else
    ko "ana akış source sırasında koştu (PROMPT/WORK_DONE tanımlı!)"
fi

# ─────────────────────────────────────────────────────────────────────────────
echo
echo "3) Yeni paketleme: native binary → node YOK, doğrudan çalıştırma"
# ─────────────────────────────────────────────────────────────────────────────
TMP_DIR="$(mktemp -d "${TMPDIR:-/tmp}/acr-claw-mac-test.XXXXXX")"
trap 'rm -rf "$TMP_DIR"' EXIT

mkdir -p "$TMP_DIR/native"
cat > "$TMP_DIR/native/claude.exe" <<'STUB'
#!/bin/bash
# Sahte NATIVE claude binary'si (gerçekte Mach-O; test için kabuk stub'ı)
: "${ARGS_FILE:=/dev/null}"
printf '%s\n' "$@" > "$ARGS_FILE"
[ "${1:-}" = "--version" ] && echo "9.9.9"
exit 0
STUB
chmod +x "$TMP_DIR/native/claude.exe"
ln -s "claude.exe" "$TMP_DIR/native/claude"   # gerçek paketlemedeki symlink

CLAUDE_CMD=()
build_claude_cmd "$TMP_DIR/native/claude"
rc=$?
assert_eq 0 "$rc" "native: build_claude_cmd → 0"
assert_eq 1 "${#CLAUDE_CMD[@]}" "native: komut TEK elemanlı (node ön eki yok)"
assert_eq "$TMP_DIR/native/claude" "${CLAUDE_CMD[0]:-}" "native: doğrudan claude yolu"

export ARGS_FILE="$TMP_DIR/native/args.txt"
ver_out=$("${CLAUDE_CMD[@]}" --version 2>&1)
assert_eq "9.9.9" "$ver_out" "native: komut gerçekten çalıştı"
assert_eq "--version" "$(cat "$TMP_DIR/native/args.txt" 2>/dev/null)" \
    "native: argümanlar binary'ye ulaştı"

# ─────────────────────────────────────────────────────────────────────────────
echo
echo "4) Eski paketleme: cli.js → node ile çalıştırma (geriye uyumluluk)"
# ─────────────────────────────────────────────────────────────────────────────
mkdir -p "$TMP_DIR/js"
cat > "$TMP_DIR/js/cli.js" <<'JSFILE'
#!/usr/bin/env node
console.log("cli-js");
JSFILE
chmod +x "$TMP_DIR/js/cli.js"
ln -s "cli.js" "$TMP_DIR/js/claude"
cat > "$TMP_DIR/js/node" <<'NODESTUB'
#!/bin/bash
# Sahte node
: "${ARGS_FILE:=/dev/null}"
printf '%s\n' "$@" > "$ARGS_FILE"
echo "node-stub"
exit 0
NODESTUB
chmod +x "$TMP_DIR/js/node"

CLAUDE_CMD=()
build_claude_cmd "$TMP_DIR/js/claude"
rc=$?
assert_eq 0 "$rc" "js: build_claude_cmd → 0"
assert_eq 2 "${#CLAUDE_CMD[@]}" "js: komut İKİ elemanlı (node + betik)"
assert_eq "$TMP_DIR/js/node" "${CLAUDE_CMD[0]:-}" "js: ilk eleman node"
assert_eq "$TMP_DIR/js/claude" "${CLAUDE_CMD[1]:-}" "js: ikinci eleman claude betiği"

export ARGS_FILE="$TMP_DIR/js/args.txt"
js_out=$("${CLAUDE_CMD[@]}" -p "merhaba" 2>&1)
assert_eq "node-stub" "$js_out" "js: node ile çalıştırıldı"
assert_eq "$TMP_DIR/js/claude" "$(head -1 "$TMP_DIR/js/args.txt" 2>/dev/null)" \
    "js: node'a betik yolu geçildi"

# ─────────────────────────────────────────────────────────────────────────────
echo
echo "5) Fail-closed davranışlar"
# ─────────────────────────────────────────────────────────────────────────────
# 5a) .js hedefi var ama node YOK → node ŞART, komut kurulmaz (rc=2)
mkdir -p "$TMP_DIR/js2"
cp "$TMP_DIR/js/cli.js" "$TMP_DIR/js2/cli.js"
OLD_PATH="$PATH"
PATH="/usr/bin:/bin"    # realpath/readlink var, node YOK
CLAUDE_CMD=()
build_claude_cmd "$TMP_DIR/js2/cli.js"
rc=$?
PATH="$OLD_PATH"
assert_eq 2 "$rc" "js + node yok: rc=2 (fail-closed)"
assert_eq 0 "${#CLAUDE_CMD[@]}" "js + node yok: komut boş"

# 5b) Hedef yok
CLAUDE_CMD=()
build_claude_cmd "$TMP_DIR/olmayan/claude"
rc=$?
assert_eq 1 "$rc" "hedef yok: rc=1"
assert_eq 0 "${#CLAUDE_CMD[@]}" "hedef yok: komut boş"

# 5c) Kırık symlink
ln -s "$TMP_DIR/hicbir-yer" "$TMP_DIR/broken-claude"
CLAUDE_CMD=()
build_claude_cmd "$TMP_DIR/broken-claude"
rc=$?
assert_eq 1 "$rc" "kırık symlink: rc=1"
assert_eq 0 "${#CLAUDE_CMD[@]}" "kırık symlink: komut boş"

# 5d) Boş argüman
CLAUDE_CMD=()
build_claude_cmd ""
rc=$?
assert_eq 1 "$rc" "boş yol: rc=1"

# 5e) Binary var ama çalıştırılabilir değil
mkdir -p "$TMP_DIR/noexec"
: > "$TMP_DIR/noexec/claude.exe"
chmod 644 "$TMP_DIR/noexec/claude.exe"
ln -s "claude.exe" "$TMP_DIR/noexec/claude"
CLAUDE_CMD=()
build_claude_cmd "$TMP_DIR/noexec/claude"
rc=$?
assert_eq 3 "$rc" "çalıştırılamaz binary: rc=3"
assert_eq 0 "${#CLAUDE_CMD[@]}" "çalıştırılamaz binary: komut boş"

# ─────────────────────────────────────────────────────────────────────────────
echo
echo "6) send_to_claude çağrı biçimi (regresyon)"
# ─────────────────────────────────────────────────────────────────────────────
# grep -c eşleşme yokken de "0" basar ama exit 1 döner → çıkış kodu yutulur.
# `--` şart: aranan metin "--" ile başlıyorsa grep onu bayrak sanar.
# Sayım yalnız send_to_claude gövdesinde yapılır (1.4.0: gözetmenin işçi başlatması da stdin'i /dev/null'a bağlar).
SEND_BODY="$(awk '/^send_to_claude\(\) \{/,/^}/' "$MAC_SH")"
cnt() { local n; n="$(printf '%s\n' "$SEND_BODY" | grep -cF -- "$1" 2>/dev/null)"; printf '%s' "${n:-0}"; }

assert_eq 2 "$(cnt '"${CLAUDE_CMD[@]}" -p "$message"')" \
    "her iki dal da CLAUDE_CMD ile çağırıyor (stream-json + text)"
assert_eq 0 "$(cnt '"$node_bin" "$claude_full_path"')" \
    "node ön eki tamamen kaldırıldı"
assert_eq 2 "$(cnt '            --dangerously-skip-permissions \')" "skip-permissions korundu"
assert_eq 2 "$(cnt '--settings "$guard_settings"')" "guard --settings korundu"
assert_eq 2 "$(cnt '"${session_args[@]}"')" "session_args korundu"
assert_eq 2 "$(cnt '< /dev/null')" "stdin=/dev/null korundu"
assert_eq 2 "$(cnt 'exit_code=${PIPESTATUS[0]}')" "PIPESTATUS iki dalda da (stream-json + text — ikisi de süzgece borulu)"
assert_eq 2 "$(cnt 'CLAUDE_CONFIG_DIR="$CLAUDE_CFG_DIR"')" "ayrı Claude kimliği korundu"
assert_eq 2 "$(cnt 'ACR_CLAW_RUNNER=1 ACR_CLAW_READONLY="$readonly_env" CLAUDE_CONFIG_DIR="$CLAUDE_CFG_DIR"')" \
    "her iki dal claude'u runner ve salt-okur işaretiyle başlatıyor (guard proje sınırı)"
assert_eq 2 "$(cnt '${ro_args[@]+"${ro_args[@]}"} \')" "her iki dal salt-okur araç sınırını güvenli genişletmeyle geçiriyor"
assert_eq 2 "$(cnt '${effort_args[@]+"${effort_args[@]}"} \')" \
    "her iki dal effort'u güvenli genişletmeyle geçiriyor"
assert_eq 1 "$(cnt 'effort="$(runner_effort)"')" "effort çağrı öncesi yapılandırmadan okunuyor"

# ─────────────────────────────────────────────────────────────────────────────
echo
echo "6b) Oturum effort'u (yapılandırmadan, 26.09.2026)"
# ─────────────────────────────────────────────────────────────────────────────
EFF_DIR="$TMP_DIR/effort"
mkdir -p "$EFF_DIR"
eff() { printf '%s' "$1" > "$EFF_DIR/c.json"; runner_effort "$EFF_DIR/c.json"; }

assert_eq "high"  "$(eff '{"effort":"high","apis":[]}')"   "effort=high → high"
assert_eq "xhigh" "$(eff '{"effort":" XHIGH ","apis":[]}')" "büyük harf/boşluk normalize edilir"
assert_eq ""      "$(eff '{"effort":"turbo","apis":[]}')"  "geçersiz değer → boş (bayrak yok)"
assert_eq ""      "$(eff '{"apis":[]}')"                     "alan yok → boş (kullanıcının kendi ayarı)"
assert_eq ""      "$(eff '{bozuk json')"                     "bozuk yapılandırma → boş (fail-safe)"
assert_eq ""      "$(runner_effort "$EFF_DIR/yok.json")"     "yapılandırma dosyası yok → boş"

# Güvenli genişletme macOS'un kendi bash 3.2'sinde, set -u altında:
# boş dizi hiç argüman üretmemeli, dolu dizi iki ayrı argüman üretmeli.
BASH32="/bin/bash"
bos_out="$("$BASH32" -uc 'a=(); printf "<%s>" x ${a[@]+"${a[@]}"} y' 2>&1)"
assert_eq "<x><y>" "$bos_out" "bash 3.2 + set -u: boş effort dizisi argüman üretmez"
dolu_out="$("$BASH32" -uc 'a=(--effort high); printf "<%s>" x ${a[@]+"${a[@]}"} y' 2>&1)"
assert_eq "<x><--effort><high><y>" "$dolu_out" "bash 3.2 + set -u: dolu dizi iki ayrı argüman"

# ─────────────────────────────────────────────────────────────────────────────
echo
echo "6c) Salt-okur tahmin turu (runner 1.3.10) — sahte claude ikilisiyle gerçek çağrı"
# ─────────────────────────────────────────────────────────────────────────────
# Sahte ikili argümanlarını ve ortamını dosyaya yazar, stream-json sonuç olayı basar. Ağa çıkılmaz.
RO_DIR="$TMP_DIR/salt-okur"; mkdir -p "$RO_DIR/proje" "$RO_DIR/cfg"
cat > "$RO_DIR/claude" <<'FAKE'
#!/bin/bash
printf '%s\n' "$@" > "$RO_OUT/args"
printf '%s' "${ACR_CLAW_READONLY:-}" > "$RO_OUT/env"
printf '%s\n' '{"type":"result","is_error":false,"num_turns":2,"duration_ms":1000,"result":"Plan:\n```json\n{\"dakika\": 90, \"plan\": \"• Form\\n• Test\"}\n```"}'
exit 0
FAKE
chmod +x "$RO_DIR/claude"
export RO_OUT="$RO_DIR"
ro_run() { # <CLAUDE_READONLY değeri>
    rm -f "$RO_DIR/args" "$RO_DIR/env"
    CLAUDE_STATUS=ok CLAUDE_BIN_PATH="$RO_DIR/claude" CLAUDE_CFG_DIR="$RO_DIR/cfg" GUARD_PY="$REPO_ROOT/scripts/claude-guard.py" \
        SELF_DIR="$REPO_ROOT/scripts" LOG_FILE="$RO_DIR/log" CLAUDE_READONLY="$1" \
        send_to_claude "tahmin istemi" "$RO_DIR/proje" "" "11111111-2222-3333-4444-555555555555"
}
ro_run 1; ro_rc=$?
ro_args_out="$(cat "$RO_DIR/args" 2>/dev/null)"
assert_eq 0 "$ro_rc" "salt-okur çağrı başarılı"
assert_eq "1" "$(cat "$RO_DIR/env" 2>/dev/null)" "guard salt-okur kipinde (ACR_CLAW_READONLY=1)"
case "$ro_args_out" in *"--tools=Read,Grep,Glob"*) ok "araçlar Read/Grep/Glob ile sınırlı" ;; *) ko "--tools=Read,Grep,Glob yok: $ro_args_out" ;; esac
case "$ro_args_out" in *"--strict-mcp-config"*) ok "MCP sunucuları yüklenmez" ;; *) ko "--strict-mcp-config yok" ;; esac
case "$ro_args_out" in *'"matcher": ".*"'*) ok "guard bütün araçlarda koşar" ;; *) ko "guard eşleyicisi .* değil" ;; esac
case "$LAST_RESULT" in *'"dakika": 90'*) ok "ajanın son mesajı LAST_RESULT'a alındı" ;; *) ko "LAST_RESULT: $LAST_RESULT" ;; esac
ro_run ""
ro_args_out="$(cat "$RO_DIR/args" 2>/dev/null)"
assert_eq "" "$(cat "$RO_DIR/env" 2>/dev/null)" "normal turda salt-okur kapalı"
case "$ro_args_out" in *"--tools"*) ko "normal turda araç sınırı OLMAMALI" ;; *) ok "normal turda araç sınırı yok" ;; esac
case "$ro_args_out" in *'Bash|Write|Edit|NotebookEdit|Read|Grep|Glob'*) ok "normal turda guard eşleyicisi aynı" ;; *) ko "normal tur eşleyicisi değişti" ;; esac
case "$ro_args_out" in *'"command": "python3 '*) ok "guard varsayılan yorumlayıcıyla çağrılır" ;; *) ko "guard komutu python3 ile başlamıyor" ;; esac
case "$ro_args_out" in *'"onFailure": "block"'*) ok "guard çökerse araç engellenir (onFailure=block)" ;; *) ko "guard kancasında onFailure=block yok" ;; esac
GUARD_PYTHON="/usr/bin/python3 -I" ro_run ""
ro_args_out="$(cat "$RO_DIR/args" 2>/dev/null)"
case "$ro_args_out" in *'"command": "/usr/bin/python3 -I '*) ok "guard verilen mutlak yorumlayıcıyla çağrılır (Linux birimi)" ;; *) ko "guard yorumlayıcısı ortamdan alınmadı" ;; esac

# ─────────────────────────────────────────────────────────────────────────────
echo
echo "7) Gerçek ortam smoke (kurulu claude ile)"
# ─────────────────────────────────────────────────────────────────────────────
REAL_CLAUDE="$(command -v claude 2>/dev/null || true)"
if [ -n "$REAL_CLAUDE" ]; then
    CLAUDE_CMD=()
    build_claude_cmd "$REAL_CLAUDE"
    rc=$?
    assert_eq 0 "$rc" "kurulu claude: build_claude_cmd → 0"
    real_out="$("${CLAUDE_CMD[@]}" --version 2>&1)"
    real_rc=$?
    real_ver="$(printf '%s\n' "$real_out" | head -1)"
    # Hem çıkış kodu hem de İLK SATIRIN sürüm biçimi kontrol edilir: node ile
    # açılan native binary exit 1 + stack trace verir (stack içinde nvm yol
    # sürümü geçtiği için "çıktıda sürüm var mı" tek başına yetmez).
    if [ "$real_rc" -eq 0 ] && printf '%s' "$real_ver" | grep -Eq '^[0-9]+\.[0-9]+\.[0-9]+'; then
        ok "kurulu claude --version çalıştı: $real_ver"
    else
        ko "kurulu claude çalıştırılamadı (rc=$real_rc): $real_ver"
    fi
else
    skip "kurulu claude bulunamadı (PATH'te yok)"
fi

# ─────────────────────────────────────────────────────────────────────────────
echo
echo "8) Çalıştırma modu: source guard ana akışı KESMİYOR"
# ─────────────────────────────────────────────────────────────────────────────
# Kum havuzu: mac.sh'ın KOPYASI, sahte HOME (kendi config'i + log'u) ve
# ayrı kilit dosyası ile koşar. Gerçek /tmp/acr-claw.lock'a, gerçek config'e
# ve ağa DOKUNMAZ; apis listesi boş olduğu için hiçbir proje işlenmez.
SANDBOX="$TMP_DIR/exec"
mkdir -p "$SANDBOX/home/scripts"
sed 's#^LOCK_FILE=.*#LOCK_FILE="'"$SANDBOX"'/acr-claw.lock"#' "$MAC_SH" > "$SANDBOX/mac.sh"
printf '{"prompt":"test prompt","apis":[]}' > "$SANDBOX/home/scripts/acr-claw-projects.json"

if grep -q '^LOCK_FILE="/tmp/acr-claw.lock"' "$SANDBOX/mac.sh"; then
    ko "kum havuzu kilidi ayrıştırılamadı — çalıştırma testi koşulmadı (gerçek kilide dokunulmaz)"
else
    HOME="$SANDBOX/home" bash "$SANDBOX/mac.sh"
    exec_rc=$?
    assert_eq 0 "$exec_rc" "mac.sh çalıştırma modunda 0 ile bitti"
    if grep -q "ACR-Claw Mac v10.0 başladı" "$SANDBOX/home/scripts/acr-claw.log" 2>/dev/null; then
        ok "ana akış çalıştırma modunda koştu (guard yalnız source'ta durduruyor)"
    else
        ko "ana akış çalıştırma modunda KOŞMADI — guard akışı kesiyor!"
    fi
fi

# ─────────────────────────────────────────────────────────────────────────────
echo
printf '=== Sonuç: %d geçti, %d kaldı, %d atlandı ===\n' "$PASS" "$FAIL" "$SKIP"
[ "$FAIL" -eq 0 ] || exit 1
exit 0
