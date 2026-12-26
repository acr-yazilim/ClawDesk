#!/bin/bash
# =============================================================================
# ACR-Claw — scripts/linux/claude-runner-yolu.sh testleri (07.11.2026)
# Sahte claude ikilileriyle: sürüm tabanı, en yeni seçimi, açık yol, hata metni. Gerçek claude çağrılmaz.
# Kullanım:  bash scripts/tests/test-linux-runner-yolu.sh
# =============================================================================
set -uo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
COZUCU="$SCRIPT_DIR/../linux/claude-runner-yolu.sh"
PASS=0; FAIL=0
ok() { PASS=$((PASS + 1)); printf '  \033[32m✓\033[0m %s\n' "$1"; }
ko() { FAIL=$((FAIL + 1)); printf '  \033[31m✗\033[0m %s\n' "$1"; }
assert_eq() { if [ "$1" = "$2" ]; then ok "$3"; else ko "$3 — beklenen: '$1', gelen: '$2'"; fi; }

echo "=== claude-runner-yolu.sh (Linux çözücüsü) ==="
TMP="$(mktemp -d "${TMPDIR:-/tmp}/acr-claw-yolu-test.XXXXXX")"; trap 'rm -rf "$TMP"' EXIT
sahte() { # <yol> <sürüm>
    mkdir -p "$(dirname "$1")"
    printf '#!/bin/sh\n[ "$1" = --version ] && echo "%s (Claude Code)"\n' "$2" > "$1"; chmod +x "$1"
}
kos() { # <HOME> <PATH ekleri> [env...] → stdout; çıkış kodu RC'ye
    local h="$1" p="$2"; shift 2
    OUT=$(env -i HOME="$h" PATH="$p:/usr/bin:/bin" "$@" bash "$COZUCU" 2>"$TMP/err"); RC=$?
    ERR=$(cat "$TMP/err")
}

# 1. Yalnız resmî kurulum yeri, yeterli sürüm → o yol.
H1="$TMP/h1"; sahte "$H1/.local/bin/claude" 2.1.317
kos "$H1" "$TMP/bos"
assert_eq 0 "$RC" "yeterli sürüm: çıkış 0"
assert_eq "$H1/.local/bin/claude" "$OUT" "resmî kurulum yeri seçilir"

# 2. İki aday: PATH'teki daha yeni → en yeni seçilir (sort -V: 2.1.400 > 2.1.317).
sahte "$TMP/p2/claude" 2.1.400
kos "$H1" "$TMP/p2"
assert_eq "$TMP/p2/claude" "$OUT" "adaylar arasından en yeni sürüm seçilir"

# 3. Yalnız eski sürüm → hata, eskisine düşülmez.
H3="$TMP/h3"; sahte "$H3/.local/bin/claude" 2.1.233
kos "$H3" "$TMP/bos"
assert_eq 1 "$RC" "eski sürüm: çıkış 1"
assert_eq "" "$OUT" "eski sürümde yol basılmaz"
case "$ERR" in *"en az 2.1.295"*"2.1.233"*) ok "hata metni tabanı ve görülen sürümü söyler" ;; *) ko "hata metni eksik: $ERR" ;; esac

# 4. Eski + yeni karışık → yeni olan.
sahte "$TMP/p4/claude" 2.1.300
kos "$H3" "$TMP/p4"
assert_eq "$TMP/p4/claude" "$OUT" "eski aday yok sayılır, yeterli olan seçilir"

# 5. Açık yol verilmişse yalnız o; eskiyse hata (öteki yeni adaya kaçılmaz).
kos "$H1" "$TMP/p2" CLAUDE_RUNNER_YOLU="$H3/.local/bin/claude"
assert_eq 1 "$RC" "açık yol eskiyse hata"
kos "$H3" "$TMP/bos" CLAUDE_RUNNER_YOLU="$TMP/p2/claude"
assert_eq "$TMP/p2/claude" "$OUT" "açık yol yeterliyse o seçilir"

# 6. Hiç claude yok → hata.
kos "$TMP/bos-ev" "$TMP/bos"
assert_eq 1 "$RC" "claude yoksa çıkış 1"

# 7b. Opus 5.5 destekli ama onFailure öncesi sürüm (2.1.290) yeterli sayılmaz.
H8="$TMP/h8"; sahte "$H8/.local/bin/claude" 2.1.290
kos "$H8" "$TMP/bos"
assert_eq 1 "$RC" "2.1.290 onFailure desteklemez: reddedilir"

# 7. Sürüm basamak sayısı: 2.1.1000 > 2.1.999 (metin karşılaştırması değil).
H7="$TMP/h7"; sahte "$H7/.local/bin/claude" 2.1.999; sahte "$TMP/p7/claude" 2.1.1000
kos "$H7" "$TMP/p7"
assert_eq "$TMP/p7/claude" "$OUT" "sürümler sayısal karşılaştırılır"

echo
echo "=== Sonuç: $PASS geçti, $FAIL kaldı ==="
[ "$FAIL" -eq 0 ]
