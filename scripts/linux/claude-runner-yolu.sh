#!/bin/bash
# Linux runner'ı için Claude ikilisinin yolunu basar (07.11.2026).
#
# mac.sh her turda bu çözücüyü bir kez çağırır (ACR_CLAW_CLAUDE_RESOLVER). Çözücü hata verirse o tur claude işi
# ALINMAZ; mac.sh PATH aramasına düşmez.
#
# Kural: "Runner asla eski claude ile koşmaz." En az EN_AZ sürümü gerekir: Opus 5.5 desteği (2.1.280) ve guard
# çökerse aracı engelleyen onFailure=block (2.1.295). Eskisine sessizce
# DÜŞÜLMEZ: uygun aday yoksa çıkış 1 ve Türkçe hata.
#
# Adaylar: CLAUDE_RUNNER_YOLU verilmişse yalnız o; yoksa resmî kurulumun yeri (~/.local/bin/claude) ve PATH'teki
# claude. Uygun adaylar arasından EN YENİ sürüm seçilir.
# Kullanım: CLAUDE_BIN="$(scripts/linux/claude-runner-yolu.sh)" || exit 1
set -u
EN_AZ="${ACR_CLAW_CLAUDE_EN_AZ:-2.1.295}"

surum() { "$1" --version 2>/dev/null | awk '{print $1; exit}'; }
yeterli() { [ -n "$1" ] && [ "$(printf '%s\n%s\n' "$EN_AZ" "$1" | sort -V | head -1)" = "$EN_AZ" ]; }

adaylar() {
    if [ -n "${CLAUDE_RUNNER_YOLU:-}" ]; then printf '%s\n' "$CLAUDE_RUNNER_YOLU"; return; fi
    [ -x "$HOME/.local/bin/claude" ] && printf '%s\n' "$HOME/.local/bin/claude"
    command -v claude 2>/dev/null
}

en_iyi=""; en_iyi_v=""; gorulen=""
while IFS= read -r yol; do
    [ -n "$yol" ] && [ -x "$yol" ] || continue
    v="$(surum "$yol")"
    gorulen="$gorulen $yol=${v:-?}"
    if yeterli "$v"; then
        if [ -z "$en_iyi_v" ] || { [ "$v" != "$en_iyi_v" ] && [ "$(printf '%s\n%s\n' "$en_iyi_v" "$v" | sort -V | tail -1)" = "$v" ]; }; then
            en_iyi="$yol"; en_iyi_v="$v"
        fi
    fi
done < <(adaylar)

if [ -z "$en_iyi" ]; then
    echo "HATA: en az $EN_AZ sürümlü claude bulunamadı (görülen:${gorulen:- hiç}). Eski runner ile koşulmaz." >&2
    exit 1
fi
printf '%s\n' "$en_iyi"
